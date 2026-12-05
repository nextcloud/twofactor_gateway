<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Migration;

use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IProviderCatalogGateway;
use OCA\TwoFactorGateway\Service\GatewayConfigService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayUserDataService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Only gateways with a complete instance are offered. On every upgrade (a new
 * version can add required fields) this recomputes the stored completeness.
 * A gateway from before instances sends from its primary configuration
 * (GatewayDispatchService); it gets an instance from it, so it stays offered.
 * Users of a gateway that is not configured are reported.
 */
class KeepConfiguredGatewaysOffered implements IRepairStep {
	public function __construct(
		private GatewayFactory $gatewayFactory,
		private GatewayConfigService $gatewayConfigService,
		private GatewayInstanceRegistry $gatewayInstanceRegistry,
		private GatewayUserDataService $userData,
		private GatewayLock $gatewayLock,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Keep configured two-factor gateways offered, report users of unconfigured ones';
	}

	#[\Override]
	public function run(IOutput $output): void {
		foreach ($this->gatewayFactory->getFqcnList() as $fqcn) {
			try {
				$gateway = $this->gatewayFactory->get($fqcn);
				$gatewayName = $gateway->getProviderId();
				// Only this independent marker may be written before taking the lock.
				// It prevents hiding a working legacy factor if preparation is deferred.
				$this->gatewayInstanceRegistry->setPreparationPending($gatewayName, true);
				$this->gatewayLock->runDuringUpgrade($gatewayName, function () use ($gateway, $gatewayName, $output): void {
					if ($this->prepareGateway($gateway, $output)) {
						$this->gatewayInstanceRegistry->setPreparationPending($gatewayName, false);
					}
				});
			} catch (\Throwable $e) {
				// One broken gateway must not keep the others from being prepared.
				$output->warning("Could not prepare gateway $fqcn: {$e->getMessage()}. Retry with occ maintenance:repair.");
			}
		}
	}

	private function prepareGateway(IGateway $gateway, IOutput $output): bool {
		$gatewayName = $gateway->getProviderId();
		$this->gatewayConfigService->refreshCompletenessWithDrivers($gateway);
		if ($this->gatewayInstanceRegistry->isConfigured($gatewayName)) {
			return true;
		}
		// Only a gateway from before instances: purging the last instance also
		// deletes the primary configuration, and the admin settings do not
		// maintain it, so next to instances it may be outdated.
		$restoreFailed = false;
		if ($this->gatewayInstanceRegistry->countInstances($gatewayName) === 0) {
			try {
				$this->restorePrimaryConfiguration($gateway, $output);
			} catch (\Throwable $e) {
				// E.g. a driver the new version no longer has; the report on affected users must still run.
				$restoreFailed = true;
				$output->warning("Could not restore gateway $gatewayName from its primary configuration: {$e->getMessage()}. Retry with occ maintenance:repair.");
			}
		}
		if ($this->gatewayInstanceRegistry->isConfigured($gatewayName)) {
			return true;
		}
		$enabled = $this->userData->getEnabledUserIds($gatewayName);
		$users = count($enabled);
		if ($users > 0) {
			$others = count($this->userData->getOtherUserIdsWithData($gatewayName, $enabled));
			if ($restoreFailed) {
				$output->warning("$users user(s) use $gatewayName as a second factor, but its preparation failed; $others more user(s) have stored setup data. The provider stays registered until preparation succeeds. Resolve the error and run occ maintenance:repair.");
			} else {
				$output->warning("$users user(s) use $gatewayName as a second factor, but it is not configured, so it is no longer offered; $others more user(s) have stored setup data (unfinished or disabled). Until it is configured again they cannot log in with it, and occ twofactorauth:disable does not work for a provider that is not registered. Configure it again, or run occ twofactorauth:gateway:remove $gatewayName to remove it with all their data.");
			}
			return !$restoreFailed;
		}
		// Incomplete instances may be completed again, and a primary configuration
		// that failed to restore may be fixed: keep their users' data then.
		if (!$restoreFailed && $this->gatewayInstanceRegistry->countInstances($gatewayName) === 0) {
			$leftovers = $this->userData->deleteUnusedData($gatewayName);
			if ($leftovers > 0) {
				$output->info("Deleted leftover setup data of $leftovers user(s) for $gatewayName, which is not configured");
			}
		}
		return !$restoreFailed;
	}

	/**
	 * The instance is made from what sends today: the gateway's primary
	 * configuration, or for a gateway with driver registries (WhatsApp) the
	 * selector's default driver, as the admin settings create them.
	 */
	private function restorePrimaryConfiguration(IGateway $gateway, IOutput $output): void {
		if ($gateway->isComplete()) {
			$this->restore($gateway, $gateway, 'Default', $gateway->getConfiguration(), $output);
			return;
		}
		if (!$gateway instanceof IProviderCatalogGateway) {
			return;
		}
		if (!isset(GatewayInstanceRegistry::DRIVER_IDS[$gateway->getProviderId()])) {
			return;
		}
		$selector = $gateway->getProviderSelectorField();
		$driverId = (string)($selector->default ?? '');
		$driver = $this->gatewayFactory->get($driverId);
		if ($driver instanceof IGateway && $driver->isComplete()) {
			$this->restore($gateway, $driver, "Default ($driverId)", [...$driver->getConfiguration(), $selector->field => $driverId], $output);
		}
	}

	/**
	 * isComplete() only checks that the keys exist, so an instance whose
	 * values turn out empty is removed again instead of piling up.
	 *
	 * @param array<string, string> $config
	 */
	private function restore(IGateway $gateway, IGateway $source, string $label, array $config, IOutput $output): void {
		$instance = $this->gatewayConfigService->createInstance($gateway, $label, $config);
		if ($instance['isComplete']) {
			$output->info("Created a gateway instance from the primary configuration of {$source->getProviderId()}");
			return;
		}
		$this->gatewayConfigService->deleteInstance($gateway, $instance['id']);
	}
}
