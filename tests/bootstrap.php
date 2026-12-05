<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

if (PHP_SAPI === 'cli') {
	@ini_set('memory_limit', '1G');
}

$moduleRoot = dirname(__DIR__);
$inertiaRoot = dirname($moduleRoot) . '/Inertia';
$workspaceRoot = dirname($moduleRoot) . '/React';
$entriesRoot = dirname($moduleRoot) . '/Entries';

if (is_dir($inertiaRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Inertia', $inertiaRoot . '/src/');
}
if (is_dir($workspaceRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\React', $workspaceRoot . '/src/');
}
if (is_dir($entriesRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Entries', $entriesRoot . '/src/');
}
if (is_dir($moduleRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Currency', $moduleRoot . '/src/');
}
if (is_dir($moduleRoot . '/commands')) {
	wire('classLoader')->addNamespace('Totoglu\\Currency\\Commands', $moduleRoot . '/commands/');
}

if (is_file($workspaceRoot . '/React.module.php')) {
	require_once $workspaceRoot . '/React.module.php';
}
if (is_file($entriesRoot . '/EntriesField.php')) {
	require_once $entriesRoot . '/EntriesField.php';
}
if (is_file($entriesRoot . '/Entries.module.php')) {
	require_once $entriesRoot . '/Entries.module.php';
}
require_once $moduleRoot . '/Currency.module.php';
require_once $moduleRoot . '/ProcessCurrency.module.php';

/**
 * Ensure `React`, `Entries`, and `Currency` are booted in memory for Pest tests.
 */
function bootCurrencyForTesting(): Currency
{
	$modules = wire('modules');

	$workspace = wire('react');
	if (!$workspace instanceof React) {
		$workspace = new React();
		wire($workspace);
		$workspace->wired();
		$workspace->init();
	}
	$modules->set('React', $workspace);
	wire()->fuel->set('react', $workspace);

	$entries = wire('entries');
	if (!$entries instanceof Entries) {
		$entries = new Entries();
		wire($entries);
		$entries->wired();
		$entries->init();
	} else {
		$entries->tableManager()->install();
		$entries->init();
	}
	$modules->set('Entries', $entries);

	$currency = wire('currency');
	if (!$currency instanceof Currency) {
		$currency = new Currency();
		wire($currency);
		$currency->wired();
		$currency->init();
	}
	$modules->set('Currency', $currency);
	wire()->fuel->set('currency', $currency);

	if (!$modules->isInstalled('ProcessCurrency')) {
		$proc = new ProcessCurrency();
		wire($proc);
		$proc->init();
		$modules->set('ProcessCurrency', $proc);
	}

	\Totoglu\Currency\Storage\CurrencyBlueprints::register($entries, true);
	\Totoglu\Currency\Storage\CurrencySeeds::seed($entries);
	$currency->resetState();

	return $currency;
}

bootCurrencyForTesting();
