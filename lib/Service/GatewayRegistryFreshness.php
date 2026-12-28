<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Exception\GatewayRegistryStaleException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/** Reject writes based on a registry repopulated by a concurrent reader. */
class GatewayRegistryFreshness {
	public function __construct(
		private IAppConfig $appConfig,
		private IDBConnection $db,
	) {
	}

	public function refresh(string $gatewayName): void {
		$this->appConfig->clearCache(true);
		$keys = array_map(GatewayConfigService::registryKey(...), GatewayInstanceRegistry::registryIds($gatewayName));
		$qb = $this->db->getQueryBuilder();
		$qb->select('configkey', 'configvalue')
			->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->in('configkey', $qb->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		try {
			$persisted = [];
			while ($row = $result->fetchAssociative()) {
				$persisted[(string)$row['configkey']] = (string)$row['configvalue'];
			}
		} finally {
			$result->closeCursor();
		}

		foreach ($keys as $key) {
			if ($this->appConfig->getValueString(Application::APP_ID, $key, '[]') !== ($persisted[$key] ?? '[]')) {
				throw new GatewayRegistryStaleException('The gateway configuration changed. Please try again.');
			}
		}
	}
}
