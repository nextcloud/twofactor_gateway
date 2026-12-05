<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Exception\GatewayRegistryStaleException;
use OCA\TwoFactorGateway\Service\GatewayRegistryFreshness;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class GatewayRegistryFreshnessTest extends TestCase {
	public function testStaleCachedRegistryCannotBeWritten(): void {
		$db = Server::get(IDBConnection::class);
		$gateway = 'test-registry-' . bin2hex(random_bytes(8));
		$key = 'instances:' . $gateway;
		$registry = '[{"id":"current"}]';
		$qb = $db->getQueryBuilder();
		$qb->insert('appconfig')->values([
			'appid' => $qb->createNamedParameter(Application::APP_ID),
			'configkey' => $qb->createNamedParameter($key),
			'configvalue' => $qb->createNamedParameter($registry),
		])->executeStatement();
		try {
			$cache = $this->createMock(IAppConfig::class);
			$cache->expects($this->exactly(2))->method('clearCache')->with(true);
			$cache->method('getValueString')->with(Application::APP_ID, $key, '[]')->willReturnOnConsecutiveCalls($registry, '[]');
			$freshness = new GatewayRegistryFreshness($cache, $db);
			$freshness->refresh($gateway);
			$this->expectException(GatewayRegistryStaleException::class);
			$freshness->refresh($gateway);
		} finally {
			$qb = $db->getQueryBuilder();
			$qb->delete('appconfig')
				->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
				->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)))
				->executeStatement();
		}
	}
}
