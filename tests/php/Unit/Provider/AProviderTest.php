<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider;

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
			'sms uses the instance name and host' => [
				SMSProvider::class, 'sms', false, 'Example Cloud', 'cloud.example.com',
				'012345 is your Nextcloud authentication code for Example Cloud', 'cloud.example.com', false,
			],
			'sms preserves literal markdown characters in plain text and strips the port' => [
				SMSProvider::class, 'sms', false, 'Cloud_*[`', 'cloud.example.com:8443',
				'012345 is your Nextcloud authentication code for Cloud_*[`', 'cloud.example.com', false,
			],
			'signal uses a different instance name and host' => [
				SignalProvider::class, 'signal', false, 'Nuvem São Paulo', 'other.example.com',
				'012345 is your Nextcloud authentication code for Nuvem São Paulo', 'other.example.com', false,
			],
			'telegram uses markdown for the code and escapes the instance name' => [
				TelegramProvider::class, 'telegram', true, 'Cloud_*[`', 'cloud.example.com:443',
				'`012345` is your Nextcloud authentication code for Cloud\_\*\[\`', 'cloud.example.com', false,
			],
			'whatsapp preserves the existing session code and extra authentication code' => [
				WhatsAppProvider::class, 'whatsapp', true, 'Example Cloud', 'cloud.example.com',
				'`012345` is your Nextcloud authentication code for Example Cloud', 'cloud.example.com', true,
			],
			'xmpp receives the origin-bound line too' => [
				XMPPProvider::class, 'xmpp', false, 'Example Cloud', 'cloud.example.com',
				'012345 is your Nextcloud authentication code for Example Cloud', 'cloud.example.com', false,
			],
		];
	}

	#[DataProvider('challengeMessages')]
	public function testLoginChallengeContainsInstanceNameAndOriginBoundCode(string $providerClass, string $gatewayName, bool $allowMarkdown, string $name, string $requestHost, string $expectedText, string $expectedHost, bool $reuseCode): void {
		$originalDefaults = Server::get(Defaults::class);
		$originalRequest = Server::get(IRequest::class);
		$defaults = $this->createMock(Defaults::class);
		$defaults->expects($this->once())->method('getName')->willReturn($name);
		$request = $this->createMock(IRequest::class);
		$request->expects($this->once())->method('getServerHost')->willReturn($requestHost);
		\OC::$server->registerService(Defaults::class, static fn () => $defaults);
		\OC::$server->registerService(IRequest::class, static fn () => $request);

		try {
			$user = $this->createMock(IUser::class);
			$identifier = '+15550101000';
			$secret = '012345';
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
			$l10n->method('t')->willReturnCallback(static fn (string $message, array $parameters): string => vsprintf($message, $parameters));
			$template = $this->createMock(ITemplate::class);
			$templateManager = $this->createMock(ITemplateManager::class);
			$templateManager->expects($this->once())->method('getTemplate')->with('twofactor_gateway', 'challenge')->willReturn($template);
			$dispatch = $this->createMock(GatewayDispatchService::class);
			$dispatch->expects($this->once())->method('sendForUser')
				->with($user, $gatewayName, $identifier, $expectedText . "\n\n@" . $expectedHost . ' #' . $secret, ['code' => $secret])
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
			);

			$this->assertSame($template, $provider->getTemplate($user));
		} finally {
			\OC::$server->registerService(Defaults::class, static fn () => $originalDefaults);
			\OC::$server->registerService(IRequest::class, static fn () => $originalRequest);
		}
	}
}
