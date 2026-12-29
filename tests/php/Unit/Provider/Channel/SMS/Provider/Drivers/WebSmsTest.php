<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\WebSms;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class WebSmsTest extends AppTestCase {
	private const SUCCESS = '{"statusCode":2000,"statusMessage":"OK","smsCount":1}';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	#[DataProvider('hosts')]
	public function testRequestGoesToThePlatformOfTheAccount(?string $host, string $expectedUrl): void {
		$this->client->expects($this->once())->method('post')
			->with($expectedUrl, $this->callback(function (array $options): bool {
				$this->assertSame('Basic ' . base64_encode('user:password'), $options['headers']['Authorization']);
				$this->assertSame([
					'messageContent' => 'code 123456',
					'test' => false,
					'recipientAddressList' => ['4367612345678'],
				], $options['json']);
				return true;
			}))
			->willReturn($this->makeResponse(200, self::SUCCESS));

		$driver = $this->makeDriver();
		if ($host !== null) {
			$driver->setHost($host);
		}
		$driver->send('4367612345678', 'code 123456');
	}

	public static function hosts(): array {
		return [
			'configured before the host could be chosen' => [null, 'https://api.websms.com/rest/smsmessaging/text'],
			'websms' => ['api.websms.com', 'https://api.websms.com/rest/smsmessaging/text'],
			'link mobility' => ['api.linkmobility.eu', 'https://api.linkmobility.eu/rest/smsmessaging/text'],
		];
	}

	#[DataProvider('numbers')]
	public function testRecipientIsSentWithDigitsOnly(string $identifier): void {
		$this->client->expects($this->once())->method('post')
			->with($this->anything(), $this->callback(fn (array $options): bool => $options['json']['recipientAddressList'] === ['4367612345678']))
			->willReturn($this->makeResponse(200, self::SUCCESS));

		$this->makeDriver()->send($identifier, 'code');
	}

	public static function numbers(): array {
		return [
			'plus' => ['+4367612345678'],
			'international prefix' => ['004367612345678'],
			'formatted' => [' +43 (676) 123-456-78 '],
		];
	}

	public function testQueuedMessageIsAccepted(): void {
		$this->client->expects($this->once())->method('post')
			->willReturn($this->makeResponse(200, '{"statusCode":2001,"statusMessage":"OK_QUEUED"}'));

		$this->makeDriver()->send('+4367612345678', 'code');
	}

	#[DataProvider('rejections')]
	public function testRejectedMessageIsAnError(int $status, string $body, string $expected): void {
		$this->client->method('post')->willReturn($this->makeResponse($status, $body));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage($expected);
		$this->makeDriver()->send('+4367612345678', 'code');
	}

	public static function rejections(): array {
		return [
			'error with HTTP 200' => [200, '{"statusCode":4002,"statusMessage":"Invalid recipient"}', 'websms API returned HTTP 200 4002 Invalid recipient'],
			'wrong credentials' => [401, '', 'websms API returned HTTP 401'],
			'not json' => [200, '<html></html>', 'websms API returned HTTP 200'],
		];
	}

	public function testTransportFailureIsWrapped(): void {
		$this->client->method('post')->willThrowException(new \RuntimeException('timeout'));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to reach the websms API: timeout');
		$this->makeDriver()->send('+4367612345678', 'code');
	}

	public function testCredentialsAreNotSentToAnUnknownHost(): void {
		$this->client->expects($this->never())->method('post');
		$driver = $this->makeDriver();
		$driver->setHost('sms.example.com');

		$this->expectException(ConfigurationException::class);
		$driver->send('+4367612345678', 'code');
	}

	public function testHostIsNormalizedAndValidated(): void {
		$driver = $this->makeDriver();
		$this->assertSame(['host' => 'api.linkmobility.eu'], $driver->validateConfiguration(['host' => ' API.linkmobility.eu ']));
		$this->assertSame(['host' => ''], $driver->validateConfiguration(['host' => '']));

		$this->expectException(\InvalidArgumentException::class);
		$driver->validateConfiguration(['host' => 'sms.example.com']);
	}

	private function makeDriver(): WebSms {
		$driver = new WebSms($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setUser('user');
		$driver->setPassword('password');
		return $driver;
	}

	private function makeResponse(int $status, string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
