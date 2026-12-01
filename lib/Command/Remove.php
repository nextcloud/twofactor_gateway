<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Christoph Wurst <christoph@winzerhof-wurst.at>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Command;

use OCA\TwoFactorGateway\Exception\GatewayBusyException;
use OCA\TwoFactorGateway\Provider\Gateway\AGateway;
use OCA\TwoFactorGateway\Provider\Gateway\Factory;
use OCA\TwoFactorGateway\Service\GatewayInstanceRegistry;
use OCA\TwoFactorGateway\Service\GatewayLock;
use OCA\TwoFactorGateway\Service\GatewayPurgeService;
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
		private GatewayPurgeService $gatewayPurgeService,
		private GatewayInstanceRegistry $gatewayInstanceRegistry,
		private GatewayLock $gatewayLock,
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
		$gatewayName = strtolower((string)$input->getArgument('gateway'));
		if (!array_key_exists($gatewayName, $this->gateways)) {
			$helper = new QuestionHelper();
			$labelsById = GatewayChoiceFormatter::gatewayLabels($this->gateways);
			$choiceQuestion = new ChoiceQuestion('Please choose a provider:', array_values($labelsById));
			$selectedLabel = $helper->ask($input, $output, $choiceQuestion);
			$selectedGatewayId = GatewayChoiceFormatter::resolveIdFromLabel($labelsById, (string)$selectedLabel);
			if ($selectedGatewayId === null) {
				$output->writeln('<error>Invalid gateway selection.</error>');
				return Command::FAILURE;
			}
			$gatewayName = $selectedGatewayId;
		}

		$shown = $this->counts($gatewayName);
		[$enabled, $others, $instances] = $shown;
		$force = (bool)$input->getOption('force');
		if (($enabled > 0 || $others > 0 || $instances > 0) && !$force) {
			$output->writeln("<comment>This deletes $instances instance(s) of $gatewayName and the setup data of $others user(s). $enabled user(s) use it as a second factor and will lose it; with enforced two-factor authentication they have to set up another one at their next login.</comment>");
			if (!$input->isInteractive()) {
				$output->writeln('<error>Not removed. Use --force to remove anyway.</error>');
				return Command::FAILURE;
			}
			$question = new ConfirmationQuestion('Remove anyway? [y/N] ', false);
			if (!(new QuestionHelper())->ask($input, $output, $question)) {
				$output->writeln('Not removed.');
				return Command::FAILURE;
			}
		}

		try {
			$removed = $this->gatewayLock->run($gatewayName, function () use ($gatewayName, $shown, $force): ?array {
				$current = $this->counts($gatewayName);
				// What the admin saw must still be true when the purge runs.
				if (!$force && $current !== $shown) {
					return null;
				}
				return [$this->gatewayPurgeService->purge($gatewayName), $current[1]];
			});
		} catch (GatewayBusyException) {
			$output->writeln('<error>Another change to this gateway is running. Please try again.</error>');
			return Command::FAILURE;
		} catch (\Throwable $e) {
			$output->writeln("<error>Removing gateway $gatewayName failed: {$e->getMessage()}. Nothing or only part of it was removed; check the log, then run the command again.</error>");
			return Command::FAILURE;
		}
		if ($removed === null) {
			$output->writeln('<error>The gateway changed meanwhile, nothing was removed. Run the command again.</error>');
			return Command::FAILURE;
		}
		$this->gatewayPurgeService->syncAfterPurge($gatewayName);
		$output->writeln("Removed gateway $gatewayName. {$removed[0]} user(s) lost this second factor, setup data of {$removed[1]} more user(s) was deleted.");
		return Command::SUCCESS;
	}

	/** @return array{int, int, int} users who use the gateway, other users with its data, its instances */
	private function counts(string $gatewayName): array {
		return [
			count($this->gatewayPurgeService->getEnabledUserIds($gatewayName)),
			count($this->gatewayPurgeService->getOtherUserIdsWithData($gatewayName)),
			$this->gatewayInstanceRegistry->countInstances($gatewayName),
		];
	}
}
