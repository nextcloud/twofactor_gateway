<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Command;

use OCA\TwoFactorGateway\Exception\InvalidProviderException;
use OCA\TwoFactorGateway\Exception\MessageTransmissionException;
use OCA\TwoFactorGateway\Provider\Gateway\Factory;
use OCA\TwoFactorGateway\Provider\Gateway\ITestMessageProvider;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Test extends Command {
	public function __construct(
		private IUserManager $userManager,
		private Factory $gatewayFactory,
	) {
		parent::__construct('twofactorauth:gateway:test');
		$this->setDescription('Send a test message through a gateway');

		$fqcnList = $this->gatewayFactory->getFqcnList();
		$gateways = [];
		foreach ($fqcnList as $fqcn) {
			$gateway = $this->gatewayFactory->get($fqcn);
			$gateways[$gateway->getProviderId()] = $gateway;
		}

		$this->addArgument(
			'gateway',
			InputArgument::REQUIRED,
			'The name of the gateway: ' . implode(', ', array_keys($gateways))
		);
		$this->addArgument(
			'identifier',
			InputArgument::REQUIRED,
			'The identifier of the recipient , e.g. phone number, user id, etc.'
		);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$gatewayName = $input->getArgument('gateway');
		$identifier = $this->normalizeIdentifier((string)$gatewayName, (string)$input->getArgument('identifier'));

		try {
			$gateway = $this->gatewayFactory->get($gatewayName);
			if (!$gateway->isComplete()) {
				$output->writeln("<error>Gateway $gatewayName is not configured</error>");
				return 1;
			}
		} catch (InvalidProviderException $e) {
			$output->writeln("<error>{$e->getMessage()}</error>");
			return 1;
		}

		try {
			$test = $gateway instanceof ITestMessageProvider
				? $gateway->createTestMessage()
				: ['message' => 'Two Factor Gateway test message', 'extra' => []];
		} catch (MessageTransmissionException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		}
		$message = $test['message'];

		$output->writeln('');
		$output->writeln('<info>════════════════════════════════════════════════════════════════</info>');
		$output->writeln('<info>  Two-Factor Gateway Test</info>');
		$output->writeln('<info>════════════════════════════════════════════════════════════════</info>');
		$output->writeln('');
		$output->writeln('  <comment>Gateway:</comment>     ' . $gatewayName);
		$output->writeln('  <comment>Recipient:</comment>   ' . $identifier);
		$output->writeln('  <comment>Message:</comment>     ' . $message);
		$output->writeln('');
		$output->writeln('<info>Sending message...</info>');

		try {
			$gateway->send($identifier, $message, $test['extra']);
		} catch (MessageTransmissionException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		}

		$output->writeln('');
		$output->writeln('<info>✓ Message successfully sent!</info>');
		$output->writeln('');

		return 0;
	}

	private function normalizeIdentifier(string $gatewayName, string $identifier): string {
		$identifier = trim($identifier);
		if ($gatewayName !== 'telegram') {
			return $identifier;
		}

		if ($identifier === '' || str_starts_with($identifier, '@') || str_starts_with($identifier, '+')) {
			return $identifier;
		}

		if (preg_match('/^-?\d+$/', $identifier) === 1) {
			return $identifier;
		}

		if (preg_match('/^[A-Za-z][A-Za-z0-9_]{2,}$/', $identifier) === 1) {
			return '@' . $identifier;
		}

		return $identifier;
	}
}
