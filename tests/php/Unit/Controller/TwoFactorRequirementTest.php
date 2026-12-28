<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Controller;

use OCA\TwoFactorGateway\Controller\LoginSetupController;
use OCP\AppFramework\Http\Attribute\NoTwoFactorRequired;
use OCP\Authentication\TwoFactorAuth\ALoginSetupController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A session that passed the password but not the second factor must not be
 * able to change gateway identifiers or enable gateways, otherwise the second
 * factor can be redirected to an attacker.
 */
class TwoFactorRequirementTest extends TestCase {
	public static function controllers(): array {
		$controllers = [];
		foreach (glob(__DIR__ . '/../../../../lib/Controller/*Controller.php') as $file) {
			$name = basename($file, '.php');
			$controllers[$name] = ['OCA\\TwoFactorGateway\\Controller\\' . $name];
		}
		return $controllers;
	}

	#[DataProvider('controllers')]
	public function testNoEndpointSkipsTheSecondFactor(string $controller): void {
		foreach ((new ReflectionClass($controller))->getMethods() as $method) {
			$this->assertSame(
				[],
				$method->getAttributes(NoTwoFactorRequired::class),
				$controller . '::' . $method->getName() . ' must not skip the second factor',
			);
			$this->assertStringNotContainsString('@NoTwoFactorRequired', (string)$method->getDocComment());
		}
	}

	public function testLoginSetupIsGatedByTheServer(): void {
		$this->assertTrue(is_subclass_of(LoginSetupController::class, ALoginSetupController::class));
	}
}
