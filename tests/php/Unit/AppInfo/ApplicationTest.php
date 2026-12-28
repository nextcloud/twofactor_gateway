<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\AppInfo;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Notification\Notifier;
use OCA\TwoFactorGateway\Provider\Channel\Signal\Provider as SignalProvider;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Provider as TelegramProvider;
use OCA\TwoFactorGateway\Provider\Channel\XMPP\Provider as XMPPProvider;
use OCA\TwoFactorGateway\Provider\Factory;
use OCA\TwoFactorGateway\Provider\Gateway\BootstrapFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGatewayBootstrap;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class ApplicationTest extends AppTestCase {
	public function testRegisterPublishesNotifierAndProvidersOfConfiguredGateways(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$gatewayBootstrap = $this->createMock(IGatewayBootstrap::class);

		$context->expects($this->once())
			->method('registerNotifierService')
			->with(Notifier::class);
		$gatewayBootstrap->expects($this->once())
			->method('register')
			->with($context);

		$this->assertSame(
			[SignalProvider::class],
			$this->registeredProviders($context, ['signal' => true, 'telegram' => false, 'xmpp' => false], [$gatewayBootstrap]),
		);
	}

	public function testRegisterKeepsProviderWhenVisibilityCheckFails(): void {
		$context = $this->createMock(IRegistrationContext::class);

		$this->assertSame(
			[SignalProvider::class, TelegramProvider::class, XMPPProvider::class],
			$this->registeredProviders($context, ['signal' => true]),
		);
	}

	public function testRegisterKeepsAllProvidersWhenVisibilityServiceIsUnavailable(): void {
		$context = $this->createMock(IRegistrationContext::class);

		$this->assertSame(
			[SignalProvider::class, TelegramProvider::class, XMPPProvider::class],
			$this->registeredProviders($context, null),
		);
	}

	public function testRegisterKeepsGatewayVisibleWhilePreparationIsPending(): void {
		$registry = new GatewayInstanceRegistry($this->makeInMemoryAppConfig());
		self::$store[Application::APP_ID] = ['visibility-pending:signal' => '1'];
		$context = $this->createMock(IRegistrationContext::class);
		$this->assertSame([SignalProvider::class], $this->registeredProviders($context, [], [], $registry));

		unset(self::$store[Application::APP_ID]['visibility-pending:signal']);
		$context = $this->createMock(IRegistrationContext::class);
		$this->assertSame([], $this->registeredProviders($context, [], [], $registry));
	}

	/**
	 * @param array<string, bool>|null $visible gateway => visible; missing gateways throw, null fails the service itself
	 * @param list<IGatewayBootstrap> $bootstraps
	 * @return list<string>
	 */
	private function registeredProviders(IRegistrationContext $context, ?array $visible, array $bootstraps = [], ?GatewayInstanceRegistry $registry = null): array {
		$registered = [];
		$context->method('registerTwoFactorProvider')
			->willReturnCallback(function (string $class) use (&$registered): void {
				$registered[] = $class;
			});

		$bootstrapFactory = $this->createMock(BootstrapFactory::class);
		$bootstrapFactory->method('getInstances')->willReturn($bootstraps);

		$providerFactory = $this->createMock(Factory::class);
		$providerFactory->method('getFqcnList')->willReturn([SignalProvider::class, TelegramProvider::class, XMPPProvider::class]);

		$visibility = $registry;
		if ($registry === null && $visible !== null) {
			$visibility = $this->createMock(GatewayInstanceRegistry::class);
			$visibility->method('isConfigured')->willReturnCallback(static function (string $gateway) use ($visible): bool {
				if (!array_key_exists($gateway, $visible)) {
					throw new \RuntimeException('app config unavailable');
				}
				return $visible[$gateway];
			});
		}

		$app = new class($bootstrapFactory, $providerFactory, $visibility) extends Application {
			public function __construct(
				private BootstrapFactory $bootstrapFactory,
				private Factory $providerFactory,
				private ?GatewayInstanceRegistry $visibility,
			) {
				parent::__construct();
			}

			protected function getBootstrapFactory(): BootstrapFactory {
				return $this->bootstrapFactory;
			}

			protected function getProviderFactory(): Factory {
				return $this->providerFactory;
			}

			protected function getInstanceRegistry(): GatewayInstanceRegistry {
				return $this->visibility ?? throw new \RuntimeException('database unavailable');
			}
		};
		$app->register($context);

		return $registered;
	}
}
