<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Controller;

use OCA\TwoFactorGateway\Service\GatewayRuntimeAvailabilityService;
use OCA\TwoFactorGateway\Service\SetupService;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Authentication\TwoFactorAuth\ALoginSetupController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Gateway setup during login when two-factor authentication is enforced.
 *
 * The server only lets a session with a pending second factor reach this
 * controller while the user has no two-factor provider enabled yet.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class LoginSetupController extends ALoginSetupController {
	use TGatewayVerification;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private SetupService $setup,
		private GatewayRuntimeAvailabilityService $gatewayRuntimeAvailabilityService,
	) {
		parent::__construct('twofactor_gateway', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/login-setup/{gateway}/verification')]
	public function getVerificationState(string $gateway): JSONResponse {
		return $this->readVerificationState($gateway);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/login-setup/{gateway}/verification/start')]
	public function startVerification(string $gateway, string $identifier): JSONResponse {
		return $this->sendVerificationCode($gateway, $identifier);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/login-setup/{gateway}/verification/finish')]
	public function finishVerification(string $gateway, string $verificationCode): JSONResponse {
		return $this->confirmVerificationCode($gateway, $verificationCode);
	}
}
