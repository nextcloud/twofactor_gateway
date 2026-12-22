<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Gateway;

/** A transport that can be configured without enabling authentication. */
interface IAuthenticationGateway {
	/** @param array<string, string> $config */
	public function supportsAuthentication(array $config): bool;
}
