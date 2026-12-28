<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Command;

use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Exception\GatewayChangedException;
use OCA\TwoFactorGateway\Exception\GatewayPurgeException;
use OCA\TwoFactorGateway\Provider\Gateway\AGateway;
use OCA\TwoFactorGateway\Provider\Gateway\Factory;
use OCA\TwoFactorGateway\Service\GatewayPurgeImpact;
use OCA\TwoFactorGateway\Service\GatewayRemovalService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;

class Remove extends Command {
	/** @var AGateway[] */
	private array $gateways = [];

	public function __construct(
		private Factory $gatewayFactory,
		private GatewayRemovalService $gatewayRemovalService,
	) {
		parent::__construct('twofactorauth:gateway:remove');
		$this->setDescription('Remove a gateway: its instances, its configuration and the two-factor data of all users who set it up');

		$fqcnList = $this->gatewayFactory->getFqcnList();
		foreach ($fqcnList as $fqcn) {
			$gateway = $this->gatewayFactory->get($fqcn);
			$this->gateways[$gateway->getProviderId()] = $gateway;
		}

		$this->addArgument(
			'gateway',
			InputArgument::OPTIONAL,
			'The gateway id: ' . implode(', ', array_keys($this->gateways))
		);
		$this->addOption(
			'force',
			'f',
			InputOption::VALUE_NONE,
			'Remove without asking, even if users lose this second factor',
		);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$gatewayName = $this->resolveGateway($input, $output);
		if ($gatewayName === null) {
			return Command::FAILURE;
		}

		try {
			$shown = null;
			if (!$input->getOption('force')) {
				$shown = $this->gatewayRemovalService->inspectGateway($gatewayName);
				if (!$this->confirm($gatewayName, $shown, $input, $output)) {
					return Command::FAILURE;
				}
			}
			$removed = $this->gatewayRemovalService->removeGateway($gatewayName, $shown);
		} catch (GatewayBusyException|GatewayChangedException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		} catch (GatewayPurgeException $e) {
			$output->writeln("<error>Removing gateway $gatewayName failed during {$e->stage}. Nothing or only part of it was removed; check the log, then run the command again.</error>");
			return Command::FAILURE;
		}

		$output->writeln(sprintf(
			'Removed gateway %s. %d user(s) lost this second factor, setup data of %d more user(s) was deleted.',
			$gatewayName,
			count($removed->enabledUsers),
			count($removed->otherUsers),
		));
		return Command::SUCCESS;
	}

	private function resolveGateway(InputInterface $input, OutputInterface $output): ?string {
		$gatewayName = strtolower((string)$input->getArgument('gateway'));
		if (isset($this->gateways[$gatewayName])) {
			return $gatewayName;
		}
		if ($gatewayName !== '' || !$input->isInteractive() || $this->gateways === []) {
			$output->writeln('<error>Specify a valid gateway id.</error>');
			return null;
		}

		$labelsById = GatewayChoiceFormatter::gatewayLabels($this->gateways);
		$choice = new ChoiceQuestion('Please choose a provider:', array_values($labelsById));
		$selected = (new QuestionHelper())->ask($input, $output, $choice);
		$id = GatewayChoiceFormatter::resolveIdFromLabel($labelsById, (string)$selected);
		if ($id === null) {
			$output->writeln('<error>Invalid gateway selection.</error>');
		}
		return $id;
	}

	private function confirm(string $gatewayName, GatewayPurgeImpact $impact, InputInterface $input, OutputInterface $output): bool {
		if (!$impact->hasData()) {
			return true;
		}
		$output->writeln(sprintf(
			'<comment>This deletes %d instance(s) of %s and the setup data of %d user(s). %d user(s) use it as a second factor and will lose it; with enforced two-factor authentication they have to set up another one at their next login.</comment>',
			count($impact->instanceIds),
			$gatewayName,
			count($impact->otherUsers),
			count($impact->enabledUsers),
		));
		if (!$input->isInteractive()) {
			$output->writeln('<error>Not removed. Use --force to remove anyway.</error>');
			return false;
		}
		$question = new ConfirmationQuestion('Remove anyway? [y/N] ', false);
		if (!(new QuestionHelper())->ask($input, $output, $question)) {
			$output->writeln('Not removed.');
			return false;
		}
		return true;
	}
}
