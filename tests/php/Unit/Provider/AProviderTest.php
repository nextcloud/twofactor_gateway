<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\Provider\Channel\Signal\Provider as SignalProvider;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider as SMSProvider;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Provider as TelegramProvider;
use OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider as WhatsAppProvider;
use OCA\TwoFactorGateway\Provider\Channel\XMPP\Provider as XMPPProvider;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Settings;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayDispatchService;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\StateStorage;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Services\IInitialState;
use OCP\Defaults;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Template\ITemplate;
use OCP\Template\ITemplateManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AProviderTest extends TestCase {
	public static function challengeMessages(): array {
		return [
			'sms uses the default Nextcloud name' => [
				SMSProvider::class, 'sms', false, 'Nextcloud', 'cloud.example.com', '012345',
				'012345 is your Nextcloud authentication code for Nextcloud', 'cloud.example.com', false,
			],
			'sms uses a custom name with the same host and code' => [
				SMSProvider::class, 'sms', false, 'Example Cloud', 'cloud.example.com', '012345',
				'012345 is your Nextcloud authentication code for Example Cloud', 'cloud.example.com', false,
			],
			'sms uses a custom host with the same name and code' => [
				SMSProvider::class, 'sms', false, 'Example Cloud', 'login.team.example.net:10443', '012345',
				'012345 is your Nextcloud authentication code for Example Cloud', 'login.team.example.net', false,
			],
			'sms uses a different code with the same name and host' => [
				SMSProvider::class, 'sms', false, 'Example Cloud', 'cloud.example.com', '987654',
				'987654 is your Nextcloud authentication code for Example Cloud', 'cloud.example.com', false,
			],
			'sms preserves literal markdown characters in plain text and strips the port' => [
				SMSProvider::class, 'sms', false, 'Cloud_*[`', 'cloud.example.com:8443', '000007',
				'000007 is your Nextcloud authentication code for Cloud_*[`', 'cloud.example.com', false,
			],
			'signal uses a different instance name without the origin-bound line' => [
				SignalProvider::class, 'signal', false, 'Nuvem São Paulo', 'other.example.com', '456789',
				'456789 is your Nextcloud authentication code for Nuvem São Paulo', null, false,
			],
			'telegram uses markdown for the code and escapes the instance name' => [
				TelegramProvider::class, 'telegram', true, 'Cloud_*[`', 'cloud.example.com:443', '010203',
				'`010203` is your Nextcloud authentication code for Cloud\_\*\[\`', null, false,
			],
			'whatsapp preserves the existing session code and extra authentication code' => [
				WhatsAppProvider::class, 'whatsapp', true, 'Example Cloud', 'cloud.example.com', '654321',
				'`654321` is your Nextcloud authentication code for Example Cloud', null, true,
			],
			'xmpp does not receive the origin-bound line' => [
				XMPPProvider::class, 'xmpp', false, 'Example Cloud', 'cloud.example.com', '135790',
				'135790 is your Nextcloud authentication code for Example Cloud', null, false,
			],
			'translation may reorder arguments and the custom name can contain percent signs' => [
				SMSProvider::class, 'sms', false, 'Equipe 100% – Nuvem', 'empresa.example.org', '864209',
				'O código de autenticação para Equipe 100% – Nuvem é 864209', 'empresa.example.org', false,
				'O código de autenticação para %2$s é %1$s',
			],
		];
	}

	#[DataProvider('challengeMessages')]
	public function testLoginChallengeContainsInstanceNameAndOriginBoundCodeOnlyForSms(string $providerClass, string $gatewayName, bool $allowMarkdown, string $name, string $requestHost, string $secret, string $expectedText, ?string $expectedHost, bool $reuseCode, ?string $translation = null): void {
		$originalDefaults = Server::get(Defaults::class);
		$originalRequest = Server::get(IRequest::class);
		$defaults = $this->createMock(Defaults::class);
		$defaults->expects($this->once())->method('getName')->willReturn($name);
		$request = $this->createMock(IRequest::class);
		$request->expects($expectedHost === null ? $this->never() : $this->once())->method('getServerHost')->willReturn($requestHost);
		\OC::$server->registerService(Defaults::class, static fn () => $defaults);
		\OC::$server->registerService(IRequest::class, static fn () => $request);

		try {
			$user = $this->createMock(IUser::class);
			$identifier = '+15550101000';
			$sessionKey = 'twofactor_gateway_' . $gatewayName . '_secret';
			$gateway = $this->createMock(IGateway::class);
			$gateway->method('getSettings')->willReturn(new Settings(name: $gatewayName, allowMarkdown: $allowMarkdown));
			$factory = $this->createMock(GatewayFactory::class);
			$factory->method('get')->with($gatewayName)->willReturn($gateway);
			$storage = $this->createMock(StateStorage::class);
			$storage->expects($this->once())->method('get')->with($user, $gatewayName)
				->willReturn(State::verifying($user, $gatewayName, $identifier, '999999')->verify());
			$session = $this->createMock(ISession::class);
			$session->expects($this->once())->method('exists')->with($sessionKey)->willReturn($reuseCode);
			$session->expects($reuseCode ? $this->once() : $this->never())->method('get')->with($sessionKey)->willReturn($secret);
			$session->expects($reuseCode ? $this->never() : $this->once())->method('set')->with($sessionKey, $secret);
			$random = $this->createMock(ISecureRandom::class);
			$random->expects($reuseCode ? $this->never() : $this->once())->method('generate')->with(6, ISecureRandom::CHAR_DIGITS)->willReturn($secret);
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(static fn (string $message, array $parameters): string => vsprintf($translation ?? $message, $parameters));
			$template = $this->createMock(ITemplate::class);
			$templateManager = $this->createMock(ITemplateManager::class);
			$templateManager->expects($this->once())->method('getTemplate')->with('twofactor_gateway', 'challenge')->willReturn($template);
			$expectedMessage = $expectedHost === null ? $expectedText : $expectedText . "\n\n@" . $expectedHost . ' #' . $secret;
			$dispatch = $this->createMock(GatewayDispatchService::class);
			$dispatch->expects($this->once())->method('sendForUser')
				->with($user, $gatewayName, $identifier, $expectedMessage, ['code' => $secret])
				->willReturn(['providerId' => $gatewayName, 'instanceId' => '', 'publicInstanceId' => '', 'label' => '']);

			$provider = new $providerClass(
				$factory,
				$storage,
				$session,
				$random,
				$l10n,
				$templateManager,
				$this->createMock(IInitialState::class),
				$dispatch,
				$this->createMock(GatewayRuntimeAvailabilityService::class),
				$this->createStub(AuditLogger::class),
				$this->createStub(IAccountManager::class),
			);

			$this->assertSame($template, $provider->getTemplate($user));
		} finally {
			\OC::$server->registerService(Defaults::class, static fn () => $originalDefaults);
			\OC::$server->registerService(IRequest::class, static fn () => $originalRequest);
		}
	}

	public static function profilePhoneNumbers(): array {
		return [
			'sms' => [SMSProvider::class, 'sms', '+15550101000', ['phone-sms' => '+15550101000']],
			'signal' => [SignalProvider::class, 'signal', '+15550101000', ['phone-signal' => '+15550101000']],
			'whatsapp' => [WhatsAppProvider::class, 'whatsapp', '+15550101000', ['phone-whatsapp' => '+15550101000']],
			'empty profile' => [SMSProvider::class, 'sms', '', ['phone-sms' => '']],
			'missing property' => [SMSProvider::class, 'sms', null, ['phone-sms' => '']],
			'telegram is not limited to phone numbers' => [TelegramProvider::class, 'telegram', '+15550101000', []],
			'xmpp does not use phone numbers' => [XMPPProvider::class, 'xmpp', '+15550101000', []],
		];
	}

	#[DataProvider('profilePhoneNumbers')]
	public function testSetupProvidesTheProfilePhoneNumberOnlyToPhoneChannels(string $providerClass, string $gatewayName, ?string $phone, array $expected): void {
		$user = $this->createMock(IUser::class);
		$account = $this->createMock(IAccount::class);
		if ($phone === null) {
			$account->method('getProperty')->willThrowException(new PropertyDoesNotExistException(IAccountManager::PROPERTY_PHONE));
		} else {
			$property = $this->createMock(IAccountProperty::class);
			$property->method('getValue')->willReturn($phone);
			$account->method('getProperty')->with(IAccountManager::PROPERTY_PHONE)->willReturn($property);
		}
		$accountManager = $this->createMock(IAccountManager::class);
		$accountManager->method('getAccount')->with($user)->willReturn($account);

		$settings = new Settings(name: $gatewayName);
		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn($gatewayName);
		$gateway->method('getSettings')->willReturn($settings);
		$factory = $this->createMock(GatewayFactory::class);
		$factory->method('get')->willReturn($gateway);
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $data) use (&$provided): void {
			$provided[$key] = $data;
		});

		$provider = new $providerClass(
			$factory,
			$this->createMock(StateStorage::class),
			$this->createMock(ISession::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(IL10N::class),
			$this->createMock(ITemplateManager::class),
			$initialState,
			$this->createMock(GatewayDispatchService::class),
			$this->createMock(GatewayRuntimeAvailabilityService::class),
			$this->createStub(AuditLogger::class),
			$accountManager,
		);

		$expected = ['settings-' . $gatewayName => $settings, ...$expected];
		$provider->getPersonalSettings($user);
		$this->assertSame($expected, $provided);

		$provided = [];
		$provider->getLoginSetup($user);
		$this->assertSame($expected, $provided);
	}
}
