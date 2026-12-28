<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Migration;

use OCA\TwoFactorGateway\AppInfo\Application;
use OCA\TwoFactorGateway\Provider\Channel\Telegram\Factory as TelegramFactory;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Rewrites a Telegram driver's display name ("Telegram Bot") to its id
 * ("telegram_bot") where older versions stored the name: in the instances
 * created by `occ twofactorauth:gateway:configure` and in the legacy driver
 * selection. The admin settings and the session health check compare ids.
 */
class TelegramDriverIds implements IRepairStep {
	public function __construct(
		private IAppConfig $appConfig,
		private TelegramFactory $telegramFactory,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Store Telegram drivers by id';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$idsByName = [];
		foreach ($this->telegramFactory->getFqcnList() as $fqcn) {
			$settings = $this->telegramFactory->get($fqcn)->getSettings();
			if ($settings->id !== null) {
				$idsByName[$settings->name] = $settings->id;
			}
		}

		$keys = ['telegram_provider_name'];
		$registry = json_decode($this->appConfig->getValueString(Application::APP_ID, 'instances:telegram', '[]'), true);
		foreach (is_array($registry) ? $registry : [] as $meta) {
			$id = is_array($meta) ? trim((string)($meta['id'] ?? '')) : '';
			if ($id !== '') {
				$keys[] = 'telegram:' . $id . ':provider';
			}
		}

		$rewritten = 0;
		foreach ($keys as $key) {
			$value = $this->appConfig->getValueString(Application::APP_ID, $key);
			if (isset($idsByName[$value])) {
				$this->appConfig->setValueString(Application::APP_ID, $key, $idsByName[$value]);
				$rewritten++;
			}
		}
		if ($rewritten > 0) {
			$output->info("Stored $rewritten Telegram driver selection(s) by id");
		}
	}
}
