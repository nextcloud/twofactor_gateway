<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Service;

final class GatewayPurgeImpact {
	/**
	 * @param list<string> $enabledUsers
	 * @param list<string> $otherUsers
	 * @param list<string> $instanceIds Qualified instance identifiers
	 */
	public function __construct(
		public readonly array $enabledUsers,
		public readonly array $otherUsers,
		public readonly array $instanceIds,
	) {
	}

	public function hasData(): bool {
		return $this->enabledUsers !== [] || $this->otherUsers !== [] || $this->instanceIds !== [];
	}

	public function matches(self $other): bool {
		return $this->enabledUsers === $other->enabledUsers
			&& $this->otherUsers === $other->otherUsers
			&& $this->instanceIds === $other->instanceIds;
	}
}
