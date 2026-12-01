<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Serialises writes to a gateway's instance registry and its purge.
 *
 * Uses core's ILockingProvider, the same backend for web and occ. Core
 * releases all locks of a request when it shuts down, also after a fatal
 * error or timeout (register_shutdown_function in lib/OC.php). A caller that
 * finds the lock taken retries for up to two seconds, then gets
 * GatewayBusyException. With file locking disabled the provider does not lock.
 * A killed process (SIGKILL, Ctrl+C in occ) runs no shutdown; its lock then
 * stays until filelocking.ttl (default one hour).
 */
class GatewayLock {
	private const RETRY_SLEEP_MS = 50;
	private static bool $warnedNoLocking = false;

	public function __construct(
		private ILockingProvider $lockingProvider,
		private IAppConfig $appConfig,
		private IConfig $config,
		private LoggerInterface $logger,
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
		$key = 'twofactor_gateway/gateway/' . GatewayInstanceRegistry::gatewayOf($gatewayName);
		$this->acquire($key);
		try {
			// Read what other requests wrote, not this request's cached copy. With
			// APCu, a request that loaded the config before the last write can still
			// put its older copy back into the shared cache (3 s TTL).
			$this->appConfig->clearCache();
			return $callback();
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @throws GatewayBusyException */
	private function acquire(string $key): void {
		if (!self::$warnedNoLocking && !$this->config->getSystemValueBool('filelocking.enabled', true)) {
			self::$warnedNoLocking = true;
			$this->logger->warning('File locking is disabled, so concurrent changes to two-factor gateways are not serialised.');
		}
		$deadline = hrtime(true) + $this->retryForMs * 1_000_000;
		while (true) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if (hrtime(true) >= $deadline) {
					throw new GatewayBusyException($e->getMessage(), 0, $e);
				}
			}
			usleep(self::RETRY_SLEEP_MS * 1000);
		}
	}
}
