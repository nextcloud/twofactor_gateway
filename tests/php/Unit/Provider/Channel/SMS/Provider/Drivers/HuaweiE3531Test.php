<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\HuaweiE3531;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\MockObject\MockObject;

final class HuaweiE3531Test extends AppTestCase {
	private const API = 'http://192.168.8.1/api';
	private const SESSION = '<response><SesInfo>SessionID=abc</SesInfo><TokInfo>token</TokInfo></response>';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	public function testSendUsesTheSessionOfTheStick(): void {
		$this->client->expects($this->once())
			->method('get')
			->with(self::API . '/webserver/SesTokInfo')
			->willReturn($this->makeResponse(self::SESSION));
		$this->client->expects($this->once())
			->method('post')
			->with(self::API . '/sms/send-sms', $this->callback(function (array $options): bool {
				$this->assertSame('SessionID=abc', $options['headers']['Cookie']);
				$this->assertSame('token', $options['headers']['__RequestVerificationToken']);
				$request = simplexml_load_string($options['body']);
				$this->assertNotFalse($request);
				$this->assertSame('+14155550123', (string)$request->Phones->Phone);
				$this->assertSame('123456 <is> your code & more', (string)$request->Content);
				return true;
			}))
			->willReturn($this->makeResponse('<response>OK</response>'));

		$this->makeDriver()->send('+14155550123', '123456 <is> your code & more');
	}

	public function testErrorOfTheStickIsReported(): void {
		$this->client->method('get')->willReturn($this->makeResponse(self::SESSION));
		$this->client->method('post')->willReturn($this->makeResponse('<error><code>113018</code><message/></error>'));

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver()->send('+14155550123', 'code');
	}

	public function testConnectionFailureIsReported(): void {
		$this->client->method('get')->willThrowException(new \RuntimeException('timeout'));
		$this->client->expects($this->never())->method('post');

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver()->send('+14155550123', 'code');
	}

	private function makeDriver(): HuaweiE3531 {
		$driver = new HuaweiE3531($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setApi(self::API);
		return $driver;
	}

	private function makeResponse(string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
