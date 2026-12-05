<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\GatewayChangedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeException;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCP\AppFramework\QueryException;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\DB\Exception as DBException;
use OCP\Exceptions\AppConfigException;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/** Removes user data before configuration, leaving unrelated settings untouched. */
class GatewayPurgeService {
	public function __construct(
		private GatewayFactory $gatewayFactory,
		private ProviderFactory $providerFactory,
		private GatewayUserDataService $userData,
		private GatewayInstanceRegistry $instanceRegistry,
		private IAppConfig $appConfig,
		private GatewayConfigurationSyncService $syncService,
		private LoggerInterface $logger,
	) {
	}

	/** @throws GatewayPurgeException */
	public function inspect(string $gatewayName): GatewayPurgeImpact {
		try {
			$enabled = $this->userData->getEnabledUserIds($gatewayName);
			return new GatewayPurgeImpact(
				$enabled,
				$this->userData->getOtherUserIdsWithData($gatewayName, $enabled),
				$this->instanceRegistry->getInstanceIds($gatewayName),
			);
		} catch (DBException|AppConfigException $e) {
			throw $this->failure($gatewayName, 'inspect', $e);
		}
	}

	/**
	 * Resolve all providers before deleting anything. User data is removed first
	 * so a later configuration failure does not leave users on a dead gateway.
	 *
	 * @throws GatewayChangedException if the confirmed impact changed
	 * @throws GatewayPurgeException
	 */
	public function purge(string $gatewayName, ?GatewayPurgeImpact $expected = null): GatewayPurgeImpact {
		$gatewayName = GatewayInstanceRegistry::gatewayOf($gatewayName);
		[$provider, $gateways] = $this->resolve($gatewayName);
		$impact = $this->inspect($gatewayName);
		if ($expected !== null && !$expected->matches($impact)) {
			throw new GatewayChangedException('The gateway changed meanwhile, nothing was removed. Run the command again.');
		}
		try {
			$this->userData->remove($gatewayName, $provider, $impact->enabledUsers);
		} catch (DBException|\InvalidArgumentException $e) {
			throw $this->failure($gatewayName, 'user data', $e);
		}

		try {
			foreach ($gateways as $id => $gateway) {
				$this->removeConfiguration($id, $gateway);
			}
			$this->instanceRegistry->setPreparationPending($gatewayName, false);
		} catch (DBException|AppConfigException|ConfigurationException $e) {
			throw $this->failure($gatewayName, 'configuration', $e);
		}
		return $impact;
	}

	/** Follow-up synchronization is independent of the purge result. */
	public function syncAfterPurge(string $gatewayName): void {
		try {
			$gateway = $this->gatewayFactory->get(GatewayInstanceRegistry::gatewayOf($gatewayName));
		} catch (\InvalidArgumentException|QueryException $e) {
			$this->logger->warning('Unable to resolve gateway {gateway} for synchronization after removal', ['gateway' => $gatewayName, 'exception' => $e]);
			return;
		}
		$this->syncService->syncAfterConfigurationChange($gateway);
	}

	/** @return array{IProvider, array<string, IGateway>} */
	private function resolve(string $gatewayName): array {
		try {
			$gateways = [];
			foreach (GatewayInstanceRegistry::registryIds($gatewayName) as $id) {
				$gateway = $this->gatewayFactory->get($id);
				if (!$gateway instanceof IGateway) {
					throw new ConfigurationException("Invalid gateway $id");
				}
				$gateways[$id] = $gateway;
			}
			$provider = $this->providerFactory->get($gatewayName);
			if (!$provider instanceof IProvider) {
				throw new ConfigurationException("Invalid provider $gatewayName");
			}
			return [$provider, $gateways];
		} catch (\InvalidArgumentException|QueryException|ConfigurationException $e) {
			throw $this->failure($gatewayName, 'resolution', $e);
		}
	}

	private function removeConfiguration(string $id, IGateway $gateway): void {
		$gateway->remove();
		$this->appConfig->deleteKey(Application::APP_ID, GatewayConfigService::registryKey($id));
		$this->appConfig->deleteKey(Application::APP_ID, $id . '_provider_name');
		// Includes obsolete and orphaned instance fields without repeatedly
		// rewriting the registry or reading secret values during deletion.
		foreach ($this->appConfig->getKeys(Application::APP_ID) as $key) {
			if (str_starts_with($key, $id . ':')) {
				$this->appConfig->deleteKey(Application::APP_ID, $key);
			}
		}
	}

	private function failure(string $gatewayName, string $stage, \Exception $cause): GatewayPurgeException {
		$exception = new GatewayPurgeException($gatewayName, $stage, $cause);
		$this->logger->error('Removing gateway {gateway} failed during {stage}', [
			'gateway' => $gatewayName,
			'stage' => $stage,
			'exception' => $exception,
		]);
		return $exception;
	}
}
