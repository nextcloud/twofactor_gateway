<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Exception;

/** The configured file locking backend is disabled. */
class GatewayLockUnavailableException extends GatewayBusyException {
}
