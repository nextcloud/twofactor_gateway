<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Daif Alazmi <daif@daif.net>
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

use Exception;
use InvalidArgumentException;
use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldType;
use OCA\TwoFactorGateway\Provider\Gateway\IGatewayConfigurationValidator;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

/**
 * Sends SMS through any HTTP API that takes the phone number and the text as parameters.
 *
 * @method string getUrl()
 * @method static setUrl(string $url)
 * @method string getFormat()
 * @method static setFormat(string $format)
 * @method string getNumberParameter()
 * @method static setNumberParameter(string $numberParameter)
 * @method string getMessageParameter()
 * @method static setMessageParameter(string $messageParameter)
 * @method string getHeaders()
 * @method static setHeaders(string $headers)
 * @method string getParameters()
 * @method static setParameters(string $parameters)
 * @method string getSuccessText()
 * @method static setSuccessText(string $successText)
 */
class GenericHttp extends AProvider implements IGatewayConfigurationValidator {
	public const FORMAT_GET = 'get';
	public const FORMAT_FORM = 'form';
	public const FORMAT_JSON = 'json';
	private const FORMATS = [self::FORMAT_GET, self::FORMAT_FORM, self::FORMAT_JSON];

	private IClient $client;

	public function __construct(
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();
	}

	public function createSettings(): Settings {
		return new Settings(
			id: 'generic_http',
			name: 'Generic HTTP API',
			fields: [
				new FieldDefinition(
					field: 'url',
					prompt: 'Please enter the URL of the SMS API:',
					helper: 'Use HTTPS: the request carries the verification code',
				),
				new FieldDefinition(
					field: 'format',
					prompt: 'Please enter the request format (get, form or json):',
					default: self::FORMAT_JSON,
					helper: 'get: GET with a query string; form: POST with form fields; json: POST with a JSON body',
				),
				new FieldDefinition(
					field: 'number_parameter',
					prompt: 'Please enter the name of the phone number parameter:',
					default: 'to',
				),
				new FieldDefinition(
					field: 'message_parameter',
					prompt: 'Please enter the name of the message parameter:',
					default: 'message',
				),
				new FieldDefinition(
					field: 'headers',
					prompt: 'Please enter extra HTTP headers (leave empty for none):',
					optional: true,
					type: FieldType::SECRET,
					helper: 'Format: X-Api-Key=secret&X-Other=value. Write & as %26 and % as %25 inside a value',
				),
				new FieldDefinition(
					field: 'parameters',
					prompt: 'Please enter extra parameters (leave empty for none):',
					optional: true,
					type: FieldType::SECRET,
					helper: 'Format: sender=Nextcloud&user=name. Write & as %26 and % as %25 inside a value',
				),
				new FieldDefinition(
					field: 'success_text',
					prompt: 'Please enter a text that the response contains on success (leave empty to check only the HTTP status):',
					optional: true,
					helper: 'For APIs that answer HTTP 200 even when they reject the message',
				),
			]
		);
	}

	#[\Override]
	public function validateConfiguration(array $config, array $previous = []): array {
		$merged = [...$previous, ...$config];
		self::assertUrl($merged['url'] ?? '');
		self::assertFormat($merged['format'] ?? self::FORMAT_JSON);
		self::parsePairs($merged['parameters'] ?? '');
		self::parseHeaders($merged['headers'] ?? '');
		return $config;
	}

	#[\Override]
	public function send(string $identifier, string $message) {
		$url = trim($this->getUrl());
		$format = strtolower(trim($this->getFormat()));
		try {
			self::assertUrl($url);
			self::assertFormat($format);
			$headers = self::parseHeaders($this->optional('headers'));
			$parameters = self::parsePairs($this->optional('parameters'));
		} catch (InvalidArgumentException $ex) {
			throw new ConfigurationException($ex->getMessage());
		}
		// Set last, so that an extra parameter can never replace the number or the message.
		$parameters[$this->getNumberParameter()] = trim($identifier);
		$parameters[$this->getMessageParameter()] = $message;

		$options = [
			'headers' => $headers,
			'http_errors' => false,
			// A redirect could hand the code and the credentials to another host.
			'allow_redirects' => false,
		];

		try {
			if ($format === self::FORMAT_GET) {
				$separator = str_contains($url, '?') ? '&' : '?';
				$query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
				$response = $this->client->get($url . $separator . $query, $options);
			} else {
				$options[$format === self::FORMAT_JSON ? 'json' : 'form_params'] = $parameters;
				$response = $this->client->post($url, $options);
			}
		} catch (Exception $ex) {
			// The original error may quote the URL, which holds the code and credentials in GET requests,
			// so neither its message nor the exception itself is passed on.
			throw new MessageTransmissionException('Failed to reach the SMS API (' . $ex::class . ')');
		}

		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new MessageTransmissionException('SMS API returned HTTP ' . $status);
		}
		$successText = $this->optional('success_text');
		if ($successText !== '' && !str_contains((string)$response->getBody(), $successText)) {
			throw new MessageTransmissionException('SMS API response does not contain the configured success text');
		}
	}

	private function optional(string $field): string {
		try {
			return trim(match ($field) {
				'headers' => $this->getHeaders(),
				'parameters' => $this->getParameters(),
				'success_text' => $this->getSuccessText(),
			});
		} catch (ConfigurationException) {
			return '';
		}
	}

	private static function assertUrl(string $url): void {
		$url = trim($url);
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		if (filter_var($url, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true) || str_contains($url, '#')) {
			throw new InvalidArgumentException('The SMS API URL must be a valid http or https URL without a fragment.');
		}
	}

	private static function assertFormat(string $format): void {
		if (!in_array(strtolower(trim($format)), self::FORMATS, true)) {
			throw new InvalidArgumentException('The request format must be get, form or json.');
		}
	}

	/** @return array<string, string> */
	private static function parseHeaders(string $raw): array {
		$headers = self::parsePairs($raw);
		foreach ($headers as $name => $value) {
			if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', (string)$name) !== 1 || preg_match('/[\r\n\0]/', $value) === 1) {
				throw new InvalidArgumentException('The extra HTTP headers are not valid.');
			}
		}
		return $headers;
	}

	/**
	 * Unlike parse_str(), keeps "+" in values and dots in names, which API keys and header names may contain.
	 *
	 * @return array<string, string>
	 */
	private static function parsePairs(string $raw): array {
		$pairs = [];
		foreach (explode('&', trim($raw)) as $pair) {
			if ($pair === '') {
				continue;
			}
			[$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
			$name = trim(rawurldecode($name));
			if ($name === '' || $value === null) {
				throw new InvalidArgumentException('Extra headers and parameters must use the format name=value&other=value.');
			}
			$pairs[$name] = rawurldecode($value);
		}
		return $pairs;
	}
}
