<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Exception;

use Exception;

/** The gateway's lock stayed taken; other lock errors are not this. */
class GatewayBusyException extends Exception {
}
