<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness\Gateway;
use OCA\TwoFactorGateway\Provider\FieldExposure;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

class GatewayTest extends AppTestCase {
	private IClient&MockObject $client;
	private LoggerInterface&MockObject $logger;
	private Gateway $gateway;

	protected function setUp(): void {
		parent::setUp();

		$appConfig = $this->makeInMemoryAppConfig();
		$clientService = $this->createMock(IClientService::class);
		$this->client = $this->createMock(IClient::class);
		$clientService->method('newClient')->willReturn($this->client);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);

		$this->logger = $this->createMock(LoggerInterface::class);

		$this->gateway = new Gateway(
			appConfig: $appConfig,
			clientService: $clientService,
			l10n: $l10n,
			logger: $this->logger,
		);
	}

	public function testCreateSettingsMarksAllFieldsAsDelegated(): void {
		$settings = $this->gateway->createSettings();
		$fieldByName = [];
		foreach ($settings->fields as $field) {
			$fieldByName[$field->field] = $field;
		}

		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['api_version']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['phone_number_id']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['phone_number_display']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['access_token']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['template_name']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['template_language']->getExposure());
		$this->assertSame(FieldExposure::DELEGATED->value, $fieldByName['template_category']->getExposure());
	}

	public function testSendUsesTemplateAndDefaultApiVersionWhenNotConfigured(): void {
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');
		$this->gateway->setTemplateName('test_twofactor_token');
		$this->gateway->setTemplateLanguage('pt_BR');

		$this->client->expects($this->once())
			->method('post')
			->with(
				'https://graph.facebook.com/v22.0/test_9999999999999/messages',
				$this->callback(static function (array $options): bool {
					$payload = $options['json'] ?? [];
					$parameters = $payload['template']['components'][0]['parameters'][0] ?? [];

					return ($options['headers']['Authorization'] ?? null) === 'Bearer token-123'
						&& ($payload['to'] ?? null) === '5511999990000'
						&& ($payload['type'] ?? null) === 'template'
						&& ($payload['template']['name'] ?? null) === 'test_twofactor_token'
						&& ($payload['template']['language']['code'] ?? null) === 'pt_BR'
						&& ($parameters['text'] ?? null) === 'Two Factor Gateway test message';
				}),
			)
			->willReturn($this->createJsonResponse(['messages' => [['id' => 'wamid.1']]]));

		$this->gateway->send('+55 (11) 99999-0000', 'Two Factor Gateway test message');
	}

	public function testUtilityTemplatePreservesOrderedBodyParameters(): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setAccessToken('synthetic-token');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->gateway->setTemplateCategory('UTILITY');
		$this->client->expects($this->once())->method('post')
			->with($this->anything(), $this->callback(static fn (array $options): bool
				=> ($options['json']['template']['components'][0]['parameters'] ?? null) === [
					['type' => 'text', 'text' => 'First'],
					['type' => 'text', 'text' => 'Second'],
					['type' => 'text', 'text' => 'Third'],
				]
			))->willReturn($this->createJsonResponse(['messages' => [['id' => 'synthetic-id']]]));
		$this->gateway->send('5511999990000', 'Fallback', [
			'body_parameters' => ['First', 'Second', 'Third'],
			'expected_body_parameter_count' => 3,
		]);
	}

	public function testDirectCallerCanOverrideOtpTemplateWithoutChangingAdminSettings(): void {
		$this->gateway->setPhoneNumberId('synthetic-id');
		$this->gateway->setAccessToken('synthetic-token');
		$this->gateway->setTemplateName('configured_auth');
		$this->gateway->setTemplateLanguage('en_US');
		$this->gateway->setTemplateCategory('AUTHENTICATION');
		$this->client->expects($this->once())->method('post')->with(
			$this->anything(),
			$this->callback(static fn (array $options): bool
				=> $options['json']['template'] === [
					'name' => 'utility_notification',
					'language' => ['code' => 'pt_BR'],
					'components' => [['type' => 'body', 'parameters' => [
						['type' => 'text', 'text' => 'Synthetic document'],
						['type' => 'text', 'text' => 'https://example.invalid/sign'],
					]]],
				],
			))->willReturn($this->createJsonResponse(['messages' => [['id' => 'synthetic-id']]]));
		$this->gateway->send('5511999990000', 'Fallback', [
			'template_name' => 'utility_notification',
			'template_language' => 'pt_BR',
			'template_category' => 'UTILITY',
			'body_parameters' => ['Synthetic document', 'https://example.invalid/sign'],
			'expected_body_parameter_count' => 2,
		]);
		$this->assertSame('configured_auth', $this->gateway->getTemplateName());
		$this->assertSame('AUTHENTICATION', $this->gateway->getTemplateCategory());
	}

	public function testMetaParameterMismatchDoesNotExposePayloadOrCredentialsInLogs(): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setAccessToken('synthetic-credential-private');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->logger->expects($this->once())->method('warning')->with(
			'WhatsApp Business send failed.',
			$this->callback(static function (array $context): bool {
				$serialized = json_encode($context, JSON_THROW_ON_ERROR);
				return !str_contains($serialized, 'synthetic-credential-private')
					&& !str_contains($serialized, 'Synthetic private variable')
					&& !str_contains($serialized, '5511999990000')
					&& ($context['reason'] ?? null) === 'meta_rejected'
					&& !isset($context['exception'], $context['identifier'], $context['errorClass']);
			}),
		);
		$this->client->expects($this->once())->method('post')->willReturn(
			$this->createJsonResponse(['error' => [
				'code' => 132000,
				'message' => 'Synthetic private variable',
			]]),
		);
		$this->expectException(MessageTransmissionException::class);
		$this->gateway->send('5511999990000', 'Fallback', [
			'body_parameters' => ['Synthetic private variable'],
		]);
	}

	public function testCallerDeclaredCountRejectsIncompletePayloadBeforeHttp(): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->client->expects($this->never())->method('post');
		$this->expectException(MessageTransmissionException::class);
		$this->gateway->send('5511999990000', 'Default message', [
			'body_parameters' => ['First'], 'expected_body_parameter_count' => 2,
		]);
	}

	public function testDefaultSingleBodyVariableRemainsUnchanged(): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setAccessToken('synthetic-token');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->client->expects($this->once())->method('post')->with(
			$this->anything(),
			$this->callback(static fn (array $options): bool
				=> ($options['json']['template']['components'][0]['parameters'] ?? null) === [
					['type' => 'text', 'text' => 'Default single value'],
				]),
		)->willReturn($this->createJsonResponse(['messages' => [['id' => 'synthetic-id']]]));
		$this->gateway->send('5511999990000', 'Default single value');
	}

	public function testSendThrowsWhenTemplateNameIsMissing(): void {
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');

		$this->client->expects($this->never())->method('post');

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Template name is required for WhatsApp Business. Configure an approved template with body variable {{1}}.');

		$this->gateway->send('+55 (11) 99999-0000', 'Two Factor Gateway test message');
	}

	public function testSendThrowsWhenTemplateLanguageIsMissing(): void {
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');
		$this->gateway->setTemplateName('test_twofactor_token');

		$this->client->expects($this->never())->method('post');

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Template language code is required for WhatsApp Business.');

		$this->gateway->send('+55 (11) 99999-0000', 'Two Factor Gateway test message');
	}

	public function testSendThrowsWhenIdentifierIsInvalid(): void {
		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Invalid phone number for WhatsApp Business.');

		$this->gateway->send('not-a-phone', 'Two Factor Gateway test message');
	}

	public function testSendThrowsProviderErrorMessageWhenGraphReturnsErrorPayload(): void {
		$this->gateway->setApiVersion('v25.0');
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');
		$this->gateway->setTemplateName('test_twofactor_token');
		$this->gateway->setTemplateLanguage('pt_BR');

		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'WhatsApp Business send failed.',
				$this->callback(static fn (array $context): bool
					=> $context === ['reason' => 'meta_rejected']),
			);

		$this->client->expects($this->once())
			->method('post')
			->willReturn($this->createJsonResponse([
				'error' => [
					'message' => 'Unsupported post request',
				],
			]));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Meta rejected the WhatsApp template message.');

		$this->gateway->send('+55 (11) 99999-0000', 'Two Factor Gateway test message');
	}

	public function testHttp400ParameterMismatchOnlyLogsSafeMetadata(): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setAccessToken('synthetic-bearer-value');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn((string)json_encode([
			'error' => ['code' => 132000, 'message' => 'Synthetic private message'],
		]));
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn(400);
		$response->method('getBody')->willReturn($stream);
		$failure = new class($response) extends \RuntimeException {
			public function __construct(
				private IResponse $response,
			) {
				parent::__construct('Bearer synthetic-bearer-value and Synthetic private message');
			}
			public function getResponse(): IResponse {
				return $this->response;
			}
		};
		$this->client->expects($this->once())->method('post')->willThrowException($failure);
		$this->logger->expects($this->once())->method('warning')->with(
			'WhatsApp Business send failed.',
			$this->callback(static function (array $context): bool {
				$encoded = json_encode($context, JSON_THROW_ON_ERROR);
				return ($context['httpStatus'] ?? null) === 400
					&& ($context['metaErrorCode'] ?? null) === 132000
					&& !str_contains($encoded, 'synthetic-bearer-value')
					&& !str_contains($encoded, 'Synthetic private message')
					&& ($context['reason'] ?? null) === 'transport_failure'
					&& !isset($context['exception'], $context['identifier'], $context['errorClass']);
			}),
		);
		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to send message through WhatsApp Business.');
		$this->gateway->send('5511999990000', 'Notification', ['body_parameters' => ['A', 'B']]);
	}

	#[DataProvider('untrustedProviderErrorBodies')]
	public function testProviderErrorDetailsAreExcludedFromPublicErrorsAndLogs(string $untrustedResponse): void {
		$this->gateway->setPhoneNumberId('synthetic-phone-id');
		$this->gateway->setAccessToken('synthetic-secret');
		$this->gateway->setTemplateName('synthetic_utility');
		$this->gateway->setTemplateLanguage('pt_BR');
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($untrustedResponse);
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn(400);
		$response->method('getBody')->willReturn($stream);
		$error = new class($response) extends \RuntimeException {
			public function __construct(
				private IResponse $response,
			) {
				parent::__construct('synthetic-redaction-marker');
			}
			public function getResponse(): IResponse {
				return $this->response;
			}
		};
		$this->client->expects($this->once())->method('post')->willThrowException($error);
		$this->logger->expects($this->once())->method('warning')->with(
			'WhatsApp Business send failed.',
			['reason' => 'transport_failure', 'httpStatus' => 400],
		);
		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to send message through WhatsApp Business.');
		$this->gateway->send('0000000000', 'Synthetic message');
	}

	public static function untrustedProviderErrorBodies(): array {
		return [
			'invalid JSON with sensitive text' => ['not-json synthetic-redaction-marker'],
			'string provider code' => ['{"error":{"code":"132000","message":"synthetic-redaction-marker"}}'],
			'oversized private response' => [str_repeat('synthetic-redaction-marker ', 500)],
			'deeply nested response' => ['{"error":{"nested":{"nested":{"nested":{"nested":{"nested":{"nested":{"nested":{"nested":{"code":132000}}}}}}}}}}'],
		];
	}

	public function testSendWrapsUnexpectedClientException(): void {
		$this->gateway->setApiVersion('v25.0');
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');
		$this->gateway->setTemplateName('test_twofactor_token');
		$this->gateway->setTemplateLanguage('pt_BR');

		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'WhatsApp Business send failed.',
				$this->callback(static fn (array $context): bool
					=> $context === ['reason' => 'transport_failure']),
			);

		$this->client->expects($this->once())
			->method('post')
			->willThrowException(new \RuntimeException('Network down'));

		$this->expectException(MessageTransmissionException::class);
		$this->expectExceptionMessage('Failed to send message through WhatsApp Business.');

		$this->gateway->send('+55 (11) 99999-0000', 'Two Factor Gateway test message');
	}

	public function testSendUsesConfiguredTemplateWhenTemplateNameIsConfigured(): void {
		$this->gateway->setApiVersion('v25.0');
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');
		$this->gateway->setTemplateName('test_twofactor_verification');
		$this->gateway->setTemplateLanguage('pt_BR');

		$this->client->expects($this->once())
			->method('post')
			->with(
				'https://graph.facebook.com/v25.0/test_9999999999999/messages',
				$this->callback(static function (array $options): bool {
					$payload = $options['json'] ?? [];
					$parameters = $payload['template']['components'][0]['parameters'][0] ?? [];

					return ($payload['type'] ?? null) === 'template'
						&& ($payload['template']['name'] ?? null) === 'test_twofactor_verification'
						&& ($payload['template']['language']['code'] ?? null) === 'pt_BR'
						&& ($parameters['type'] ?? null) === 'text'
						&& ($parameters['text'] ?? null) === 'Your verification code is 123456.';
				}),
			)
			->willReturn($this->createJsonResponse(['messages' => [['id' => 'wamid.2']]]));

		$this->gateway->send('+55 (11) 99999-0000', 'Your verification code is 123456.');
	}

	public function testSendUsesRuntimeTemplateOverridesFromExtra(): void {
		$this->gateway->setApiVersion('v25.0');
		$this->gateway->setPhoneNumberId('test_9999999999999');
		$this->gateway->setAccessToken('token-123');

		$this->client->expects($this->once())
			->method('post')
			->with(
				'https://graph.facebook.com/v25.0/test_9999999999999/messages',
				$this->callback(static function (array $options): bool {
					$payload = $options['json'] ?? [];
					$parameters = $payload['template']['components'][0]['parameters'][0] ?? [];

					return ($payload['type'] ?? null) === 'template'
						&& ($payload['template']['name'] ?? null) === 'test_twofactor_custom_message'
						&& ($payload['template']['language']['code'] ?? null) === 'pt_BR'
						&& ($parameters['text'] ?? null) === 'Two Factor Gateway custom test message.';
				}),
			)
			->willReturn($this->createJsonResponse(['messages' => [['id' => 'wamid.3']]]));

		$this->gateway->send(
			'+55 (11) 99999-0000',
			'Two Factor Gateway custom test message.',
			[
				'template_name' => 'test_twofactor_custom_message',
				'template_language' => 'pt_BR',
			],
		);
	}

	public function testAuthenticationTemplateUsesConfiguredNameAndOtpButton(): void {
		$this->gateway->setPhoneNumberId('test_999');
		$this->gateway->setAccessToken('private-token');
		$this->gateway->setTemplateName('user_configured_otp');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->gateway->setTemplateCategory('AUTHENTICATION');
		$this->client->expects($this->once())->method('post')->with(
			'https://graph.facebook.com/v22.0/test_999/messages',
			$this->callback(static function (array $options): bool {
				$template = $options['json']['template'];
				return $template['name'] === 'user_configured_otp'
					&& $template['components'][0]['parameters'][0]['text'] === '482931'
					&& $template['components'][1]['sub_type'] === 'url'
					&& $template['components'][1]['index'] === '0'
					&& $template['components'][1]['parameters'][0]['text'] === '482931';
			}),
		)->willReturn($this->createJsonResponse(['messages' => [['id' => 'wamid.test']]]));
		$this->gateway->send('+5511999990000', 'Explanatory login message', ['code' => '482931']);
	}

	public function testAuthenticationTemplateRejectsNonOtpMessages(): void {
		$this->gateway->setPhoneNumberId('test_999');
		$this->gateway->setAccessToken('private-token');
		$this->gateway->setTemplateName('user_configured_otp');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->gateway->setTemplateCategory('AUTHENTICATION');
		$this->client->expects($this->never())->method('post');
		$this->expectException(MessageTransmissionException::class);
		$this->gateway->send('+5511999990000', 'Two Factor Gateway test message');
	}

	public function testAdministrativeTestMessageGeneratesSixDigitCode(): void {
		$this->gateway->setTemplateName('auth');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->gateway->setTemplateCategory('AUTHENTICATION');
		$payload = $this->gateway->createTestMessage();
		$this->assertMatchesRegularExpression('/^[0-9]{6}$/', $payload['message']);
		$this->assertSame(['code' => $payload['message']], $payload['extra']);
		$this->assertArrayNotHasKey('template_name', $payload['extra']);
	}

	public function testClientExceptionDoesNotLogBearerToken(): void {
		$this->gateway->setPhoneNumberId('test_999');
		$this->gateway->setAccessToken('sensitive-token-do-not-log');
		$this->gateway->setTemplateName('configured_template');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->client->method('post')->willThrowException(new \RuntimeException('Bearer sensitive-token-do-not-log'));
		$this->logger->expects($this->once())->method('warning')->with(
			'WhatsApp Business send failed.',
			$this->callback(static function (array $context): bool {
				return !str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'sensitive-token-do-not-log')
					&& !isset($context['exception']);
			}),
		);
		$this->expectException(MessageTransmissionException::class);
		$this->gateway->send('+5511999990000', 'test');
	}

	public function testGuidedSetupUsesCatalogPolicyAndRetainsSelectedCategory(): void {
		$this->client->expects($this->exactly(2))->method('get')
			->willReturnCallback(function (string $url): IResponse {
				if (str_ends_with($url, '/phone_numbers')) {
					return $this->createJsonResponse(['data' => [[
						'id' => 'phone-123',
						'display_phone_number' => '+55 11 99999-0000',
						'platform_type' => 'CLOUD_API',
					]]]);
				}
				if (str_ends_with($url, '/message_templates')) {
					return $this->createJsonResponse(['data' => [
						[
							'name' => 'configured_auth_code', 'language' => 'pt_BR',
							'status' => 'APPROVED', 'category' => 'AUTHENTICATION',
							'components' => [
								['type' => 'BODY', 'text' => 'Your code is {{1}}'],
								['type' => 'BUTTONS', 'buttons' => [
									['type' => 'OTP', 'otp_type' => 'COPY_CODE'],
								]],
							],
						],
					]]);
				}
				throw new \LogicException('Unexpected Graph API URL: ' . $url);
			});

		$started = $this->gateway->interactiveSetupStart([]);
		$sessionId = $started['sessionId'];
		$credentials = $this->gateway->interactiveSetupStep($sessionId, 'set_credentials', [
			'token' => 'sensitive-token',
			'apiVersion' => 'v22.0',
			'whatsAppBusinessAccountId' => 'business-123',
		]);
		$this->assertSame('phones_discovery', $credentials['step']);

		$phones = $this->gateway->interactiveSetupStep($sessionId, 'discover_phones');
		$this->assertSame('phone_selection', $phones['step']);
		$this->assertTrue($phones['phoneNumbers'][0]['is_selectable']);

		$selected = $this->gateway->interactiveSetupStep($sessionId, 'select_phone', [
			'phoneNumberId' => 'phone-123',
		]);
		$this->assertSame('templates_discovery', $selected['step']);

		$catalog = $this->gateway->interactiveSetupStep($sessionId, 'discover_templates');
		$this->assertSame('template_selection', $catalog['step']);
		$this->assertSame('AUTHENTICATION', $catalog['templates'][0]['category']);
		$this->assertTrue($catalog['templates'][0]['is_selectable']);

		$finished = $this->gateway->interactiveSetupStep($sessionId, 'finalize', [
			'templateName' => 'configured_auth_code',
			'templateLanguage' => 'pt_BR',
		]);
		$this->assertSame('complete', $finished['step']);
		$this->assertSame('AUTHENTICATION', $finished['result']['template_category']);
		$this->assertSame('configured_auth_code', $finished['result']['template_name']);
		$this->assertSame(
			'missing',
			$this->gateway->appConfig->getValueString('twofactor_gateway', 'whatsappbusiness_setup_' . $sessionId, 'missing'),
		);
	}

	#[DataProvider('incompatibleDefaultTemplates')]
	public function testAdministrativeOtpTestRejectsIncompatibleTemplateWithoutBreakingApplicationDelivery(string $name, string $language, string $category): void {
		$gateway = $this->gateway->withRuntimeConfig([
			'phone_number_id' => '12345',
			'access_token' => 'synthetic-token',
			'template_name' => $name,
			'template_language' => $language,
			'template_category' => $category,
		]);
		$this->client->expects($this->once())->method('post')
			->with($this->anything(), $this->callback(static fn (array $options): bool => $options['json']['template'] === [
				'name' => 'synthetic_signature_invite',
				'language' => ['code' => 'pt_BR'],
				'components' => [['type' => 'body', 'parameters' => [
					['type' => 'text', 'text' => 'Please sign this document'],
					['type' => 'text', 'text' => 'https://example.invalid/sign'],
				]]],
			]))->willReturn($this->createJsonResponse(['messages' => [['id' => 'synthetic-id']]]));

		try {
			$gateway->createTestMessage();
			$this->fail('An unverified or absent authentication template must not generate a test OTP.');
		} catch (MessageTransmissionException $e) {
			$this->assertStringContainsString('Select an approved WhatsApp authentication template', $e->getMessage());
		}

		$gateway->send('5511999990000', 'Synthetic notification', [
			'template_name' => 'synthetic_signature_invite',
			'template_language' => 'pt_BR',
			'template_category' => 'UTILITY',
			'body_parameters' => ['Please sign this document', 'https://example.invalid/sign'],
			'expected_body_parameter_count' => 2,
		]);
	}

	public static function incompatibleDefaultTemplates(): array {
		return [
			'legacy unknown category' => ['legacy', 'pt_BR', ''],
			'utility' => ['notification', 'pt_BR', 'UTILITY'],
			'marketing' => ['marketing', 'pt_BR', 'MARKETING'],
			'application only' => ['', '', ''],
			'missing language' => ['auth', '', 'AUTHENTICATION'],
		];
	}

	#[DataProvider('catalogValidationCases')]
	public function testConfigurationValidatesActualMetaTemplate(array $templates, string $language, bool $accepted): void {
		$this->client->expects($this->exactly(2))->method('get')->willReturnCallback(function (string $url, array $options) use ($templates): IResponse {
			if (str_ends_with($url, '/12345/phone_numbers')) {
				return $this->createJsonResponse(['data' => [['id' => '67890', 'platform_type' => 'CLOUD_API']]]);
			}
			$this->assertSame('https://graph.facebook.com/v22.0/12345/message_templates', $url);
			$this->assertSame('candidate', $options['query']['name']);
			return $this->createJsonResponse(['data' => $templates]);
		});
		$config = [
			'access_token' => 'synthetic-token',
			'phone_number_id' => '67890',
			'whatsapp_business_account_id' => '12345',
			'template_name' => 'candidate',
			'template_language' => $language,
			'template_category' => 'AUTHENTICATION',
		];
		if (!$accepted) {
			$this->expectException(\InvalidArgumentException::class);
		}
		$validated = $this->gateway->validateConfiguration($config);
		$this->assertSame('AUTHENTICATION', $validated['template_category']);
		$this->assertSame('12345', $validated['whatsapp_business_account_id']);
	}

	public static function catalogValidationCases(): array {
		$auth = [
			'name' => 'candidate', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'AUTHENTICATION',
			'components' => [
				['type' => 'BODY', 'text' => 'Code {{1}}'],
				['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]],
			],
		];
		$utility = array_replace($auth, ['category' => 'UTILITY']);
		$multiple = $auth;
		$multiple['components'][0]['text'] = '{{1}} {{2}}';
		return [
			'valid' => [[$auth], 'pt_BR', true],
			'category cannot be forged' => [[$utility], 'pt_BR', false],
			'parameter count' => [[$multiple], 'pt_BR', false],
			'wrong language' => [[$auth], 'en_US', false],
			'empty catalog' => [[], 'pt_BR', false],
		];
	}

	#[DataProvider('wizardSelectionCases')]
	public function testWizardFinalizationRequiresVerifiedSelection(bool $discover, array $catalog, array $selection, bool $accepted): void {
		$this->client->method('get')->willReturnCallback(function (string $url) use ($catalog): IResponse {
			return $this->createJsonResponse(['data' => str_ends_with($url, '/phone_numbers')
				? [['id' => '67890', 'platform_type' => 'CLOUD_API']]
				: $catalog]);
		});
		$id = $this->gateway->interactiveSetupStart([])['sessionId'];
		$this->gateway->interactiveSetupStep($id, 'set_credentials', [
			'token' => 'synthetic-token', 'apiVersion' => 'v22.0', 'whatsAppBusinessAccountId' => '12345',
		]);
		$this->gateway->interactiveSetupStep($id, 'discover_phones');
		$this->gateway->interactiveSetupStep($id, 'select_phone', ['phoneNumberId' => '67890']);
		if ($discover) {
			$this->gateway->interactiveSetupStep($id, 'discover_templates');
		}
		$result = $this->gateway->interactiveSetupStep($id, 'finalize', $selection);
		$this->assertSame($accepted ? 'ok' : 'error', $result['status']);
		if ($accepted) {
			$this->assertSame('', $result['result']['template_name']);
			$this->assertSame('', $result['result']['template_category']);
			$this->assertFalse($this->gateway->supportsAuthentication($result['result']));
		}
	}

	public static function wizardSelectionCases(): array {
		$utility = ['name' => 'candidate', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'UTILITY',
			'components' => [['type' => 'BODY', 'text' => '{{1}} {{2}}']]];
		$select = ['templateName' => 'candidate', 'templateLanguage' => 'pt_BR'];
		return [
			'before discovery' => [false, [], $select, false],
			'empty catalog' => [true, [], $select, false],
			'utility selected' => [true, [$utility], $select, false],
			'conflicting skip' => [true, [$utility], $select + ['skipAuthentication' => 'true'], false],
			'explicit application only' => [true, [], ['skipAuthentication' => 'true'], true],
		];
	}

	public function testCatalogPaginatesUsingOnlyTheCursorOnTheTrustedEndpoint(): void {
		$auth = self::catalogValidationCases()['valid'][0][0];
		$this->client->expects($this->exactly(3))->method('get')->willReturnCallback(function (string $url, array $options) use ($auth): IResponse {
			if (str_ends_with($url, '/12345/phone_numbers')) {
				return $this->createJsonResponse(['data' => [['id' => '67890', 'platform_type' => 'CLOUD_API']]]);
			}
			$this->assertSame('https://graph.facebook.com/v22.0/12345/message_templates', $url);
			if (!isset($options['query']['after'])) {
				return $this->createJsonResponse([
					'data' => [], 'paging' => ['next' => 'https://example.invalid/next', 'cursors' => ['after' => 'cursor-2']],
				]);
			}
			$this->assertSame('cursor-2', $options['query']['after']);
			return $this->createJsonResponse(['data' => [$auth]]);
		});
		$validated = $this->gateway->validateConfiguration([
			'access_token' => 'synthetic-token',
			'phone_number_id' => '67890',
			'whatsapp_business_account_id' => '12345',
			'template_name' => 'candidate',
			'template_language' => 'pt_BR',
		]);
		$this->assertSame('AUTHENTICATION', $validated['template_category']);
	}

	public function testChangingCredentialsInvalidatesPreviouslyDiscoveredCatalog(): void {
		$auth = self::catalogValidationCases()['valid'][0][0];
		$this->client->method('get')->willReturnCallback(function (string $url) use ($auth): IResponse {
			return $this->createJsonResponse(['data' => str_ends_with($url, '/phone_numbers')
				? [['id' => '67890', 'platform_type' => 'CLOUD_API']]
				: [$auth]]);
		});
		$id = $this->gateway->interactiveSetupStart([])['sessionId'];
		$credentials = ['token' => 'synthetic-token', 'apiVersion' => 'v22.0', 'whatsAppBusinessAccountId' => '12345'];
		$this->gateway->interactiveSetupStep($id, 'set_credentials', $credentials);
		$this->gateway->interactiveSetupStep($id, 'discover_phones');
		$this->gateway->interactiveSetupStep($id, 'select_phone', ['phoneNumberId' => '67890']);
		$this->gateway->interactiveSetupStep($id, 'discover_templates');
		$this->gateway->interactiveSetupStep($id, 'set_credentials', array_replace($credentials, ['token' => 'new-synthetic-token']));
		$this->assertSame('error', $this->gateway->interactiveSetupStep($id, 'discover_templates')['status']);
		$this->assertSame('error', $this->gateway->interactiveSetupStep($id, 'finalize', ['templateName' => 'candidate', 'templateLanguage' => 'pt_BR'])['status']);
	}

	public function testUnrelatedEditPreservesLegacyTemplateWithoutCallingMeta(): void {
		$this->client->expects($this->never())->method('get');
		$config = ['template_name' => 'legacy', 'template_language' => 'pt_BR', 'template_category' => '', 'access_token' => 'synthetic'];
		$this->assertSame([], $this->gateway->validateConfiguration([], $config));
	}

	#[DataProvider('incompleteOverrideCases')]
	public function testPartialTemplateOverrideCannotInheritAuthenticationSettings(array $extra): void {
		$this->gateway->setTemplateName('auth');
		$this->gateway->setTemplateLanguage('pt_BR');
		$this->gateway->setTemplateCategory('AUTHENTICATION');
		$this->client->expects($this->never())->method('post');
		$this->expectException(MessageTransmissionException::class);
		$this->gateway->send('5511999990000', 'Synthetic message', $extra);
	}

	public static function incompleteOverrideCases(): array {
		return [
			'name only' => [['template_name' => 'utility']],
			'language only' => [['template_language' => 'en_US']],
			'category only' => [['template_category' => 'UTILITY']],
		];
	}

	private function createJsonResponse(array $payload): IResponse {
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn((string)json_encode($payload));

		$response = $this->createStub(IResponse::class);
		$response->method('getBody')->willReturn($stream);

		return $response;
	}
}
