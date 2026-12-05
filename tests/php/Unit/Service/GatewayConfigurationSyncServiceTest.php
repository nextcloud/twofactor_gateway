<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Provider\Gateway\IConfigurationChangeAwareGateway;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Service\GatewayConfigurationSyncService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GatewayConfigurationSyncServiceTest extends TestCase {
	private GatewayConfigurationSyncService $service;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new GatewayConfigurationSyncService($this->logger);
	}

	public function testSyncAfterConfigurationChangeDelegatesToAwareGateway(): void {
		/** @var IGateway&IConfigurationChangeAwareGateway&MockObject $gateway */
		$gateway = $this->createMockForIntersectionOfInterfaces([IGateway::class, IConfigurationChangeAwareGateway::class]);
		$gateway->expects($this->once())
			->method('syncAfterConfigurationChange');

		$this->service->syncAfterConfigurationChange($gateway);
	}

	public function testSyncAfterConfigurationChangeDoesNothingForGatewayWithoutCapability(): void {
		$gateway = $this->createMock(IGateway::class);

		$this->service->syncAfterConfigurationChange($gateway);

		$this->addToAssertionCount(1);
	}

	public function testSyncAfterConfigurationChangeLogsKnownConfigurationFailures(): void {
		/** @var IGateway&IConfigurationChangeAwareGateway&MockObject $gateway */
		$gateway = $this->createMockForIntersectionOfInterfaces([IGateway::class, IConfigurationChangeAwareGateway::class]);
		$gateway->expects($this->once())
			->method('syncAfterConfigurationChange')
			->willThrowException(new ConfigurationException('sync failed'));
		$this->logger->expects($this->once())->method('warning');

		$this->service->syncAfterConfigurationChange($gateway);

		$this->addToAssertionCount(1);
	}

	public function testProgrammingErrorsAreNotSwallowed(): void {
		$gateway = $this->createMockForIntersectionOfInterfaces([IGateway::class, IConfigurationChangeAwareGateway::class]);
		$gateway->method('syncAfterConfigurationChange')->willThrowException(new \TypeError('invalid return type'));
		$this->expectException(\TypeError::class);
		$this->service->syncAfterConfigurationChange($gateway);
	}
}
