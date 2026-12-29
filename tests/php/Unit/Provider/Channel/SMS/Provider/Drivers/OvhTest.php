<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\InvalidProviderException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\Ovh;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\MockObject\MockObject;

final class OvhTest extends AppTestCase {
	private const API = 'https://api.ovh.com/1.0';
	private const NUMBER = '+14155550123';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	public function testSendSignsTheJobWithTheServerTime(): void {
		// Far from the local clock, so that the test fails if the driver does not use the time of the server.
		$serverTime = time() + 86400;
		$this->answerGetRequests(['sms-ab1-1', 'sms-ab1-2'], (string)$serverTime);
		$this->client->expects($this->once())
			->method('post')
			->with(self::API . '/sms/sms-ab1-1/jobs', $this->callback(function (array $options) use ($serverTime): bool {
				$this->assertSame([self::NUMBER], $options['json']['receivers']);
				$this->assertSame('123456 is your code', $options['json']['message']);
				$this->assertSame('Nextcloud', $options['json']['sender']);

				$headers = $options['headers'];
				$this->assertSame('app-key', $headers['X-Ovh-Application']);
				$this->assertSame('consumer-key', $headers['X-Ovh-Consumer']);
				$this->assertEqualsWithDelta($serverTime, $headers['X-Ovh-Timestamp'], 5);
				$signed = implode('+', [
					'app-secret',
					'consumer-key',
					'POST',
					self::API . '/sms/sms-ab1-1/jobs',
					json_encode($options['json']),
					$headers['X-Ovh-Timestamp'],
				]);
				$this->assertSame('$1$' . sha1($signed), $headers['X-Ovh-Signature']);
				return true;
			}))
			->willReturn($this->makeResponse('{"validReceivers":["+14155550123"]}'));

		$this->makeDriver()->send(self::NUMBER, '123456 is your code');
	}

	public function testRejectedReceiverIsReported(): void {
		$this->answerGetRequests(['sms-ab1-1']);
		$this->client->method('post')->willReturn($this->makeResponse('{"validReceivers":[],"invalidReceivers":["+14155550123"]}'));

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver()->send(self::NUMBER, 'code');
	}

	public function testUnknownAccountIsReported(): void {
		$this->answerGetRequests(['sms-other-1']);
		$this->client->expects($this->never())->method('post');

		$this->expectException(InvalidProviderException::class);
		$this->expectExceptionMessage('SMS account sms-ab1-1 not found');
		$this->makeDriver()->send(self::NUMBER, 'code');
	}

	public function testUnknownEndpointIsReported(): void {
		$this->client->expects($this->never())->method('get');

		$this->expectException(InvalidProviderException::class);
		$this->expectExceptionMessage('Endpoint ovh-mars not found');
		$this->makeDriver('ovh-mars')->send(self::NUMBER, 'code');
	}

	/** @param list<string> $accounts */
	private function answerGetRequests(array $accounts, ?string $serverTime = null): void {
		$this->client->method('get')->willReturnCallback(fn (string $url): IResponse => $this->makeResponse(match ($url) {
			self::API . '/auth/time' => $serverTime ?? (string)time(),
			self::API . '/sms' => json_encode($accounts, JSON_THROW_ON_ERROR),
		}));
	}

	private function makeDriver(string $endpoint = 'ovh-eu'): Ovh {
		$driver = new Ovh($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setEndpoint($endpoint);
		$driver->setApplicationKey('app-key');
		$driver->setApplicationSecret('app-secret');
		$driver->setConsumerKey('consumer-key');
		$driver->setAccount('sms-ab1-1');
		$driver->setSender('Nextcloud');
		return $driver;
	}

	private function makeResponse(string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
