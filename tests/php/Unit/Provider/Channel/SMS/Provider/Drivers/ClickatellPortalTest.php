<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\ClickatellPortal;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\TestWith;

final class ClickatellPortalTest extends AppTestCase {
	#[TestWith([['apikey' => 'key'], ''])]
	#[TestWith([['apikey' => 'key', 'from' => ''], ''])]
	#[TestWith([['apikey' => 'key', 'from' => '+4999'], '&from=%2B4999'])]
	public function testSenderNumberIsSentOnlyWhenSet(array $config, string $expectedSuffix): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(202);
		$response->method('getBody')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('get')
			->with('https://platform.clickatell.com/messages/http/send?apiKey=key&to=%2B4912345&content=code' . $expectedSuffix)
			->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$driver = new ClickatellPortal($clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->withRuntimeConfig($config)->send('+4912345', 'code');
	}
}
