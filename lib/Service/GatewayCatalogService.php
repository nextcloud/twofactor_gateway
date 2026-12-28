<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCP\IUser;

/**
 * @psalm-import-type GatewayInstanceArray from GatewayInstanceRecord
 * @psalm-import-type GatewayInstanceViewArray from GatewayInstanceRecord
 */
class GatewayCatalogService {
	public function __construct(
		private GatewayFactory $gatewayFactory,
		private GatewayConfigService $configService,
		private GatewayInstanceViewFactory $gatewayInstanceViewFactory,
		private GatewayPermissionService $gatewayPermissionService,
		private GatewayInstanceRegistry $gatewayInstanceRegistry,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function listGateways(?IUser $actor): array {
		return array_values(array_map(
			fn (string $fqcn): array => $this->createGatewayEntry($actor, $this->gatewayFactory->get($fqcn)),
			$this->gatewayFactory->getFqcnList(),
		));
	}

	/** @return array<string, mixed> */
	public function createGatewayEntry(?IUser $actor, IGateway $gateway): array {
		$scope = $this->gatewayPermissionService->resolveViewScope($actor);
		$instances = $this->gatewayPermissionService->filterVisibleInstances($actor, $this->configService->listInstances($gateway));

		$entry = $this->gatewayInstanceViewFactory->createGatewayEntry($gateway, $instances, $scope);
		if ($scope === GatewayViewScope::ADMIN && is_array($entry['instances'] ?? null)) {
			// Only full admins may delete the last instance, which removes the gateway
			// for all users; counted over all instances of the gateway.
			$isLast = $this->isLastInstance($gateway);
			$entry['instances'] = array_map(static fn (array $instance): array => [...$instance, 'isLastInstance' => $isLast], $entry['instances']);
		}
		return $entry;
	}

	/**
	 * @param GatewayInstanceArray $instance
	 * @return array<string, mixed> GatewayInstanceViewArray, for full admins with isLastInstance
	 */
	public function createInstanceView(?IUser $actor, IGateway $gateway, array $instance): array {
		$scope = $this->gatewayPermissionService->resolveViewScope($actor);
		$view = $this->gatewayInstanceViewFactory->createInstanceView($gateway, $instance, $scope);
		if ($scope === GatewayViewScope::ADMIN) {
			$view['isLastInstance'] = $this->isLastInstance($gateway);
		}
		return $view;
	}

	private function isLastInstance(IGateway $gateway): bool {
		return $this->gatewayInstanceRegistry->countInstances(GatewayInstanceRegistry::gatewayOf($gateway->getProviderId())) <= 1;
	}
}
