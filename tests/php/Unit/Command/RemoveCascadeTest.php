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
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RemoveCascadeTest extends TestCase {
	private GatewayPurgeService&MockObject $purgeService;

	/** @param int|list<int> $instances counts returned one after the other; the last one repeats */
	private function makeTester(array $enabledUsers, array $otherUsers = [], int|array $instances = 0): CommandTester {
		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn('signal');
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn(['SignalGateway']);
		$gatewayFactory->method('get')->willReturn($gateway);

		$this->purgeService = $this->createMock(GatewayPurgeService::class);
		$this->purgeService->method('getEnabledUserIds')->with('signal')->willReturn($enabledUsers);
		$this->purgeService->method('getOtherUserIdsWithData')->with('signal')->willReturn($otherUsers);

		$registry = $this->createMock(GatewayInstanceRegistry::class);
		$counts = (array)$instances;
		$registry->method('countInstances')->with('signal')->willReturnCallback(static function () use (&$counts): int {
			return count($counts) > 1 ? array_shift($counts) : $counts[0];
		});

		return new CommandTester(new Remove($gatewayFactory, $this->purgeService, $registry, new GatewayLock($this->createMock(ILockingProvider::class), $this->createMock(IAppConfig::class), $this->createMock(IConfig::class), $this->createMock(LoggerInterface::class), 0)));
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

	public function testAbortsWhenTheGatewayChangedAfterConfirmation(): void {
		$tester = $this->makeTester([], [], [1, 2]);
		$tester->setInputs(['y']);
		$this->purgeService->expects($this->never())->method('purge');

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal']));
		$this->assertStringContainsString('changed meanwhile', $tester->getDisplay());
	}
}
