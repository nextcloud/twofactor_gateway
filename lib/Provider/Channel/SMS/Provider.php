<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS;

use OCA\TwoFactorGateway\Provider\AProvider;
use OCP\IRequest;
use OCP\Server;

class Provider extends AProvider {

	#[\Override]
	public function getDisplayName(): string {
		return $this->l10n->t('Message gateway verification');
	}

	#[\Override]
	public function getDescription(): string {
		return $this->l10n->t('Authenticate via SMS');
	}

	#[\Override]
	protected function isPhoneNumberChannel(): bool {
		return true;
	}

	/** Origin-bound one-time code line, see https://wicg.github.io/sms-one-time-codes/ */
	#[\Override]
	protected function getMessageSuffix(string $secret): string {
		// Strip the port: the origin-bound line expects a bare host
		$host = preg_replace('/:\d+$/', '', Server::get(IRequest::class)->getServerHost());

		return "\n\n@" . $host . ' #' . $secret;
	}
}
