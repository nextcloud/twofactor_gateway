<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS\Provider\Drivers;

use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\GenericHttp;
use OCA\TwoFactorGateway\Provider\FieldSensitivity;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class GenericHttpTest extends AppTestCase {
	private const URL = 'https://sms.example.com/send';

	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
	}

	public function testCredentialFieldsAreSecret(): void {
		$secret = [];
		foreach ((new GenericHttp($this->clientService))->createSettings()->fields as $field) {
			if ($field->getSensitivity() === FieldSensitivity::SECRET->value) {
				$secret[] = $field->field;
			}
		}
		$this->assertSame(['headers', 'parameters'], $secret);
	}

	public function testJsonRequest(): void {
		$driver = $this->makeDriver('json');
		$driver->setHeaders('X-Api-Key=a+b%26c&X.Dotted=1');
		$driver->setParameters('sender=Nextcloud');

		$this->client->expects($this->never())->method('get');
		$this->client->expects($this->once())->method('post')
			->with(self::URL, $this->callback(function (array $options): bool {
				$this->assertSame(['X-Api-Key' => 'a+b&c', 'X.Dotted' => '1'], $options['headers']);
				$this->assertSame(['sender' => 'Nextcloud', 'to' => '+4912345', 'text' => 'code 123456'], $options['json']);
				$this->assertFalse($options['allow_redirects']);
				return true;
			}))
			->willReturn($this->makeResponse(200));

		$driver->send('+4912345', 'code 123456');
	}

	public function testFormRequest(): void {
		$this->client->expects($this->once())->method('post')
			->with(self::URL, $this->callback(function (array $options): bool {
				$this->assertSame(['to' => '+4912345', 'text' => 'code'], $options['form_params']);
				$this->assertArrayNotHasKey('json', $options);
				return true;
			}))
			->willReturn($this->makeResponse(202));

		$this->makeDriver('form')->send('+4912345', 'code');
	}

	#[DataProvider('getUrls')]
	public function testGetRequestKeepsTheQueryOfTheUrl(string $url, string $expected): void {
		$driver = $this->makeDriver('GET');
		$driver->setUrl($url);
		$this->client->expects($this->never())->method('post');
		$this->client->expects($this->once())->method('get')
			->with($expected, $this->anything())
			->willReturn($this->makeResponse(200));

		$driver->send('+4912345', 'a & b');
	}

	public static function getUrls(): array {
		return [
			'plain' => [self::URL, self::URL . '?to=%2B4912345&text=a%20%26%20b'],
			'with query' => [self::URL . '?app=ws', self::URL . '?app=ws&to=%2B4912345&text=a%20%26%20b'],
		];
	}

	public function testExtraParametersCannotReplaceNumberOrMessage(): void {
		$driver = $this->makeDriver('json');
		$driver->setParameters('to=666&text=other');
		$this->client->expects($this->once())->method('post')
			->with(self::URL, $this->callback(fn (array $options): bool => $options['json'] === ['to' => '+4912345', 'text' => 'code']))
			->willReturn($this->makeResponse(200));

		$driver->send('+4912345', 'code');
	}

	#[DataProvider('failedStatuses')]
	public function testStatusOutside2xxIsAnError(int $status): void {
		$this->client->method('post')->willReturn($this->makeResponse($status));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('HTTP ' . $status);
		$this->makeDriver('json')->send('+4912345', 'code');
	}

	public static function failedStatuses(): array {
		return [[302], [401], [500]];
	}

	public function testMissingSuccessTextIsAnError(): void {
		$driver = $this->makeDriver('json');
		$driver->setSuccessText('"status":"ok"');
		$this->client->method('post')->willReturn($this->makeResponse(200, '{"status":"error"}'));

		$this->expectException(MessageTransmissionException::class);
		$driver->send('+4912345', 'code');
	}

	public function testSuccessTextIsAccepted(): void {
		$driver = $this->makeDriver('json');
		$driver->setSuccessText('"status":"ok"');
		$this->client->expects($this->once())->method('post')->willReturn($this->makeResponse(200, '{"status":"ok"}'));

		$driver->send('+4912345', 'code');
	}

	public function testTransportErrorDoesNotLeakTheRequest(): void {
		$this->client->method('get')->willThrowException(
			new \RuntimeException('cURL error for https://sms.example.com/send?text=123456&key=secret'),
		);
		try {
			$this->makeDriver('get')->send('+4912345', '123456');
			$this->fail('Expected a transmission error');
		} catch (MessageTransmissionException $ex) {
			$this->assertStringNotContainsString('123456', $ex->getMessage());
			$this->assertStringNotContainsString('secret', $ex->getMessage());
			$this->assertNull($ex->getPrevious());
		}
	}

	#[DataProvider('invalidConfigurations')]
	public function testInvalidConfigurationIsRejected(array $config): void {
		$this->expectException(\InvalidArgumentException::class);
		(new GenericHttp($this->clientService))->validateConfiguration([...['url' => self::URL, 'format' => 'json'], ...$config]);
	}

	public static function invalidConfigurations(): array {
		return [
			'no url' => [['url' => '']],
			'other scheme' => [['url' => 'file:///etc/passwd']],
			'fragment' => [['url' => self::URL . '#a']],
			'format' => [['format' => 'xml']],
			'header without value' => [['headers' => 'X-Api-Key']],
			'header injection' => [['headers' => 'X-Api-Key=a%0D%0AX-Evil: 1']],
			'header name' => [['headers' => 'X Api=1']],
			'parameter without name' => [['parameters' => '=1']],
		];
	}

	public function testPartialUpdateIsValidatedAgainstThePreviousConfiguration(): void {
		$config = ['format' => 'form'];
		$this->assertSame($config, (new GenericHttp($this->clientService))->validateConfiguration($config, ['url' => self::URL]));
	}

	public function testInvalidStoredConfigurationIsNotSent(): void {
		$driver = $this->makeDriver('xml');
		$this->client->expects($this->never())->method('post');

		$this->expectException(ConfigurationException::class);
		$driver->send('+4912345', 'code');
	}

	private function makeDriver(string $format): GenericHttp {
		$driver = new GenericHttp($this->clientService);
		$driver->setAppConfig($this->makeInMemoryAppConfig());
		$driver->setUrl(self::URL);
		$driver->setFormat($format);
		$driver->setNumberParameter('to');
		$driver->setMessageParameter('text');
		return $driver;
	}

	private function makeResponse(int $status, string $body = ''): IResponse&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}
}
