<?php

declare(strict_types=1);

namespace Totoglu\Currency\Commands;

use ProcessWire\Currency;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use function Laravel\Prompts\info;

final class CurrencySyncCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('currency:sync')
			->setDescription('Synchronize Currency exchange rates from the configured or specified provider (ecb, tcmb, manual)')
			->addOption('provider', 'p', InputOption::VALUE_REQUIRED, 'Exchange rate provider key (ecb, tcmb, manual)')
			->addOption('date', 'd', InputOption::VALUE_REQUIRED, 'Optional effective date (YYYY-MM-DD)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fetch and validate rates without persisting changes')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output structured JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$asJson = (bool) $input->getOption('json');
		$dryRun = (bool) $input->getOption('dry-run');

		try {
			$pw = ProcessWire::getCurrentInstance();
			if (!$pw instanceof ProcessWire || !$pw->modules->isInstalled('Currency')) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}
			$currency = Currency::instance($pw);
			if (!$currency instanceof Currency) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}
			if ((bool) $pw->config->demo) {
				return $this->failCommand($output, $asJson, 'DEMO_MODE', 'Exchange rate sync is disabled in demo mode.');
			}

			$rawProvider = $input->getOption('provider');
			$provider = is_string($rawProvider) && trim($rawProvider) !== '' ? strtolower(trim($rawProvider)) : null;

			$rawDate = $input->getOption('date');
			$date = is_string($rawDate) && trim($rawDate) !== '' ? trim($rawDate) : null;

			$result = $currency->syncRates($provider, $date, $dryRun);

			if ($asJson) {
				return $this->outputJsonSuccess($output, ['dryRun' => $dryRun] + $result->toArray());
			}

			$prefix = $dryRun ? '[DRY RUN] ' : '';
			info(sprintf(
				'%sSynced %d currencies (%d history rows) from %s for %s (base %s).',
				$prefix,
				$result->updatedCount,
				$result->historyCount,
				strtoupper($result->provider),
				$result->effectiveDate,
				$result->baseCurrency
			));

			return Command::SUCCESS;
		} catch (\Throwable $e) {
			return $this->failCommand($output, $asJson, 'SYNC_FAILED', $e->getMessage());
		}
	}
}
