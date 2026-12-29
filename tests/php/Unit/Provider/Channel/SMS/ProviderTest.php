<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\SMS;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider;
use OCA\TwoFactorGateway\Provider\Gateway\Factory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayDispatchService;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\StateStorage;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\ISession;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use OCP\Template\ITemplateManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProviderTest extends TestCase {
	private Factory&MockObject $gatewayFactory;
	private StateStorage&MockObject $stateStorage;
	private ISession&MockObject $session;
	private ISecureRandom&MockObject $random;
	private IL10n&MockObject $l10n;
	private IInitialState&MockObject $initialState;
	private ITemplateManager&MockObject $templateManager;
	private Provider $provider;
	private AuditLogger&MockObject $auditLogger;

	protected function setUp(): void {
		parent::setUp();

		$this->gatewayFactory = $this->createMock(Factory::class);
		$this->gatewayFactory->method('get')->willReturn($this->createMock(IGateway::class));
		$this->stateStorage = $this->createMock(StateStorage::class);
		$this->session = $this->createMock(ISession::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->templateManager = $this->createMock(ITemplateManager::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);

		$this->provider = new Provider(
			$this->gatewayFactory,
			$this->stateStorage,
			$this->session,
			$this->random,
			$this->l10n,
			$this->templateManager,
			$this->initialState,
			$this->createMock(GatewayDispatchService::class),
			$this->createMock(GatewayRuntimeAvailabilityService::class),
			$this->auditLogger,
			$this->createStub(IAccountManager::class),
		);
	}

	public function testIsTwoFactorAuthDisabledForUser() {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$state = new State($user, StateStorage::STATE_DISABLED, 'signal');
		$this->stateStorage->expects($this->once())
			->method('get')
			->with($user)
			->willReturn($state);

		$enabled = $this->provider->isTwoFactorAuthEnabledForUser($user);

		$this->assertFalse($enabled);
	}

	public function testIsTwoFactorAuthEnabledForUser() {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$state = new State($user, StateStorage::STATE_ENABLED, 'signal');
		$this->stateStorage->expects($this->once())
			->method('get')
			->with($user)
			->willReturn($state);

		$enabled = $this->provider->isTwoFactorAuthEnabledForUser($user);

		$this->assertTrue($enabled);
	}

	/** The gateway stays enabled for a user who has not finished changing their identifier. */
	#[TestWith([StateStorage::STATE_ENABLED])]
	#[TestWith([StateStorage::STATE_VERIFYING])]
	public function testDisableForLogsUnlessDisabled(int $state): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->stateStorage->method('get')->willReturn(new State($user, $state, 'sms'));
		$this->stateStorage->expects($this->once())->method('persist');
		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::ProviderDisabled, 'Two-factor gateway "%s" disabled for user "%s"', [
				'gateway' => 'sms',
				'userId' => 'user123',
			]);

		$this->provider->disableFor($user);
	}

	public function testDisableForIsNotLoggedWhenNotEnabled(): void {
		$user = $this->createMock(IUser::class);
		$this->stateStorage->method('get')->willReturn(new State($user, StateStorage::STATE_DISABLED, 'sms'));
		$this->stateStorage->expects($this->never())->method('persist');
		$this->auditLogger->expects($this->never())->method('log');

		$this->provider->disableFor($user);
	}
}
