<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Service;

use OCA\TwoFactorGateway\AuditLog\AuditLogger;
use OCA\TwoFactorGateway\AuditLog\Operation;
use OCA\TwoFactorGateway\Exception\GatewayChangedException;
use OCA\TwoFactorGateway\Exception\GatewayLastInstancePermissionDeniedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeConfirmationRequiredException;
use OCA\TwoFactorGateway\Provider\Gateway\Factory;
use OCA\TwoFactorGateway\Provider\Gateway\IGateway;
use OCA\TwoFactorGateway\Provider\Settings;
use OCA\TwoFactorGateway\Service\GatewayConfigService;
use OCA\TwoFactorGateway\Service\GatewayConfigurationSyncService;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayPermissionService;
use OCA\TwoFactorGateway\Service\GatewayPurgeImpact;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
use OCA\TwoFactorGateway\Service\GatewayRemovalService;
use OCA\TwoFactorGateway\Tests\Unit\AppTestCase;
use OCP\Group\ISubAdmin;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;

class GatewayRemovalServiceTest extends AppTestCase {
	private GatewayConfigService $config;
	private GatewayPurgeService&MockObject $purge;
	private GatewayConfigurationSyncService&MockObject $sync;
	private GatewayRemovalService $service;
	private AuditLogger&MockObject $auditLogger;

	protected function setUp(): void {
		parent::setUp();
		$appConfig = $this->makeInMemoryAppConfig();
		$this->config = new GatewayConfigService($appConfig, $this->createStub(Factory::class), $this->createStub(AuditLogger::class));
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $id): bool => $id === 'admin');
		$groups->method('isDelegatedAdmin')->willReturnCallback(static fn (string $id): bool => $id === 'delegate');
		$group = $this->createStub(IGroup::class);
		$group->method('getGID')->willReturn('team');
		$subAdmin = $this->createStub(ISubAdmin::class);
		$subAdmin->method('getSubAdminsGroups')->willReturn([$group]);
		$this->purge = $this->createMock(GatewayPurgeService::class);
		$this->sync = $this->createMock(GatewayConfigurationSyncService::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$lock = $this->createStub(GatewayLock::class);
		$lock->method('run')->willReturnCallback(static fn (string $name, callable $callback): mixed => $callback());
		$this->service = new GatewayRemovalService(
			$this->config,
			new GatewayPermissionService($groups, $subAdmin),
			new GatewayInstanceRegistry($appConfig),
			$this->purge,
			$this->sync,
			$lock,
			$this->auditLogger,
		);
	}

	private function gateway(string $id = 'signal'): IGateway {
		$gateway = $this->createStub(IGateway::class);
		$gateway->method('getProviderId')->willReturn($id);
		$gateway->method('getSettings')->willReturn(new Settings(name: $id));
		return $gateway;
	}

	private function actor(string $id): IUser {
		$actor = $this->createStub(IUser::class);
		$actor->method('getUID')->willReturn($id);
		return $actor;
	}

	public function testDeletingOneOfTwoInstancesDoesNotPurge(): void {
		$gateway = $this->gateway();
		$first = $this->config->createInstance($gateway, 'First', [], ['team']);
		$second = $this->config->createInstance($gateway, 'Second', [], ['team']);
		$this->purge->expects($this->never())->method('purge');
		$this->sync->expects($this->once())->method('syncAfterConfigurationChange')->with($gateway);

		$this->auditLogger->expects($this->never())->method('log');

		$this->service->deleteInstance($this->actor('delegate'), $gateway, $second['id'], false);

		$this->assertSame([$first], $this->config->listInstances($gateway));
	}

	public function testLastInstanceRequiresConfirmation(): void {
		$gateway = $this->gateway();
		$record = $this->config->createInstance($gateway, 'Last', []);
		$this->purge->expects($this->never())->method('purge');
		$this->sync->expects($this->never())->method('syncAfterConfigurationChange');

		$this->auditLogger->expects($this->never())->method('log');

		try {
			$this->service->deleteInstance($this->actor('admin'), $gateway, $record['id'], false);
			$this->fail('Last instance requires confirmation');
		} catch (GatewayPurgeConfirmationRequiredException) {
			$this->assertSame([$record], $this->config->listInstances($gateway));
		}
	}

	public function testDelegatedAdminCannotPurgeEvenWithConfirmation(): void {
		$gateway = $this->gateway();
		$record = $this->config->createInstance($gateway, 'Last', [], ['team']);
		$this->purge->expects($this->never())->method('purge');
		$this->sync->expects($this->never())->method('syncAfterConfigurationChange');

		$this->auditLogger->expects($this->never())->method('log');

		try {
			$this->service->deleteInstance($this->actor('delegate'), $gateway, $record['id'], true);
			$this->fail('Only full admins can purge');
		} catch (GatewayLastInstancePermissionDeniedException) {
			$this->assertSame([$record], $this->config->listInstances($gateway));
		}
	}

	public function testLastDriverInstancePurgesCanonicalGateway(): void {
		$gateway = $this->gateway('gowhatsapp');
		$record = $this->config->createInstance($gateway, 'Last', []);
		$this->purge->expects($this->once())->method('purge')->with('whatsapp')->willReturn(new GatewayPurgeImpact([], [], ['gowhatsapp:' . $record['id']]));
		$this->purge->expects($this->once())->method('syncAfterPurge')->with('whatsapp');
		$this->sync->expects($this->never())->method('syncAfterConfigurationChange');

		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::GatewayRemoved, 'Gateway "%s" removed, %s user(s) lost it as second factor', ['gateway' => 'whatsapp', 'enabledUsers' => 0]);

		$this->service->deleteInstance($this->actor('admin'), $gateway, $record['id'], true);
	}

	public function testRemoveGatewayLogsHowManyUsersLostTheSecondFactor(): void {
		$impact = new GatewayPurgeImpact(['alice', 'bob'], ['carol'], ['signal:a', 'signal:b']);
		$this->purge->expects($this->once())->method('purge')->with('signal', null)->willReturn($impact);
		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::GatewayRemoved, 'Gateway "%s" removed, %s user(s) lost it as second factor', ['gateway' => 'signal', 'enabledUsers' => 2]);

		$this->assertSame($impact, $this->service->removeGateway('signal'));
	}

	public function testFailedRemoveGatewayIsNotLogged(): void {
		$this->purge->method('purge')->willThrowException(new GatewayChangedException('changed'));
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(GatewayChangedException::class);
		$this->service->removeGateway('signal');
	}
}
