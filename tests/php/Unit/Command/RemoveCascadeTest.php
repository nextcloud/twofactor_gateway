<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Command;

use OCA\TwoFactorGateway\Command\Remove;
use OCA\TwoFactorGateway\Exception\GatewayChangedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeException;
use OCA\TwoFactorGateway\Provider\Gateway\Factory as GatewayFactory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayPurgeImpact;
use OCA\TwoFactorGateway\Service\GatewayRemovalService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RemoveCascadeTest extends TestCase {
	private GatewayRemovalService&MockObject $removalService;
	private GatewayPurgeImpact $impact;

	private function makeTester(array $enabledUsers, array $otherUsers = [], int $instances = 0): CommandTester {
		$gateway = $this->createMock(IGateway::class);
		$gateway->method('getProviderId')->willReturn('signal');
		$gatewayFactory = $this->createMock(GatewayFactory::class);
		$gatewayFactory->method('getFqcnList')->willReturn(['SignalGateway']);
		$gatewayFactory->method('get')->willReturn($gateway);

		$this->impact = new GatewayPurgeImpact($enabledUsers, $otherUsers, array_map(static fn (int $id): string => "signal:$id", array_slice(range(1, max(1, $instances)), 0, $instances)));
		$this->removalService = $this->createMock(GatewayRemovalService::class);
		$this->removalService->method('inspectGateway')->with('signal')->willReturn($this->impact);

		return new CommandTester(new Remove($gatewayFactory, $this->removalService));
	}

	public function testRemovesEmptyGatewayWithoutAsking(): void {
		$tester = $this->makeTester([]);
		$this->removalService->expects($this->once())->method('removeGateway')->with('signal', $this->impact)->willReturn($this->impact);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'Signal'], ['interactive' => false]));
		$this->assertStringContainsString('0 user(s) lost this second factor', $tester->getDisplay());
	}

	public function testRefusesWithoutForceWhenInstancesOrSetupDataWouldBeDeleted(): void {
		foreach ([[[], ['carol'], 0], [[], [], 1]] as [$enabled, $others, $instances]) {
			$tester = $this->makeTester($enabled, $others, $instances);
			$this->removalService->expects($this->never())->method('removeGateway');

			$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		}
	}

	public function testRefusesWithoutForceWhenUsersAreAffected(): void {
		$tester = $this->makeTester(['alice', 'bob']);
		$this->removalService->expects($this->never())->method('removeGateway');

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		$this->assertStringContainsString('2 user(s) use it as a second factor', $tester->getDisplay());
		$this->assertStringContainsString('--force', $tester->getDisplay());
	}

	public function testRemovesWithUsersAfterConfirmation(): void {
		$tester = $this->makeTester(['alice']);
		$tester->setInputs(['y']);
		$this->removalService->expects($this->once())->method('removeGateway')->with('signal', $this->impact)->willReturn($this->impact);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'signal']));
		$this->assertStringContainsString('1 user(s) lost this second factor', $tester->getDisplay());
	}

	public function testKeepsGatewayWhenConfirmationIsDenied(): void {
		$tester = $this->makeTester(['alice']);
		$tester->setInputs(['n']);
		$this->removalService->expects($this->never())->method('removeGateway');

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal']));
	}

	public function testForceRemovesWithUsers(): void {
		$tester = $this->makeTester(['alice']);
		$this->removalService->expects($this->never())->method('inspectGateway');
		$this->removalService->expects($this->once())->method('removeGateway')->with('signal', null)->willReturn($this->impact);

		$this->assertSame(Command::SUCCESS, $tester->execute(['gateway' => 'signal', '--force' => true], ['interactive' => false]));
	}

	public function testFailedPurgeIsReported(): void {
		$tester = $this->makeTester([]);
		$this->removalService->method('removeGateway')->willThrowException(new GatewayPurgeException('signal', 'user data', new \RuntimeException('private database details')));

		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal'], ['interactive' => false]));
		$this->assertStringContainsString('then run the command again', $tester->getDisplay());
	}

	public function testInvalidGatewayDoesNotSelectAnotherGatewayEvenWithForce(): void {
		$tester = $this->makeTester(['alice']);
		$this->removalService->expects($this->never())->method('removeGateway');
		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'typo', '--force' => true], ['interactive' => false]));
	}

	public function testChangedGatewayRequiresNewConfirmation(): void {
		$tester = $this->makeTester(['alice']);
		$tester->setInputs(['y']);
		$this->removalService->method('removeGateway')->willThrowException(new GatewayChangedException('The gateway changed meanwhile'));
		$this->assertSame(Command::FAILURE, $tester->execute(['gateway' => 'signal']));
		$this->assertStringContainsString('gateway changed meanwhile', $tester->getDisplay());
	}
}
