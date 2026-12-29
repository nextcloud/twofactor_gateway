<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

use Exception;
use InvalidArgumentException;
use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\Gateway\IGatewayConfigurationValidator;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

/**
 * @method string getUser()
 * @method static setUser(string $user)
 * @method string getPassword()
 * @method static setPassword(string $password)
 * @method string getHost()
 * @method static setHost(string $host)
 */
class WebSms extends AProvider implements IGatewayConfigurationValidator {
	private const DEFAULT_HOST = 'api.websms.com';
	// Each account exists on only one of the two platforms.
	private const HOSTS = [self::DEFAULT_HOST, 'api.linkmobility.eu'];
	private const STATUS_SENT = [2000, 2001];

	private IClient $client;

	public function __construct(
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();
	}

	public function createSettings(): Settings {
		return new Settings(
			id: 'websms_de',
			name: 'WebSMS.de',
			fields: [
				new FieldDefinition(
					field: 'user',
					prompt: 'Please enter your websms.de username:',
				),
				new FieldDefinition(
					field: 'password',
					prompt: 'Please enter your websms.de password:',
				),
				new FieldDefinition(
					field: 'host',
					prompt: 'Please enter the API host of your account (api.websms.com or api.linkmobility.eu):',
					default: self::DEFAULT_HOST,
					optional: true,
					helper: 'Accounts created at linkmobility.eu use api.linkmobility.eu',
				),
			]
		);
	}

	#[\Override]
	public function validateConfiguration(array $config, array $previous = []): array {
		if (isset($config['host'])) {
			$config['host'] = strtolower(trim($config['host']));
			if ($config['host'] !== '' && !in_array($config['host'], self::HOSTS, true)) {
				throw new InvalidArgumentException('The API host must be ' . implode(' or ', self::HOSTS) . '.');
			}
		}
		return $config;
	}

	#[\Override]
	public function send(string $identifier, string $message) {
		$user = $this->getUser();
		$password = $this->getPassword();
		$host = $this->resolveHost();
		try {
			$response = $this->client->post('https://' . $host . '/rest/smsmessaging/text', [
				'headers' => [
					'Authorization' => 'Basic ' . base64_encode("$user:$password"),
					'Content-Type' => 'application/json',
					'Accept' => 'application/json',
				],
				'json' => [
					'messageContent' => $message,
					'test' => false,
					'recipientAddressList' => [self::toMsisdn($identifier)],
				],
				'http_errors' => false,
			]);
		} catch (Exception $ex) {
			throw new MessageTransmissionException('Failed to reach the websms API: ' . $ex->getMessage(), 0, $ex);
		}

		// The API answers HTTP 200 even when it rejects the message.
		$body = json_decode((string)$response->getBody(), true);
		$status = is_array($body) ? (int)($body['statusCode'] ?? 0) : 0;
		if (!in_array($status, self::STATUS_SENT, true)) {
			$detail = is_array($body) ? trim($status . ' ' . (string)($body['statusMessage'] ?? '')) : '';
			throw new MessageTransmissionException(trim('websms API returned HTTP ' . $response->getStatusCode() . ' ' . $detail));
		}
	}

	private function resolveHost(): string {
		try {
			$host = $this->getHost();
		} catch (ConfigurationException) {
			return self::DEFAULT_HOST;
		}
		if (!in_array($host, self::HOSTS, true)) {
			throw new ConfigurationException('Invalid websms API host');
		}
		return $host;
	}

	/** The API expects the international number with digits only, e.g. 4367612345678. */
	private static function toMsisdn(string $identifier): string {
		return preg_replace(['/\D+/', '/^00/'], '', $identifier) ?? '';
	}
}
