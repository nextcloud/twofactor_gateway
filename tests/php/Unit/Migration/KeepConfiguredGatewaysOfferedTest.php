<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Migration;

use OCA\TwoFactorGateway\Migration\KeepConfiguredGatewaysOffered;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IProviderCatalogGateway;
use OCA\TwoFactorGateway\Service\GatewayConfigService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayRegistryFreshness;
use OCA\TwoFactorGateway\Service\GatewayUserDataService;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Migration\IOutput;

class KeepConfiguredGatewaysOfferedTest extends AppTestCase {
	/** @var array<string, bool> gateways that have a complete instance */
	private array $configured = [];

	public function testRestoresWorkingGatewaysReportsUsedOnesAndCleansUnusedOnes(): void {
		$gateways = [];
		foreach (['signal', 'xmpp', 'telegram', 'gowhatsapp', 'whatsappbusiness'] as $id) {
			$gateway = $this->createMock(IGateway::class);
			$gateway->method('getProviderId')->willReturn($id);
			// signal and the gowhatsapp driver still work from their primary configuration
			$gateway->method('isComplete')->willReturn(in_array($id, ['signal', 'gowhatsapp'], true));
			$gateway->method('getConfiguration')->willReturn(['base_url' => 'http://gowa', 'phone' => '491']);
			$gateways[$id] = $gateway;
		}
		$whatsapp = $this->createMockForIntersectionOfInterfaces([IGateway::class, IProviderCatalogGateway::class]);
		$whatsapp->method('getProviderId')->willReturn('whatsapp');
		// Only the default driver sends without instances; whatsappbusiness, also complete, is not restored.
		$whatsapp->method('getProviderSelectorField')->willReturn(new FieldDefinition('provider', 'Provider', default: 'gowhatsapp'));
		$gateways['whatsapp'] = $whatsapp;
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn(['signal', 'xmpp', 'telegram', 'whatsapp']);
		$gatewayFactory->method('get')->willReturnCallback(static fn (string $id): IGateway => $gateways[$id]);

		$configService = $this->createMock(GatewayConfigService::class);
		$configService->expects($this->exactly(2))->method('createInstance')->willReturnCallback(function (IGateway $gateway, string $label, array $config): array {
			$expected = [
				'signal' => ['Default', ['base_url' => 'http://gowa', 'phone' => '491']],
				'whatsapp' => ['Default (gowhatsapp)', ['base_url' => 'http://gowa', 'phone' => '491', 'provider' => 'gowhatsapp']],
			];
			$this->assertSame($expected[$gateway->getProviderId()], [$label, $config]);
			$this->configured[$gateway->getProviderId()] = true;
			return ['id' => 'new', 'isComplete' => true];
		});
		$configService->expects($this->never())->method('deleteInstance');
		// xmpp is used by two users, telegram by nobody.
		$userData = $this->createMock(GatewayUserDataService::class);
		$userData->method('getEnabledUserIds')->willReturnCallback(static fn (string $gw): array => $gw === 'xmpp' ? ['a', 'b'] : []);
		$userData->expects($this->once())->method('deleteUnusedData')->with('telegram')->willReturn(1);

		$output = $this->createMock(IOutput::class);
		$warnings = [];
		$output->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$this->step($gatewayFactory, $configService, $this->registry(0), $userData)->run($output);

		$this->assertCount(1, $warnings);
		$this->assertStringContainsString('2 user(s) use xmpp', $warnings[0]);
	}

	/** Next to instances the primary configuration may be outdated: the admin settings do not maintain it. */
	public function testAGatewayWithOnlyIncompleteInstancesIsReportedNotRestored(): void {
		$xmpp = $this->createMock(IGateway::class);
		$xmpp->method('getProviderId')->willReturn('xmpp');
		$xmpp->method('isComplete')->willReturn(true);
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->expects($this->never())->method('createInstance');
		$userData = $this->createMock(GatewayUserDataService::class);
		$userData->method('getEnabledUserIds')->willReturn(['a']);
		$userData->expects($this->never())->method('deleteUnusedData');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('1 user(s) use xmpp'));

		$this->step($this->factory(['xmpp' => $xmpp]), $configService, $this->registry(1), $userData)->run($output);
	}

	/** isComplete() only checks that the keys exist; empty values give an incomplete instance. */
	public function testAnIncompleteRestoredInstanceIsRemovedAndItsUsersAreReported(): void {
		$xmpp = $this->createMock(IGateway::class);
		$xmpp->method('getProviderId')->willReturn('xmpp');
		$xmpp->method('isComplete')->willReturn(true);
		$xmpp->method('getConfiguration')->willReturn(['server' => '']);
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->method('createInstance')->willReturn(['id' => 'empty', 'isComplete' => false]);
		$configService->expects($this->once())->method('deleteInstance')->with($xmpp, 'empty');
		$userData = $this->createMock(GatewayUserDataService::class);
		$userData->method('getEnabledUserIds')->willReturn(['a']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('1 user(s) use xmpp'));

		$this->step($this->factory(['xmpp' => $xmpp]), $configService, $this->registry(0), $userData)->run($output);
	}

	public function testAnUnresolvableDriverStillReportsTheUsers(): void {
		$sms = $this->createMock(IGateway::class);
		$sms->method('getProviderId')->willReturn('sms');
		$sms->method('isComplete')->willThrowException(new \RuntimeException('Provider <gone> does not exist'));
		$userData = $this->createMock(GatewayUserDataService::class);
		$userData->method('getEnabledUserIds')->willReturn(['a']);
		$output = $this->createMock(IOutput::class);
		$warnings = [];
		$output->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$this->step($this->factory(['sms' => $sms]), $this->createMock(GatewayConfigService::class), $this->registry(0), $userData)->run($output);

		$this->assertCount(2, $warnings);
		$this->assertStringContainsString('Could not restore gateway sms', $warnings[0]);
		$this->assertStringContainsString('1 user(s) use sms', $warnings[1]);
	}

	public function testAFailingGatewayDoesNotStopTheOthers(): void {
		$signal = $this->createMock(IGateway::class);
		$signal->method('getProviderId')->willReturn('signal');
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn(['broken', 'signal']);
		$gatewayFactory->method('get')->willReturnCallback(static fn (string $id): IGateway => $id === 'signal' ? $signal : throw new \RuntimeException('boom'));
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->expects($this->once())->method('refreshCompletenessWithDrivers')->with($signal);
		$this->configured['signal'] = true;
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('broken'));

		$this->step($gatewayFactory, $configService, $this->registry(1), $this->createMock(GatewayUserDataService::class))->run($output);
	}

	public function testBusyGatewayIsDeferredAndCanBePreparedOnRepair(): void {
		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn('signal');
		$gateway->method('isComplete')->willReturn(false);
		$registry = new GatewayInstanceRegistry($this->makeInMemoryAppConfig());
		$owner = $this->createMock(ILockingProvider::class);
		$busy = true;
		$owner->method('acquireLock')->willReturnCallback(static function () use (&$busy): void {
			if ($busy) {
				throw new LockedException('twofactor_gateway/gateway/signal');
			}
		});
		$lock = new GatewayLock($owner, $this->createStub(GatewayRegistryFreshness::class), $this->createConfiguredStub(IConfig::class, ['getSystemValueBool' => true]), 0);
		$configService = $this->createMock(GatewayConfigService::class);
		$configService->expects($this->once())->method('refreshCompletenessWithDrivers')->with($gateway);
		$userData = $this->createMock(GatewayUserDataService::class);
		$userData->expects($this->once())->method('deleteUnusedData')->with('signal');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('occ maintenance:repair'));
		$step = new KeepConfiguredGatewaysOffered($this->factory(['signal' => $gateway]), $configService, $registry, $userData, $lock);

		$step->run($output);
		$this->assertTrue($registry->isPreparationPending('signal'));
		$this->assertFalse($registry->isConfigured('signal'));

		$busy = false;
		$step->run($output);
		$this->assertFalse($registry->isPreparationPending('signal'));
		$this->assertFalse($registry->isConfigured('signal'));
	}

	/** @param array<string, IGateway> $gateways */
	private function factory(array $gateways): GatewayFactory {
		$factory = $this->createMock(GatewayFactory::class);
		$factory->method('getFqcnList')->willReturn(array_keys($gateways));
		$factory->method('get')->willReturnCallback(static fn (string $id): IGateway => $gateways[$id]);
		return $factory;
	}

	private function registry(int $instancesOfUnconfigured): GatewayInstanceRegistry {
		$registry = $this->createMock(GatewayInstanceRegistry::class);
		$registry->method('isConfigured')->willReturnCallback(fn (string $gw): bool => $this->configured[$gw] ?? false);
		$registry->method('countInstances')->willReturnCallback(fn (string $gw): int => isset($this->configured[$gw]) ? 1 : $instancesOfUnconfigured);
		return $registry;
	}

	private function step(GatewayFactory $factory, GatewayConfigService $configService, GatewayInstanceRegistry $registry, GatewayUserDataService $userData): KeepConfiguredGatewaysOffered {
		$lock = new GatewayLock($this->createMock(ILockingProvider::class), $this->createStub(GatewayRegistryFreshness::class), $this->createConfiguredStub(IConfig::class, ['getSystemValueBool' => true]), 0);
		return new KeepConfiguredGatewaysOffered($factory, $configService, $registry, $userData, $lock);
	}
}
