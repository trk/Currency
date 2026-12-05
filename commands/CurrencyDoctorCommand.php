<?php

declare(strict_types=1);

namespace Totoglu\Currency\Commands;

use ProcessWire\Currency;
use ProcessWire\Entries;
use ProcessWire\Permission;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Entries\Entity\EntryItem;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

final class CurrencyDoctorCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('currency:doctor')
			->setDescription('Inspect Currency blueprints, RBAC permissions, frontend bundles, and storage health')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output structured JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$asJson = (bool) $input->getOption('json');

		try {
			$pw = ProcessWire::getCurrentInstance();
			if (!$pw instanceof ProcessWire || !$pw->modules->isInstalled('Currency')) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}
			$currency = Currency::instance($pw);
			if (!$currency instanceof Currency) {
				return $this->failCommand($output, $asJson, 'MODULE_NOT_INSTALLED', 'Currency module is not installed.');
			}

			$entries = Entries::instance($currency);
			if (!$entries instanceof Entries) {
				return $this->failCommand($output, $asJson, 'DEPENDENCY_MISSING', 'Entries module is not available.');
			}

			$registry = $entries->registry();
			$missingBlueprints = [];
			foreach (CurrencyBlueprints::allTypes() as $type) {
				if (!$registry->has($type)) {
					$missingBlueprints[] = $type;
				}
			}

			$missingPermissions = [];
			$permissionsApi = $currency->wire()->permissions;
			$sanitizer = $currency->wire()->sanitizer;
			foreach (CurrencyAccess::allPermissions() as $permName) {
				$perm = $permissionsApi->get('name=' . $sanitizer->selectorValue($permName));
				if (!$perm instanceof Permission || $perm->id <= 0 || $perm->name !== $permName) {
					$missingPermissions[] = $permName;
				}
			}

			$moduleRoot = dirname(__DIR__);
			$adminBundle = is_file($moduleRoot . '/dist/ProcessCurrency.js');
			$adminCss = is_file($moduleRoot . '/dist/Currency.css');

			$hasCurrencies = !in_array(CurrencyBlueprints::TYPE_CURRENCIES, $missingBlueprints, true);
			$hasHistory = !in_array(CurrencyBlueprints::TYPE_RATE_HISTORY, $missingBlueprints, true);

			$baseValid = true;
			$baseCode = '';
			$baseError = '';
			if (!$hasCurrencies) {
				$baseValid = false;
				$baseError = 'Missing currency-currencies blueprint.';
			} else {
				/** @var list<EntryItem> $baseItems */
				$baseItems = [];
				foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=10') as $candidate) {
					if ($candidate instanceof EntryItem && !$candidate->isNull() && !$candidate->isTrash()) {
						$baseItems[] = $candidate;
					}
				}
				if (count($baseItems) !== 1) {
					$baseValid = false;
					$baseError = count($baseItems) === 0
						? 'No active base currency entry found (is_base=1).'
						: sprintf('Expected exactly 1 base currency entry, found %d.', count($baseItems));
				} else {
					$baseItem = $baseItems[0];
					$baseCode = strtoupper(trim((string) $baseItem->getUnformatted('code')));
					if (!$baseItem->isPublished()) {
						$baseValid = false;
						$baseError = "Base currency '{$baseCode}' is not published.";
					} elseif ((string) $baseItem->getUnformatted('exchange_rate') !== '1.00000000') {
						$baseValid = false;
						$baseError = sprintf(
							"Base currency '%s' has invalid exchange_rate '%s' (expected '1.00000000').",
							$baseCode,
							(string) $baseItem->getUnformatted('exchange_rate')
						);
					}
				}
			}

			$healthy = $missingBlueprints === []
				&& $missingPermissions === []
				&& $adminBundle
				&& $adminCss
				&& $baseValid;

			$report = [
				'healthy' => $healthy,
				'missingBlueprints' => $missingBlueprints,
				'missingPermissions' => $missingPermissions,
				'baseCurrencyValid' => $baseValid,
				'baseCurrency' => $baseCode,
				'baseCurrencyError' => $baseError,
				'bundles' => [
					'adminWorkspaceJs' => $adminBundle,
					'adminWorkspaceCss' => $adminCss,
				],
				'counts' => [
					'activeCurrencies' => $hasCurrencies ? $entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES) : 0,
					'totalCurrencies' => $hasCurrencies ? $entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=unpublished') : 0,
					'historyRows' => $hasHistory ? $entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY) : 0,
				],
			];

			if ($asJson) {
				if (!$healthy) {
					$output->writeln((string) json_encode([
						'ok' => false,
						'error' => [
							'code' => 'UNHEALTHY',
							'message' => 'Currency detected configuration or bundle issues.',
						],
						'data' => $report,
					], JSON_UNESCAPED_SLASHES));

					return Command::FAILURE;
				}

				return $this->outputJsonSuccess($output, $report);
			}

			if ($healthy) {
				info('Currency health check passed.');

				return Command::SUCCESS;
			}

			error('Currency detected configuration or bundle issues.');
			if ($missingBlueprints !== []) {
				$output->writeln(' - Missing blueprints: ' . implode(', ', $missingBlueprints));
			}
			if ($missingPermissions !== []) {
				$output->writeln(' - Missing permissions: ' . implode(', ', $missingPermissions));
			}
			if (!$adminBundle) {
				$output->writeln(' - Missing bundle: dist/ProcessCurrency.js');
			}
			if (!$adminCss) {
				$output->writeln(' - Missing bundle: dist/Currency.css');
			}
			if ($baseError !== '') {
				$output->writeln(' - Base currency: ' . $baseError);
			}

			return Command::FAILURE;
		} catch (\Throwable $e) {
			return $this->failCommand($output, $asJson, 'DOCTOR_FAILED', $e->getMessage());
		}
	}
}
