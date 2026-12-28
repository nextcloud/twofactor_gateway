<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Factory;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Gateway;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\GenericHttp;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers\Sms77Io;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class GatewayTest extends AppTestCase {
	public function testCliConfigurePersistsSelectedProvider(): void {
		$appConfig = $this->makeInMemoryAppConfig();

		$client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$provider = new Sms77Io($clientService);
		$provider->setAppConfig($appConfig);

		/** @var Factory&MockObject $factory */
		$factory = $this->createMock(Factory::class);
		$factory->method('getFqcnList')->willReturn([Sms77Io::class]);
		$factory->method('get')->with(Sms77Io::class)->willReturn($provider);

		$input = new ArrayInput([]);
		$stream = fopen('php://memory', 'r+');
		$this->assertIsResource($stream);
		fwrite($stream, "0\nsecret-key\n");
		rewind($stream);
		$input->setStream($stream);

		$output = new BufferedOutput();
		$gateway = new Gateway($appConfig, $factory);

		$this->assertSame(0, $gateway->cliConfigure($input, $output));
		$this->assertSame(
			'sms77io',
			$appConfig->getValueString(Application::APP_ID, 'sms_provider_name'),
		);
		$this->assertSame(
			'secret-key',
			$appConfig->getValueString(Application::APP_ID, 'sms77io_api_key'),
		);
	}

	public function testCliConfigureStoresNothingWhenTheProviderRejectsTheAnswers(): void {
		$appConfig = $this->makeInMemoryAppConfig();
		$gateway = $this->makeGenericHttpGateway($appConfig);

		$input = new ArrayInput([]);
		$stream = fopen('php://memory', 'r+');
		$this->assertIsResource($stream);
		fwrite($stream, "0\nnot-a-url\njson\nto\nmessage\n\n\n\n");
		rewind($stream);
		$input->setStream($stream);
		$output = new BufferedOutput();

		$this->assertSame(1, $gateway->cliConfigure($input, $output));
		$this->assertStringContainsString('must be a valid http or https URL', $output->fetch());
		$this->assertSame('', $appConfig->getValueString(Application::APP_ID, 'sms_provider_name'));
		$this->assertSame('', $appConfig->getValueString(Application::APP_ID, 'generic_http_url'));
	}

	public function testValidateConfigurationUsesTheSelectedProvider(): void {
		$appConfig = $this->makeInMemoryAppConfig();
		$gateway = $this->makeGenericHttpGateway($appConfig);
		$this->assertSame(['url' => 'x'], $gateway->validateConfiguration(['url' => 'x']));

		$gateway->setProvider('generic_http');
		$this->expectException(\InvalidArgumentException::class);
		$gateway->validateConfiguration(['url' => 'x']);
	}

	public function testSendUsesTheConfigurationOfTheInstance(): void {
		$appConfig = $this->makeInMemoryAppConfig();
		$client = $this->createMock(IClient::class);
		$gateway = $this->makeGenericHttpGateway($appConfig, $client);
		$gateway->setProvider('generic_http');
		$primary = ['url' => 'https://primary.example.com', 'format' => 'json', 'number_parameter' => 'to', 'message_parameter' => 'text', 'headers' => 'X-Api-Key=primary'];
		foreach ($primary as $field => $value) {
			$appConfig->setValueString(Application::APP_ID, 'generic_http_' . $field, $value);
		}

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$sent = [];
		$client->method('post')->willReturnCallback(function (string $url, array $options) use (&$sent, $response): IResponse {
			$sent[] = [$url, $options['headers']];
			return $response;
		});

		$instance = [...$primary, 'url' => 'https://instance.example.com', 'headers' => ''];
		$gateway->withRuntimeConfig($instance)->send('+4912345', 'code');
		$gateway->send('+4912345', 'code');

		$this->assertSame([
			['https://instance.example.com', []],
			['https://primary.example.com', ['X-Api-Key' => 'primary']],
		], $sent);
	}

	private function makeGenericHttpGateway(IAppConfig $appConfig, ?IClient $client = null): Gateway {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client ?? $this->createMock(IClient::class));
		$provider = new GenericHttp($clientService);
		$provider->setAppConfig($appConfig);

		$factory = $this->createMock(Factory::class);
		$factory->method('getFqcnList')->willReturn([GenericHttp::class]);
		$factory->method('get')->willReturn($provider);
		return new Gateway($appConfig, $factory);
	}
}
