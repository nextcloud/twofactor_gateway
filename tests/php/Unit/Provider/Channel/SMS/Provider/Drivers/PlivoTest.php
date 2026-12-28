<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\Plivo;
use OCA\TwoFactorGateway\Provider\FieldType;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class PlivoTest extends AppTestCase {
	private const ENDPOINT = 'https://api.plivo.com/v1/Account/MATESTAUTHID/Message/';
	private const SUCCESS = '{"message":"message(s) queued","message_uuid":["db3ce55a-7f1d-11e1-8ea7-1231380bc196"],"api_id":"db342550-7f1d-11e1-8ea7-1231380bc196"}';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	public function testSettings(): void {
		$settings = (new Plivo($this->clientService))->createSettings();

		$this->assertSame('plivo', $settings->id);
		$this->assertSame('Plivo', $settings->name);
		$this->assertSame(['auth_id', 'auth_token', 'sender'], array_map(fn ($f) => $f->field, $settings->fields));
		$this->assertSame(FieldType::SECRET, $settings->fields[1]->type);
	}

	public function testSendPostsTheMessage(): void {
		$this->client->expects($this->once())
			->method('post')
			->with(self::ENDPOINT, $this->callback(function (array $opts): bool {
				$this->assertSame(['MATESTAUTHID', 'test-auth-token'], $opts['auth']);
				$this->assertSame([
					'src' => '+14155550100',
					'dst' => '+14155550123',
					'text' => '123456 is your Nextcloud verification code',
					'log' => 'number_only',
				], $opts['json']);
				$this->assertFalse($opts['http_errors']);
				return true;
			}))
			->willReturn($this->makeResponse(202, self::SUCCESS));

		$this->makeConfiguredDriver()->send('+14155550123', '123456 is your Nextcloud verification code');
	}

	#[DataProvider('validNumbers')]
	public function testDestinationIsSentAsE164(string $identifier, string $expected): void {
		$this->client->expects($this->once())
			->method('post')
			->with(self::ENDPOINT, $this->callback(fn (array $opts): bool => $opts['json']['dst'] === $expected))
			->willReturn($this->makeResponse(202, self::SUCCESS));

		$this->makeConfiguredDriver()->send($identifier, 'code');
	}

	public static function validNumbers(): array {
		return [
			'without plus' => ['14155550123', '+14155550123'],
			'international prefix' => ['005521955550123', '+5521955550123'],
			'formatted' => [' +1 (415) 555-0123 ', '+14155550123'],
		];
	}

	#[DataProvider('invalidNumbers')]
	public function testInvalidDestinationIsRejected(string $identifier): void {
		$this->client->expects($this->never())->method('post');

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Plivo: invalid phone number');
		$this->makeConfiguredDriver()->send($identifier, 'code');
	}

	public static function invalidNumbers(): array {
		return [
			'several recipients' => ['+14155550123<+14155550124'],
			'national format' => ['021955550123'],
			'text' => ['alice'],
			'empty' => [''],
			'too long' => ['+1234567890123456'],
		];
	}

	#[DataProvider('failedResponses')]
	public function testFailedResponseIsAnError(int $status, string $body, string $expected): void {
		$this->client->method('post')->willReturn($this->makeResponse($status, $body));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessageMatches('/^' . preg_quote($expected, '/') . '$/');
		$this->makeConfiguredDriver()->send('+14155550123', 'code');
	}

	public static function failedResponses(): array {
		return [
			'plain text' => [401, 'Could not verify your access level for that URL.', 'Plivo API returned HTTP 401'],
			'json error' => [400, '{"api_id":"a1","error":"invalid src"}', 'Plivo API returned HTTP 400 invalid src'],
			'no message id' => [200, '{"message_uuid":[]}', 'Plivo API returned HTTP 200'],
		];
	}

	public function testTransportFailureIsWrapped(): void {
		$this->client->method('post')->willThrowException(new \RuntimeException('timeout'));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to reach the Plivo API: timeout');
		$this->makeConfiguredDriver()->send('+14155550123', 'code');
	}

	private function makeConfiguredDriver(): Plivo {
		$driver = new Plivo($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setAuthId('MATESTAUTHID');
		$driver->setAuthToken('test-auth-token');
		$driver->setSender('+14155550100');
		return $driver;
	}

	private function makeResponse(int $status, string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
