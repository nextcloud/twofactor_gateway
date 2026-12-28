<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Controller;

use OCA\TwoFactorGateway\Controller\LoginSetupController;
use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\Provider\State;
use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LoginSetupControllerTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private SetupService&MockObject $setup;
	private GatewayRuntimeAvailabilityService&MockObject $availability;
	private LoginSetupController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->userSession = $this->createMock(IUserSession::class);
		$this->setup = $this->createMock(SetupService::class);
		$this->availability = $this->createMock(GatewayRuntimeAvailabilityService::class);
		$this->controller = new LoginSetupController(
			$this->createMock(IRequest::class),
			$this->userSession,
			$this->setup,
			$this->availability,
		);
	}

	public static function endpoints(): array {
		return [
			'state' => ['getVerificationState', ['signal'], 'assertGatewayExists'],
			'start' => ['startVerification', ['signal', '+100'], 'startSetup'],
			'finish' => ['finishVerification', ['signal', '123456'], 'finishSetup'],
		];
	}

	#[DataProvider('endpoints')]
	public function testRequiresAUser(string $method, array $arguments, string $serviceMethod): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->setup->expects($this->never())->method($serviceMethod);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->$method(...$arguments)->getStatus());
	}

	#[DataProvider('endpoints')]
	public function testReturnsTheSetupError(string $method, array $arguments, string $serviceMethod): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->setup->expects($this->once())->method($serviceMethod)
			->willThrowException(new VerificationException('Invalid gateway'));

		$response = $this->controller->$method(...$arguments);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Invalid gateway'], $response->getData());
	}

	public function testStateIsUnavailableWhenTheGatewayIsNotAvailable(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->availability->method('isAvailableForUser')->willReturn(false);
		$this->setup->expects($this->never())->method('getState');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $this->controller->getVerificationState('signal')->getStatus());
	}

	public function testSetupFlow(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->availability->method('isAvailableForUser')->willReturn(true);
		$state = State::verifying($user, 'signal', '+100', '123456');
		$this->setup->method('getState')->willReturn($state);
		$this->setup->expects($this->once())->method('startSetup')->with($user, 'signal', '+100')->willReturn($state);
		$this->setup->expects($this->once())->method('finishSetup')->with($user, 'signal', '123456')->willReturn($state->verify());

		$this->assertSame($state->jsonSerialize(), $this->controller->getVerificationState('signal')->getData());
		$this->assertSame(['phoneNumber' => '+100'], $this->controller->startVerification('signal', '+100')->getData());
		$this->assertSame(Http::STATUS_OK, $this->controller->finishVerification('signal', '123456')->getStatus());
	}
}
