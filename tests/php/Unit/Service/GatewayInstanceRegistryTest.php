<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;

class GatewayInstanceRegistryTest extends AppTestCase {
	/** @param array<string, string> $values */
	private function makeService(array $values): GatewayInstanceRegistry {
		$appConfig = $this->makeInMemoryAppConfig();
		self::$store[Application::APP_ID] = $values;
		return new GatewayInstanceRegistry($appConfig);
	}

	public function testGatewayWithoutInstanceHasNone(): void {
		$this->assertSame(0, $this->makeService(['instances:signal' => '[{"id":"a"}]'])->countInstances('xmpp'));
	}

	public function testInstancesAreCountedWhateverTheCase(): void {
		$service = $this->makeService(['instances:signal' => '[{"id":"a"}]']);

		$this->assertSame(1, $service->countInstances('signal'));
		$this->assertSame(1, $service->countInstances('Signal'));
	}

	public function testEmptyOrInvalidRegistryCountsAsNoInstance(): void {
		$service = $this->makeService(['instances:signal' => '[]', 'instances:xmpp' => '{broken']);

		$this->assertSame(0, $service->countInstances('signal'));
		$this->assertSame(0, $service->countInstances('xmpp'));
		$this->assertSame([], GatewayInstanceRegistry::decodeRegistry('"text"'));
	}

	public function testMalformedAndDuplicateEntriesDoNotCountAsAdditionalInstances(): void {
		$service = $this->makeService([
			'instances:signal' => '[{"id":"a"},{"id":"a"},null,"broken",{"id":[]},{"id":""},{}]',
			'instances:xmpp' => '{"not-a-list":{"id":"x"}}',
		]);

		$this->assertSame(['signal:a'], $service->getInstanceIds('signal'));
		$this->assertSame(1, $service->countInstances('signal'));
		$this->assertSame(0, $service->countInstances('xmpp'));
	}

	public function testLeftoverStateKeysAreNoInstances(): void {
		$service = $this->makeService([
			'sms_provider_name' => 'sms77io',
			'telegram_provider_name' => 'bot',
			'gowhatsapp_health_status' => 'down',
		]);

		$this->assertSame(0, $service->countInstances('sms'));
		$this->assertSame(0, $service->countInstances('telegram'));
		$this->assertSame(0, $service->countInstances('whatsapp'));
	}

	public function testCatalogDriverInstancesCountForTheGateway(): void {
		$this->assertSame(1, $this->makeService(['instances:gowhatsapp' => '[{"id":"a"}]'])->countInstances('whatsapp'));
		$this->assertSame(1, $this->makeService(['instances:whatsappbusiness' => '[{"id":"a"}]'])->countInstances('whatsapp'));
	}

	public function testDriverIdsListEveryDriverWithItsProviderId(): void {
		// Driver gateways live in Channel\<Gateway>\Provider\Drivers\<Driver>\Gateway.
		$loader = require __DIR__ . '/../../../../vendor/autoload.php';
		$found = [];
		foreach (array_keys($loader->getClassMap()) as $fqcn) {
			if (preg_match('/^OCA\\\\TwoFactorGateway\\\\Provider\\\\Channel\\\\([^\\\\]+)\\\\Provider\\\\Drivers\\\\[^\\\\]+\\\\Gateway$/', $fqcn, $m) === 1) {
				$found[strtolower($m[1])][] = (new \ReflectionClass($fqcn))->newInstanceWithoutConstructor()->getProviderId();
			}
		}
		$normalize = static function (array $map): array {
			ksort($map);
			return array_map(static function (array $ids): array {
				sort($ids);
				return $ids;
			}, $map);
		};

		$this->assertSame($normalize(GatewayInstanceRegistry::DRIVER_IDS), $normalize($found));
	}

	public function testDriverIdsMapToTheirGateway(): void {
		$this->assertSame('whatsapp', GatewayInstanceRegistry::gatewayOf('GoWhatsApp'));
		$this->assertSame('signal', GatewayInstanceRegistry::gatewayOf('signal'));
		$this->assertSame(['whatsapp', 'gowhatsapp', 'whatsappbusiness'], GatewayInstanceRegistry::registryIds('whatsappbusiness'));
	}

	public function testCountsInstancesOfGatewayAndDrivers(): void {
		$service = $this->makeService([
			'instances:gowhatsapp' => '[{"id":"a"},{"id":"b"}]',
			'instances:whatsappbusiness' => '[{"id":"c"}]',
		]);

		$this->assertSame(3, $service->countInstances('gowhatsapp'));
	}

	public function testGatewayIsConfiguredWhenItOrADriverHasAnInstance(): void {
		$this->assertFalse($this->makeService(['instances:signal' => '[]'])->isConfigured('signal'));
		$this->assertTrue($this->makeService(['instances:signal' => '[{"id":"a"}]'])->isConfigured('Signal'));
		$this->assertTrue($this->makeService(['instances:gowhatsapp' => '[{"id":"a"}]'])->isConfigured('whatsapp'));
	}

	public function testOnlyCompleteInstancesMakeAGatewayConfigured(): void {
		$this->assertFalse($this->makeService(['instances:signal' => '[{"id":"a","complete":false}]'])->isConfigured('signal'));
		$this->assertTrue($this->makeService(['instances:signal' => '[{"id":"a","complete":false},{"id":"b","complete":true}]'])->isConfigured('signal'));
		$this->assertSame(1, $this->makeService(['instances:signal' => '[{"id":"a","complete":false}]'])->countInstances('signal'));
	}
}
