<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Provider\Gateway\IConfigurationChangeAwareGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCP\AppFramework\QueryException;
use OCP\DB\Exception as DBException;
use OCP\Exceptions\AppConfigException;
use Psr\Log\LoggerInterface;

class GatewayConfigurationSyncService {
	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	public function syncAfterConfigurationChange(IGateway $gateway): void {
		if (!($gateway instanceof IConfigurationChangeAwareGateway)) {
			return;
		}

		try {
			$gateway->syncAfterConfigurationChange();
		} catch (ConfigurationException|DBException|AppConfigException|QueryException $e) {
			$this->logger->warning('Gateway {gateway} configuration was saved but synchronization failed', [
				'gateway' => $gateway->getProviderId(),
				'exception' => $e,
			]);
		}
	}
}
