<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Rainer Dohmen <rdohmen@pensionmoselblick.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\XMPP;

use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\PhoneNumberMask;
use OCA\TwoFactorGateway\Provider\FieldDefinition;
use OCA\TwoFactorGateway\Provider\FieldExposure;
use OCA\TwoFactorGateway\Provider\Gateway\AGateway;
use OCA\TwoFactorGateway\Provider\Settings;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * @method string getSender()
 * @method static setSender(string $sender)
 * @method string getPassword()
 * @method static setPassword(string $password)
 * @method string getServer()
 * @method static setServer(string $server)
 * @method string getUsername()
 * @method static setUsername(string $username)
 * @method string getMethod()
 * @method static setMethod(string $method)
 */
class Gateway extends AGateway {
	public function __construct(
		public IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($appConfig);
	}

	#[\Override]
	public function createSettings(): Settings {
		return new Settings(
			name: 'XMPP',
			instructions: <<<HTML
				<p>In order to receive authentication codes via XMPP, your XMPP Server must support http requests (ask your admin).</p>
				<p>Enter your JID (XMPP address) to receive your verification code below.</p>
				HTML,
			fields: [
				new FieldDefinition(
					field: 'sender',
					prompt: 'Please enter your sender XMPP-JID:',
					exposure: FieldExposure::DELEGATED,
				),
				new FieldDefinition(
					field: 'password',
					prompt: 'Please enter your sender XMPP password:',
					exposure: FieldExposure::DELEGATED,
				),
				new FieldDefinition(
					field: 'server',
					prompt: 'Please enter full path to access REST/HTTP API:',
					exposure: FieldExposure::DELEGATED,
				),
				new FieldDefinition(
					field: 'username',
					prompt: 'XMPP username (derived from sender JID)',
					optional: true,
					exposure: FieldExposure::DELEGATED,
				),
				new FieldDefinition(
					field: 'method',
					prompt: 'Please enter 1 or 2 for XMPP sending option:',
					exposure: FieldExposure::DELEGATED,
				),
			],
		);
	}

	#[\Override]
	public function send(string $identifier, string $message, array $extra = []): void {
		$maskedIdentifier = PhoneNumberMask::maskIdentifier($identifier);
		$this->logger->debug('sending xmpp message to ' . $maskedIdentifier);

		$sender = $this->getSender();
		$password = $this->getPassword();
		$server = $this->getServer();
		$method = $this->getMethod();
		$user = $this->getUsername();
		$url = $server . $identifier;
		$from = $sender;

		if ($method === '1') {
			$from = $user;
		}
		if ($method === '2') {
			$from = $sender;
		}
		$this->logger->debug('Preparing XMPP request', [
			'recipient' => $maskedIdentifier,
			'method' => $method,
		]);

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($ch, CURLOPT_POST, 1);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $message);
		curl_setopt($ch, CURLOPT_USERPWD, $from . ':' . $password);
		curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/plain']);
		// curl does not throw: it returns false when it cannot connect, and an HTTP error is a normal answer.
		$response = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error = curl_error($ch);
		curl_close($ch);

		if ($response === false) {
			$this->logger->error('Could not reach the XMPP server', ['recipient' => $maskedIdentifier, 'error' => $error]);
			throw new MessageTransmissionException('Failed to reach the XMPP server');
		}
		if ($status < 200 || $status >= 300) {
			$this->logger->error('The XMPP server rejected the message', ['recipient' => $maskedIdentifier, 'status' => $status]);
			throw new MessageTransmissionException('XMPP server returned HTTP ' . $status);
		}
		$this->logger->debug('XMPP message to ' . $maskedIdentifier . ' sent');
	}

	#[\Override]
	public function cliConfigure(InputInterface $input, OutputInterface $output): int {
		$helper = new QuestionHelper();
		$settings = $this->getSettings();
		$fields = [];
		foreach ($settings->fields as $field) {
			$fields[$field->field] = $field;
		}
		$sender = '';
		$username = '';
		while (empty($sender) or substr_count($sender, '@') !== 1) {
			$senderQuestion = new Question($fields['sender']->prompt . ' ');
			$sender = $helper->ask($input, $output, $senderQuestion);
			if (empty($sender)) {
				$output->writeln('XMPP-JID must not be empty!');
			} elseif (substr_count($sender, '@') !== 1) {
				$output->writeln('XMPP-JID not valid!');
			} else {
				$username = explode('@', $sender)[0];
			}
		}
		$output->writeln("Using $sender as XMPP-JID.\nUsing $username as username.");
		$password = '';
		while (empty($password)) {
			$passwordQuestion = new Question($fields['password']->prompt . ' ');
			$password = $helper->ask($input, $output, $passwordQuestion);
			if (empty($password)) {
				$output->writeln('Password must not be empty!');
			}
		}
		$output->writeln('Password accepted.');
		$server = '';
		while (empty($server)) {
			$serverQuestion = new Question($fields['server']->prompt . ' ');
			$server = $helper->ask($input, $output, $serverQuestion);
			if (empty($server)) {
				$output->writeln('API path must not be empty!');
			}
		}
		$output->writeln("Using $server as full URL to access REST/HTTP API.");
		$method = 0;
		while (intval($method) < 1 or intval($method) > 2) {
			echo $fields['method']->prompt . PHP_EOL;
			echo "(1) prosody with mod_rest\n";
			echo "(2) prosody with mod_post_msg\n";
			$methodQuestion = new Question('Your choice: ');
			$method = $helper->ask($input, $output, $methodQuestion);
		}
		if ($method === '1') {
			$output->writeln('Using prosody with mod_rest as XMPP sending option.');
		} elseif ($method === '2') {
			$output->writeln('Using prosody with mod_post_msg as XMPP sending option.');
		}
		$output->writeln('XMPP Admin Configuration finished.');

		$this->setSender($sender);
		$this->setPassword($password);
		$this->setServer($server);
		$this->setUsername($username);
		$this->setMethod($method);
		return 0;
	}
}
