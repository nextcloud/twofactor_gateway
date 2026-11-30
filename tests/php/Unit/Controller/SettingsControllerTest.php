<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Controller;

use OCA\TwoFactorGateway\Controller\SettingsController;
use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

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
