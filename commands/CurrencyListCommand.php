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
use function Laravel\Prompts\table;

final class CurrencyListCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('currency:list')
			->setDescription('List configured Currency currencies, exchange rates, spreads, and base currency status')
			->addOption('all', 'a', InputOption::VALUE_NONE, 'Include inactive currencies')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output structured JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$asJson = (bool) $input->getOption('json');
		$includeAll = (bool) $input->getOption('all');

		try {
			$pw = ProcessWire::getCurrentInstance();
			if (!$pw instanceof ProcessWire || !$pw->modules->isInstalled('Currency')) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}
			$currency = Currency::instance($pw);
			if (!$currency instanceof Currency) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}

			$converter = $currency->converter();
			$defs = $includeAll ? $converter->allCurrencies() : $converter->activeCurrencies();
			$rows = [];
			foreach ($defs as $def) {
				$rows[] = $def->toArray();
			}

			if ($asJson) {
				$baseCode = '';
				try {
					$baseCode = $converter->baseCurrency()->code;
				} catch (\Throwable) {
				}

				return $this->outputJsonSuccess($output, [
					'baseCurrency' => $baseCode,
					'count' => count($rows),
					'currencies' => $rows,
				]);
			}

			$tableRows = [];
			foreach ($defs as $def) {
				$tableRows[] = [
					$def->code,
					$def->title,
					$def->symbol,
					(string) $def->minorUnits,
					$def->exchangeRate,
					$def->spreadPercent . '%',
					(string) $def->roundingIncrement,
					$def->rateSource,
					$def->isBase ? 'YES' : 'no',
					$def->isActive ? 'active' : 'inactive',
				];
			}

			table(
				['Code', 'Title', 'Symbol', 'Scale', 'Rate', 'Spread', 'Inc', 'Source', 'Base', 'Status'],
				$tableRows
			);

			return Command::SUCCESS;
		} catch (\Throwable $e) {
			return $this->failCommand($output, $asJson, 'LIST_FAILED', $e->getMessage());
		}
	}
}
