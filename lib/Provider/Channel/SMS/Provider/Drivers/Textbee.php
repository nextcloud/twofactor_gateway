<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 textbee contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

use Exception;
use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldType;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

/**
 * textbee sends SMS from an Android phone through the textbee app.
 * API reference: https://textbee.dev/docs/sending-sms/sending-sms
 *
 * @method string getApiKey()
 * @method static setApiKey(string $apiKey)
 *
 * @method string getDeviceId()
 * @method static setDeviceId(string $deviceId)
 *
 * @method string getBaseUrl()
 * @method static setBaseUrl(string $baseUrl)
 */
class Textbee extends AProvider {
	public const DEFAULT_BASE_URL = 'https://api.textbee.dev/api/v1';

	private IClient $client;

	public function __construct(
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();
	}

	public function createSettings(): Settings {
		return new Settings(
			id: 'textbee',
			name: 'textbee',
			fields: [
				new FieldDefinition(
					field: 'api_key',
					prompt: 'Please enter your textbee API key:',
					type: FieldType::SECRET,
					helper: 'Create an API key in the textbee dashboard at https://textbee.dev/dashboard',
				),
				new FieldDefinition(
					field: 'device_id',
					prompt: 'Please enter the textbee device ID (leave empty to use your default device):',
					optional: true,
					helper: 'The device ID is shown in the textbee dashboard',
				),
				new FieldDefinition(
					field: 'base_url',
					prompt: 'Please enter the textbee API base URL:',
					default: self::DEFAULT_BASE_URL,
					optional: true,
					helper: 'Change it only for a self-hosted textbee server',
				),
			]
		);
	}

	#[\Override]
	public function send(string $identifier, string $message) {
		$payload = [
			'recipients' => [trim($identifier)],
			'message' => $message,
		];
		try {
			$deviceId = trim($this->getDeviceId());
		} catch (ConfigurationException) {
			$deviceId = '';
		}
		if ($deviceId !== '') {
			$payload['deviceId'] = $deviceId;
		}
		try {
			$baseUrl = trim($this->getBaseUrl());
		} catch (ConfigurationException) {
			$baseUrl = '';
		}
		$baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL, '/');
		$apiKey = $this->getApiKey();

		try {
			$response = $this->client->post($baseUrl . '/gateway/send-sms', [
				'headers' => [
					'Accept' => 'application/json',
					'x-api-key' => $apiKey,
				],
				'json' => $payload,
				'http_errors' => false,
			]);
		} catch (Exception $ex) {
			throw new MessageTransmissionException(
				'Failed to reach the textbee API: ' . $ex->getMessage(),
				0,
				$ex,
			);
		}

		$status = $response->getStatusCode();
		$decoded = json_decode((string)$response->getBody(), true);
		$accepted = is_array($decoded)
			&& is_array($decoded['data'] ?? null)
			&& ($decoded['data']['success'] ?? false) === true;
		if ($status < 200 || $status >= 300 || !$accepted) {
			$reason = '';
			if (is_array($decoded)) {
				$error = $decoded['error'] ?? $decoded['message'] ?? '';
				if (is_array($error)) {
					$error = implode(', ', array_filter($error, 'is_string'));
				}
				$reason = is_string($error) ? $error : '';
			}
			throw new MessageTransmissionException(
				trim('textbee API returned HTTP ' . $status . ' ' . $reason),
			);
		}
	}
}
