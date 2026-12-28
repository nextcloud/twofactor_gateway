<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Controller;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\Controller\SettingsController;
use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\Provider\Factory as ProviderFactory;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayDispatchService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\SetupService;
use OCA\TwoFactorGateway\Service\StateStorage;
use OCP\AppFramework\Http;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsControllerTest extends TestCase {
	private function makeController(SetupService $setup, ?GatewayRuntimeAvailabilityService $availability = null): SettingsController {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		return new SettingsController(
			$this->createMock(IRequest::class),
			$userSession,
			$setup,
			$this->createMock(GatewayFactory::class),
			$availability ?? $this->createMock(GatewayRuntimeAvailabilityService::class),
		);
	}

	private function makeSetupWithRealProviderFactory(StateStorage $storage): SetupService {
		$dispatch = $this->createMock(GatewayDispatchService::class);
		$dispatch->expects($this->never())->method('sendForUser');
		$registry = $this->createMock(IRegistry::class);
		$registry->expects($this->never())->method('enableProviderFor');
		$registry->expects($this->never())->method('disableProviderFor');
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new SetupService(
			$storage,
			new GatewayFactory(),
			new ProviderFactory(),
			$this->createStub(ISecureRandom::class),
			$registry,
			$l10n,
			$dispatch,
			$this->createStub(LoggerInterface::class),
			$this->createStub(GatewayInstanceRegistry::class),
			$this->createStub(GatewayLock::class),
			$this->createStub(GatewayRuntimeAvailabilityService::class),
			$this->createStub(AuditLogger::class),
		);
	}

	public static function invalidGatewayRequests(): array {
		return [
			'unknown gateway: state' => ['nope', 'getVerificationState', []],
			'unknown gateway: start' => ['nope', 'startVerification', ['0123456789']],
			'unknown gateway: finish' => ['nope', 'finishVerification', ['123456']],
			'unknown gateway: revoke' => ['nope', 'revokeVerification', []],
			'catalog driver: state' => ['gowhatsapp', 'getVerificationState', []],
			'catalog driver: start' => ['gowhatsapp', 'startVerification', ['0123456789']],
			'catalog driver: finish' => ['gowhatsapp', 'finishVerification', ['123456']],
			'catalog driver: revoke' => ['gowhatsapp', 'revokeVerification', []],
		];
	}

	#[DataProvider('invalidGatewayRequests')]
	public function testInvalidGatewayRequestsDoNotDispatchOrModifyState(string $gateway, string $method, array $arguments): void {
		$storage = $this->createMock(StateStorage::class);
		$storage->method('get')->willReturn(State::disabled($this->createStub(IUser::class), $gateway));
		$storage->expects($this->never())->method('persist');
		$availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$availability->expects($this->never())->method('isAvailableForUser');

		$response = $this->makeController($this->makeSetupWithRealProviderFactory($storage), $availability)->$method($gateway, ...$arguments);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Invalid gateway'], $response->getData());
	}

	public static function validGatewayAvailability(): array {
		return [
			'available' => [true, Http::STATUS_OK],
			'unavailable' => [false, Http::STATUS_SERVICE_UNAVAILABLE],
		];
	}

	#[DataProvider('validGatewayAvailability')]
	public function testKnownGatewayRespectsAvailability(bool $available, int $status): void {
		$state = State::disabled($this->createStub(IUser::class), 'signal');
		$storage = $this->createMock(StateStorage::class);
		$storage->expects($this->exactly($available ? 1 : 0))->method('get')->willReturn($state);
		$storage->expects($this->never())->method('persist');
		$availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$availability->expects($this->once())->method('isAvailableForUser')->with($this->anything(), 'signal')->willReturn($available);

		$response = $this->makeController($this->makeSetupWithRealProviderFactory($storage), $availability)->getVerificationState('signal');

		$this->assertSame($status, $response->getStatus());
		$this->assertSame($available ? $state->jsonSerialize() : [], $response->getData());
	}

	public function testRevokeVerificationReportsVerificationErrorsAs400(): void {
		$setup = $this->createMock(SetupService::class);
		$setup->method('disable')->willThrowException(new VerificationException('Invalid gateway'));

		$response = $this->makeController($setup)->revokeVerification('nope');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Invalid gateway'], $response->getData());
	}

	public function testRevokeVerificationReturnsTheNewState(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$setup = $this->createMock(SetupService::class);
		$state = State::disabled($user, 'signal');
		$setup->method('disable')->willReturn($state);

		$response = $this->makeController($setup)->revokeVerification('signal');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($state->jsonSerialize(), $response->getData());
	}

	public function testVerificationStateOfUnknownGatewayIs400(): void {
		$setup = $this->createMock(SetupService::class);
		$setup->method('assertGatewayExists')->willThrowException(new VerificationException('Invalid gateway'));

		$response = $this->makeController($setup)->getVerificationState('gowhatsapp');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Invalid gateway'], $response->getData());
	}

	public function testVerificationStateIs503WhileTheGatewayIsUnavailable(): void {
		$availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$availability->method('isAvailableForUser')->willReturn(false);

		$response = $this->makeController($this->createMock(SetupService::class), $availability)->getVerificationState('signal');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
	}

	public function testVerificationStateReturnsTheState(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$state = State::disabled($user, 'signal');
		$setup = $this->createMock(SetupService::class);
		$setup->method('getState')->willReturn($state);
		$availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$availability->method('isAvailableForUser')->willReturn(true);

		$response = $this->makeController($setup, $availability)->getVerificationState('signal');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($state->jsonSerialize(), $response->getData());
	}
}
