<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

final class CurlFunctionStubs {
	/** @var array<int, mixed> */
	public static array $options = [];
	public static string|false $response = '';
}

function curl_init(): object {
	CurlFunctionStubs::$options = [];
	return new \stdClass();
}

function curl_setopt(object $handle, int $option, mixed $value): bool {
	CurlFunctionStubs::$options[$option] = $value;
	return true;
}

function curl_exec(object $handle): string|false {
	return CurlFunctionStubs::$response;
}

function curl_close(object $handle): void {
	// no-op for tests
}
