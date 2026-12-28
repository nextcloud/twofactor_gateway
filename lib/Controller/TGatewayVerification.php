<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Controller;

use OCA\TwoFactorGateway\Exception\VerificationException;
use OCA\TwoFactorGateway\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Gateway setup shared by the personal settings and the setup during login.
 *
 * Access control stays in the controllers: these actions change the second
 * factor of the current user.
 *
 * @psalm-import-type TwoFactorGatewayState from ResponseDefinitions
 */
trait TGatewayVerification {
	/**
	 * @return JSONResponse<Http::STATUS_OK, TwoFactorGatewayState, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|JSONResponse<Http::STATUS_SERVICE_UNAVAILABLE, array{}, array{}>
	 */
	private function readVerificationState(string $gateway): JSONResponse {
		$user = $this->userSession->getUser();
		if (is_null($user)) {
			return new JSONResponse(['message' => 'User not found'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$this->setup->assertGatewayExists($gateway);
		} catch (VerificationException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->gatewayRuntimeAvailabilityService->isAvailableForUser($user, $gateway)) {
			return new JSONResponse([], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		return new JSONResponse($this->setup->getState($user, $gateway)->jsonSerialize());
	}

	/**
	 * @return JSONResponse<Http::STATUS_OK, array{phoneNumber: ?string}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private function sendVerificationCode(string $gateway, string $identifier): JSONResponse {
		$user = $this->userSession->getUser();
		if (is_null($user)) {
			return new JSONResponse(['message' => 'User not found'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$state = $this->setup->startSetup($user, $gateway, $identifier);
		} catch (VerificationException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse([
			'phoneNumber' => $state->getIdentifier(),
		]);
	}

	/**
	 * @return JSONResponse<Http::STATUS_OK, array{}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private function confirmVerificationCode(string $gateway, string $verificationCode): JSONResponse {
		$user = $this->userSession->getUser();
		if (is_null($user)) {
			return new JSONResponse(['message' => 'User not found'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$this->setup->finishSetup($user, $gateway, $verificationCode);
		} catch (VerificationException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse([]);
	}
}
