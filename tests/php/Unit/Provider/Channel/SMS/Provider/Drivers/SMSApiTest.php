<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\CurlFunctionStubs;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\SMSApi;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/CurlFunctionStubs.php';

final class SMSApiTest extends AppTestCase {
	public function testSendRequest(): void {
		CurlFunctionStubs::$response = '{"count":1,"list":[{"id":"1"}]}';

		$this->makeDriver()->send('+14155550123', '123456 is your code');

		$this->assertSame('https://api.smsapi.com/sms.do', CurlFunctionStubs::$options[CURLOPT_URL]);
		$this->assertSame(['Authorization: Bearer secret'], CurlFunctionStubs::$options[CURLOPT_HTTPHEADER]);
		$this->assertSame([
			'to' => '+14155550123',
			'from' => 'Nextcloud',
			'message' => '123456 is your code',
			'format' => 'json',
		], CurlFunctionStubs::$options[CURLOPT_POSTFIELDS]);
	}

	#[DataProvider('failures')]
	public function testFailureIsReported(string|false $response): void {
		CurlFunctionStubs::$response = $response;

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver()->send('+14155550123', 'code');
	}

	public static function failures(): array {
		return [
			'no connection' => [false],
			'API error' => ['{"error":101,"message":"Authorization failed"}'],
			'nothing sent' => ['{"count":0}'],
			'without JSON' => ['Bad gateway'],
		];
	}

	private function makeDriver(): SMSApi {
		$driver = new SMSApi($this->createStub(IClientService::class));
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setToken('secret');
		$driver->setSender('Nextcloud');
		return $driver;
	}
}
