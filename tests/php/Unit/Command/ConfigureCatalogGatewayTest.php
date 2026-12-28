<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Command;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\Command\Configure;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Factory;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Gateway;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Provider\Drivers\Bot;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Settings;
use OCA\TwoFactorGateway\Service\GatewayConfigService;
use OCA\TwoFactorGateway\Service\GatewayConfigurationSyncService;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

class ConfigureCatalogGatewayTest extends TestCase {
	private array $store = [];

	private function makeGateway(): array {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->store[$key] ?? $default);
		$appConfig->method('hasKey')->willReturnCallback(fn (string $app, string $key): bool => array_key_exists($key, $this->store));
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): bool {
			unset($this->store[$key]);
			return true;
		});
		$http = $this->createMock(IClientService::class);
		$http->expects($this->never())->method('newClient');
		$bot = new Bot($this->createStub(LoggerInterface::class), $this->createStub(IL10N::class), $http);
		$bot->setAppConfig($appConfig);
		$client = $this->createMock(AProvider::class);
		$client->method('getSettings')->willReturn(new Settings(name: 'Telegram Client API', id: 'telegram_client', fields: [new FieldDefinition(field: 'api_id', prompt: 'API ID')]));
		$client->method('withRuntimeConfig')->willReturnSelf();
		$factory = $this->createMock(Factory::class);
		$factory->method('getFqcnList')->willReturn(['Bot', 'Client']);
		$factory->method('get')->willReturnMap([['Bot', $bot], ['telegram_bot', $bot], ['Client', $client], ['telegram_client', $client]]);
		$gateway = new Gateway($appConfig, $factory);
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn([Gateway::class]);
		$gatewayFactory->method('get')->with(Gateway::class)->willReturn($gateway);
		return [$gateway, $gatewayFactory, new GatewayConfigService($appConfig, $gatewayFactory, $this->createStub(AuditLogger::class)), $client];
	}

	public static function existingConfigurations(): array {
		return [
			'new installation' => [false, false],
			'existing default client' => [true, false],
			'legacy selection' => [false, true],
		];
	}

	#[DataProvider('existingConfigurations')]
	public function testConfigureStoresSelectedDriverBeforeSynchronizing(bool $existingDefault, bool $legacySelection): void {
		[$gateway, $factory, $config, $client] = $this->makeGateway();
		$client->expects($this->never())->method('cliConfigure');
		$existingId = null;
		if ($existingDefault) {
			$existingId = $config->createInstance($gateway, 'Existing', ['provider' => 'telegram_client', 'api_id' => '4711'])['id'];
		}
		if ($legacySelection) {
			$this->store['telegram_provider_name'] = 'telegram_client';
		}
		$sync = $this->createMock(GatewayConfigurationSyncService::class);
		$sync->expects($this->once())->method('syncAfterConfigurationChange')->willReturnCallback(function () use ($gateway, $config): void {
			$instances = $config->listInstances($gateway);
			$this->assertCount(1, $instances);
			$this->assertSame('telegram_bot', $instances[0]['config']['provider']);
			$this->assertSame('synthetic-token', $instances[0]['config']['token']);
		});
		$tester = new CommandTester(new Configure($factory, $sync, $config, $this->gatewayLock()));
		$tester->setInputs(['0', 'synthetic-token']);
		$this->assertSame(0, $tester->execute(['gateway' => 'telegram']));
		$instances = $config->listInstances($gateway);
		$this->assertCount(1, $instances);
		$this->assertTrue($instances[0]['default']);
		$this->assertSame('telegram_bot', $instances[0]['config']['provider']);
		$this->assertSame('synthetic-token', $instances[0]['config']['token']);
		if ($existingDefault) {
			$this->assertSame($existingId, $instances[0]['id']);
			$this->assertSame('Existing', $instances[0]['label']);
		}
		$this->assertSame($legacySelection ? 'telegram_bot' : null, $this->store['telegram_provider_name'] ?? null);
	}

	public function testFailedDriverDoesNotCreateInstanceOrSynchronize(): void {
		[, $factory, $config, $client] = $this->makeGateway();
		$client->expects($this->once())->method('cliConfigure')->willReturn(7);
		$sync = $this->createMock(GatewayConfigurationSyncService::class);
		$sync->expects($this->never())->method('syncAfterConfigurationChange');
		$tester = new CommandTester(new Configure($factory, $sync, $config, $this->gatewayLock()));
		$tester->setInputs(['1']);
		$this->assertSame(7, $tester->execute(['gateway' => 'telegram']));
		$this->assertArrayNotHasKey('instances:telegram', $this->store);
		$this->assertArrayNotHasKey('telegram_provider_name', $this->store);
	}
	private function gatewayLock(): GatewayLock {
		$lock = $this->createStub(GatewayLock::class);
		$lock->method('run')->willReturnCallback(static fn (string $name, callable $callback): mixed => $callback());
		return $lock;
	}
}
