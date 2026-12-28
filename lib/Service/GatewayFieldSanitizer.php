<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

use OCA\TwoFactorGateway\Exception\GatewayPermissionDeniedException;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldExposure;
use OCA\TwoFactorGateway\Provider\FieldSensitivity;

class GatewayFieldSanitizer {
	/**
	 * @param list<FieldDefinition> $fields
	 * @return list<FieldDefinition>
	 */
	public function filterFields(array $fields, GatewayViewScope $scope): array {
		return array_values(array_filter(
			$fields,
			fn (FieldDefinition $field): bool => $this->shouldExposeFieldMetadata($field, $scope),
		));
	}

	/**
	 * @param array<string, string> $config
	 * @param list<FieldDefinition> $fields
	 * @return array<string, string>
	 */
	public function sanitizeConfig(array $config, array $fields, GatewayViewScope $scope): array {
		$visibleFieldNames = [];
		foreach ($this->filterFields($fields, $scope) as $field) {
			if ($scope !== GatewayViewScope::ADMIN && $this->isSecretField($field)) {
				continue;
			}

			$visibleFieldNames[$field->field] = true;
		}

		return array_intersect_key($config, $visibleFieldNames);
	}

	/**
	 * @param list<FieldDefinition> $fields
	 * @param array<string, string> $config
	 * @throws GatewayPermissionDeniedException
	 */
	public function assertCanWriteConfigurationFields(array $fields, GatewayViewScope $scope, array $config): void {
		if ($scope === GatewayViewScope::ADMIN || $config === []) {
			return;
		}

		$known = array_map(static fn (FieldDefinition $field): string => $field->field, $fields);
		$writable = array_map(static fn (FieldDefinition $field): string => $field->field, $this->filterFields($fields, $scope));
		$disallowed = array_diff(array_intersect(array_keys($config), $known), $writable);
		if ($disallowed !== []) {
			sort($disallowed);
			throw new GatewayPermissionDeniedException(
				'You are not allowed to modify the following fields: ' . implode(', ', $disallowed),
			);
		}
	}

	private function shouldExposeFieldMetadata(FieldDefinition $field, GatewayViewScope $scope): bool {
		$exposure = FieldExposure::fromNullable($field->getExposure());
		if ($exposure === FieldExposure::NEVER) {
			return false;
		}

		if ($scope === GatewayViewScope::ADMIN) {
			return true;
		}

		return match ($scope) {
			GatewayViewScope::DELEGATED => $exposure === FieldExposure::DELEGATED,
			GatewayViewScope::RUNTIME => $exposure === FieldExposure::RUNTIME && !$this->isSecretField($field),
			GatewayViewScope::ADMIN => true,
		};
	}

	private function isSecretField(FieldDefinition $field): bool {
		return FieldSensitivity::fromNullable($field->getSensitivity()) === FieldSensitivity::SECRET;
	}
}
