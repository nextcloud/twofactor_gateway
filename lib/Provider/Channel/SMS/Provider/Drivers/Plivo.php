<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Chris Jenkins <chris.j@guruinventions.com>
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

use Exception;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldType;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

/**
 * API reference: https://www.plivo.com/docs/messaging/api/message
 *
 * @method string getAuthId()
 * @method static setAuthId(string $authId)
 *
 * @method string getAuthToken()
 * @method static setAuthToken(string $authToken)
 *
 * @method string getSender()
 * @method static setSender(string $sender)
 */
class Plivo extends AProvider {
	private IClient $client;

	public function __construct(
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();
	}

	public function createSettings(): Settings {
		return new Settings(
			id: 'plivo',
			name: 'Plivo',
			fields: [
				new FieldDefinition(
					field: 'auth_id',
					prompt: 'Please enter your Plivo Auth ID:',
					helper: 'The Auth ID and the Auth Token are shown in the Plivo console at https://cx.plivo.com/home',
				),
				new FieldDefinition(
					field: 'auth_token',
					prompt: 'Please enter your Plivo Auth Token:',
					type: FieldType::SECRET,
				),
				new FieldDefinition(
					field: 'sender',
					prompt: 'Please enter the sender (Plivo phone number in E.164 format, like +12345678901, or sender ID):',
					helper: 'The US and Canada only accept a Plivo phone number, and some countries require the sender ID to be registered first',
				),
			]
		);
	}

	/**
	 * Plivo expects E.164. It also reads "<" as a separator between recipients, so anything that is not
	 * a single phone number is rejected.
	 */
	private static function toE164(string $identifier): string {
		$number = (string)preg_replace('/[\s().\/-]/', '', $identifier);
		$number = (string)preg_replace('/^(\+|00)/', '', $number);
		if (preg_match('/^[1-9]\d{6,14}$/D', $number) !== 1) {
			throw new MessageTransmissionException('Plivo: invalid phone number, use the international format');
		}
		return '+' . $number;
	}

	#[\Override]
	public function send(string $identifier, string $message) {
		$destination = self::toE164($identifier);
		$authId = trim($this->getAuthId());
		$authToken = trim($this->getAuthToken());
		$sender = trim($this->getSender());

		try {
			$response = $this->client->post('https://api.plivo.com/v1/Account/' . rawurlencode($authId) . '/Message/', [
				'auth' => [$authId, $authToken],
				'headers' => [
					'Accept' => 'application/json',
				],
				'json' => [
					'src' => $sender,
					'dst' => $destination,
					'text' => $message,
					// Keep the verification code out of the Plivo logs
					'log' => 'number_only',
				],
				'http_errors' => false,
			]);
		} catch (Exception $ex) {
			throw new MessageTransmissionException(
				'Failed to reach the Plivo API: ' . $ex->getMessage(),
				0,
				$ex,
			);
		}

		$status = $response->getStatusCode();
		$decoded = json_decode((string)$response->getBody(), true);
		if ($status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['message_uuid'])) {
			$error = is_array($decoded) ? ($decoded['error'] ?? '') : '';
			throw new MessageTransmissionException(
				trim('Plivo API returned HTTP ' . $status . ' ' . (is_string($error) ? $error : '')),
			);
		}
	}
}
