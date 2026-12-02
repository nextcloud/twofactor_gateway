<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Migration;

use OCA\TwoFactorGateway\Migration\TelegramDriverIds;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Factory as TelegramFactory;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class TelegramDriverIdsTest extends TestCase {
	public function testRewritesDisplayNamesToIdsAndLeavesIdsAlone(): void {
		$bot = $this->createMock(AProvider::class);
		$bot->method('getSettings')->willReturn(new Settings(name: 'Telegram Bot', id: 'telegram_bot', fields: []));
		$client = $this->createMock(AProvider::class);
		$client->method('getSettings')->willReturn(new Settings(name: 'Telegram Client API', id: 'telegram_client', fields: []));
		$factory = $this->createMock(TelegramFactory::class);
		$factory->method('getFqcnList')->willReturn(['Bot', 'Client']);
		$factory->method('get')->willReturnMap([['Bot', $bot], ['Client', $client]]);

		$store = [
			'instances:telegram' => json_encode([['id' => 'a'], ['id' => 'b'], 'broken']),
			'telegram:a:provider' => 'Telegram Bot',
			'telegram:b:provider' => 'telegram_client',
			'telegram_provider_name' => 'Telegram Client API',
		];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static function (string $app, string $key, string $default = '') use (&$store): string {
			return $store[$key] ?? $default;
		});
		$appConfig->method('setValueString')->willReturnCallback(static function (string $app, string $key, string $value) use (&$store): bool {
			$store[$key] = $value;
			return true;
		});

		(new TelegramDriverIds($appConfig, $factory))->run($this->createMock(IOutput::class));

		$this->assertSame('telegram_bot', $store['telegram:a:provider']);
		$this->assertSame('telegram_client', $store['telegram:b:provider']);
		$this->assertSame('telegram_client', $store['telegram_provider_name']);
	}
}
