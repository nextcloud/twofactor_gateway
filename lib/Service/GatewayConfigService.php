<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\GatewayInstanceNotFoundException;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldSensitivity;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IProviderCatalogGateway;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\IAppConfig;

/**
 * Manages multiple named configuration instances per gateway, stored in IAppConfig.
 *
 * Storage key patterns:
 *   Registry : "instances:{gatewayId}"             → JSON array of InstanceRecord
 *   Fields   : "{gatewayId}:{instanceId}:{field}"  → string value
 */
class GatewayConfigService {
	public function __construct(
		private IAppConfig $appConfig,
		private GatewayFactory $gatewayFactory,
		private AuditLogger $auditLogger,
	) {
	}

	/**
	 * Return the full list of available gateways together with their configured
	 * instances, ready to be serialised to the admin frontend.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function getGatewayList(): array {
		$result = [];
		foreach ($this->gatewayFactory->getFqcnList() as $fqcn) {
			$gateway = $this->gatewayFactory->get($fqcn);
			$settings = $gateway->getSettings();
			$gatewayEntry = [
				'id' => $settings->id ?? $gateway->getProviderId(),
				'name' => $settings->name,
				'instructions' => $settings->instructions,
				'allowMarkdown' => $settings->allowMarkdown,
				'fields' => array_map(fn ($f) => $f->jsonSerialize(), $settings->fields),
				'instances' => $this->listInstances($gateway),
			];

			if ($gateway instanceof IProviderCatalogGateway) {
				$gatewayEntry['providerSelector'] = $gateway->getProviderSelectorField()->jsonSerialize();
				$gatewayEntry['providerCatalog'] = array_map(
					static fn (array $provider): array => [
						'id' => (string)($provider['id'] ?? ''),
						'name' => (string)($provider['name'] ?? ''),
						'fields' => array_map(
							static fn ($field): array => $field->jsonSerialize(),
							$provider['fields'] ?? [],
						),
					],
					$gateway->getProviderCatalog(),
				);
			}

			$result[] = $gatewayEntry;
		}
		return $result;
	}

	/**
	 * List all configured instances for a gateway.
	 *
	 * @return list<array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string}>
	 */
	public function listInstances(IGateway $gateway): array {
		$registry = $this->loadRegistry($gateway->getProviderId());
		return array_values(array_map(fn (array $meta) => $this->buildInstanceRecord($gateway, $meta), $registry));
	}

	/** As refreshCompleteness(), for the gateway and each catalog driver registry. */
	public function refreshCompletenessWithDrivers(IGateway $gateway): void {
		foreach (GatewayInstanceRegistry::registryIds($gateway->getProviderId()) as $id) {
			try {
				$owner = $id === $gateway->getProviderId() ? $gateway : $this->gatewayFactory->get($id);
			} catch (\Throwable) {
				// A driver that cannot be loaded keeps its stored flags; the others are still refreshed.
				continue;
			}
			if (!$owner instanceof IGateway) {
				continue;
			}
			$this->refreshCompleteness($owner);
		}
	}

	/**
	 * Store in each registry record whether the instance is complete, so the
	 * visibility check at app registration can tell without the gateway
	 * services (GatewayInstanceRegistry::isConfigured()).
	 */
	private function refreshCompleteness(IGateway $gateway): void {
		$gatewayId = $gateway->getProviderId();
		try {
			$gateway->getSettings();
			if ($gateway instanceof IProviderCatalogGateway) {
				$gateway->getProviderCatalog();
			}
		} catch (\Throwable) {
			// Fails for every instance alike (e.g. Telegram whose default instance has an
			// unknown driver), so it says nothing about each one: keep the stored flags.
			return;
		}
		$registry = $this->loadRegistry($gatewayId);
		$changed = false;
		foreach ($registry as &$meta) {
			try {
				$complete = $this->buildInstanceRecord($gateway, $meta)['isComplete'];
			} catch (\Throwable) {
				// Only this instance fails, e.g. its stored values break the driver: it cannot send.
				$complete = false;
			}
			if (($meta['complete'] ?? null) !== $complete) {
				$meta['complete'] = $complete;
				$changed = true;
			}
		}
		unset($meta);
		if ($changed) {
			$this->saveRegistry($gatewayId, $registry);
		}
	}

	/**
	 * Return a single named instance.
	 *
	 * @return array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string}
	 * @throws GatewayInstanceNotFoundException
	 */
	public function getInstance(IGateway $gateway, string $instanceId): array {
		$meta = $this->findOrFail($gateway, $instanceId);
		return $this->buildInstanceRecord($gateway, $meta);
	}

	/**
	 * Create a new named configuration instance.
	 *
	 * The very first instance for a gateway automatically becomes the default.
	 *
	 * @param array<string, string> $config
	 * @param list<string> $groupIds
	 * @param int $priority
	 * @return array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string}
	 */
	public function createInstance(IGateway $gateway, string $label, array $config, array $groupIds = [], int $priority = 0, ?string $createdByUserId = null): array {
		$gatewayId = $gateway->getProviderId();
		$registry = $this->loadRegistry($gatewayId);

		$isFirst = empty($registry);
		$instanceId = $this->generateId();
		$this->storeFieldValues($gatewayId, $instanceId, $gateway, $config);

		$meta = [
			'id' => $instanceId,
			'label' => $label,
			'default' => $isFirst,
			'createdAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
			'groupIds' => $this->normalizeGroupIds($groupIds),
			'priority' => $this->normalizePriority($priority),
			'createdByUserId' => $this->normalizeCreatedByUserId($createdByUserId),
		];
		$record = $this->buildInstanceRecord($gateway, $meta);
		$meta['complete'] = $record['isComplete'];
		$registry[] = $meta;
		$this->saveRegistry($gatewayId, $registry);
		$this->logInstanceChange(Operation::InstanceCreated, $gatewayId, $record);

		return $record;
	}

	/**
	 * Update an existing instance's label and/or configuration.
	 *
	 * @param array<string, string> $config
	 * @param list<string> $groupIds
	 * @param int $priority
	 * @return array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string}
	 * @throws GatewayInstanceNotFoundException
	 */
	public function updateInstance(IGateway $gateway, string $instanceId, string $label, array $config, array $groupIds = [], int $priority = 0): array {
		$gatewayId = $gateway->getProviderId();
		$registry = $this->loadRegistry($gatewayId);
		$existingRecord = $this->getInstance($gateway, $instanceId);

		$record = null;
		foreach ($registry as &$meta) {
			if ($meta['id'] === $instanceId) {
				$meta['label'] = $label;
				$meta['groupIds'] = $this->normalizeGroupIds($groupIds);
				$meta['priority'] = $this->normalizePriority($priority);
				$this->storeFieldValues($gatewayId, $instanceId, $gateway, $config);
				$this->deleteObsoleteFieldValues($gatewayId, $instanceId, $gateway, $existingRecord, $config);
				$record = $this->buildInstanceRecord($gateway, $meta);
				$meta['complete'] = $record['isComplete'];
				break;
			}
		}
		unset($meta);

		if ($record === null) {
			throw new GatewayInstanceNotFoundException($gatewayId, $instanceId);
		}

		$this->saveRegistry($gatewayId, $registry);
		$this->logInstanceChange(Operation::InstanceUpdated, $gatewayId, $record);
		return $record;
	}

	/**
	 * Delete an instance.
	 *
	 * The registry is saved normalised: if the deleted instance was the
	 * default, the first remaining one becomes the default.
	 *
	 * @throws GatewayInstanceNotFoundException
	 */
	public function deleteInstance(IGateway $gateway, string $instanceId): void {
		$gatewayId = $gateway->getProviderId();
		$registry = $this->loadRegistry($gatewayId);

		$found = false;
		$registry = array_values(array_filter($registry, function (array $meta) use ($instanceId, &$found): bool {
			if ($meta['id'] === $instanceId) {
				$found = true;
				return false;
			}
			return true;
		}));

		if (!$found) {
			throw new GatewayInstanceNotFoundException($gatewayId, $instanceId);
		}

		$this->deleteFieldValues($gatewayId, $instanceId, $gateway);
		$registry = self::normalizeRegistryDefaults($registry);
		$this->saveRegistry($gatewayId, $registry);
		$this->auditLogger->log(Operation::InstanceDeleted, 'Gateway instance "%s" of gateway "%s" deleted', [
			'instanceId' => $instanceId,
			'gateway' => $gatewayId,
		]);
	}

	/**
	 * Promote an instance to the default.
	 *
	 * @throws GatewayInstanceNotFoundException
	 */
	public function setDefaultInstance(IGateway $gateway, string $instanceId): void {
		$gatewayId = $gateway->getProviderId();
		$registry = $this->loadRegistry($gatewayId);

		$found = false;
		$changed = false;
		foreach ($registry as &$meta) {
			if ($meta['id'] === $instanceId) {
				$changed = !$meta['default'];
				$meta['default'] = true;
				$found = true;
			} else {
				$meta['default'] = false;
			}
		}
		unset($meta);

		if (!$found) {
			throw new GatewayInstanceNotFoundException($gatewayId, $instanceId);
		}

		$this->saveRegistry($gatewayId, $registry);
		if ($changed) {
			$this->auditLogger->log(Operation::InstanceDefaultSet, 'Gateway instance "%s" of gateway "%s" set as default', [
				'instanceId' => $instanceId,
				'gateway' => $gatewayId,
			]);
		}
	}

	/**
	 * Create a default instance from a gateway's legacy primary configuration.
	 *
	 * Returns true if a new instance was created, false if the gateway was not
	 * fully configured (isComplete() returns false) or already has instances.
	 */
	public function createDefaultInstanceFromPrimaryConfiguration(IGateway $gateway): bool {
		if (!$gateway->isComplete()) {
			return false;
		}

		$gatewayId = $gateway->getProviderId();
		if (!empty($this->loadRegistry($gatewayId))) {
			return false;
		}

		$config = $gateway->getConfiguration();
		$this->createInstance($gateway, 'Default', $config);
		return true;
	}

	/**
	 * Id of the default instance in a stored registry, normalised as the
	 * service reads it: the first one marked default, else the first one.
	 */
	public static function defaultInstanceId(string $rawRegistry): string {
		foreach (self::normalizeRegistryDefaults(GatewayInstanceRegistry::decodeRegistry($rawRegistry)) as $meta) {
			if ($meta['default']) {
				return trim((string)($meta['id'] ?? ''));
			}
		}
		return '';
	}

	public static function registryKey(string $gatewayId): string {
		return 'instances:' . $gatewayId;
	}

	/**
	 * @return list<array{id: string, label: string, default: bool, createdAt: string, groupIds?: list<string>, priority?: int, createdByUserId?: ?string, complete?: bool}>
	 */
	private function loadRegistry(string $gatewayId): array {
		$raw = $this->appConfig->getValueString(Application::APP_ID, $this->registryKey($gatewayId), '[]');
		/** @var list<array{id: string, label: string, default: bool, createdAt: string, createdByUserId?: ?string, complete?: bool}> */
		$result = GatewayInstanceRegistry::decodeRegistry($raw);
		// Normalised in memory only: readers (login routing, admin list) run
		// without the gateway lock and must not write. Writers save it normalised.
		$normalized = self::normalizeRegistryDefaults($result);
		return $normalized;
	}

	/**
	 * @param list<array{id: string, label: string, default: bool, createdAt: string, groupIds?: list<string>, priority?: int, createdByUserId?: ?string, complete?: bool}> $registry
	 * @return list<array{id: string, label: string, default: bool, createdAt: string, groupIds?: list<string>, priority?: int, createdByUserId?: ?string, complete?: bool}>
	 */
	private static function normalizeRegistryDefaults(array $registry): array {
		if ($registry === []) {
			return $registry;
		}
		$hasDefault = false;
		foreach ($registry as $i => $meta) {
			$isDefault = !$hasDefault && (bool)($meta['default'] ?? false);
			$hasDefault = $hasDefault || $isDefault;
			$registry[$i]['default'] = $isDefault;
		}
		$registry = array_values($registry);
		if (!$hasDefault) {
			$registry[0]['default'] = true;
		}
		return $registry;
	}

	/**
	 * @param list<array{id: string, label: string, default: bool, createdAt: string, groupIds?: list<string>, priority?: int, createdByUserId?: ?string, complete?: bool}> $registry
	 */
	private function saveRegistry(string $gatewayId, array $registry): void {
		$this->appConfig->setValueString(Application::APP_ID, $this->registryKey($gatewayId), json_encode(array_values($registry), JSON_THROW_ON_ERROR));
	}

	/** @throws GatewayInstanceNotFoundException */
	private function findOrFail(IGateway $gateway, string $instanceId): array {
		foreach ($this->loadRegistry($gateway->getProviderId()) as $meta) {
			if ($meta['id'] === $instanceId) {
				return $meta;
			}
		}
		throw new GatewayInstanceNotFoundException($gateway->getProviderId(), $instanceId);
	}

	private function instanceFieldKey(string $gatewayId, string $instanceId, string $fieldName): string {
		return $gatewayId . ':' . $instanceId . ':' . $fieldName;
	}

	/**
	 * @param array<string, string> $config
	 */
	private function storeFieldValues(string $gatewayId, string $instanceId, IGateway $gateway, array $config): void {
		foreach ($this->resolvePersistedFieldDefinitions($gatewayId, $instanceId, $gateway, $config) as $fieldName => $field) {
			if (!array_key_exists($fieldName, $config)) {
				continue;
			}

			if ($this->shouldPreserveExistingSecretValue($gatewayId, $instanceId, $field, $config[$fieldName])) {
				continue;
			}

			$this->appConfig->setValueString(
				Application::APP_ID,
				$this->instanceFieldKey($gatewayId, $instanceId, $fieldName),
				(string)$config[$fieldName],
			);
		}
	}

	private function deleteFieldValues(string $gatewayId, string $instanceId, IGateway $gateway): void {
		$fieldNames = array_map(
			static fn (FieldDefinition $field): string => $field->field,
			$gateway->getSettings()->fields,
		);

		if ($gateway instanceof IProviderCatalogGateway) {
			$fieldNames[] = $gateway->getProviderSelectorField()->field;
			foreach ($gateway->getProviderCatalog() as $provider) {
				foreach ($provider['fields'] ?? [] as $providerField) {
					if ($providerField instanceof FieldDefinition) {
						$fieldNames[] = $providerField->field;
					}
				}
			}
		}

		foreach (array_values(array_unique($fieldNames)) as $fieldName) {
			$this->appConfig->deleteKey(
				Application::APP_ID,
				$this->instanceFieldKey($gatewayId, $instanceId, $fieldName),
			);
		}
	}

	/**
	 * Remove provider-specific values that no longer belong to the active catalog provider.
	 *
	 * @param array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string} $existingRecord
	 * @param array<string, string> $config
	 */
	private function deleteObsoleteFieldValues(string $gatewayId, string $instanceId, IGateway $gateway, array $existingRecord, array $config): void {
		if (!($gateway instanceof IProviderCatalogGateway)) {
			return;
		}

		$selector = $gateway->getProviderSelectorField();
		$previousProviderId = trim((string)($existingRecord['config'][$selector->field] ?? ''));
		$currentProviderId = trim((string)($config[$selector->field] ?? ''));

		if ($previousProviderId === '' || $currentProviderId === '' || $previousProviderId === $currentProviderId) {
			return;
		}

		$currentProviderFields = [];
		foreach ($gateway->getProviderCatalog() as $provider) {
			if ((string)($provider['id'] ?? '') !== $currentProviderId) {
				continue;
			}

			foreach ($provider['fields'] ?? [] as $providerField) {
				if ($providerField instanceof FieldDefinition) {
					$currentProviderFields[$providerField->field] = true;
				}
			}
			break;
		}

		foreach ($gateway->getProviderCatalog() as $provider) {
			if ((string)($provider['id'] ?? '') !== $previousProviderId) {
				continue;
			}

			foreach ($provider['fields'] ?? [] as $providerField) {
				if (!($providerField instanceof FieldDefinition)) {
					continue;
				}

				if (isset($currentProviderFields[$providerField->field])) {
					continue;
				}

				$this->appConfig->deleteKey(
					Application::APP_ID,
					$this->instanceFieldKey($gatewayId, $instanceId, $providerField->field),
				);
			}
			break;
		}
	}

	/** @return array<string, string> */
	private function loadFieldValues(string $gatewayId, string $instanceId, Settings $settings): array {
		$config = [];
		foreach ($settings->fields as $field) {
			$config[$field->field] = $this->appConfig->getValueString(
				Application::APP_ID,
				$this->instanceFieldKey($gatewayId, $instanceId, $field->field),
				$field->default,
			);
		}
		return $config;
	}

	/**
	 * @param array<string, string> $config
	 * @return array<string, FieldDefinition>
	 */
	private function resolvePersistedFieldDefinitions(string $gatewayId, string $instanceId, IGateway $gateway, array $config): array {
		$fieldDefinitions = [];
		foreach ($gateway->getSettings()->fields as $field) {
			$fieldDefinitions[$field->field] = $field;
		}

		if (!($gateway instanceof IProviderCatalogGateway)) {
			return $fieldDefinitions;
		}

		$selector = $gateway->getProviderSelectorField();
		$fieldDefinitions[$selector->field] = $selector;
		$selectedProvider = trim((string)($config[$selector->field]
			?? $this->appConfig->getValueString(
				Application::APP_ID,
				$this->instanceFieldKey($gatewayId, $instanceId, $selector->field),
				$selector->default,
			)));
		if ($selectedProvider === '') {
			return $fieldDefinitions;
		}

		foreach ($gateway->getProviderCatalog() as $provider) {
			if ((string)($provider['id'] ?? '') !== $selectedProvider) {
				continue;
			}

			foreach ($provider['fields'] ?? [] as $providerField) {
				if ($providerField instanceof FieldDefinition) {
					$fieldDefinitions[$providerField->field] = $providerField;
				}
			}
			break;
		}

		return $fieldDefinitions;
	}

	private function shouldPreserveExistingSecretValue(string $gatewayId, string $instanceId, FieldDefinition $field, string $value): bool {
		if (FieldSensitivity::fromNullable($field->getSensitivity()) !== FieldSensitivity::SECRET) {
			return false;
		}

		if (trim($value) !== '') {
			return false;
		}

		$existingValue = $this->appConfig->getValueString(
			Application::APP_ID,
			$this->instanceFieldKey($gatewayId, $instanceId, $field->field),
			"\0__missing__\0",
		);

		return $existingValue !== "\0__missing__\0";
	}

	private function generateId(): string {
		return bin2hex(random_bytes(8));
	}

	/**
	 * @param array{id: string, label: string, default: bool, createdAt: string, groupIds?: list<string>, priority?: int, createdByUserId?: ?string, complete?: bool} $meta
	 * @return array{id: string, label: string, default: bool, createdAt: string, config: array<string, string>, isComplete: bool, groupIds: list<string>, priority: int, createdByUserId: ?string}
	 */
	private function buildInstanceRecord(IGateway $gateway, array $meta): array {
		$settings = $gateway->getSettings();
		$config = $this->loadFieldValues($gateway->getProviderId(), $meta['id'], $settings);
		$completenessSettings = $settings;

		if ($gateway instanceof IProviderCatalogGateway) {
			$selector = $gateway->getProviderSelectorField();
			if (!array_key_exists($selector->field, $config)) {
				$config[$selector->field] = $this->appConfig->getValueString(
					Application::APP_ID,
					$this->instanceFieldKey($gateway->getProviderId(), $meta['id'], $selector->field),
					$selector->default,
				);
			}

			$selectedProvider = trim((string)$config[$selector->field]);

			if ($selectedProvider !== '') {
				foreach ($gateway->getProviderCatalog() as $provider) {
					if ((string)($provider['id'] ?? '') !== $selectedProvider) {
						continue;
					}

					$providerFields = array_values(array_filter(
						$provider['fields'] ?? [],
						static fn ($field): bool => $field instanceof FieldDefinition,
					));
					$allowedFieldNames = [$selector->field];

					foreach ($providerFields as $field) {
						$allowedFieldNames[] = $field->field;
						if (!array_key_exists($field->field, $config)) {
							$config[$field->field] = $this->appConfig->getValueString(
								Application::APP_ID,
								$this->instanceFieldKey($gateway->getProviderId(), $meta['id'], $field->field),
								$field->default,
							);
						}
					}

					$completenessSettings = new Settings(
						name: $settings->name,
						id: $settings->id,
						allowMarkdown: $settings->allowMarkdown,
						instructions: $settings->instructions,
						fields: array_values(array_merge([$selector], $providerFields)),
					);

					// Keep only selector + fields of the active provider.
					// This prevents stale fields from other providers from appearing in admin cards/forms.
					$config = array_intersect_key($config, array_flip($allowedFieldNames));
					break;
				}
			}
		}

		$isComplete = $this->isInstanceComplete($completenessSettings, $config);
		$groupIds = is_array($meta['groupIds'] ?? null) ? $this->normalizeGroupIds($meta['groupIds']) : [];
		$priority = $this->normalizePriority($meta['priority'] ?? 0);

		$record = new GatewayInstanceRecord(
			id: $meta['id'],
			label: $meta['label'],
			default: $meta['default'],
			createdAt: $meta['createdAt'],
			config: $config,
			isComplete: $isComplete,
			groupIds: $groupIds,
			priority: $priority,
			createdByUserId: $this->normalizeCreatedByUserId($meta['createdByUserId'] ?? null),
		);

		return $record->toArray();
	}

	/** @param list<string> $groupIds
	 * @return list<string>
	 */
	private function normalizeGroupIds(array $groupIds): array {
		$normalized = array_values(array_unique(array_filter(array_map(
			static fn ($groupId): string => trim((string)$groupId),
			$groupIds,
		), static fn (string $groupId): bool => $groupId !== '')));
		sort($normalized);
		return $normalized;
	}

	private function normalizePriority(mixed $priority): int {
		if (!is_numeric($priority)) {
			return 0;
		}

		return (int)$priority;
	}

	/**
	 * @param Operation::InstanceCreated|Operation::InstanceUpdated $operation
	 * @param array{id: string, groupIds: list<string>, priority: int, ...} $record
	 */
	private function logInstanceChange(Operation $operation, string $gatewayId, array $record): void {
		$action = $operation === Operation::InstanceCreated ? 'created' : 'updated';
		$this->auditLogger->log($operation, 'Gateway instance "%s" of gateway "%s" ' . $action . ' with groups [%s] and priority %s', [
			'instanceId' => $record['id'],
			'gateway' => $gatewayId,
			'groupIds' => implode(', ', $record['groupIds']),
			'priority' => $record['priority'],
		]);
	}

	private function normalizeCreatedByUserId(mixed $createdByUserId): ?string {
		$createdByUserId = trim((string)$createdByUserId);
		return $createdByUserId !== '' ? $createdByUserId : null;
	}

	/** @param array<string, string> $config */
	private function isInstanceComplete(Settings $settings, array $config): bool {
		// No fields: the driver could not be resolved, so nothing can be sent.
		if ($settings->fields === []) {
			return false;
		}
		foreach ($settings->fields as $field) {
			if ($field->optional) {
				continue;
			}
			if (!isset($config[$field->field]) || $config[$field->field] === '') {
				return false;
			}
		}
		return true;
	}
}
