<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use donatj\MockWebServer\Response;

/** Answers of the services that the gateways talk to, reduced to what the gateways read. */
final class FakeServices {
	/** @return array<string, Response> Response of each path */
	public static function responses(string $service): array {
		return match ($service) {
			'signal-cli REST API' => [
				'/api/v1/rpc' => self::json(['error' => 'not found'], 404),
				'/v1/about' => self::json(['versions' => ['v1', 'v2']]),
				'/v2/send' => self::json(['timestamp' => '1767000000000'], 201),
			],
			'rejecting signal-cli REST API' => [
				'/api/v1/rpc' => self::json(['error' => 'not found'], 404),
				'/v1/about' => self::json(['versions' => ['v1', 'v2']]),
				'/v2/send' => self::json(['error' => 'Unregistered user'], 400),
			],
			'signal-cli JSON-RPC' => [
				'/api/v1/rpc' => self::json(['jsonrpc' => '2.0', 'result' => ['timestamp' => 1767000000000], 'id' => '1']),
			],
			'GoWhatsApp' => [
				'/user/check' => self::json(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => true]]),
				'/send/message' => self::json(['code' => 'SUCCESS', 'results' => ['message_id' => '1']]),
			],
			'GoWhatsApp without the recipient' => [
				'/user/check' => self::json(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => false]]),
			],
			'XMPP' => [
				'/msg/user@example.com' => new Response(''),
			],
			'rejecting XMPP' => [
				'/msg/user@example.com' => new Response('Unauthorized', [], 401),
			],
			'SMS' => [
				'/sms' => self::json(['status' => 'queued']),
			],
			'rejecting SMS' => [
				'/sms' => self::json(['status' => 'error'], 500),
			],
			'textbee' => [
				'/gateway/send-sms' => self::json(['data' => ['success' => true, 'smsBatchId' => '1']], 201),
			],
		};
	}

	private static function json(array $body, int $status = 200): Response {
		return new Response(json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json'], $status);
	}
}
