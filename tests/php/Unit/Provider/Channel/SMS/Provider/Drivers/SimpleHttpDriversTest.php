<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\CegedimVortext;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\ClickatellCentral;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\ClickSend;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\ClockworkSMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\EcallSMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\PlaySMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\PuzzelSMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\SerwerSMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\SipGate;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\SMSGlobal;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\SpryngSMS;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\Voipbuster;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\VoipMs;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/** Drivers that send the message with a single HTTP request. */
final class SimpleHttpDriversTest extends AppTestCase {
	private const NUMBER = '+14155550123';
	private const MESSAGE = '123456 is your code & more';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	/**
	 * @param class-string<AProvider> $class
	 * @param array<string, string> $config
	 * @param array<string, mixed> $options
	 */
	#[DataProvider('requests')]
	public function testSendRequest(string $class, array $config, string $method, string $url, array $options, string $answer): void {
		$this->client->expects($this->once())
			->method($method)
			->with($url, $options)
			->willReturn($this->makeResponse($answer));

		$this->makeDriver($class, $config)->send(self::NUMBER, self::MESSAGE);
	}

	/** @param class-string<AProvider> $class */
	#[DataProvider('requests')]
	public function testConnectionFailureIsReported(string $class, array $config, string $method): void {
		$this->client->method($method)->willThrowException(new \RuntimeException('timeout'));

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver($class, $config)->send(self::NUMBER, self::MESSAGE);
	}

	/** @param class-string<AProvider> $class */
	#[DataProvider('requests')]
	public function testSettingsListTheConfiguredFields(string $class, array $config): void {
		$settings = $this->makeDriver($class, $config)->createSettings();

		$this->assertEqualsCanonicalizing(array_keys($config), array_map(fn ($field) => $field->field, $settings->fields));
	}

	public static function requests(): array {
		return [
			'CegedimVortext' => [
				CegedimVortext::class,
				['user' => 'alice', 'password' => 'secret', 'endpoint' => 'eb-pub'],
				'post',
				'https://messages.cloud.cegedim.com/sms',
				[
					'json' => ['message' => self::MESSAGE, 'phoneNumber' => self::NUMBER],
					'auth' => ['alice', 'secret'],
				],
				'{"messageId":"1"}',
			],
			'ClickSend' => [
				ClickSend::class,
				['user' => 'alice', 'apikey' => 'secret'],
				'get',
				'https://api-mapper.clicksend.com/http/v2/send.php',
				['query' => [
					'method' => 'http',
					'username' => 'alice',
					'key' => 'secret',
					'to' => self::NUMBER,
					'message' => self::MESSAGE,
					'senderid' => 'nextcloud',
				]],
				'',
			],
			'ClickatellCentral' => [
				ClickatellCentral::class,
				['api' => '42', 'user' => 'alice', 'password' => 'se&cret'],
				'get',
				'https://api.clickatell.com/http/sendmsg?user=alice&password=se%26cret&api_id=42&to=%2B14155550123&text=123456+is+your+code+%26+more',
				[],
				'ID: abc',
			],
			'ClockworkSMS' => [
				ClockworkSMS::class,
				['apitoken' => 'secret'],
				'get',
				'https://api.clockworksms.com/http/send.aspx',
				['query' => ['key' => 'secret', 'to' => self::NUMBER, 'content' => self::MESSAGE]],
				'',
			],
			'EcallSMS' => [
				EcallSMS::class,
				['username' => 'alice', 'password' => 'secret', 'sender' => 'Nextcloud'],
				'get',
				'https://url.ecall.ch/api/sms',
				['query' => [
					'username' => 'alice',
					'password' => 'secret',
					'Callback' => 'Nextcloud',
					'address' => self::NUMBER,
					'message' => self::MESSAGE,
				]],
				'',
			],
			'PlaySMS' => [
				PlaySMS::class,
				['url' => 'https://playsms.local/index.php', 'user' => 'alice', 'password' => 'secret'],
				'get',
				'https://playsms.local/index.php',
				['query' => [
					'app' => 'ws',
					'u' => 'alice',
					'h' => 'secret',
					'op' => 'pv',
					'to' => self::NUMBER,
					'msg' => self::MESSAGE,
				]],
				'',
			],
			'PuzzelSMS' => [
				PuzzelSMS::class,
				['url' => 'https://puzzel.local/send', 'user' => 'alice', 'password' => 'secret', 'serviceid' => '7'],
				'get',
				'https://puzzel.local/send',
				['query' => [
					'username' => 'alice',
					'password' => 'secret',
					'message[0].recipient' => self::NUMBER,
					'message[0].content' => self::MESSAGE,
					'serviceId' => '7',
				]],
				'',
			],
			'SerwerSMS' => [
				SerwerSMS::class,
				['login' => 'alice', 'password' => 'secret', 'sender' => 'Nextcloud'],
				'post',
				'https://api2.serwersms.pl/messages/send_sms',
				[
					'headers' => ['Content-Type' => 'application/json'],
					'json' => [
						'username' => 'alice',
						'password' => 'secret',
						'phone' => self::NUMBER,
						'text' => self::MESSAGE,
						'sender' => 'Nextcloud',
					],
				],
				'{"success":true}',
			],
			'SipGate' => [
				SipGate::class,
				['token_id' => 'token', 'access_token' => 'secret', 'web_sms_extension' => 's0'],
				'post',
				'https://api.sipgate.com/v2/sessions/sms',
				[
					'headers' => [
						'Authorization' => 'Basic ' . base64_encode('token:secret'),
						'Content-Type' => 'application/json',
						'Accept' => 'application/json',
					],
					'json' => ['smsId' => 's0', 'message' => self::MESSAGE, 'recipient' => self::NUMBER, 'sendAt' => null],
				],
				'',
			],
			'SMSGlobal' => [
				SMSGlobal::class,
				['url' => 'https://api.smsglobal.com/http-api.php', 'user' => 'alice', 'password' => 'secret'],
				'get',
				'https://api.smsglobal.com/http-api.php',
				['query' => [
					'action' => 'sendsms',
					'user' => 'alice',
					'password' => 'secret',
					'origin' => 'nextcloud',
					'from' => 'nextcloud',
					'to' => '14155550123',
					'text' => self::MESSAGE,
					'clientcharset' => 'UTF-8',
					'detectcharset' => 1,
				]],
				'',
			],
			'SpryngSMS' => [
				SpryngSMS::class,
				['apitoken' => 'secret'],
				'post',
				'https://rest.spryngsms.com/v1/messages?with%5B%5D=recipients',
				[
					'headers' => [
						'Accept' => 'application/json',
						'Authorization' => 'Bearer secret',
						'Content-Type' => 'application/json',
					],
					'json' => [
						'body' => self::MESSAGE,
						'encoding' => 'plain',
						'originator' => 'Nextcloud',
						'recipients' => [self::NUMBER],
						'route' => '1',
					],
				],
				'',
			],
			'VoipMs' => [
				VoipMs::class,
				['api_user' => 'alice', 'api_password' => 'secret', 'did' => '4155550100'],
				'get',
				'https://voip.ms/api/v1/rest.php',
				['query' => [
					'api_username' => 'alice',
					'api_password' => 'secret',
					'method' => 'sendSMS',
					'did' => '4155550100',
					'dst' => self::NUMBER,
					'message' => self::MESSAGE,
				]],
				'',
			],
			'Voipbuster' => [
				Voipbuster::class,
				['api_user' => 'alice', 'api_password' => 'secret', 'did' => '4155550100'],
				'get',
				'https://www.voipbuster.com/myaccount/sendsms.php',
				['query' => [
					'username' => 'alice',
					'password' => 'secret',
					'from' => '4155550100',
					'to' => self::NUMBER,
					'text' => self::MESSAGE,
				]],
				'',
			],
		];
	}

	/** @param class-string<AProvider> $class */
	#[DataProvider('rejections')]
	public function testRejectedMessageIsReported(string $class, string $answer): void {
		[, $config, $method] = self::requests()[(new \ReflectionClass($class))->getShortName()];
		$this->client->method($method)->willReturn($this->makeResponse($answer));

		$this->expectException(MessageTransmissionException::class);
		$this->makeDriver($class, $config)->send(self::NUMBER, self::MESSAGE);
	}

	public static function rejections(): array {
		return [
			'CegedimVortext without a message id' => [CegedimVortext::class, '{"error":"rejected"}'],
			'ClickatellCentral error' => [ClickatellCentral::class, 'ERR: 001, Authentication failed'],
			'SerwerSMS refused' => [SerwerSMS::class, '{"success":false}'],
			'SerwerSMS error' => [SerwerSMS::class, '{"error":{"code":1000}}'],
			'SerwerSMS without JSON' => [SerwerSMS::class, 'Bad gateway'],
		];
	}

	public function testCegedimVortextRejectsAnUnknownEndpoint(): void {
		$this->client->expects($this->never())->method('post');

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Unknown endpoint key: other');
		$this->makeDriver(CegedimVortext::class, ['user' => 'alice', 'password' => 'secret', 'endpoint' => 'other'])
			->send(self::NUMBER, self::MESSAGE);
	}

	/**
	 * @param class-string<AProvider> $class
	 * @param array<string, string> $config
	 */
	private function makeDriver(string $class, array $config): AProvider {
		$driver = new $class($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		foreach ($config as $field => $value) {
			$driver->{'set' . str_replace('_', '', ucwords($field, '_'))}($value);
		}
		return $driver;
	}

	private function makeResponse(string $body): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
