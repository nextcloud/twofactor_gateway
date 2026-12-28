<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\AppInfo;

use OCA\TwoFactorGateway\Notification\Notifier;
use OCA\TwoFactorGateway\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Factory;
use OCA\TwoFactorGateway\Provider\Gateway\BootstrapFactory;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use OCP\Server;

class Application extends App implements IBootstrap {
	public const APP_ID = 'twofactor_gateway';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);

		foreach ($this->getBootstrapFactory()->getInstances() as $gatewayBootstrap) {
			$gatewayBootstrap->register($context);
		}

		foreach ($this->getProviderFactory()->getFqcnList() as $class) {
			if ($this->isVisible($class)) {
				$context->registerTwoFactorProvider($class);
			}
		}
	}

	/**
	 * Core lists every registered provider in the login setup and in the
	 * personal security settings, so providers of empty gateways are not
	 * registered. On error or while an upgrade repair is pending, the
	 * provider stays registered.
	 */
	private function isVisible(string $providerClass): bool {
		try {
			$gatewayName = AProvider::gatewayNameFromClass($providerClass);
			$registry = $this->getInstanceRegistry();
			return $registry->isConfigured($gatewayName) || $registry->isPreparationPending($gatewayName);
		} catch (\Throwable) {
			return true;
		}
	}

	protected function getBootstrapFactory(): BootstrapFactory {
		return Server::get(BootstrapFactory::class);
	}

	protected function getProviderFactory(): Factory {
		return Server::get(Factory::class);
	}

	/** Built from a core service only: the app's own services must not be bound before boot. */
	protected function getInstanceRegistry(): GatewayInstanceRegistry {
		return new GatewayInstanceRegistry(Server::get(IAppConfig::class));
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		// No-op: runtime sync is executed by reconcile background jobs.
	}
}
