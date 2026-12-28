<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 textbee contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\Textbee;
use OCA\TwoFactorGateway\Provider\FieldType;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\MockObject\MockObject;

final class TextbeeTest extends AppTestCase {
	private const ENDPOINT = 'https://api.textbee.dev/api/v1/gateway/send-sms';
	private const SUCCESS = '{"data":{"success":true,"message":"SMS added to queue for processing","smsBatchId":"b1"}}';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	public function testSettings(): void {
		$settings = (new Textbee($this->clientService))->createSettings();

		$this->assertSame('textbee', $settings->id);
		$this->assertSame('textbee', $settings->name);
		$this->assertSame(['api_key', 'device_id', 'base_url'], array_map(fn ($f) => $f->field, $settings->fields));
		$this->assertSame(FieldType::SECRET, $settings->fields[0]->type);
		$this->assertFalse($settings->fields[0]->optional);
		$this->assertTrue($settings->fields[1]->optional);
		$this->assertTrue($settings->fields[2]->optional);
		$this->assertSame(Textbee::DEFAULT_BASE_URL, $settings->fields[2]->default);
	}

	public function testSendPostsJsonWithApiKeyHeader(): void {
		$driver = $this->makeConfiguredDriver();

		$this->client->expects($this->once())
			->method('post')
			->with(
				self::ENDPOINT,
				$this->callback(function (array $opts): bool {
					$this->assertSame('test-api-key', $opts['headers']['x-api-key']);
					$this->assertSame(['+15555550123'], $opts['json']['recipients']);
					$this->assertSame('123456 is your Nextcloud verification code', $opts['json']['message']);
					$this->assertArrayNotHasKey('deviceId', $opts['json']);
					$this->assertFalse($opts['http_errors']);
					return true;
				}),
			)
			->willReturn($this->makeResponse(200, self::SUCCESS));

		$driver->send('+15555550123', '123456 is your Nextcloud verification code');
	}

	public function testDeviceIdIsSentWhenSet(): void {
		$driver = $this->makeConfiguredDriver();
		$driver->setDeviceId('64f1c2a9b7e4d3f2a1b0c9d8');

		$this->client->expects($this->once())
			->method('post')
			->with(self::ENDPOINT, $this->callback(fn (array $opts): bool => ($opts['json']['deviceId'] ?? null) === '64f1c2a9b7e4d3f2a1b0c9d8'))
			->willReturn($this->makeResponse(200, self::SUCCESS));

		$driver->send('+15555550123', 'code');
	}

	public function testCustomBaseUrlIsUsed(): void {
		$driver = $this->makeConfiguredDriver();
		$driver->setBaseUrl('https://sms.example.com/api/v1/');

		$this->client->expects($this->once())
			->method('post')
			->with('https://sms.example.com/api/v1/gateway/send-sms', $this->anything())
			->willReturn($this->makeResponse(200, self::SUCCESS));

		$driver->send('+15555550123', 'code');
	}

	public function testApiErrorIsReported(): void {
		$driver = $this->makeConfiguredDriver();
		$this->client->method('post')->willReturn(
			$this->makeResponse(401, '{"message":"Unauthorized","statusCode":401}'),
		);

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('textbee API returned HTTP 401 Unauthorized');
		$driver->send('+15555550123', 'code');
	}

	public function testErrorFieldIsReported(): void {
		$driver = $this->makeConfiguredDriver();
		$this->client->method('post')->willReturn(
			$this->makeResponse(400, '{"error":"Invalid device id"}'),
		);

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('textbee API returned HTTP 400 Invalid device id');
		$driver->send('+15555550123', 'code');
	}

	public function testUnsuccessfulBodyIsAnError(): void {
		$driver = $this->makeConfiguredDriver();
		$this->client->method('post')->willReturn(
			$this->makeResponse(200, '{"data":{"success":false}}'),
		);

		$this->expectException(MessageTransmissionException::class);
		$driver->send('+15555550123', 'code');
	}

	public function testNonJsonAnswerIsAnError(): void {
		$driver = $this->makeConfiguredDriver();
		$this->client->method('post')->willReturn($this->makeResponse(502, '<html>Bad gateway</html>'));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('textbee API returned HTTP 502');
		$driver->send('+15555550123', 'code');
	}

	public function testTransportFailureIsWrapped(): void {
		$driver = $this->makeConfiguredDriver();
		$this->client->method('post')->willThrowException(new \RuntimeException('timeout'));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to reach the textbee API: timeout');
		$driver->send('+15555550123', 'code');
	}

	private function makeConfiguredDriver(): Textbee {
		$driver = new Textbee($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setApiKey('test-api-key');
		return $driver;
	}

	private function makeResponse(int $status, string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
