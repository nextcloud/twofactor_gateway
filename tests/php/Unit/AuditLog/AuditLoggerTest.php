<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\AuditLog;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {
	private IEventDispatcher&MockObject $eventDispatcher;
	private AuditLogger $auditLogger;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->auditLogger = new AuditLogger($this->eventDispatcher);
	}

	public function testLog(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event): bool {
				$this->assertSame('Two-factor gateway "%s" disabled for user "%s"', $event->getLogMessage());
				$this->assertSame(['gateway' => 'signal', 'userId' => 'alice'], $event->getParameters());
				$this->assertFalse($event->getObfuscateParameters());
				$this->assertTrue(AuditEvents::hasOperation($event, 'twofactor_gateway.provider.disabled'));
				return true;
			}));

		$this->auditLogger->log(Operation::ProviderDisabled, 'Two-factor gateway "%s" disabled for user "%s"', ['gateway' => 'signal', 'userId' => 'alice']);
	}
}
