<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GatewayLockTest extends TestCase {
	private function lock(ILockingProvider $lockingProvider, ?IAppConfig $appConfig = null, int $retryForMs = 0): GatewayLock {
		return new GatewayLock($lockingProvider, $appConfig ?? $this->createMock(IAppConfig::class), $this->createMock(IConfig::class), $this->createMock(LoggerInterface::class), $retryForMs);
	}

	public function testLockIsReleasedOnErrorAndConfigIsReadFresh(): void {
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->expects($this->once())->method('acquireLock')->with('twofactor_gateway/gateway/whatsapp', ILockingProvider::LOCK_EXCLUSIVE);
		$lockingProvider->expects($this->once())->method('releaseLock')->with('twofactor_gateway/gateway/whatsapp', ILockingProvider::LOCK_EXCLUSIVE);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('clearCache');

		$this->expectException(\RuntimeException::class);
		$this->lock($lockingProvider, $appConfig)->run('GoWhatsApp', static fn () => throw new \RuntimeException('failed'));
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
}
