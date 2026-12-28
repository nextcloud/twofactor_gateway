<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\AuditLog;

/**
 * Operations Two-Factor Gateway writes to the admin audit log, in the form `app.entity.action`
 *
 * The values are matched by log consumers (filters, alert rules, SIEM imports),
 * so changing one is a breaking change for them. Case names may be renamed.
 */
enum Operation: string {
	case ProviderEnabled = 'twofactor_gateway.provider.enabled';
	case ProviderDisabled = 'twofactor_gateway.provider.disabled';
	case ProviderIdentifierChanged = 'twofactor_gateway.provider.identifier_changed';
	case InstanceCreated = 'twofactor_gateway.instance.created';
	case InstanceUpdated = 'twofactor_gateway.instance.updated';
	case InstanceDeleted = 'twofactor_gateway.instance.deleted';
	case InstanceDefaultSet = 'twofactor_gateway.instance.default_set';
	case GatewayRemoved = 'twofactor_gateway.gateway.removed';
	case InteractiveSetupCompleted = 'twofactor_gateway.interactive_setup.completed';

	/**
	 * Short description of when the operation is logged, used for the documentation
	 */
	public function description(): string {
		return match ($this) {
			self::ProviderEnabled => 'A user verified their identifier and enabled a gateway as second factor; the identifier is masked',
			self::ProviderDisabled => 'A user disabled a gateway as second factor, or an admin disabled it for a user',
			self::ProviderIdentifierChanged => 'A user with the gateway enabled as second factor changed their identifier, before verifying the new one; the identifier is masked',
			self::InstanceCreated => 'A gateway instance was created in the admin settings or with occ twofactorauth:gateway:configure; configuration values are not logged',
			self::InstanceUpdated => 'A gateway instance was changed in the admin settings or with occ twofactorauth:gateway:configure or twofactorauth:gateway:routing; configuration values are not logged',
			self::InstanceDeleted => 'A gateway instance was deleted',
			self::InstanceDefaultSet => 'A gateway instance became the default of its gateway',
			self::GatewayRemoved => 'A gateway was removed with all its instances and user data, by deleting its last instance or with occ twofactorauth:gateway:remove; the number of users who lost it as second factor is logged',
			self::InteractiveSetupCompleted => 'An admin completed the interactive setup of a gateway, which links the messenger account that sends the codes',
		};
	}
}
