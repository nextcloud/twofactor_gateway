<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayConfigService;
use OCA\TwoFactorGateway\Service\GatewayConfigurationSyncService;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class GatewayPurgeServiceTest extends AppTestCase {
	private const USER = 'purge-test-user';
	private const OTHER_USER = 'purge-test-other';

	protected function tearDown(): void {
		Server::get(IUserManager::class)->get(self::USER)?->delete();
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('twofactor_providers')
			->where($qb->expr()->in('uid', $qb->createNamedParameter([self::USER, self::OTHER_USER], IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
		$qb = $db->getQueryBuilder();
		$qb->delete('preferences')
			->where($qb->expr()->in('userid', $qb->createNamedParameter([self::USER, self::OTHER_USER], IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	private function enable(string $uid, string $providerId): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('twofactor_providers')
			->values([
				'provider_id' => $qb->createNamedParameter($providerId),
				'uid' => $qb->createNamedParameter($uid),
				'enabled' => $qb->createNamedParameter(1),
			])
			->executeStatement();
	}

	private function setUserValue(string $uid, string $key, string $value): void {
		Server::get(IUserConfig::class)->setValueString($uid, Application::APP_ID, $key, $value);
	}

	/** @return array<string, string> configkey => configvalue of one user */
	private function userValues(string $uid): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('configkey', 'configvalue')
			->from('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)));
		$values = [];
		foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
			$values[(string)$row['configkey']] = (string)$row['configvalue'];
		}
		ksort($values);
		return $values;
	}

	private function providerRows(string $providerId): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('twofactor_providers')
			->where($qb->expr()->eq('provider_id', $qb->createNamedParameter($providerId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private IAppConfig&MockObject $appConfig;
	private IRegistry&MockObject $registry;

	private function makeService(IGateway $gateway, GatewayConfigService $configService, ?IProvider $provider = null): GatewayPurgeService {
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('get')->with('signal')->willReturn($gateway);
		$providerFactory = $this->createMock(ProviderFactory::class);
		$providerFactory->method('get')->with('signal')->willReturn($provider ?? $this->createMock(IProvider::class));
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->registry = $this->createMock(IRegistry::class);
		$this->registry->method('cleanUp')->willReturnCallback(static fn (string $providerId) => Server::get(IRegistry::class)->cleanUp($providerId));

		return new GatewayPurgeService(
			$gatewayFactory,
			$providerFactory,
			$configService,
			$this->createMock(GatewayConfigurationSyncService::class),
			$this->registry,
			Server::get(IUserManager::class),
			Server::get(IUserConfig::class),
			$this->appConfig,
			Server::get(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testUsersAreSplitIntoEnabledAndOthersWithData(): void {
		$this->enable(self::USER, 'gateway_signal');
		$this->setUserValue(self::USER, 'signal_verified', 'true');
		$this->setUserValue(self::OTHER_USER, 'signal_verification_code', '123456');
		$this->setUserValue(self::OTHER_USER, 'sms_verified', 'true');

		$service = $this->makeService($this->createMock(IGateway::class), $this->createMock(GatewayConfigService::class));

		$this->assertSame([self::USER], $service->getEnabledUserIds('Signal'));
		$this->assertSame([self::OTHER_USER], $service->getOtherUserIdsWithData('signal'));
		$this->assertSame([], $service->getEnabledUserIds('sms'));
		$this->assertSame([self::OTHER_USER], $service->getOtherUserIdsWithData('sms'));
	}

	public function testPurgeRemovesConfigurationAndUserDataOfThisGatewayOnly(): void {
		Server::get(IUserManager::class)->createUser(self::USER, 'Purge-test-password-1234');
		$this->enable(self::USER, 'gateway_signal');
		$this->enable(self::USER, 'gateway_sms');
		$this->enable(self::OTHER_USER, 'gateway_signal');
		$this->setUserValue(self::USER, 'signal_verified', 'true');
		$this->setUserValue(self::USER, 'signal_identifier', '+4917000000');
		$this->setUserValue(self::USER, 'sms_verified', 'true');

		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn('signal');
		$gateway->expects($this->once())->method('remove');
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->method('listInstances')->with($gateway)->willReturn([['id' => 'a'], ['id' => 'b']]);
		$deleted = [];
		$configService->method('deleteInstance')->willReturnCallback(function (IGateway $gw, string $id) use (&$deleted): void {
			$deleted[] = $id;
		});
		$provider = $this->createMock(IProvider::class);
		$service = $this->makeService($gateway, $configService, $provider);
		$this->appConfig->method('getKeys')->willReturn(['signal:a:url', 'signal:a:old_driver_token', 'signal:b:url', 'signal:c:url', 'sms_provider_name']);
		$removedKeys = [];
		$this->appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key) use (&$removedKeys): void {
			$removedKeys[] = $key;
		});
		// Only the existing user gets the per-user event; cleanUp() takes the rest.
		$this->registry->expects($this->once())->method('disableProviderFor')
			->with($provider, $this->callback(static fn (IUser $user): bool => $user->getUID() === self::USER));

		$this->assertSame(2, $service->purge('Signal'));

		$this->assertSame(['a', 'b'], $deleted);
		sort($removedKeys);
		$this->assertSame(['instances:signal', 'signal:a:old_driver_token', 'signal:a:url', 'signal:b:url', 'signal:c:url', 'signal_provider_name'], $removedKeys);
		$this->assertSame(['sms_verified' => 'true'], $this->userValues(self::USER));
		$this->assertSame(0, $this->providerRows('gateway_signal'));
		$this->assertSame(1, $this->providerRows('gateway_sms'));
	}

	public function testNothingIsDeletedWhenTheProviderCannotBeLoaded(): void {
		$this->enable(self::USER, 'gateway_signal');
		$gateway = $this->createMock(IGateway::class);
		$gateway->expects($this->never())->method('remove');
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->expects($this->never())->method('deleteInstance');
		$service = $this->makeService($gateway, $configService);
		$providerFactory = new \ReflectionProperty(GatewayPurgeService::class, 'providerFactory');
		$failing = $this->createMock(ProviderFactory::class);
		$failing->method('get')->willThrowException(new \InvalidArgumentException('Invalid type <signal>'));
		$providerFactory->setValue($service, $failing);

		try {
			$service->purge('signal');
			$this->fail('purge() should fail');
		} catch (\InvalidArgumentException) {
		}
		$this->assertSame(1, $this->providerRows('gateway_signal'));
	}
}
