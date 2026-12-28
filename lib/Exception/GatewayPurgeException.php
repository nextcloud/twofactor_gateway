<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Exception;

class GatewayPurgeException extends \RuntimeException {
	public function __construct(
		public readonly string $gateway,
		public readonly string $stage,
		\Exception $previous,
	) {
		parent::__construct("Removing gateway $gateway failed during $stage", previous: $previous);
	}
}
