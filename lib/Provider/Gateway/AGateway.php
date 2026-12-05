<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Gateway;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\IAppConfig;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class AGateway implements IGateway {
	use TConfigurable;
	public const SCHEMA = [];
	protected ?Settings $settings = null;

	public function __construct(
		public IAppConfig $appConfig,
	) {
	}

	/**
	 * @throws MessageTransmissionException
	 */
	#[\Override]
	abstract public function send(string $identifier, string $message, array $extra = []): void;

	#[\Override]
	public function isComplete(?Settings $settings = null): bool {
		if (!is_object($settings)) {
			$settings = $this->getSettings();
		}
		$providerId = $settings->id ?? $this->getProviderId();
		foreach ($settings->fields as $field) {
			if ($field->optional) {
				continue;
			}
			$key = self::keyFromFieldName($providerId, $field->field);
			// Use null so both lazy and non-lazy stored keys are found.
			if (!$this->appConfig->hasKey(Application::APP_ID, $key, null)) {
				return false;
			}
		}
		return true;
	}

	#[\Override]
	public function getConfiguration(?Settings $settings = null): array {
		if (!is_object($settings)) {
			$settings = $this->getSettings();
		}
		$providerId = $settings->id ?? $this->getProviderId();
		$config = [];
		foreach ($settings->fields as $field) {
			$config[$field->field] = $this->appConfig->getValueString(
				Application::APP_ID,
				self::keyFromFieldName($providerId, $field->field),
				$field->default,
			);
		}
		return $config;
	}

	/**
	 * Read the values collected by cliConfigure() for the instance being saved.
	 * Catalog gateways may need a different source from their active configuration.
	 *
	 * @return array<string, string>
	 */
	public function getCliConfiguration(): array {
		return $this->getConfiguration();
	}

	/** Forgets the cached settings, e.g. after the SMS driver was changed. */
	public function resetSettings(): void {
		$this->settings = null;
	}

	#[\Override]
	public function getSettings(): Settings {
		if ($this->settings !== null) {
			return $this->settings;
		}
		$this->settings = $this->createSettings();
		$this->settings->id = $this->settings->id ?? $this->getProviderId();
		return $this->settings;
	}

	#[\Override]
	abstract public function cliConfigure(InputInterface $input, OutputInterface $output): int;

	/**
	 * Clone the gateway with an ephemeral runtime configuration.
	 *
	 * @param array<string, string> $config
	 */
	public function withRuntimeConfig(array $config): static {
		$clone = clone $this;
		$clone->runtimeConfig = $config;
		return $clone;
	}

	#[\Override]
	public function remove(?Settings $settings = null): void {
		if (!is_object($settings)) {
			$settings = $this->getSettings();
		}
		// The field deleters take their keys from $this->settings; a driver's
		// settings must not stay cached as the gateway's own afterwards.
		$previous = $this->settings;
		$this->settings = $settings;
		try {
			foreach ($settings->fields as $field) {
				$method = 'delete' . $this->toCamel($field->field);
				$this->{$method}();
			}
		} finally {
			$this->settings = $previous;
		}
	}

	protected function toCamel(string $field): string {
		return str_replace(' ', '', ucwords(str_replace('_', ' ', $field)));
	}

	#[\Override]
	public function getProviderId(): string {
		$id = self::deriveIdFromFqcn(static::class);
		if ($id === null) {
			throw new \LogicException('Cannot derive gateway id from FQCN: ' . static::class);
		}
		return $id;
	}

	private static function deriveIdFromFqcn(string $fqcn): ?string {
		$prefix = 'OCA\\TwoFactorGateway\\Provider\\Channel\\';
		if (strncmp($fqcn, $prefix, strlen($prefix)) !== 0) {
			return null;
		}
		$rest = substr($fqcn, strlen($prefix));
		$sep = strpos($rest, '\\');
		if ($sep === false || substr($rest, $sep + 1) !== 'Gateway') {
			return null;
		}
		$type = substr($rest, 0, $sep);
		return $type !== '' ? strtolower($type) : null;
	}
}
