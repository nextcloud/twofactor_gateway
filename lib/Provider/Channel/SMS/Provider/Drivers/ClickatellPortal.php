<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christian Schrötter <cs@fnx.li>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\Drivers;

use Exception;
use OCA\TwoFactorGateway\Exception\ConfigurationException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Channel\SMS\Provider\AProvider;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

/**
 * @method string getApikey()
 * @method static setApikey(string $apikey)
 *
 * @method string getFrom()
 * @method static setFrom(string $from)
 */
class ClickatellPortal extends AProvider {
	private IClient $client;

	public function __construct(
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();
	}

	public function createSettings(): Settings {
		return new Settings(
			id: 'clickatell_portal',
			name: 'Clickatell Portal',
			fields: [
				new FieldDefinition(
					field: 'apikey',
					prompt: 'Please enter your portal.clickatell.com API-Key:',
				),
				new FieldDefinition(
					field: 'from',
					prompt: 'Please enter your sender number for two-way messaging (empty = one-way): ',
					optional: true,
				),
			],
		);
	}

	#[\Override]
	public function send(string $identifier, string $message) {
		try {
			$from = $this->getFrom();
		} catch (ConfigurationException) {
			$from = '';
		}
		$from = $from !== '' ? sprintf('&from=%s', urlencode($from)) : '';
		try {
			$response = $this->client->get(vsprintf('https://platform.clickatell.com/messages/http/send?apiKey=%s&to=%s&content=%s%s', [
				urlencode($this->getApikey()),
				urlencode($identifier),
				urlencode($message),
				$from,
			]));
		} catch (Exception $ex) {
			throw new MessageTransmissionException();
		}

		$body = (string)$response->getBody();
		if ($response->getStatusCode() !== 202) {
			throw new MessageTransmissionException($body);
		}
	}
}
