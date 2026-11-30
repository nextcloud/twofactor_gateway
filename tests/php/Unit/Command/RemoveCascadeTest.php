<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Command;

use OCA\TwoFactorGateway\Command\Remove;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RemoveCascadeTest extends TestCase {
	private GatewayPurgeService&MockObject $purgeService;

	private function makeTester(array $enabledUsers, array $otherUsers = [], int $instances = 0): CommandTester {
		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn('signal');
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn(['SignalGateway']);
		$gatewayFactory->method('get')->willReturn($gateway);

		$this->purgeService = $this->createMock(GatewayPurgeService::class);
		$this->purgeService->method('getEnabledUserIds')->with('signal')->willReturn($enabledUsers);
		$this->purgeService->method('getOtherUserIdsWithData')->with('signal')->willReturn($otherUsers);

		$registry = $this->createMock(GatewayInstanceRegistry::class);
		$registry->method('countInstances')->with('signal')->willReturn($instances);

		return new CommandTester(new Remove($gatewayFactory, $this->purgeService, $registry));
	}

	public function testRemovesEmptyGatewayWithoutAsking(): void {
		$tester = $this->makeTester([]);
		$this->purgeService->expects($this->once())->method('purge')->with('signal')->willReturn(0);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'Signal'], ['interactive' => false]));
		$this->assertStringContainsString('0 user(s) lost this second factor', $tester->getDisplay());
	}

	public function testRefusesWithoutForceWhenInstancesOrSetupDataWouldBeDeleted(): void {
		foreach ([[[], ['carol'], 0], [[], [], 1]] as [$enabled, $others, $instances]) {
			$tester = $this->makeTester($enabled, $others, $instances);
			$this->purgeService->expects($this->never())->method('purge');

			$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		}
	}

	public function testRefusesWithoutForceWhenUsersAreAffected(): void {
		$tester = $this->makeTester(['alice', 'bob']);
		$this->purgeService->expects($this->never())->method('purge');

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		$this->assertStringContainsString('2 user(s) use it as a second factor', $tester->getDisplay());
		$this->assertStringContainsString('--force', $tester->getDisplay());
	}

	public function testRemovesWithUsersAfterConfirmation(): void {
		$tester = $this->makeTester(['alice']);
		$tester->setInputs(['y']);
		$this->purgeService->expects($this->once())->method('purge')->with('signal')->willReturn(1);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'signal']));
		$this->assertStringContainsString('1 user(s) lost this second factor', $tester->getDisplay());
	}

	public function testKeepsGatewayWhenConfirmationIsDenied(): void {
		$tester = $this->makeTester(['alice']);
		$tester->setInputs(['n']);
		$this->purgeService->expects($this->never())->method('purge');

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal']));
	}

	public function testForceRemovesWithUsers(): void {
		$tester = $this->makeTester(['alice']);
		$this->purgeService->expects($this->once())->method('purge')->with('signal')->willReturn(1);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'signal', '--force' => true], ['interactive' => false]));
	}

	public function testFailedPurgeIsReported(): void {
		$tester = $this->makeTester([]);
		$this->purgeService->method('purge')->willThrowException(new \RuntimeException('database gone'));

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		$this->assertStringContainsString('then run the command again', $tester->getDisplay());
	}
}
