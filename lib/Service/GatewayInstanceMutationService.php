<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IGatewayConfigurationValidator;
use OCP\IUser;

/**
 * Administrative instance mutations. Resolve permissions and persisted state
 * under the gateway lock, but synchronize external sessions after release.
 *
 * @psalm-import-type GatewayInstanceArray from GatewayInstanceRecord
 */
class GatewayInstanceMutationService {
	public function __construct(
		private GatewayConfigService $configService,
		private GatewayPermissionService $permissions,
		private GatewayFieldSanitizer $fieldSanitizer,
		private GatewayLock $gatewayLock,
		private GatewayConfigurationSyncService $syncService,
	) {
	}

	/**
	 * @param array<string, string> $config
	 * @param list<string> $groupIds
	 * @return GatewayInstanceArray
	 */
	public function createInstance(?IUser $actor, IGateway $gateway, string $label, array $config, array $groupIds, int $priority): array {
		$record = $this->gatewayLock->run($gateway->getProviderId(), function () use ($actor, $gateway, $label, $config, $groupIds, $priority): array {
			$this->assertCanWrite($actor, $gateway, $config, $groupIds);
			if ($gateway instanceof IGatewayConfigurationValidator) {
				$config = $gateway->validateConfiguration($config);
			}
			return $this->configService->createInstance($gateway, $label, $config, $groupIds, $priority, $actor?->getUID());
		});
		$this->syncService->syncAfterConfigurationChange($gateway);
		return $record;
	}

	/**
	 * @param array<string, string> $config
	 * @param list<string> $groupIds
	 * @return GatewayInstanceArray
	 */
	public function updateInstance(?IUser $actor, IGateway $gateway, string $instanceId, string $label, array $config, array $groupIds, int $priority): array {
		$record = $this->gatewayLock->run($gateway->getProviderId(), function () use ($actor, $gateway, $instanceId, $label, $config, $groupIds, $priority): array {
			$previous = $this->configService->getInstance($gateway, $instanceId);
			$this->permissions->assertCanEditInstance($actor, $previous);
			$this->assertCanWrite($actor, $gateway, $config, $groupIds);
			if ($gateway instanceof IGatewayConfigurationValidator) {
				$config = $gateway->validateConfiguration($config, $previous['config']);
			}
			return $this->configService->updateInstance($gateway, $instanceId, $label, $config, $groupIds, $priority);
		});
		$this->syncService->syncAfterConfigurationChange($gateway);
		return $record;
	}

	public function setDefaultInstance(?IUser $actor, IGateway $gateway, string $instanceId): void {
		$this->gatewayLock->run($gateway->getProviderId(), function () use ($actor, $gateway, $instanceId): void {
			$this->permissions->assertCanManageRouting($actor, $this->configService->getInstance($gateway, $instanceId));
			$this->configService->setDefaultInstance($gateway, $instanceId);
		});
		$this->syncService->syncAfterConfigurationChange($gateway);
	}

	/**
	 * @param array<string, string> $config
	 * @param list<string> $groupIds
	 */
	private function assertCanWrite(?IUser $actor, IGateway $gateway, array $config, array $groupIds): void {
		$this->permissions->assertCanCreateInstanceForGroups($actor, $groupIds);
		$this->fieldSanitizer->assertCanWriteConfigurationFields($gateway->getSettings()->fields, $this->permissions->resolveViewScope($actor), $config);
	}
}
