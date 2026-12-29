<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\PhoneNumberMask;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayDispatchService;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\StateStorage;
use OCA\TwoFactorGateway\Settings\PersonalSettings;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Services\IInitialState;
use OCP\Authentication\TwoFactorAuth\IActivatableAtLogin;
use OCP\Authentication\TwoFactorAuth\IDeactivatableByAdmin;
use OCP\Authentication\TwoFactorAuth\ILoginSetupProvider;
use OCP\Authentication\TwoFactorAuth\IPersonalProviderSettings;
use OCP\Authentication\TwoFactorAuth\IProvider;
use OCP\Authentication\TwoFactorAuth\IProvidesIcons;
use OCP\Authentication\TwoFactorAuth\IProvidesPersonalSettings;
use OCP\Defaults;
use OCP\IL10N;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Template\ITemplate;
use OCP\Template\ITemplateManager;

abstract class AProvider implements IProvider, IProvidesIcons, IDeactivatableByAdmin, IProvidesPersonalSettings, IActivatableAtLogin {

	protected string $gatewayName = '';
	protected IGateway $gateway;

	private function getSessionKey(): string {
		return 'twofactor_gateway_' . $this->getGatewayName() . '_secret';
	}

	public function __construct(
		protected GatewayFactory $gatewayFactory,
		protected StateStorage $stateStorage,
		protected ISession $session,
		protected ISecureRandom $secureRandom,
		protected IL10N $l10n,
		protected ITemplateManager $templateManager,
		protected IInitialState $initialState,
		private GatewayDispatchService $gatewayDispatchService,
		private GatewayRuntimeAvailabilityService $gatewayRuntimeAvailabilityService,
		private AuditLogger $auditLogger,
		private IAccountManager $accountManager,
	) {
		$this->gateway = $this->gatewayFactory->get($this->getGatewayName());
	}

	private function getGatewayName(): string {
		if ($this->gatewayName) {
			return $this->gatewayName;
		}
		$this->gatewayName = self::gatewayNameFromClass(static::class);
		return $this->gatewayName;
	}

	/** Gateway name of a provider class, e.g. `OCA\TwoFactorGateway\Provider\Channel\Signal\Provider` -> `signal`. */
	public static function gatewayNameFromClass(string $fqcn): string {
		$parts = explode('\\', $fqcn);
		[$name] = array_slice($parts, -2, 1);
		return strtolower($name);
	}

	#[\Override]
	public function getId(): string {
		return 'gateway_' . $this->getGatewayName();
	}

	private function getSecret(): string {
		if ($this->session->exists($this->getSessionKey())) {
			return $this->session->get($this->getSessionKey());
		}

		$secret = $this->secureRandom->generate(6, ISecureRandom::CHAR_DIGITS);
		$this->session->set($this->getSessionKey(), $secret);

		return $secret;
	}

	/** Channel-specific text appended to the authentication code message. */
	protected function getMessageSuffix(string $secret): string {
		return '';
	}

	#[\Override]
	public function getTemplate(IUser $user): ITemplate {
		$secret = $this->getSecret();

		try {
			$identifier = $this->stateStorage->get($user, $this->getGatewayName())->getIdentifier() ?? '';

			$name = Server::get(Defaults::class)->getName();

			if ($this->gateway->getSettings()->allowMarkdown) {
				// Unbalanced markdown in the instance name makes Telegram reject the message
				$name = addcslashes($name, '_*`[');
				$message = $this->l10n->t('`%1$s` is your Nextcloud authentication code for %2$s', [$secret, $name]);
			} else {
				$message = $this->l10n->t('%1$s is your Nextcloud authentication code for %2$s', [$secret, $name]);
			}
			$message .= $this->getMessageSuffix($secret);

			$this->gatewayDispatchService->sendForUser(
				$user,
				$this->getGatewayName(),
				$identifier,
				$message,
				['code' => $secret],
			);
		} catch (MessageTransmissionException) {
			return $this->templateManager->getTemplate('twofactor_gateway', 'error');
		}

		$tmpl = $this->templateManager->getTemplate('twofactor_gateway', 'challenge');
		$tmpl->assign('phone', PhoneNumberMask::maskNumber($identifier));
		return $tmpl;
	}

	#[\Override]
	public function verifyChallenge(IUser $user, string $challenge): bool {
		$valid = $this->session->exists($this->getSessionKey())
			&& $this->session->get($this->getSessionKey()) === $challenge;

		if ($valid) {
			$this->session->remove($this->getSessionKey());
		}

		return $valid;
	}

	#[\Override]
	public function isTwoFactorAuthEnabledForUser(IUser $user): bool {
		return $this->stateStorage->get($user, $this->getGatewayName())->getState() === StateStorage::STATE_ENABLED;
	}

	/** Whether users of this channel are always identified by a phone number. */
	protected function isPhoneNumberChannel(): bool {
		return false;
	}

	private function provideSetupState(IUser $user): void {
		$providerId = $this->gateway->getProviderId();
		$this->initialState->provideInitialState('settings-' . $providerId, $this->gateway->getSettings());
		if ($this->isPhoneNumberChannel()) {
			$this->initialState->provideInitialState('phone-' . $providerId, $this->getProfilePhoneNumber($user));
		}
	}

	private function getProfilePhoneNumber(IUser $user): string {
		try {
			return $this->accountManager->getAccount($user)->getProperty(IAccountManager::PROPERTY_PHONE)->getValue();
		} catch (PropertyDoesNotExistException) {
			return '';
		}
	}

	#[\Override]
	public function getPersonalSettings(IUser $user): IPersonalProviderSettings {
		$this->provideSetupState($user);
		return new PersonalSettings(
			$this->getGatewayName(),
			$this->gatewayRuntimeAvailabilityService->isAvailableForUser($user, $this->getGatewayName()),
		);
	}

	#[\Override]
	public function getLoginSetup(IUser $user): ILoginSetupProvider {
		$this->provideSetupState($user);
		return new AtLoginProvider(
			$this->getGatewayName(),
			$this->gatewayRuntimeAvailabilityService->isAvailableForUser($user, $this->getGatewayName()),
		);
	}

	#[\Override]
	public function getLightIcon(): String {
		return Server::get(IURLGenerator::class)->imagePath(Application::APP_ID, 'app.svg');
	}

	#[\Override]
	public function getDarkIcon(): String {
		return Server::get(IURLGenerator::class)->imagePath(Application::APP_ID, 'app-dark.svg');
	}

	#[\Override]
	public function disableFor(IUser $user) {
		$state = $this->stateStorage->get($user, $this->getGatewayName());
		// A user who is changing their identifier is in the verifying state while the gateway is still enabled
		if ($state->getState() !== StateStorage::STATE_DISABLED) {
			$this->stateStorage->persist($state->disabled($user, $this->getGatewayName()));
			$this->auditLogger->log(Operation::ProviderDisabled, 'Two-factor gateway "%s" disabled for user "%s"', [
				'gateway' => $this->getGatewayName(),
				'userId' => $user->getUID(),
			]);
		}
	}
}
