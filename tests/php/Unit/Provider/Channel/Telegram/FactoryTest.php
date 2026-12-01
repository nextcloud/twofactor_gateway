<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\Telegram;

use OCA\TwoFactorGateway\Provider\Channel\Telegram\Factory;
use PHPUnit\Framework\TestCase;

class FactoryTest extends TestCase {
	public function testResolvesADriverByIdAndByItsLegacyDisplayName(): void {
		$factory = new Factory();

		$this->assertSame('telegram_bot', $factory->get('telegram_bot')->getSettings()->id);
		// Stored by occ configure before 6.0.
		$this->assertSame('telegram_bot', $factory->get('Telegram Bot')->getSettings()->id);
	}
}
