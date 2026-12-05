<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OC\Lock\DBLockingProvider;
use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Exception\GatewayLockUnavailableException;
use OCA\TwoFactorGateway\Exception\GatewayRegistryStaleException;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayRegistryFreshness;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class GatewayLockTest extends TestCase {
	private function lock(ILockingProvider $lockingProvider, ?GatewayRegistryFreshness $freshness = null, int $retryForMs = 0, bool $enabled = true): GatewayLock {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->with('filelocking.enabled', true)->willReturn($enabled);
		return new GatewayLock($lockingProvider, $freshness ?? $this->createStub(GatewayRegistryFreshness::class), $config, $retryForMs);
	}

	public function testLockIsReleasedOnErrorAndConfigIsReadFresh(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->expects($this->once())->method('acquireLock')->with('twofactor_gateway/gateway/whatsapp', ILockingProvider::LOCK_EXCLUSIVE);
		$lockingProvider->expects($this->once())->method('releaseLock')->with('twofactor_gateway/gateway/whatsapp', ILockingProvider::LOCK_EXCLUSIVE);
		$freshness = $this->createMock(GatewayRegistryFreshness::class);
		$freshness->expects($this->once())->method('refresh')->with('GoWhatsApp');

		$this->expectException(\RuntimeException::class);
		$this->lock($lockingProvider, $freshness)->run('GoWhatsApp', static fn () => throw new \RuntimeException('failed'));
	}

	public function testUpgradeRejectsMutationWithoutFileLocking(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->expects($this->never())->method('acquireLock');

		$this->expectException(GatewayLockUnavailableException::class);
		$this->lock($lockingProvider, null, 0, false)->runDuringUpgrade('signal', fn () => $this->fail('Upgrade mutated without locking'));
	}

	public function testUpgradeRejectsMutationWhenTheLockStaysTaken(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->method('acquireLock')->willThrowException(new LockedException('twofactor_gateway/gateway/signal'));
		$lockingProvider->expects($this->never())->method('releaseLock');

		$this->expectException(GatewayBusyException::class);
		$this->lock($lockingProvider)->runDuringUpgrade('signal', fn () => $this->fail('Upgrade mutated while another writer owns the lock'));
	}

	public function testUpgradeRejectsMutationWhenTheFreshnessCheckFails(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->expects($this->once())->method('releaseLock');
		$freshness = $this->createMock(GatewayRegistryFreshness::class);
		$freshness->method('refresh')->willThrowException(new GatewayRegistryStaleException('stale'));

		$this->expectException(GatewayRegistryStaleException::class);
		$this->lock($lockingProvider, $freshness)->runDuringUpgrade('signal', fn () => $this->fail('Upgrade mutated a stale registry'));
	}

	public function testRetriesUntilTheLockIsFree(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$calls = 0;
		$lockingProvider->expects($this->exactly(3))->method('acquireLock')->willReturnCallback(function () use (&$calls): void {
			if (++$calls < 3) {
				throw new LockedException('twofactor_gateway/gateway/signal');
			}
		});

		$this->assertSame(42, $this->lock($lockingProvider, null, 1000)->run('signal', static fn (): int => 42));
	}

	public function testGivesUpWhenTheLockStaysTaken(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->method('acquireLock')->willThrowException(new LockedException('twofactor_gateway/gateway/signal'));
		$lockingProvider->expects($this->never())->method('releaseLock');

		$this->expectException(GatewayBusyException::class);
		$this->lock($lockingProvider)->run('signal', static fn (): int => 42);
	}
	public function testDisabledLockingRejectsTheMutation(): void {
		$provider = $this->createMock(ILockingProvider::class);
		$provider->expects($this->never())->method('acquireLock');
		$this->expectException(GatewayLockUnavailableException::class);
		$this->lock($provider, enabled: false)->run('signal', fn () => $this->fail('Mutation was executed'));
	}

	public function testStaleRegistryReleasesLockWithoutMutating(): void {
		$provider = $this->createMock(ILockingProvider::class);
		$provider->expects($this->once())->method('releaseLock');
		$freshness = $this->createStub(GatewayRegistryFreshness::class);
		$freshness->method('refresh')->willThrowException(new GatewayRegistryStaleException());
		$this->expectException(GatewayRegistryStaleException::class);
		$this->lock($provider, $freshness)->run('signal', fn () => $this->fail('Mutation was executed'));
	}
	public function testIndependentDatabaseLockOwnersCannotWriteTheSameGateway(): void {
		$db = Server::get(IDBConnection::class);
		$time = Server::get(ITimeFactory::class);
		$firstProvider = new DBLockingProvider($db, $time);
		$secondProvider = new DBLockingProvider($db, $time);
		$first = $this->lock($firstProvider);
		$second = $this->lock($secondProvider);
		$id = 'tg-' . bin2hex(random_bytes(5));
		try {
			$first->run($id, function () use ($second, $id): void {
				try {
					$second->run($id, fn () => $this->fail('Competing mutation acquired the lock'));
					$this->fail('Expected a busy gateway');
				} catch (GatewayBusyException) {
					$this->assertSame(7, $second->run($id . '-other', static fn (): int => 7));
					try {
						$second->runDuringUpgrade($id, fn () => $this->fail('Upgrade bypassed an independently held database lock'));
						$this->fail('Expected a busy gateway during upgrade');
					} catch (GatewayBusyException) {
						$this->assertSame(8, $second->runDuringUpgrade($id . '-other', static fn (): int => 8));
					}
				}
			});
			$this->assertSame(42, $second->run($id, static fn (): int => 42));
		} finally {
			$firstProvider->releaseAll();
			$secondProvider->releaseAll();
			$qb = $db->getQueryBuilder();
			foreach ([$id, $id . '-other'] as $gateway) {
				$qb->delete('file_locks')
					->where($qb->expr()->eq('key', $qb->createNamedParameter('twofactor_gateway/gateway/' . $gateway)))
					->executeStatement();
			}
		}
	}
}
