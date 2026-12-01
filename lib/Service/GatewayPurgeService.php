<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Empties a gateway: its instances, its primary configuration and the
 * two-factor data of every user who set it up. Nothing of the gateway is
 * left behind, so it is no longer offered and no user keeps a second factor
 * that cannot be loaded.
 *
 * Settings an admin tuned outside the gateway's fields (e.g. GoWhatsApp
 * health thresholds) and runtime state are kept; everything that is a
 * field of the gateway or a driver is removed by remove().
 */
class GatewayPurgeService {
	public function __construct(
		private GatewayFactory $gatewayFactory,
		private ProviderFactory $providerFactory,
		private GatewayConfigService $configService,
		private GatewayConfigurationSyncService $syncService,
		private IRegistry $registry,
		private IUserManager $userManager,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Users who use the gateway as a second factor.
	 *
	 * @return list<string>
	 */
	public function getEnabledUserIds(string $gatewayName): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('uid')
			->from('twofactor_providers')
			->where($qb->expr()->eq('provider_id', $qb->createNamedParameter(self::providerId($gatewayName))))
			->andWhere($qb->expr()->eq('enabled', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		return self::sorted($qb->executeQuery()->fetchFirstColumn());
	}

	/**
	 * Users with stored gateway data who do not use it as a second factor,
	 * e.g. an unfinished setup.
	 *
	 * @return list<string>
	 */
	public function getOtherUserIdsWithData(string $gatewayName): array {
		return array_values(array_diff(self::sorted($this->userPreferenceColumn($gatewayName, 'userid')), $this->getEnabledUserIds($gatewayName)));
	}

	/**
	 * Everything is resolved before anything is deleted, so a gateway or
	 * provider that cannot be loaded leaves the data untouched.
	 *
	 * @return int number of users who lost this second factor
	 */
	public function purge(string $gatewayName): int {
		$gatewayName = GatewayInstanceRegistry::gatewayOf($gatewayName);
		$gateways = [];
		foreach (GatewayInstanceRegistry::registryIds($gatewayName) as $id) {
			$gateways[$id] = $this->gatewayFactory->get($id);
		}
		$provider = $this->providerFactory->get($gatewayName);
		$enabledUserIds = $this->getEnabledUserIds($gatewayName);
		$userKeys = $this->userPreferenceColumn($gatewayName, 'configkey');

		// Users first: if a later step fails, a configured gateway without users
		// is left, never users on a dead gateway.
		// Disabling per user lets core notify listeners (activity, audit log);
		// cleanUp() catches rows of users that no longer exist.
		if ($provider instanceof IProvider) {
			foreach ($enabledUserIds as $uid) {
				$user = $this->userManager->get($uid);
				if ($user !== null) {
					$this->registry->disableProviderFor($provider, $user);
				}
			}
		}
		$this->registry->cleanUp(self::providerId($gatewayName));
		$this->deleteUserKeys($userKeys);

		foreach ($gateways as $id => $gateway) {
			if (!$gateway instanceof IGateway) {
				continue;
			}
			foreach ($this->configService->listInstances($gateway) as $instance) {
				$this->configService->deleteInstance($gateway, $instance['id']);
			}
			$gateway->remove();
			$this->appConfig->deleteKey(Application::APP_ID, GatewayConfigService::registryKey($id));
			// Driver selection of SMS and Telegram is no field of the gateway; a stale
			// one would make a reconfigured gateway ignore its instances.
			$this->appConfig->deleteKey(Application::APP_ID, $id . '_provider_name');
			// Instance field values (`<id>:<instance>:<field>`), also those of earlier
			// drivers after a switch (e.g. SMS) and of instances missing from the registry.
			$this->deleteKeysWithPrefix($id . ':');
		}

		return count($enabledUserIds);
	}

	/** Call after releasing the gateway lock: the sync may talk to external services. */
	public function syncAfterPurge(string $gatewayName): void {
		try {
			$this->syncService->syncAfterConfigurationChange($this->gatewayFactory->get(GatewayInstanceRegistry::gatewayOf($gatewayName)));
		} catch (\Throwable $e) {
			// The gateway is gone already; a failed follow-up sync must not report the purge as failed.
			$this->logger->warning('Sync after removing gateway {gateway} failed', ['gateway' => $gatewayName, 'exception' => $e]);
		}
	}

	private function deleteKeysWithPrefix(string $prefix): void {
		foreach ($this->appConfig->getKeys(Application::APP_ID) as $key) {
			if (str_starts_with($key, $prefix)) {
				$this->appConfig->deleteKey(Application::APP_ID, $key);
			}
		}
	}

	/** @param list<string> $keys */
	private function deleteUserKeys(array $keys): void {
		foreach ($keys as $key) {
			$this->userConfig->deleteKey(Application::APP_ID, $key);
		}
	}

	private static function providerId(string $gatewayName): string {
		return 'gateway_' . GatewayInstanceRegistry::gatewayOf($gatewayName);
	}

	/**
	 * @param list<mixed> $ids
	 * @return list<string>
	 */
	private static function sorted(array $ids): array {
		$ids = array_map('strval', $ids);
		sort($ids);
		return $ids;
	}

	/**
	 * A column of the gateway's rows in the users' app config (StateStorage keys).
	 *
	 * @param 'userid'|'configkey' $column
	 * @return list<string>
	 */
	private function userPreferenceColumn(string $gatewayName, string $column): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct($column)
			->from('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->like('configkey', $qb->createNamedParameter(
				$this->db->escapeLikeParameter(StateStorage::keyPrefix(GatewayInstanceRegistry::gatewayOf($gatewayName))) . '%')));
		return array_map('strval', $qb->executeQuery()->fetchFirstColumn());
	}
}
