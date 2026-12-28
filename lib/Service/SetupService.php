<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use Exception;
use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Exception\IdentifierMissingException;
use OCA\TwoFactorGateway\Exception\InvalidProviderException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\PhoneNumberMask;
use OCA\TwoFactorGateway\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\State;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\IL10N;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

class SetupService {
	public function __construct(
		private StateStorage $stateStorage,
		private GatewayFactory $gatewayFactory,
		private ProviderFactory $providerFactory,
		private ISecureRandom $random,
		private IRegistry $providerRegistry,
		private IL10N $l10n,
		private GatewayDispatchService $gatewayDispatchService,
		private LoggerInterface $logger,
		private GatewayInstanceRegistry $instanceRegistry,
		private GatewayLock $gatewayLock,
		private GatewayRuntimeAvailabilityService $availability,
		private AuditLogger $auditLogger,
	) {
	}

	public function getState(IUser $user, string $gatewayName): State {
		return $this->stateStorage->get($user, $gatewayName);
	}

	/**
	 * @throws IdentifierMissingException
	 */
	public function getChallengePhoneNumber(IUser $user, string $gatewayName): string {
		$state = $this->stateStorage->get($user, $gatewayName);
		$identifier = $state->getIdentifier();
		if (is_null($identifier)) {
			throw new IdentifierMissingException("verified identifier for $gatewayName is missing");
		}

		return $identifier;
	}

	/**
	 * Send out confirmation message and save current identifier in user settings
	 *
	 * @throws VerificationException
	 */
	public function startSetup(IUser $user, string $gatewayName, string $identifier): State {
		// Also rejects catalog driver ids (e.g. gowhatsapp): the gateway factory
		// resolves them, but they have no provider, so finishing would fail after
		// the code was sent.
		$provider = $this->resolveProvider($gatewayName);
		$this->assertConfigured($gatewayName);
		$verificationNumber = $this->random->generate(6, ISecureRandom::CHAR_DIGITS);
		$gateway = $this->gatewayFactory->get($gatewayName);
		try {
			$message = match ($gateway->getSettings()->allow_markdown ?? false) {
				true => $this->l10n->t('`%s` is your verification code.', [$verificationNumber]),
				default => $this->l10n->t('%s is your verification code.', [$verificationNumber]),
			};
			$this->gatewayDispatchService->sendForUser(
				$user,
				$gatewayName,
				$identifier,
				$message,
				['code' => $verificationNumber],
			);
		} catch (MessageTransmissionException $ex) {
			throw new VerificationException($ex->getMessage(), $ex->getCode(), $ex);
		}

		$previousIdentifier = $this->stateStorage->get($user, $gatewayName)->getIdentifier();
		$state = $this->stateStorage->persist(
			State::verifying($user, $gatewayName, $identifier, $verificationNumber)
		);

		// Login codes go to the stored identifier, so for an enabled gateway the change applies before it is verified
		$isEnabled = $this->providerRegistry->getProviderStates($user)[$provider->getId()] ?? false;
		if ($isEnabled && $previousIdentifier !== $identifier) {
			$this->auditLogger->log(Operation::ProviderIdentifierChanged, 'Identifier of two-factor gateway "%s" changed by user "%s" to "%s"', [
				'gateway' => $gatewayName,
				'userId' => $user->getUID(),
				'identifier' => PhoneNumberMask::maskIdentifier($identifier),
			]);
		}
		return $state;
	}

	public function finishSetup(IUser $user, string $gatewayName, string $token): State {
		// Reject arbitrary gateway names before acquiring a lock.
		$provider = $this->resolveProvider($gatewayName);
		try {
			$state = $this->gatewayLock->run($gatewayName, function () use ($user, $gatewayName, $token, $provider): State {
				$this->assertConfigured($gatewayName);
				if (!$this->availability->isAvailableForUser($user, $gatewayName)) {
					throw new VerificationException($this->l10n->t('This gateway is not available for your account'));
				}
				$state = $this->stateStorage->get($user, $gatewayName);
				if (is_null($state->getVerificationCode())) {
					throw new VerificationException($this->l10n->t('no verification code set'));
				}

				if ($state->getVerificationCode() !== $token) {
					throw new VerificationException($this->l10n->t('verification token mismatch'));
				}

				$this->providerRegistry->enableProviderFor($provider, $user);

				try {
					return $this->stateStorage->persist(
						$state->verify()
					);
				} catch (Exception $e) {
					throw new VerificationException($e->getMessage());
				}
			});
		} catch (GatewayBusyException $e) {
			throw new VerificationException($this->l10n->t('The gateway configuration is temporarily unavailable. Please try again.'), 0, $e);
		}

		$this->auditLogger->log(Operation::ProviderEnabled, 'Two-factor gateway "%s" enabled by user "%s" with identifier "%s"', [
			'gateway' => $gatewayName,
			'userId' => $user->getUID(),
			'identifier' => PhoneNumberMask::maskIdentifier((string)$state->getIdentifier()),
		]);
		return $state;
	}

	/**
	 * Unconfigured gateways are not registered as providers, so enabling one
	 * would leave the user with a second factor that cannot be loaded at login.
	 *
	 * @throws VerificationException
	 */
	private function assertConfigured(string $gatewayName): void {
		if (!$this->instanceRegistry->isConfigured($gatewayName)) {
			throw new VerificationException($this->l10n->t('This gateway is not configured'));
		}
	}

	/**
	 * Check that the name belongs to a gateway with a two-factor provider.
	 *
	 * @throws VerificationException
	 */
	public function assertGatewayExists(string $gatewayName): void {
		$this->resolveProvider($gatewayName);
	}

	/**
	 * @throws VerificationException
	 */
	private function resolveProvider(string $gatewayName): AProvider {
		try {
			/** @var AProvider */
			return $this->providerFactory->get($gatewayName);
		} catch (\InvalidArgumentException|InvalidProviderException $e) {
			// Warning, not debug: the same exceptions come from a provider that fails to build.
			$this->logger->warning('No two-factor provider for gateway {gateway}', ['gateway' => $gatewayName, 'exception' => $e]);
			throw new VerificationException($this->l10n->t('Invalid gateway'));
		}
	}

	public function disable(IUser $user, string $gatewayName): State {
		$provider = $this->resolveProvider($gatewayName);
		$this->providerRegistry->enableProviderFor($provider, $user);
		$this->providerRegistry->disableProviderFor($provider, $user);

		try {
			$state = $this->stateStorage->persist(
				State::disabled($user, $gatewayName)
			);
		} catch (Exception $e) {
			throw new VerificationException($e->getMessage());
		}

		$this->auditLogger->log(Operation::ProviderDisabled, 'Two-factor gateway "%s" disabled for user "%s"', [
			'gateway' => $gatewayName,
			'userId' => $user->getUID(),
		]);
		return $state;
	}
}
