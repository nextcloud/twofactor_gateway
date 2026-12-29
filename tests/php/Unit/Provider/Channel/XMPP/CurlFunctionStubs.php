<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\XMPP;

if (!defined('CURLOPT_URL')) {
	define('CURLOPT_URL', 10002);
}
if (!defined('CURLOPT_RETURNTRANSFER')) {
	define('CURLOPT_RETURNTRANSFER', 19913);
}
if (!defined('CURLOPT_POST')) {
	define('CURLOPT_POST', 47);
}
if (!defined('CURLOPT_POSTFIELDS')) {
	define('CURLOPT_POSTFIELDS', 10015);
}
if (!defined('CURLOPT_USERPWD')) {
	define('CURLOPT_USERPWD', 10005);
}
if (!defined('CURLOPT_HTTPHEADER')) {
	define('CURLOPT_HTTPHEADER', 10023);
}

if (!defined('CURLINFO_RESPONSE_CODE')) {
	define('CURLINFO_RESPONSE_CODE', 2097154);
}

final class CurlFunctionStubs {
	/** @var list<array{option:int, value:mixed}> */
	public static array $setoptCalls = [];
	public static string|false $response = '';
	public static int $status = 200;

	public static function reset(): void {
		self::$setoptCalls = [];
		self::$response = '';
		self::$status = 200;
	}
}

function curl_init(): object {
	return new \stdClass();
}

function curl_setopt(object $handle, int $option, mixed $value): bool {
	CurlFunctionStubs::$setoptCalls[] = [
		'option' => $option,
		'value' => $value,
	];

	return true;
}

function curl_exec(object $handle): string|false {
	return CurlFunctionStubs::$response;
}

function curl_getinfo(object $handle, int $option): int {
	return CurlFunctionStubs::$status;
}

function curl_error(object $handle): string {
	return CurlFunctionStubs::$response === false ? 'Could not resolve host: xmpp.local' : '';
}

function curl_close(object $handle): void {
	// no-op for tests
}
