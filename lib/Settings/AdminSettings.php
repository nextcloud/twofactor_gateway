<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Settings;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Service\GatewayAdminInitialStateService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\IDelegatedSettings;

class AdminSettings implements IDelegatedSettings {
	public function __construct(
		private IInitialState $initialState,
		private GatewayAdminInitialStateService $gatewayAdminInitialStateService,
	) {
	}

	/**
	 * Restrict delegated AppConfig access to per-instance fields.
	 *
	 * The admin UI manages gateway instances through dedicated OCS endpoints.
	 * Instance registries (`instances:<gateway>`) are not delegated: writing them
	 * directly would add or remove instances without the purge of users' data
	 * that deleting the last instance through the OCS endpoint performs.
	 *
	 * Legacy single-instance keys such as `telegram_provider_name` or operational keys
	 * such as `gowhatsapp_webhook_secret` remain server-side only and must not be
	 * exposed through delegated settings authorization.
	 *
	 * @return list<string>
	 */
	private function getAuthorizedConfigPatterns(): array {
		return [
			'/^[a-z0-9_]+:[a-f0-9]{16}:[a-z0-9_]+$/',
		];
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin-settings', $this->gatewayAdminInitialStateService->build());
		return new TemplateResponse(Application::APP_ID, 'admin_settings');
	}

	#[\Override]
	public function getSection(): string {
		return 'security';
	}

	#[\Override]
	public function getPriority(): int {
		return 70;
	}

	#[\Override]
	public function getName(): ?string {
		return 'Two-Factor Gateway';
	}

	#[\Override]
	public function getAuthorizedAppConfig(): array {
		return [
			Application::APP_ID => $this->getAuthorizedConfigPatterns(),
		];
	}
}
