<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Gateway;

/** Validates and normalizes administrative changes before any configuration is persisted. */
interface IGatewayConfigurationValidator {
	/**
	 * @param array<string, string> $config
	 * @param array<string, string> $previous
	 * @return array<string, string>
	 * @throws \InvalidArgumentException
	 */
	public function validateConfiguration(array $config, array $previous = []): array;
}
