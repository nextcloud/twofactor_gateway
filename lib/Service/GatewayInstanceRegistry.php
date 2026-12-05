<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Counts the instances of a gateway and its catalog drivers.
 *
 * Only reads non-lazy app config keys that core has already loaded, so it is
 * cheap enough for every request.
 */
class GatewayInstanceRegistry {
	/**
	 * Catalog drivers with their own instance registry, per gateway.
	 * GatewayInstanceRegistryTest checks this against the driver classes.
	 */
	public const DRIVER_IDS = [
		'whatsapp' => ['gowhatsapp', 'whatsappbusiness'],
	];

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * Decode a stored instance registry. Anything but a JSON array is empty.
	 *
	 * @return list<array{id: string, ...}>
	 */
	public static function decodeRegistry(string $raw): array {
		$data = json_decode($raw, true);
		if (!is_array($data) || !array_is_list($data)) {
			return [];
		}
		$entries = [];
		foreach ($data as $entry) {
			if (is_array($entry) && is_string($entry['id'] ?? null) && trim($entry['id']) !== '') {
				/** @var array{id: string, ...} $entry */
				$entries[$entry['id']] ??= $entry;
			}
		}
		return array_values($entries);
	}

	/** The gateway a catalog driver belongs to; other ids are returned unchanged. */
	public static function gatewayOf(string $id): string {
		$id = strtolower($id);
		foreach (self::DRIVER_IDS as $gatewayName => $driverIds) {
			if (in_array($id, $driverIds, true)) {
				return $gatewayName;
			}
		}
		return $id;
	}

	/**
	 * The gateway and its catalog drivers.
	 *
	 * @return list<string>
	 */
	public static function registryIds(string $gatewayName): array {
		$gatewayName = self::gatewayOf($gatewayName);
		return [$gatewayName, ...(self::DRIVER_IDS[$gatewayName] ?? [])];
	}

	/** Instances of the gateway and its catalog drivers. */
	public function countInstances(string $gatewayName): int {
		return count($this->getInstanceIds($gatewayName));
	}

	/** @return list<string> Qualified instance identifiers, in stable order */
	public function getInstanceIds(string $gatewayName): array {
		$ids = [];
		foreach (self::registryIds($gatewayName) as $id) {
			$registry = $this->appConfig->getValueString(Application::APP_ID, GatewayConfigService::registryKey($id), '[]');
			foreach (self::decodeRegistry($registry) as $entry) {
				$ids[] = $id . ':' . $entry['id'];
			}
		}
		sort($ids, SORT_STRING);
		return $ids;
	}

	/**
	 * A gateway is configured if it or one of its catalog drivers has a
	 * complete instance (as stored in its registry record).
	 *
	 * That is enough because the write paths keep two invariants:
	 * - a complete primary configuration always has an instance: the
	 *   migrations create one from it, and every configuration path creates
	 *   instances;
	 * - a gateway without instances has no user data: deleting the last
	 *   instance or `occ twofactorauth:gateway:remove` purge it
	 *   (GatewayPurgeService).
	 */
	public function isConfigured(string $gatewayName): bool {
		foreach (self::registryIds($gatewayName) as $id) {
			$registry = $this->appConfig->getValueString(Application::APP_ID, GatewayConfigService::registryKey($id), '[]');
			foreach (self::decodeRegistry($registry) as $meta) {
				// Records saved before completeness was stored count as complete.
				if (($meta['complete'] ?? true) !== false) {
					return true;
				}
			}
		}
		return false;
	}

	/** Keep existing factors loadable until the upgrade repair succeeds. */
	public function isPreparationPending(string $gatewayName): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::preparationKey($gatewayName), '0') === '1';
	}

	public function setPreparationPending(string $gatewayName, bool $pending): void {
		$key = self::preparationKey($gatewayName);
		if ($pending) {
			$this->appConfig->setValueString(Application::APP_ID, $key, '1');
		} else {
			$this->appConfig->deleteKey(Application::APP_ID, $key);
		}
	}

	private static function preparationKey(string $gatewayName): string {
		return 'visibility-pending:' . self::gatewayOf($gatewayName);
	}
}
