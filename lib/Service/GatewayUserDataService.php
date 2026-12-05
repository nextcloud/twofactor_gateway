<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;

class GatewayUserDataService {
	public function __construct(
		private IRegistry $registry,
		private IUserManager $userManager,
		private IUserConfig $userConfig,
		private IDBConnection $db,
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
	 * @param list<string> $enabledUserIds
	 * @return list<string>
	 */
	public function getOtherUserIdsWithData(string $gatewayName, array $enabledUserIds): array {
		return array_values(array_diff(self::sorted($this->userPreferenceColumn($gatewayName, 'userid')), $enabledUserIds));
	}

	/**
	 * Disable existing users through the core API so listeners receive the event.
	 * Remove orphaned assignments and only the selected gateway's preferences.
	 *
	 * @param list<string> $enabledUserIds
	 */
	public function remove(string $gatewayName, IProvider $provider, array $enabledUserIds): void {
		$userKeys = $this->userPreferenceColumn($gatewayName, 'configkey');
		foreach ($enabledUserIds as $uid) {
			$user = $this->userManager->get($uid);
			if ($user !== null) {
				$this->registry->disableProviderFor($provider, $user);
			}
		}
		$this->registry->cleanUp(self::providerId($gatewayName));
		foreach ($userKeys as $key) {
			$this->userConfig->deleteKey(Application::APP_ID, $key);
		}
	}

	/**
	 * Delete the users' stored data of a gateway nobody uses, e.g. unfinished setups.
	 *
	 * @return int number of users whose data was deleted
	 */
	public function deleteUnusedData(string $gatewayName): int {
		$users = count($this->userPreferenceColumn($gatewayName, 'userid'));
		foreach ($this->userPreferenceColumn($gatewayName, 'configkey') as $key) {
			$this->userConfig->deleteKey(Application::APP_ID, $key);
		}
		return $users;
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
		sort($ids, SORT_STRING);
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
