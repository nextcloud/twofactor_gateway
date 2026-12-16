<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\GatewayLastInstancePermissionDeniedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeConfirmationRequiredException;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCP\IUser;

/** Coordinates administrative removal; controllers and commands handle presentation. */
class GatewayRemovalService {
	public function __construct(
		private GatewayConfigService $configService,
		private GatewayPermissionService $permissions,
		private GatewayInstanceRegistry $instanceRegistry,
		private GatewayPurgeService $purgeService,
		private GatewayConfigurationSyncService $syncService,
		private GatewayLock $gatewayLock,
		private AuditLogger $auditLogger,
	) {
	}

	public function inspectGateway(string $gatewayName): GatewayPurgeImpact {
		return $this->purgeService->inspect($gatewayName);
	}

	public function removeGateway(string $gatewayName, ?GatewayPurgeImpact $expected = null): GatewayPurgeImpact {
		$impact = $this->gatewayLock->run($gatewayName, fn (): GatewayPurgeImpact => $this->purgeService->purge($gatewayName, $expected));
		$this->logGatewayRemoved($gatewayName, $impact);
		$this->purgeService->syncAfterPurge($gatewayName);
		return $impact;
	}

	public function deleteInstance(?IUser $actor, IGateway $gateway, string $instanceId, bool $purge): void {
		$gatewayName = GatewayInstanceRegistry::gatewayOf($gateway->getProviderId());
		$purged = $this->gatewayLock->run($gatewayName, fn (): bool => $this->deleteOrPurge($actor, $gateway, $instanceId, $gatewayName, $purge));
		if ($purged) {
			$this->purgeService->syncAfterPurge($gatewayName);
			return;
		}
		$this->syncService->syncAfterConfigurationChange($gateway);
	}

	/** @return bool true if the whole gateway was purged */
	private function deleteOrPurge(?IUser $actor, IGateway $gateway, string $instanceId, string $gatewayName, bool $purge): bool {
		$this->permissions->assertCanDeleteInstance($actor, $this->configService->getInstance($gateway, $instanceId));
		if ($this->instanceRegistry->countInstances($gatewayName) > 1) {
			$this->configService->deleteInstance($gateway, $instanceId);
			return false;
		}

		if ($this->permissions->resolveViewScope($actor) !== GatewayViewScope::ADMIN) {
			throw new GatewayLastInstancePermissionDeniedException();
		}
		if (!$purge) {
			throw new GatewayPurgeConfirmationRequiredException();
		}
		$this->logGatewayRemoved($gatewayName, $this->purgeService->purge($gatewayName));
		return true;
	}

	private function logGatewayRemoved(string $gatewayName, GatewayPurgeImpact $impact): void {
		$this->auditLogger->log(Operation::GatewayRemoved, 'Gateway "%s" removed, %s user(s) lost it as second factor', [
			'gateway' => $gatewayName,
			'enabledUsers' => count($impact->enabledUsers),
		]);
	}
}
