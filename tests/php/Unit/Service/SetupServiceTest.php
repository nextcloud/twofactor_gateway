<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OC\Lock\DBLockingProvider;
use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Exception\InvalidProviderException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayDispatchService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayRegistryFreshness;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\SetupService;
use OCA\TwoFactorGateway\Service\StateStorage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\Lock\ILockingProvider;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SetupServiceTest extends TestCase {
	private StateStorage&MockObject $stateStorage;
	private GatewayFactory&MockObject $gatewayFactory;
	private ISecureRandom&MockObject $random;
	private ProviderFactory&MockObject $providerFactory;
	private IRegistry&MockObject $registry;
	private SetupService $setupService;
	private GatewayDispatchService&MockObject $gatewayDispatchService;
	private IL10N $l10n;
	private GatewayInstanceRegistry&MockObject $instanceRegistry;
	private bool $configured = true;
	private GatewayRuntimeAvailabilityService&MockObject $availability;
	private bool $available = true;
	private AuditLogger&MockObject $auditLogger;

	protected function setUp(): void {
		parent::setUp();

		$this->stateStorage = $this->createMock(StateStorage::class);
		$this->gatewayFactory = $this->createMock(GatewayFactory::class);
		$this->providerFactory = $this->createMock(ProviderFactory::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->registry = $this->createMock(IRegistry::class);
		$this->gatewayDispatchService = $this->createMock(GatewayDispatchService::class);
		$this->l10n = \OCP\Server::get(IL10NFactory::class)->get(Application::APP_ID);
		$this->instanceRegistry = $this->createMock(GatewayInstanceRegistry::class);
		$this->instanceRegistry->method('isConfigured')->willReturnCallback(fn (): bool => $this->configured);

		$this->availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$this->availability->method('isAvailableForUser')->willReturnCallback(fn (): bool => $this->available);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->setupService = $this->makeSetupService($this->makeLock($this->createMock(ILockingProvider::class)));
	}

	private function makeLock(ILockingProvider $provider): GatewayLock {
		return new GatewayLock($provider, $this->createStub(GatewayRegistryFreshness::class), $this->createConfiguredStub(IConfig::class, ['getSystemValueBool' => true]), 0);
	}

	private function makeSetupService(GatewayLock $lock): SetupService {
		return new SetupService(
			$this->stateStorage,
			$this->gatewayFactory,
			$this->providerFactory,
			$this->random,
			$this->registry,
			$this->l10n,
			$this->gatewayDispatchService,
			$this->createMock(LoggerInterface::class),
			$this->instanceRegistry,
			$lock,
			$this->availability,
			$this->auditLogger,
		);
	}

	public function testStartSetupTransmissionError() {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$identifier = '1234';
		$user = $this->createMock(IUser::class);
		$gateway = $this->createMock(IGateway::class);
		$this->gatewayFactory->expects($this->once())
			->method('get')
			->with('sms')
			->willReturn($gateway);
		$gateway->expects($this->never())->method('send');
		$this->gatewayDispatchService->expects($this->once())->method('sendForUser')
			->with($user, 'sms', $identifier, $this->anything(), $this->anything())
			->willThrowException(new MessageTransmissionException('Gateway unavailable'));
		$this->expectException(VerificationException::class);

		$this->setupService->startSetup($user, 'sms', $identifier);
	}

	public function testStartSetup() {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$identifier = '0123456789';
		$gatewayName = 'signal';
		$gateway = $this->createMock(IGateway::class);
		$this->gatewayFactory->expects($this->once())
			->method('get')
			->with($gatewayName)
			->willReturn($gateway);
		$user = $this->createMock(IUser::class);
		$gateway->expects($this->never())->method('send');
		$this->gatewayDispatchService->expects($this->once())->method('sendForUser')
			->with($this->anything(), $gatewayName, $identifier, $this->anything(), ['code' => '963852']);
		$this->random->expects($this->once())
			->method('generate')
			->willReturn('963852');
		$state = State::verifying($user, $gatewayName, $identifier, '963852');
		$this->stateStorage->expects($this->once())
			->method('persist')
			->with($this->equalTo($state))
			->willReturnArgument(0);

		$actualState = $this->setupService->startSetup($user, $gatewayName, $identifier);

		$this->assertEquals($state, $actualState);
	}

	public static function dataIdentifierChange(): array {
		return [
			'enabled, new identifier' => [true, '0123456000', true],
			'enabled, same identifier' => [true, '0123456789', false],
			'not enabled yet' => [false, '0123456000', false],
		];
	}

	#[DataProvider('dataIdentifierChange')]
	public function testStartSetupLogsIdentifierChangeOfEnabledGateway(bool $enabled, string $previous, bool $logged): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$provider = $this->createMock(AProvider::class);
		$provider->method('getId')->willReturn('gateway_signal');
		$this->providerFactory->method('get')->willReturn($provider);
		$this->gatewayFactory->method('get')->willReturn($this->createMock(IGateway::class));
		$this->random->method('generate')->willReturn('963852');
		$this->registry->method('getProviderStates')->with($user)->willReturn(['gateway_signal' => $enabled]);
		// An unfinished change: the state is no longer enabled, the gateway still is
		$this->stateStorage->method('get')->willReturn(State::verifying($user, 'signal', $previous, '111111'));
		$this->stateStorage->expects($this->once())->method('persist')->willReturnArgument(0);
		$this->auditLogger->expects($logged ? $this->once() : $this->never())
			->method('log')
			->with(Operation::ProviderIdentifierChanged, 'Identifier of two-factor gateway "%s" changed by user "%s" to "%s"', [
				'gateway' => 'signal',
				'userId' => 'user123',
				'identifier' => '*******789',
			]);

		$this->setupService->startSetup($user, 'signal', '0123456789');
	}

	public function testFinishSetupNoVerificationNumberSet() {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$user = $this->createMock(IUser::class);
		$state = State::disabled($user, 'telegram');
		$this->stateStorage->expects($this->once())
			->method('get')
			->willReturn($state);
		$this->stateStorage->expects($this->never())
			->method('persist');
		$this->registry->expects($this->never())
			->method('enableProviderFor');
		$this->expectException(VerificationException::class);
		$this->expectExceptionMessage($this->l10n->t('no verification code set'));

		$this->setupService->finishSetup($user, 'telegram', '123456');
	}

	public function testFinishSetupWithWrongVerificationNumber() {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$state = State::verifying($user, 'telegram', '0123456789', '654321');
		$this->stateStorage->expects($this->once())
			->method('get')
			->willReturn($state);
		$this->stateStorage->expects($this->never())
			->method('persist');
		$this->registry->expects($this->never())
			->method('enableProviderFor');
		$this->expectException(VerificationException::class);
		$this->auditLogger->expects($this->never())->method('log');
		$this->expectExceptionMessage($this->l10n->t('verification token mismatch'));

		$this->setupService->finishSetup($user, 'telegram', '123456');
	}

	public function testFinishSetup() {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$state = State::verifying($user, 'signal', '0123456789', '123456');
		$this->stateStorage->expects($this->once())
			->method('get')
			->willReturn($state);
		$provider = $this->createMock(AProvider::class);
		$this->providerFactory->expects($this->once())
			->method('get')
			->with('signal')
			->willReturn($provider);
		$this->registry->expects($this->once())
			->method('enableProviderFor')
			->with(
				$provider,
				$user
			);
		$verfied = $state->verify();
		$this->stateStorage->expects($this->once())
			->method('persist')
			->with($this->equalTo($verfied))
			->willReturnArgument(0);

		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::ProviderEnabled, 'Two-factor gateway "%s" enabled by user "%s" with identifier "%s"', [
				'gateway' => 'signal',
				'userId' => 'user123',
				'identifier' => '*******789',
			]);

		$actualState = $this->setupService->finishSetup($user, 'signal', '123456');

		$this->assertEquals($verfied, $actualState);
	}

	public function testDisable(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$provider = $this->createMock(AProvider::class);
		$this->providerFactory->method('get')->with('signal')->willReturn($provider);
		$this->registry->expects($this->once())->method('disableProviderFor')->with($provider, $user);
		$this->stateStorage->expects($this->once())->method('persist')->willReturnArgument(0);
		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::ProviderDisabled, 'Two-factor gateway "%s" disabled for user "%s"', [
				'gateway' => 'signal',
				'userId' => 'user123',
			]);

		$state = $this->setupService->disable($user, 'signal');

		$this->assertEquals(State::disabled($user, 'signal'), $state);
	}

	public function testDisableIsNotLoggedWhenTheStateCannotBeStored(): void {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$this->stateStorage->method('persist')->willThrowException(new \RuntimeException('db down'));
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(VerificationException::class);
		$this->setupService->disable($this->createMock(IUser::class), 'signal');
	}

	public function testFinishSetupWithUnknownGatewayIsAVerificationError(): void {
		$user = $this->createMock(IUser::class);
		$this->stateStorage->expects($this->never())->method('get');
		$this->stateStorage->expects($this->never())->method('persist');
		$this->providerFactory->method('get')->willThrowException(new \InvalidArgumentException('Invalid type <nope>'));
		$this->registry->expects($this->never())->method('enableProviderFor');

		$this->expectException(VerificationException::class);
		$this->setupService->finishSetup($user, 'nope', '123456');
	}

	public static function providerLookupFailures(): array {
		return [
			'unknown name' => [new \InvalidArgumentException('Invalid type <nope>')],
			'gateway catalog while building the provider' => [new InvalidProviderException('Provider <nope> does not exist')],
		];
	}

	#[DataProvider('providerLookupFailures')]
	public function testDisableUnknownGatewayIsAVerificationError(\Exception $failure): void {
		$this->providerFactory->method('get')->willThrowException($failure);
		$this->registry->expects($this->never())->method('disableProviderFor');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$this->setupService->disable($this->createMock(IUser::class), 'nope');
	}

	/** Unknown names and catalog driver ids (no provider of their own) are refused before a code is sent. */
	public function testStartSetupWithoutProviderSendsNoCode(): void {
		$this->providerFactory->method('get')->willThrowException(new \InvalidArgumentException('Invalid type <gowhatsapp>'));
		$this->gatewayFactory->expects($this->never())->method('get');
		$this->gatewayDispatchService->expects($this->never())->method('sendForUser');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$this->setupService->startSetup($this->createMock(IUser::class), 'gowhatsapp', '0123456789');
	}

	public function testStartSetupRejectsGatewayThatIsNotConfigured(): void {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$this->configured = false;
		$this->gatewayDispatchService->expects($this->never())->method('sendForUser');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$this->expectExceptionMessage('This gateway is not configured');
		$this->setupService->startSetup($this->createMock(IUser::class), 'xmpp', '0123456789');
	}

	public function testFinishSetupRejectsGatewayThatIsNotConfigured(): void {
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$user = $this->createMock(IUser::class);
		$this->stateStorage->method('get')->willReturn(State::verifying($user, 'xmpp', '0123456789', '123456'));
		$this->configured = false;
		$this->registry->expects($this->never())->method('enableProviderFor');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$this->expectExceptionMessage('This gateway is not configured');
		$this->setupService->finishSetup($user, 'xmpp', '123456');
	}
	public function testFinishSetupSerializesAgainstGatewayRemoval(): void {
		$db = Server::get(IDBConnection::class);
		$time = Server::get(ITimeFactory::class);
		$setupOwner = new DBLockingProvider($db, $time);
		$removalOwner = new DBLockingProvider($db, $time);
		$setup = $this->makeSetupService($this->makeLock($setupOwner));
		$removal = $this->makeLock($removalOwner);
		$user = $this->createMock(IUser::class);
		$state = State::verifying($user, 'whatsapp', '0123456789', '123456');
		$removed = false;
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$this->stateStorage->method('get')->willReturnCallback(function () use ($removal, $state, &$removed): State {
			try {
				$removal->run('whatsappbusiness', static function () use (&$removed): void {
					$removed = true;
				});
			} catch (GatewayBusyException) {
				// A concurrent administrative mutation cannot interleave with confirmation.
			}
			return $state;
		});
		$this->registry->expects($this->once())->method('enableProviderFor')->willReturnCallback(function () use (&$removed): void {
			$this->assertFalse($removed, 'Gateway was removed before the factor was enabled');
		});
		$this->stateStorage->expects($this->once())->method('persist')->willReturnArgument(0);

		try {
			$this->assertSame(StateStorage::STATE_ENABLED, $setup->finishSetup($user, 'whatsapp', '123456')->getState());
			$this->assertTrue($removal->run('whatsappbusiness', static fn (): bool => true));
		} finally {
			$setupOwner->releaseAll();
			$removalOwner->releaseAll();
		}
	}
	public function testFinishSetupRejectsAUserWhoseGatewayAccessWasRevoked(): void {
		$this->available = false;
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$user = $this->createMock(IUser::class);
		$this->stateStorage->method('get')->willReturn(State::verifying($user, 'signal', '0123456789', '123456'));
		$this->registry->expects($this->never())->method('enableProviderFor');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$this->setupService->finishSetup($user, 'signal', '123456');
	}

	public function testFinishSetupReturnsVerificationErrorWhenGatewayIsBusy(): void {
		$owner = $this->createMock(ILockingProvider::class);
		$owner->method('acquireLock')->willThrowException(new \OCP\Lock\LockedException('twofactor_gateway/gateway/signal'));
		$setup = $this->makeSetupService($this->makeLock($owner));
		$this->providerFactory->method('get')->willReturn($this->createMock(AProvider::class));
		$user = $this->createMock(IUser::class);
		$this->stateStorage->method('get')->willReturn(State::verifying($user, 'signal', '0123456789', '123456'));
		$this->registry->expects($this->never())->method('enableProviderFor');
		$this->stateStorage->expects($this->never())->method('persist');

		$this->expectException(VerificationException::class);
		$setup->finishSetup($user, 'signal', '123456');
	}
}
