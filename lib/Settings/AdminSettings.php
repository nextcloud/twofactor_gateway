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
		// All writes must pass through the dedicated OCS endpoints, including
		// permission checks and locking. No generic delegated AppConfig access.
		return [Application::APP_ID => []];
	}
}
