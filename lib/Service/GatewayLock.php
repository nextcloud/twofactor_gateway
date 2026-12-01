<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Exception\GatewayLockUnavailableException;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Serialises writes to a gateway's instance registry and its purge.
 *
 * Uses core's ILockingProvider, the same backend for web and occ. Core
 * releases all locks of a request when it shuts down, also after a fatal
 * error or timeout (register_shutdown_function in lib/OC.php). A caller that
 * finds the lock taken retries for up to two seconds, then gets
 * GatewayBusyException. Writes are rejected when file locking is disabled.
 * A killed process (SIGKILL, Ctrl+C in occ) runs no shutdown; its lock then
 * stays until filelocking.ttl (default one hour).
 */
class GatewayLock {
	private const RETRY_SLEEP_MS = 50;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private GatewayRegistryFreshness $registryFreshness,
		private IConfig $config,
		private int $retryForMs = 2000,
	) {
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 * @throws GatewayBusyException if the lock stays taken while retrying
	 */
	public function run(string $gatewayName, callable $callback): mixed {
		$key = self::key($gatewayName);
		$this->acquire($key);
		try {
			$this->registryFreshness->refresh($gatewayName);
			return $callback();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private static function key(string $gatewayName): string {
		return 'twofactor_gateway/gateway/' . GatewayInstanceRegistry::gatewayOf($gatewayName);
	}

	/**
	 * As run(), but an upgrade must not skip its work: if the lock cannot be
	 * taken (file locking disabled, a stale lock of a killed occ run, a failing
	 * locking backend) the callback runs unlocked, and a failed freshness
	 * check does not stop it.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function runDuringUpgrade(string $gatewayName, callable $callback): mixed {
		$key = self::key($gatewayName);
		try {
			$this->acquire($key);
		} catch (\Throwable) {
			return $callback();
		}
		try {
			try {
				$this->registryFreshness->refresh($gatewayName);
			} catch (\Throwable) {
				// The cache was cleared; the callback reads the stored registry.
			}
			return $callback();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @throws GatewayBusyException */
	private function acquire(string $key): void {
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			throw new GatewayLockUnavailableException('File locking must be enabled to change gateways.');
		}
		$deadline = hrtime(true) + $this->retryForMs * 1_000_000;
		while (true) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if (hrtime(true) >= $deadline) {
					throw new GatewayBusyException('Another change to this gateway is running. Please try again.', 0, $e);
				}
			}
			usleep(self::RETRY_SLEEP_MS * 1000);
		}
	}
}
