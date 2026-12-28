<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Exception\GatewayChangedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeException;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayConfigurationSyncService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayPurgeImpact;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
use OCA\TwoFactorGateway\Service\GatewayUserDataService;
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
	private LoggerInterface&MockObject $logger;

	private function makeService(IGateway $gateway, ?IProvider $provider = null, ?\Exception $resolutionFailure = null): GatewayPurgeService {
		$gatewayFactory = $this->createStub(GatewayFactory::class);
		$gatewayFactory->method('get')->willReturn($gateway);
		$providerFactory = $this->createStub(ProviderFactory::class);
		if ($resolutionFailure === null) {
			$providerFactory->method('get')->willReturn($provider ?? $this->createStub(IProvider::class));
		} else {
			$providerFactory->method('get')->willThrowException($resolutionFailure);
		}
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnArgument(2);
		$this->registry = $this->createMock(IRegistry::class);
		$this->registry->method('cleanUp')->willReturnCallback(static fn (string $providerId) => Server::get(IRegistry::class)->cleanUp($providerId));
		$this->logger = $this->createMock(LoggerInterface::class);

		return new GatewayPurgeService(
			$gatewayFactory,
			$providerFactory,
			new GatewayUserDataService($this->registry, Server::get(IUserManager::class), Server::get(IUserConfig::class), Server::get(IDBConnection::class)),
			new GatewayInstanceRegistry($this->appConfig),
			$this->appConfig,
			$this->createStub(GatewayConfigurationSyncService::class),
			$this->logger,
		);
	}

	public function testUsersAreSplitIntoEnabledAndOthersWithData(): void {
		$this->enable(self::USER, 'gateway_signal');
		$this->setUserValue(self::USER, 'signal_verified', 'true');
		$this->setUserValue(self::OTHER_USER, 'signal_verification_code', '123456');
		$this->setUserValue(self::OTHER_USER, 'sms_verified', 'true');

		$service = $this->makeService($this->createStub(IGateway::class));

		$this->assertSame([self::USER], $service->inspect('Signal')->enabledUsers);
		$this->assertSame([self::OTHER_USER], $service->inspect('signal')->otherUsers);
		$this->assertSame([], $service->inspect('sms')->enabledUsers);
		$this->assertSame([self::OTHER_USER], $service->inspect('sms')->otherUsers);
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
		$provider = $this->createMock(IProvider::class);
		$service = $this->makeService($gateway, $provider);
		$this->appConfig->method('getKeys')->willReturn(['signal:a:url', 'signal:a:old_driver_token', 'signal:b:url', 'signal:c:url', 'sms_provider_name']);
		$removedKeys = [];
		$this->appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key) use (&$removedKeys): void {
			$removedKeys[] = $key;
		});
		// Only the existing user gets the per-user event; cleanUp() takes the rest.
		$this->registry->expects($this->once())->method('disableProviderFor')
			->with($provider, $this->callback(static fn (IUser $user): bool => $user->getUID() === self::USER));

		$this->assertCount(2, $service->purge('Signal')->enabledUsers);
		sort($removedKeys);
		$this->assertSame(['instances:signal', 'signal:a:old_driver_token', 'signal:a:url', 'signal:b:url', 'signal:c:url', 'signal_provider_name', 'visibility-pending:signal'], $removedKeys);
		$this->assertSame(['sms_verified' => 'true'], $this->userValues(self::USER));
		$this->assertSame(0, $this->providerRows('gateway_signal'));
		$this->assertSame(1, $this->providerRows('gateway_sms'));
	}

	public function testNothingIsDeletedWhenTheProviderCannotBeLoaded(): void {
		$this->enable(self::USER, 'gateway_signal');
		$gateway = $this->createMock(IGateway::class);
		$gateway->expects($this->never())->method('remove');
		$cause = new \InvalidArgumentException('Invalid type <signal>');
		$service = $this->makeService($gateway, resolutionFailure: $cause);
		$this->logger->expects($this->once())->method('error');

		try {
			$service->purge('signal');
			$this->fail('purge() should fail');
		} catch (GatewayPurgeException $e) {
			$this->assertSame('resolution', $e->stage);
			$this->assertSame($cause, $e->getPrevious());
		}
		$this->assertSame(1, $this->providerRows('gateway_signal'));
	}

	public function testSameNumberOfDifferentUsersInvalidatesConfirmation(): void {
		$this->enable(self::USER, 'gateway_signal');
		$gateway = $this->createMock(IGateway::class);
		$gateway->expects($this->never())->method('remove');
		$service = $this->makeService($gateway);

		try {
			$service->purge('signal', new GatewayPurgeImpact([self::OTHER_USER], [], []));
			$this->fail('Changed users must require confirmation again');
		} catch (GatewayChangedException) {
			$this->assertSame(1, $this->providerRows('gateway_signal'));
		}
	}
}
