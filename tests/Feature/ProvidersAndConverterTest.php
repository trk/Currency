<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Feature;

use ProcessWire\Language;
use ProcessWire\Languages;
use ProcessWire\HookEvent;
use ProcessWire\ProcessCurrency;
use ProcessWire\SyncExchangeRatesTask;
use ProcessWire\User;
use ProcessWire\Users;
use ProcessWire\Currency;
use ProcessWire\Entries;
use ProcessWire\WireException;
use ProcessWire\WirePermissionException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Totoglu\Console\Scheduling\Event as ScheduleEvent;
use Totoglu\Currency\Commands\CurrencyDoctorCommand;
use Totoglu\Currency\Commands\CurrencyListCommand;
use Totoglu\Currency\Commands\CurrencySyncCommand;
use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Domain\CurrencySettings;
use Totoglu\Currency\Provider\EcbProvider;
use Totoglu\Currency\Provider\TcmbProvider;
use Totoglu\Currency\Service\CurrencyEntryGuard;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Storage\CurrencySeeds;
use Totoglu\Currency\Support\CurrencyWriteLock;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\HttpResponse;
use Totoglu\Currency\Value\Money;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Provider\EntriesDataProvider;
use Totoglu\React\Contract\ReactDataProviderInterface;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/schedule/SyncExchangeRatesTask.php';

/**
 * @var list<string> $currencyCreatedIds
 */
$currencyCreatedIds = [];

/**
 * @var array<string, true> $currencyInitialHistoryIds
 */
$currencyInitialHistoryIds = [];

/**
 * @var array<string, mixed> $currencySettingsSnapshot
 */
$currencySettingsSnapshot = [];

beforeEach(function () use (&$currencyCreatedIds, &$currencyInitialHistoryIds, &$currencySettingsSnapshot): void {
	$currency = bootCurrencyForTesting();
	$currency->setHttpTransport(null);
	$currencyCreatedIds = [];

	/** @var Entries $entries */
	$entries = wire('entries');
	$currencyInitialHistoryIds = [];
	foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all, limit=1000') as $histRow) {
		if ($histRow instanceof EntryItem && $histRow->id !== '') {
			$currencyInitialHistoryIds[$histRow->id] = true;
		}
	}

	$settingsRow = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$currencySettingsSnapshot = [];
	if ($settingsRow instanceof EntryItem && !$settingsRow->isNull()) {
		foreach ([
			'active_provider',
			'tcmb_rate_type',
			'auto_sync_enabled',
			'sync_interval_hours',
			'default_rounding_mode',
			'allow_visitor_override',
			'visitor_cookie_name',
			'visitor_cookie_days',
			'history_retention_days',
			'last_sync_at',
			'last_sync_provider',
			'last_sync_status',
		] as $fieldKey) {
			$currencySettingsSnapshot[$fieldKey] = $settingsRow->getUnformatted($fieldKey);
		}
	}
});

afterEach(function () use (&$currencyCreatedIds, &$currencyInitialHistoryIds, &$currencySettingsSnapshot): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	$currency->setHttpTransport(null);
	$currency->visitor()->clearActiveCurrency();

	/** @var Entries $entries */
	$entries = wire('entries');

	// Restore EUR as base first so newly created test currencies promoted to base can be deleted cleanly
	try {
		$currency->converter()->setBaseCurrency('EUR', false);
	} catch (\Throwable) {
	}

	foreach ($currencyCreatedIds as $id) {
		$item = $entries->get($id);
		if ($item !== null && !$item->isNull()) {
			$entries->delete($item);
		}
	}
	$currencyCreatedIds = [];

	$historyToDelete = [];
	foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all, limit=1000') as $histRow) {
		if ($histRow instanceof EntryItem && $histRow->id !== '' && !isset($currencyInitialHistoryIds[$histRow->id])) {
			$historyToDelete[] = $histRow;
		}
	}
	if ($historyToDelete !== []) {
		$entries->deleteMany($historyToDelete);
	}
	$currencyInitialHistoryIds = [];

	// Remove test-only custom providers from the Currency singleton
	$testProviderKeys = ['custom_fx', 'preserved_fx', 'lazy_fx', 'retry_fx', 'task_due_fx', 'task_fail_fx', 'lower_base_fx'];
	$modRef = new \ReflectionProperty($currency, 'customProviders');
	$modProviders = $modRef->getValue($currency);
	$removedProvider = false;
	if (is_array($modProviders)) {
		foreach ($testProviderKeys as $pKey) {
			if (array_key_exists($pKey, $modProviders)) {
				unset($modProviders[$pKey]);
				$removedProvider = true;
			}
		}
		if ($removedProvider) {
			$modRef->setValue($currency, $modProviders);
		}
	}
	if ($removedProvider) {
		CurrencyBlueprints::register($entries, true);
	}

	if ($currencySettingsSnapshot !== []) {
		$settingsRestore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($settingsRestore instanceof EntryItem && !$settingsRestore->isNull()) {
			$settingsRestore->of(false);
			foreach ($currencySettingsSnapshot as $k => $v) {
				$settingsRestore->set($k, $v);
			}
			$entries->save($settingsRestore);
		}
		$currencySettingsSnapshot = [];
	}

	// Restore starter rates on EUR, USD, GBP, TRY
	foreach ([
		'EUR' => ['exchange_rate' => '1.00000000', 'spread_percent' => '0.00', 'rounding_increment' => 1, 'rate_source' => 'auto'],
		'USD' => ['exchange_rate' => '1.08540000', 'spread_percent' => '0.00', 'rounding_increment' => 1, 'rate_source' => 'auto'],
		'GBP' => ['exchange_rate' => '0.85420000', 'spread_percent' => '0.00', 'rounding_increment' => 1, 'rate_source' => 'auto'],
		'TRY' => ['exchange_rate' => '37.41500000', 'spread_percent' => '0.00', 'rounding_increment' => 1, 'rate_source' => 'auto'],
	] as $code => $attrs) {
		$row = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ", code={$code}, include=all, limit=1");
		if ($row instanceof EntryItem && !$row->isNull()) {
			$row->of(false);
			foreach ($attrs as $k => $v) {
				$row->set($k, $v);
			}
			$entries->save($row);
		}
	}

	$currency->resetState();
	$entries->cache()->clearL1();
	gc_collect_cycles();
});

function createMockTransport(string $body, int $status = 200): HttpTransportInterface
{
	return new class ($body, $status) implements HttpTransportInterface {
		public string $lastUrl = '';

		public function __construct(
			private readonly string $body,
			private readonly int $status,
		) {
		}

		public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse
		{
			$this->lastUrl = $url;

			return new HttpResponse($this->status, ['content-type' => 'application/xml'], $this->body);
		}
	};
}

test('parses offline TCMB XML cleanly across rate columns, Unit=100 JPY, and cross bases', function (): void {
	$tcmbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Tarih_Date Tarih="20.11.2026" Date="11/20/2026" Bulten_No="2026/220">
	<Currency CrossOrder="0" Kod="USD" CurrencyCode="USD">
		<Unit>1</Unit>
		<ForexBuying>34.4000</ForexBuying>
		<ForexSelling>34.5000</ForexSelling>
		<BanknoteBuying>34.3500</BanknoteBuying>
		<BanknoteSelling>34.6000</BanknoteSelling>
	</Currency>
	<Currency CrossOrder="1" Kod="EUR" CurrencyCode="EUR">
		<Unit>1</Unit>
		<ForexBuying>37.3000</ForexBuying>
		<ForexSelling>37.9500</ForexSelling>
		<BanknoteBuying>37.2500</BanknoteBuying>
		<BanknoteSelling>38.0500</BanknoteSelling>
	</Currency>
	<Currency CrossOrder="4" Kod="JPY" CurrencyCode="JPY">
		<Unit>100</Unit>
		<ForexBuying>22.0000</ForexBuying>
		<ForexSelling>22.5000</ForexSelling>
	</Currency>
</Tarih_Date>
XML;

	$transport = createMockTransport($tcmbXml);

	// TRY base with forex_selling: 1 TRY = 1/34.5 USD, 1 TRY = 1/0.225 JPY = 4.44444444
	$tryProvider = new TcmbProvider($transport, 'forex_selling');
	$tryBatch = $tryProvider->fetchRates('TRY');
	expect($tryBatch->provider)->toBe('tcmb')
		->and($tryBatch->effectiveDate)->toBe('2026-11-20')
		->and($tryBatch->rateFor('TRY'))->toBe('1.00000000')
		->and($tryBatch->rateFor('USD'))->toBe('0.02898551')
		->and($tryBatch->rateFor('JPY'))->toBe('4.44444444');

	// EUR base cross-rate via TRY: 1 EUR = 37.95 TRY, 1 EUR = 37.95 / 34.50 = 1.10000000 USD
	$eurBatch = $tryProvider->fetchRates('EUR');
	expect($eurBatch->rateFor('EUR'))->toBe('1.00000000')
		->and($eurBatch->rateFor('TRY'))->toBe('37.95000000')
		->and($eurBatch->rateFor('USD'))->toBe('1.10000000');

	// Banknote buying rate column verification
	$banknoteBuying = new TcmbProvider($transport, 'banknote_buying');
	$bbBatch = $banknoteBuying->fetchRates('EUR');
	expect($bbBatch->rateFor('TRY'))->toBe('37.25000000');

	// XXE protection guard
	$xxeXml = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Tarih_Date/>';
	expect(fn() => $tryProvider->parseXml($xxeXml, 'EUR'))->toThrow(\RuntimeException::class);
});

test('parses offline ECB namespaced XML cleanly and computes cross rates', function (): void {
	$ecbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-20">
			<Cube currency="USD" rate="1.1000"/>
			<Cube currency="GBP" rate="0.8500"/>
			<Cube currency="CHF" rate="0.9350"/>
			<Cube currency="JPY" rate="165.00"/>
			<Cube currency="TRY" rate="37.4000"/>
		</Cube>
	</Cube>
</gesmes:Envelope>
XML;

	$provider = new EcbProvider(createMockTransport($ecbXml));
	$eurBatch = $provider->fetchRates('EUR');

	expect($eurBatch->provider)->toBe('ecb')
		->and($eurBatch->effectiveDate)->toBe('2026-11-20')
		->and($eurBatch->rateFor('EUR'))->toBe('1.00000000')
		->and($eurBatch->rateFor('USD'))->toBe('1.10000000')
		->and($eurBatch->rateFor('CHF'))->toBe('0.93500000')
		->and($eurBatch->rateFor('JPY'))->toBe('165.00000000');

	// USD base cross-rate: 1 USD = 1/1.10 = 0.90909091 EUR, 1 USD = 37.40/1.10 = 34.00000000 TRY
	$usdBatch = $provider->fetchRates('USD');
	expect($usdBatch->rateFor('USD'))->toBe('1.00000000')
		->and($usdBatch->rateFor('EUR'))->toBe('0.90909091')
		->and($usdBatch->rateFor('TRY'))->toBe('34.00000000');
});

test('synchronizes rates, converts with spread and increment rounding, and resolves historical FX lookups', function () use (&$currencyCreatedIds): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');

	// Create PEN with spread 2.00% and 0.05 PEN cash rounding increment (5 minor units)
	$stalePen = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=PEN, include=all');
	if ($stalePen instanceof EntryItem && $stalePen->id !== '' && !(bool) $stalePen->getUnformatted('is_base')) {
		$entries->delete($stalePen);
	}
	$pen = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'PEN',
		'title' => 'Peruvian Sol',
		'symbol' => 'S/',
		'minor_units' => 2,
		'exchange_rate' => '0.95000000',
		'spread_percent' => '2.00',
		'rounding_increment' => 5,
		'rate_source' => 'auto',
	]);
	$pen->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($pen);
	$currencyCreatedIds[] = $pen->id;

	// Create COP pinned as manual so ECB sync preserves manual override
	$staleCop = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=COP, include=all');
	if ($staleCop instanceof EntryItem && $staleCop->id !== '' && !(bool) $staleCop->getUnformatted('is_base')) {
		$entries->delete($staleCop);
	}
	$cop = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'COP',
		'title' => 'Colombian Peso',
		'symbol' => '$',
		'minor_units' => 2,
		'exchange_rate' => '4.00000000',
		'spread_percent' => '0.00',
		'rounding_increment' => 1,
		'rate_source' => 'manual',
	]);
	$cop->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($cop);
	$currencyCreatedIds[] = $cop->id;

	$ecbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-18">
			<Cube currency="USD" rate="1.1000"/>
			<Cube currency="GBP" rate="0.8500"/>
			<Cube currency="PEN" rate="0.9300"/>
			<Cube currency="TRY" rate="38.0000"/>
		</Cube>
	</Cube>
</gesmes:Envelope>
XML;

	$currency->setHttpTransport(createMockTransport($ecbXml));
	$sync = $currency->syncRates('ecb');

	expect($sync->provider)->toBe('ecb')
		->and($sync->baseCurrency)->toBe('EUR')
		->and($sync->effectiveDate)->toBe('2026-11-18')
		->and($sync->updatedCount)->toBeGreaterThanOrEqual(4)
		->and($sync->skippedCodes)->toContain('COP');

	// Verify COP manual override untouched while PEN updated to 0.93000000
	expect($currency->exchangeRate('EUR', 'COP'))->toBe('4.00000000')
		->and($currency->exchangeRate('EUR', 'PEN'))->toBe('0.93000000');

	// Spot conversion with spread + 0.05 rounding increment:
	// 100.00 EUR * 0.93 * 1.02 = 94.86 PEN -> rounded to nearest 0.05 = 94.85 PEN (9485 minor)
	$penRes = $currency->convert(Money::fromMajor('100.00', 'EUR'), 'PEN', null, true);
	expect($penRes->spreadApplied)->toBeTrue()
		->and($penRes->fxRate)->toBe('0.94860000')
		->and($penRes->converted->amountMinor)->toBe(9485)
		->and($penRes->converted->toMajorString())->toBe('94.85');

	// Spot conversion without spread: 100.00 EUR * 0.93 = 93.00 PEN
	$penMid = $currency->convert(Money::fromMajor('100.00', 'EUR'), 'PEN', null, false);
	expect($penMid->spreadApplied)->toBeFalse()
		->and($penMid->converted->amountMinor)->toBe(9300);

	// Insert earlier historical rate snapshot & verify historical lookup + prior-date fallback + cross-pair
	$currency->rateHistory()->record('EUR', 'USD', '1.05000000', 'ecb', '2026-11-10');
	$currency->rateHistory()->record('EUR', 'TRY', '36.75000000', 'ecb', '2026-11-10');

	expect($currency->exchangeRate('EUR', 'USD', '2026-11-10'))->toBe('1.05000000')
		->and($currency->exchangeRate('EUR', 'USD', '2026-11-12'))->toBe('1.05000000')
		->and($currency->exchangeRate('USD', 'TRY', '2026-11-12'))->toBe('35.00000000');

	$histConv = $currency->convert(Money::fromMajor('100.00', 'USD'), 'TRY', '2026-11-12', false);
	expect($histConv->converted->amountMinor)->toBe(350000)
		->and($histConv->effectiveDate)->toBe('2026-11-10');
});

test('formats money via intl NumberFormatter, manages visitor currency session/cookie, and executes CLI & DataProvider', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');

	$negUsd = Money::fromMajor('-1234.50', 'USD');
	$acct = $currency->format($negUsd, 'en_US', ['accounting' => true]);
	expect($acct)->toContain('$')
		->and($acct)->toContain('1,234.50')
		->and(str_starts_with($acct, '(') && str_ends_with($acct, ')'))->toBeTrue();

	$tlOverride = $currency->format(Money::fromMajor('1234.50', 'TRY'), 'en_US', ['symbol_override' => 'TL']);
	expect($tlOverride)->toContain('TL')
		->and($tlOverride)->toContain('1,234.50');

	// Visitor currency resolver
	/** @var Entries $entries */
	$entries = wire('entries');
	$settingsForVisitor = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	if ($settingsForVisitor instanceof EntryItem && !$settingsForVisitor->isNull()) {
		$settingsForVisitor->of(false);
		$settingsForVisitor->set('allow_visitor_override', 1);
		$settingsForVisitor->set('visitor_cookie_name', 'pw_currency');
		$entries->save($settingsForVisitor);
	}
	$currency->resetState();
	$currency->visitor()->clearActiveCurrency();

	expect($currency->activeCurrency())->toBe('EUR')
		->and($currency->setActiveCurrency('usd'))->toBe('USD')
		->and($currency->activeCurrency())->toBe('USD')
		->and(fn() => $currency->setActiveCurrency('ZZZ'))->toThrow(\InvalidArgumentException::class);

	// EntriesDataProvider currency-rate-history viewport & locked read-only guard
	$currency->rateHistory()->record('EUR', 'USD', '1.08540000', 'ecb', '2026-11-19');
	/** @var \ProcessWire\Users $users */
	$users = wire('users');
	$prevUser = wire('user');
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	if ($superuser instanceof \ProcessWire\User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}
	try {
		$provider = new EntriesDataProvider(CurrencyBlueprints::TYPE_RATE_HISTORY);
		wire($provider);
		expect($provider->isLocked())->toBeTrue();
		$pageResult = $provider->query(['search' => 'EUR/USD', 'limit' => 10]);
		expect($pageResult->total)->toBeGreaterThanOrEqual(1);
		$firstHistoryId = $pageResult->items[0]->id ?? '';
		$csvExport = $provider->export('csv', ['search' => 'EUR/USD']);
		expect(str_starts_with($csvExport['filename'], 'currency-rate-history-'))->toBeTrue()
			->and(str_ends_with($csvExport['filename'], '.csv'))->toBeTrue()
			->and($csvExport['body'])->toContain('EUR/USD');
		expect($provider->mutate(ReactDataProviderInterface::OP_DELETE, [$firstHistoryId]))->toBe(0);
	} finally {
		if ($prevUser instanceof \ProcessWire\User && $prevUser->id > 0) {
			$users->setCurrentUser($prevUser);
		}
	}

	// CLI commands
	$app = new Application('CurrencyTestCLI');
	$app->addCommands([
		new CurrencyDoctorCommand(),
		new CurrencyListCommand(),
		new CurrencySyncCommand(),
	]);

	$doctor = new CommandTester($app->find('currency:doctor'));
	expect($doctor->execute(['--json' => true]))->toBe(0);
	$doctorJson = json_decode($doctor->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($doctorJson['ok'] ?? false)->toBeTrue()
		->and($doctorJson['data']['healthy'] ?? false)->toBeTrue()
		->and($doctorJson['data']['missingBlueprints'] ?? null)->toBe([]);

	$list = new CommandTester($app->find('currency:list'));
	expect($list->execute(['--json' => true]))->toBe(0);
	$listJson = json_decode($list->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($listJson['ok'] ?? false)->toBeTrue()
		->and($listJson['data']['baseCurrency'] ?? '')->toBe('EUR');

	// Scheduled task executes cleanly with mocked transport
	$ecbXml = '<?xml version="1.0" encoding="UTF-8"?><gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref"><Cube><Cube time="2026-11-19"><Cube currency="USD" rate="1.0900"/></Cube></Cube></gesmes:Envelope>';
	$currency->setHttpTransport(createMockTransport($ecbXml));
	$syncCmd = new CommandTester($app->find('currency:sync'));
	expect($syncCmd->execute(['--provider' => 'ecb', '--json' => true]))->toBe(0);

	$task = new SyncExchangeRatesTask(wire());
	expect($task)->toBeInstanceOf(SyncExchangeRatesTask::class);

	// Downstream helper APIs: resolveAllowedCurrencies() and currencyOptions()
	expect($currency->resolveAllowedCurrencies())->toBe(['EUR', 'USD', 'GBP', 'TRY'])
		->and($currency->resolveAllowedCurrencies(['usd', 'INVALID', 'try', 'usd']))->toBe(['USD', 'TRY'])
		->and($currency->resolveAllowedCurrencies(['ZZZ']))->toBe(['EUR', 'USD', 'GBP', 'TRY']);

	$allOpts = $currency->currencyOptions();
	expect($allOpts)->toHaveKeys(['EUR', 'USD', 'GBP', 'TRY'])
		->and($allOpts['EUR'])->toBe('EUR — Euro (€)');

	$subOpts = $currency->currencyOptions(['gbp', 'eur', 'unknown']);
	expect(array_keys($subOpts))->toBe(['GBP', 'EUR'])
		->and($subOpts['GBP'])->toBe('GBP — British Pound (£)');
});

test('manual sync records history without overwriting auto/provider rate_source and skips pinned provider currencies on mismatch', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$snapshot = $settings instanceof EntryItem ? [
		'active_provider' => (string) $settings->getUnformatted('active_provider'),
		'last_sync_at' => (string) $settings->getUnformatted('last_sync_at'),
		'last_sync_provider' => (string) $settings->getUnformatted('last_sync_provider'),
		'last_sync_status' => (string) $settings->getUnformatted('last_sync_status'),
	] : [];

	try {
		// Pin TRY explicitly to 'tcmb' while USD & GBP remain 'auto'
		$tryItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=TRY, include=all, limit=1');
		expect($tryItem)->toBeInstanceOf(EntryItem::class);
		if ($tryItem instanceof EntryItem) {
			$tryItem->of(false);
			$tryItem->set('rate_source', 'tcmb');
			$entries->save($tryItem);
		}
		$currency->resetState();

		$manualSync = $currency->syncRates('manual');
		expect($manualSync->provider)->toBe('manual')
			->and($manualSync->historyCount)->toBeGreaterThanOrEqual(4)
			->and($manualSync->updatedCount)->toBe(0)
			->and($currency->converter()->findCurrency('USD', false)?->rateSource)->toBe('auto')
			->and($currency->converter()->findCurrency('GBP', false)?->rateSource)->toBe('auto')
			->and($currency->converter()->findCurrency('TRY', false)?->rateSource)->toBe('tcmb');

		$ecbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-20">
			<Cube currency="USD" rate="1.1200"/>
			<Cube currency="GBP" rate="0.8600"/>
			<Cube currency="TRY" rate="39.5000"/>
		</Cube>
	</Cube>
</gesmes:Envelope>
XML;

		$currency->setHttpTransport(createMockTransport($ecbXml));
		$firstSync = $currency->syncRates('ecb');
		expect($firstSync->provider)->toBe('ecb')
			->and($firstSync->updatedCount)->toBeGreaterThanOrEqual(2)
			->and($firstSync->skippedCodes)->toContain('TRY')
			->and($currency->exchangeRate('EUR', 'USD'))->toBe('1.12000000')
			->and($currency->exchangeRate('EUR', 'GBP'))->toBe('0.86000000')
			->and($currency->exchangeRate('EUR', 'TRY'))->toBe('37.41500000')
			->and($currency->converter()->findCurrency('USD', false)?->rateSource)->toBe('auto')
			->and($currency->converter()->findCurrency('TRY', false)?->rateSource)->toBe('tcmb')
			->and($currency->convert(Money::fromMajor('10.00', 'EUR'), 'USD')->provider)->toBe('ecb');

		$usdEntry = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
		expect($usdEntry)->toBeInstanceOf(EntryItem::class);
		$revCountBefore = $usdEntry instanceof EntryItem ? count($entries->revisions($usdEntry->id, 20)) : 0;

		$repeatSync = $currency->syncRates('ecb');
		expect($repeatSync->updatedCount)->toBeGreaterThanOrEqual(2);
		$revCountAfter = $usdEntry instanceof EntryItem ? count($entries->revisions($usdEntry->id, 20)) : 0;
		expect($revCountAfter)->toBe($revCountBefore);
	} finally {
		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && $snapshot !== []) {
			$restore->of(false);
			foreach ($snapshot as $k => $v) {
				$restore->set($k, $v);
			}
			$entries->save($restore);
		}
		$currency->resetState();
	}
});

test('synchronizes TCMB end-to-end across rate columns and resolves weekend and holiday 404 lookbacks', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$snapshot = $settings instanceof EntryItem ? [
		'active_provider' => (string) $settings->getUnformatted('active_provider'),
		'tcmb_rate_type' => (string) $settings->getUnformatted('tcmb_rate_type'),
		'last_sync_at' => (string) $settings->getUnformatted('last_sync_at'),
		'last_sync_provider' => (string) $settings->getUnformatted('last_sync_provider'),
		'last_sync_status' => (string) $settings->getUnformatted('last_sync_status'),
	] : [];

	$tcmbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Tarih_Date Tarih="20.11.2026" Date="11/20/2026" Bulten_No="2026/220">
	<Currency CrossOrder="0" Kod="USD" CurrencyCode="USD">
		<Unit>1</Unit>
		<ForexBuying>34.4000</ForexBuying>
		<ForexSelling>34.5000</ForexSelling>
		<BanknoteBuying>34.3500</BanknoteBuying>
		<BanknoteSelling>34.6000</BanknoteSelling>
	</Currency>
	<Currency CrossOrder="1" Kod="EUR" CurrencyCode="EUR">
		<Unit>1</Unit>
		<ForexBuying>37.8000</ForexBuying>
		<ForexSelling>37.9500</ForexSelling>
		<BanknoteBuying>37.7000</BanknoteBuying>
		<BanknoteSelling>38.1000</BanknoteSelling>
	</Currency>
	<Currency CrossOrder="2" Kod="GBP" CurrencyCode="GBP">
		<Unit>1</Unit>
		<ForexBuying>43.0000</ForexBuying>
		<ForexSelling>43.1250</ForexSelling>
		<BanknoteBuying>42.9000</BanknoteBuying>
		<BanknoteSelling>43.2500</BanknoteSelling>
	</Currency>
</Tarih_Date>
XML;

	try {
		if ($settings instanceof EntryItem) {
			$settings->of(false);
			$settings->set('active_provider', 'tcmb');
			$settings->set('tcmb_rate_type', 'forex_selling');
			$entries->save($settings);
		}
		$currency->resetState();
		$currency->setHttpTransport(createMockTransport($tcmbXml));

		$syncForex = $currency->syncRates();
		expect($syncForex->provider)->toBe('tcmb')
			->and($syncForex->updatedCount)->toBeGreaterThanOrEqual(3)
			->and($currency->settings()->lastSyncProvider)->toBe('tcmb')
			->and($currency->exchangeRate('EUR', 'USD'))->toBe('1.10000000')
			->and($currency->exchangeRate('EUR', 'TRY'))->toBe('37.95000000')
			->and($currency->converter()->findCurrency('USD', false)?->rateSource)->toBe('auto')
			->and($currency->convert(Money::fromMajor('10.00', 'EUR'), 'USD')->provider)->toBe('tcmb');

		$settingsReloaded = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($settingsReloaded instanceof EntryItem) {
			$settingsReloaded->of(false);
			$settingsReloaded->set('tcmb_rate_type', 'banknote_selling');
			$entries->save($settingsReloaded);
		}
		$currency->converter()->resetCache();
		$syncBanknote = $currency->syncRates();
		expect($syncBanknote->provider)->toBe('tcmb')
			->and($currency->exchangeRate('EUR', 'TRY'))->toBe('38.10000000');

		// Weekend Saturday 2026-11-21 skips directly to Friday 2026-11-20 in 1 HTTP call
		$weekendTransport = new class ($tcmbXml) implements HttpTransportInterface {
			/** @var list<string> */
			public array $requestedUrls = [];

			public function __construct(private readonly string $body)
			{
			}

			public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse
			{
				$this->requestedUrls[] = $url;

				return new HttpResponse(200, ['content-type' => 'application/xml'], $this->body);
			}
		};
		$weekendProvider = new TcmbProvider($weekendTransport);
		$weekendBatch = $weekendProvider->fetchRates('EUR', '2026-11-21');
		expect($weekendTransport->requestedUrls)->toBe(['https://www.tcmb.gov.tr/kurlar/202611/20112026.xml'])
			->and($weekendBatch->effectiveDate)->toBe('2026-11-20');

		// Holiday 404 lookback: Friday 20112026 returns 404, Thursday 19112026 returns 200
		$thursdayXml = str_replace(['20.11.2026', '11/20/2026'], ['19.11.2026', '11/19/2026'], $tcmbXml);
		$holidayTransport = new class ($thursdayXml) implements HttpTransportInterface {
			/** @var list<string> */
			public array $requestedUrls = [];

			public function __construct(private readonly string $body)
			{
			}

			public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse
			{
				$this->requestedUrls[] = $url;
				if (str_contains($url, '20112026.xml')) {
					return new HttpResponse(404, [], '');
				}

				return new HttpResponse(200, ['content-type' => 'application/xml'], $this->body);
			}
		};
		$holidayProvider = new TcmbProvider($holidayTransport);
		$holidayBatch = $holidayProvider->fetchRates('EUR', '2026-11-21');
		expect($holidayTransport->requestedUrls)->toBe([
			'https://www.tcmb.gov.tr/kurlar/202611/20112026.xml',
			'https://www.tcmb.gov.tr/kurlar/202611/19112026.xml',
		])->and($holidayBatch->effectiveDate)->toBe('2026-11-19');

		// Non-404 errors (e.g. HTTP 500) must fail immediately on the first attempt
		$errTransport = new class () implements HttpTransportInterface {
			/** @var list<string> */
			public array $requestedUrls = [];

			public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse
			{
				$this->requestedUrls[] = $url;

				return new HttpResponse(500, [], 'upstream failure');
			}
		};
		$errProvider = new TcmbProvider($errTransport);
		expect(fn() => $errProvider->fetchRates('EUR', '2026-11-20'))->toThrow(\RuntimeException::class)
			->and(count($errTransport->requestedUrls))->toBe(1);
	} finally {
		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && $snapshot !== []) {
			$restore->of(false);
			foreach ($snapshot as $k => $v) {
				$restore->set($k, $v);
			}
			$entries->save($restore);
		}
		$currency->resetState();
	}
});

test('routes ECB historical date lookups to 90-day archive and falls back to earlier business day', function (): void {
	$histXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-20">
			<Cube currency="USD" rate="1.1100"/>
		</Cube>
		<Cube time="2026-11-18">
			<Cube currency="USD" rate="1.0800"/>
		</Cube>
	</Cube>
</gesmes:Envelope>
XML;

	$transport = createMockTransport($histXml);
	$provider = new EcbProvider($transport);

	$fallback = $provider->fetchRates('EUR', '2026-11-19');
	expect($transport->lastUrl)->toBe(EcbProvider::DEFAULT_HISTORY_90D_URL)
		->and($fallback->effectiveDate)->toBe('2026-11-18')
		->and($fallback->rateFor('USD'))->toBe('1.08000000');

	$exact = $provider->fetchRates('EUR', '2026-11-20');
	expect($exact->effectiveDate)->toBe('2026-11-20')
		->and($exact->rateFor('USD'))->toBe('1.11000000');
});

test('supports custom ExchangeRateProviderInterface registration and persistence in settings and currencies', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$snapshot = $settings instanceof EntryItem ? [
		'active_provider' => (string) $settings->getUnformatted('active_provider'),
		'last_sync_at' => (string) $settings->getUnformatted('last_sync_at'),
		'last_sync_provider' => (string) $settings->getUnformatted('last_sync_provider'),
		'last_sync_status' => (string) $settings->getUnformatted('last_sync_status'),
	] : [];

	try {
		$customProvider = new class () implements ExchangeRateProviderInterface {
			public function key(): string
			{
				return 'custom_fx';
			}

			public function label(): string
			{
				return 'Custom FX Feed';
			}

			public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
			{
				return new ExchangeRateBatch(
					provider: $this->key(),
					baseCurrency: $baseCurrency,
					effectiveDate: $date ?? '2026-11-20',
					rates: [
						'USD' => '1.15000000',
						'GBP' => '0.88000000',
					],
				);
			}
		};

		$currency->registerExchangeRateProvider($customProvider);
		$sync = $currency->syncRates('custom_fx');

		expect($sync->provider)->toBe('custom_fx')
			->and($sync->updatedCount)->toBeGreaterThanOrEqual(2)
			->and($currency->settings()->lastSyncProvider)->toBe('custom_fx');

		$currency->resetState();
		$entries->cache()->clearL1();

		expect($currency->exchangeRate('EUR', 'USD'))->toBe('1.15000000')
			->and($currency->converter()->findCurrency('USD', false)?->rateSource)->toBe('auto');

		if ($settings instanceof EntryItem) {
			$settings->of(false);
			$settings->set('active_provider', 'custom_fx');
			$entries->save($settings);
		}
		expect(CurrencySettings::fromEntries($entries)->activeProvider)->toBe('custom_fx');
	} finally {
		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && $snapshot !== []) {
			$restore->of(false);
			foreach ($snapshot as $k => $v) {
				$restore->set($k, $v);
			}
			$entries->save($restore);
		}
		$currency->resetState();
	}
});

test('ProcessCurrency::executeSync handles JSON API calls, Inertia redirects with safe return_to, and sync errors', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$session = $wire->session;

	$origUser = $wire->user;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$snapshot = $settings instanceof EntryItem ? [
		'active_provider' => (string) $settings->getUnformatted('active_provider'),
		'last_sync_at' => (string) $settings->getUnformatted('last_sync_at'),
		'last_sync_provider' => (string) $settings->getUnformatted('last_sync_provider'),
		'last_sync_status' => (string) $settings->getUnformatted('last_sync_status'),
	] : [];

	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$origAccept = $_SERVER['HTTP_ACCEPT'] ?? null;
	$origInertia = $_SERVER['HTTP_X_INERTIA'] ?? null;

	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();

	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}

		$ecbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-20">
			<Cube currency="USD" rate="1.1350"/>
			<Cube currency="GBP" rate="0.8420"/>
			<Cube currency="TRY" rate="38.2500"/>
		</Cube>
	</Cube>
</gesmes:Envelope>
XML;
		$currency->setHttpTransport(createMockTransport($ecbXml));

		// 1. JSON POST via AdminProcessExecutor seam (inertiaFullPageAdmin must return true)
		$wire->input->setUrlSegment(1, 'sync');
		expect($proc->inertiaFullPageAdmin())->toBeTrue();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		unset($_SERVER['HTTP_X_INERTIA']);

		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'provider' => 'ecb',
		]);

		$jsonOut = $proc->___executeSync();
		$decoded = json_decode($jsonOut, true, 16, JSON_THROW_ON_ERROR);
		expect($decoded['ok'] ?? false)->toBeTrue()
			->and($decoded['data']['provider'] ?? '')->toBe('ecb')
			->and($decoded['data']['updatedCount'] ?? 0)->toBeGreaterThanOrEqual(3);

		// 2. JSON error response on invalid provider
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'provider' => 'unknown_fx',
		]);
		$errOut = $proc->___executeSync();
		$errDecoded = json_decode($errOut, true, 16, JSON_THROW_ON_ERROR);
		expect($errDecoded['ok'] ?? true)->toBeFalse()
			->and($errDecoded['error'] ?? '')->not->toBe('');

		// 3. Inertia redirect preserves safe same-module return_to (?ws=1) and blocks open redirects
		$_SERVER['HTTP_ACCEPT'] = 'text/html';
		$_SERVER['HTTP_X_INERTIA'] = 'true';
		$adminBase = $currency->adminUrl();
		$capturedRedirect = null;
		$hookId = $wire->addHookBefore('Session::redirect', static function (HookEvent $event) use (&$capturedRedirect): void {
			$capturedRedirect = (string) $event->arguments(0);
			$event->replace = true;
			$event->return = null;
		});

		try {
			$wire->input->post->setArray([
				$tokenName => $tokenValue,
				'provider' => 'ecb',
				'return_to' => $adminBase . '?ws=1',
			]);
			expect($proc->___executeSync())->toBe('')
				->and($capturedRedirect)->toBe($adminBase . '?ws=1');

			$capturedRedirect = null;
			$wire->input->post->setArray([
				$tokenName => $tokenValue,
				'provider' => 'ecb',
				'return_to' => 'https://evil.example/phish',
			]);
			expect($proc->___executeSync())->toBe('')
				->and($capturedRedirect)->toBe($adminBase);
		} finally {
			$wire->removeHook($hookId);
		}
	} finally {
		$wire->input->setUrlSegment(1, '');
		$wire->input->post->removeAll();
		if ($origMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $origMethod;
		}
		if ($origAccept === null) {
			unset($_SERVER['HTTP_ACCEPT']);
		} else {
			$_SERVER['HTTP_ACCEPT'] = $origAccept;
		}
		if ($origInertia === null) {
			unset($_SERVER['HTTP_X_INERTIA']);
		} else {
			$_SERVER['HTTP_X_INERTIA'] = $origInertia;
		}

		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && $snapshot !== []) {
			$restore->of(false);
			foreach ($snapshot as $k => $v) {
				$restore->set($k, $v);
			}
			$entries->save($restore);
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('preserves custom providers and HTTP transport across resetState(), preserves sort_order=0, invalidates cache on UUID delete(), honors 500-row export(), and formats large integers without float drift', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$database = $wire->database;

	// 1. resetState() preserves custom ExchangeRateProviderInterface and HttpTransportInterface
	$mockXml = '<?xml version="1.0" encoding="UTF-8"?><gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref"><Cube><Cube time="2026-11-20"><Cube currency="USD" rate="1.1111"/></Cube></Cube></gesmes:Envelope>';
	$mockTransport = createMockTransport($mockXml);
	$customProvider = new class () implements ExchangeRateProviderInterface {
		public function key(): string
		{
			return 'preserved_fx';
		}

		public function label(): string
		{
			return 'Preserved FX';
		}

		public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
		{
			return new ExchangeRateBatch('preserved_fx', $baseCurrency, '2026-11-20', ['USD' => '1.22220000']);
		}
	};

	$currency->setHttpTransport($mockTransport);
	$currency->registerExchangeRateProvider($customProvider);
	$currency->resetState();

	expect($currency->converter()->provider('preserved_fx')->fetchRates('EUR')->rateFor('USD'))->toBe('1.22220000')
		->and($currency->converter()->transport())->toBe($mockTransport);

	$currency->setHttpTransport(null);
	expect($currency->converter()->transport())->not->toBe($mockTransport);

	// 2. sort_order = 0 is preserved on hydrate AND UUID string delete($id) invalidates cache
	$staleMad = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=MAD, include=all');
	if ($staleMad instanceof EntryItem && $staleMad->id !== '' && !(bool) $staleMad->getUnformatted('is_base')) {
		$entries->delete($staleMad);
	}
	$zeroItem = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'MAD',
		'title' => 'Moroccan Dirham',
		'symbol' => 'MAD',
		'minor_units' => 2,
		'exchange_rate' => '10.50000000',
		'sort_order' => 0,
	]);
	$zeroItem->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($zeroItem);
	$currencyCreatedIds[] = $zeroItem->id;
	$currency->resetState();

	$hydrated = $currency->converter()->findCurrency('MAD', false);
	expect($hydrated)->not->toBeNull()
		->and($hydrated?->sortOrder)->toBe(0);

	// Warm converter cache, then delete via UUID string -> cache must clear immediately
	$entries->delete($zeroItem->id);
	$currencyCreatedIds = [];
	expect($currency->converter()->findCurrency('MAD', false))->toBeNull();

	// 3. RateHistoryRepository idempotent batch upsert, pagination, retention pruning, and EntriesDataProvider export
	$prevUser = $wire->user;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$repo = $currency->rateHistory();

	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		$recentDate = (new \DateTimeImmutable('-5 days'))->format('Y-m-d');
		$expiredDate = (new \DateTimeImmutable('-400 days'))->format('Y-m-d');
		$ratesMap = [];
		for ($i = 0; $i < 10; $i++) {
			$c2 = chr(65 + $i);
			$ratesMap['QA' . $c2] = '1.00000000';
		}
		$recorded = $repo->recordBatch(new ExchangeRateBatch('test_cap', 'EUR', $recentDate, $ratesMap));
		expect($recorded)->toBe(10);

		// Re-recording the same batch updates existing entries idempotently without duplicating rows
		$updatedRatesMap = $ratesMap;
		$updatedRatesMap['QAA'] = '1.25000000';
		expect($repo->recordBatch(new ExchangeRateBatch('test_cap', 'EUR', $recentDate, $updatedRatesMap)))->toBe(10);
		$qaaRate = $repo->findRateOnOrBefore('EUR', 'QAA', $recentDate, 'test_cap');
		expect($qaaRate['rateDecimal'] ?? null)->toBe('1.25000000');

		// Record expired snapshot and confirm pruneOlderThan() removes it cleanly
		$repo->record('EUR', 'QZZ', '2.00000000', 'test_cap', $expiredDate);
		expect($entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', provider=test_cap, include=all'))->toBe(11)
			->and($repo->pruneOlderThan(365))->toBeGreaterThanOrEqual(1)
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', provider=test_cap, include=all'))->toBe(10);

		$provider = new EntriesDataProvider(CurrencyBlueprints::TYPE_RATE_HISTORY);
		wire($provider);
		$paged = $provider->query(['fieldFilters' => ['provider' => 'test_cap'], 'limit' => 5]);
		expect($paged->limit)->toBe(5)
			->and(count($paged->items))->toBe(5)
			->and($paged->total)->toBe(10);

		$exported = $provider->export('json', ['fieldFilters' => ['provider' => 'test_cap']]);
		$exportedRows = json_decode($exported['body'], true, 16, JSON_THROW_ON_ERROR);
		expect(is_array($exportedRows) ? count($exportedRows) : 0)->toBe(10);
	} finally {
		$toDelete = [];
		foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', provider=test_cap, include=all, limit=100') as $rowItem) {
			if ($rowItem instanceof EntryItem && $rowItem->id !== '') {
				$toDelete[] = $rowItem->id;
			}
		}
		if ($toDelete !== []) {
			$entries->deleteMany($toDelete);
		}
		if ($prevUser instanceof User && $prevUser->id > 0) {
			$users->setCurrentUser($prevUser);
		}
	}

	// 4. MoneyFormatter fallback preserves >2^53 integer minor amounts without float precision loss
	$fallbackMethod = new \ReflectionMethod($currency->formatter(), 'formatFallback');
	$bigJpy = Money::fromMinor(9_007_199_254_740_993, 'JPY', 0);
	$formattedBig = (string) $fallbackMethod->invoke($currency->formatter(), $bigJpy, '¥', true);
	expect($formattedBig)->toBe('¥9,007,199,254,740,993');

	// 5. Public MoneyFormatter::format() bypasses Intl float coercion above 2^53 minor units
	expect($currency->format($bigJpy, 'en_US'))->toBe('¥9,007,199,254,740,993');

	// 6. Identity conversions validate non-empty target dates strictly before short-circuiting
	$eurTen = Money::fromMajor('10.00', 'EUR', 2);
	expect(static fn () => $currency->converter()->convert($eurTen, 'EUR', 'not-a-date'))
		->toThrow(\InvalidArgumentException::class);
	expect(static fn () => $currency->exchangeRate('EUR', 'EUR', '2026-02-30'))
		->toThrow(\InvalidArgumentException::class);

	// 7. TcmbProvider::parseXml() rejects impossible rollover dates and falls back cleanly
	$rolloverTcmbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Tarih_Date Tarih="45.13.2026" Date="13/45/2026" Bulten_No="2026/999">
	<Currency CrossOrder="0" Kod="USD" CurrencyCode="USD">
		<Unit>1</Unit>
		<ForexBuying>34.4000</ForexBuying>
		<ForexSelling>34.5000</ForexSelling>
	</Currency>
</Tarih_Date>
XML;
	$tcmbProvider = new TcmbProvider(createMockTransport($rolloverTcmbXml), 'forex_selling');
	$rolloverBatch = $tcmbProvider->parseXml($rolloverTcmbXml, 'TRY', '2026-11-20');
	expect($rolloverBatch->effectiveDate)->toBe('2026-11-20');

	// 8. Predated ECB request throws instead of returning newer future dates; TCMB custom URL validates date and skips sub-scale/sci-notation nodes
	$recentEcbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2026-11-20"><Cube currency="USD" rate="1.1000"/></Cube>
	</Cube>
</gesmes:Envelope>
XML;
	expect(static fn () => (new EcbProvider(createMockTransport($recentEcbXml)))->parseXml($recentEcbXml, 'EUR', '2020-01-15'))
		->toThrow(\RuntimeException::class);

	$tcmbCustomUrlProvider = new TcmbProvider(createMockTransport($rolloverTcmbXml), 'forex_selling', 'https://rates.example.com/today.xml');
	expect(static fn () => $tcmbCustomUrlProvider->fetchRates('TRY', '2026-02-30'))
		->toThrow(\InvalidArgumentException::class);

	$sciTcmbXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Tarih_Date Date="11/20/2026" Bulten_No="2026/1">
	<Currency Kod="USD" CurrencyCode="USD"><Unit>1</Unit><ForexSelling>35.0000</ForexSelling></Currency>
	<Currency Kod="GBP" CurrencyCode="GBP"><Unit>1</Unit><ForexSelling>1e-20</ForexSelling></Currency>
</Tarih_Date>
XML;
	$sciBatch = $tcmbCustomUrlProvider->parseXml($sciTcmbXml, 'TRY');
	expect($sciBatch->rateFor('USD'))->toBe('0.02857143')
		->and($sciBatch->rateFor('GBP'))->toBeNull();

	// 9. ManualProvider validates non-empty date strings strictly
	expect(static fn () => $currency->converter()->provider('manual')->fetchRates('EUR', '2026-02-30'))
		->toThrow(\InvalidArgumentException::class);

	// 10. Historical backfill syncRates() records history without overwriting live spot rates or last_sync_at
	$settingsEntry = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$prevSyncAt = (string) ($settingsEntry->getUnformatted('last_sync_at') ?? '');
	$usdEntry = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
	$prevUsdRate = $usdEntry instanceof EntryItem ? (string) $usdEntry->getUnformatted('exchange_rate') : '';
	try {
		$backfillXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
	<Cube>
		<Cube time="2025-01-15"><Cube currency="USD" rate="1.0350"/></Cube>
	</Cube>
</gesmes:Envelope>
XML;
		$currency->setHttpTransport(createMockTransport($backfillXml));
		$backfillResult = $currency->syncRates('ecb', '2025-01-15');
		expect($backfillResult->effectiveDate)->toBe('2025-01-15')
			->and($backfillResult->updatedCount)->toBe(0)
			->and($backfillResult->historyCount)->toBeGreaterThanOrEqual(2);

		$entries->cache()->clearL1();
		$currency->resetState();
		$usdAfterBackfill = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
		$settingsAfterBackfill = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($usdAfterBackfill instanceof EntryItem && $prevUsdRate !== '') {
			expect((string) $usdAfterBackfill->getUnformatted('exchange_rate'))->toBe($prevUsdRate);
		}
		expect((string) ($settingsAfterBackfill->getUnformatted('last_sync_at') ?? ''))->toBe($prevSyncAt);
	} finally {
		$histDel = [];
		foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', effective_date=2025-01-15, include=all, limit=100') as $h) {
			if ($h instanceof EntryItem && $h->id !== '') {
				$histDel[] = $h->id;
			}
		}
		if ($histDel !== []) {
			$entries->deleteMany($histDel);
		}
		$currency->setHttpTransport(null);
	}
});

test('CurrencyWriteLock branches cleanly across mysql, pgsql, and sqlite dialects with re-entrancy', function (): void {
	// 1. MySQL: GET_LOCK -> transaction -> inner re-entrancy skips lock -> RELEASE_LOCK
	$mysqlSql = [];
	$mysqlTxCalls = 0;
	$res = CurrencyWriteLock::executeForDialect(
		'mysql',
		'pw_cur_write_test',
		static function (callable $fn) use (&$mysqlTxCalls): mixed {
			$mysqlTxCalls++;

			return $fn();
		},
		static function (string $sql, array $params) use (&$mysqlSql): mixed {
			$mysqlSql[] = [$sql, $params];

			return str_starts_with($sql, 'SELECT GET_LOCK') ? 1 : null;
		},
		static function (): string {
			return CurrencyWriteLock::executeForDialect(
				'mysql',
				'pw_cur_write_test',
				static function (callable $fn): mixed {
					throw new \RuntimeException('Nested MySQL lock should not re-enter transaction.');
				},
				static function (string $sql, array $params): mixed {
					throw new \RuntimeException('Nested MySQL lock should not re-execute SQL: ' . $sql);
				},
				static fn(): string => 'nested-ok',
				'test-mysql-nested'
			);
		},
		'test-mysql-nested'
	);
	expect($res)->toBe('nested-ok')
		->and($mysqlTxCalls)->toBe(1)
		->and(count($mysqlSql))->toBe(2)
		->and($mysqlSql[0][0])->toStartWith('SELECT GET_LOCK')
		->and($mysqlSql[1][0])->toStartWith('DO RELEASE_LOCK');

	expect(static fn() => CurrencyWriteLock::executeForDialect(
		'mysql',
		'pw_cur_write_timeout',
		static fn(callable $fn): mixed => $fn(),
		static fn(string $sql, array $params): int => 0,
		static fn(): string => 'unreachable'
	))->toThrow(\RuntimeException::class);

	// 2. PostgreSQL: pg_advisory_xact_lock inside transaction, never GET_LOCK
	$pgsqlSql = [];
	$pgsqlEvents = [];
	$pgRes = CurrencyWriteLock::executeForDialect(
		'pgsql',
		'pw_cur_write_pg',
		static function (callable $fn) use (&$pgsqlEvents): mixed {
			$pgsqlEvents[] = 'tx_begin';
			$out = $fn();
			$pgsqlEvents[] = 'tx_end';

			return $out;
		},
		static function (string $sql, array $params) use (&$pgsqlSql, &$pgsqlEvents): null {
			$pgsqlSql[] = $sql;
			$pgsqlEvents[] = 'lock';

			return null;
		},
		static function () use (&$pgsqlEvents): string {
			$pgsqlEvents[] = 'work';

			return 'pg-ok';
		}
	);
	expect($pgRes)->toBe('pg-ok')
		->and($pgsqlSql)->toBe(['SELECT pg_advisory_xact_lock(hashtext(:lock_name))'])
		->and($pgsqlEvents)->toBe(['tx_begin', 'lock', 'work', 'tx_end']);

	// 3. SQLite: transaction only, zero advisory-lock queries
	$sqliteSql = [];
	$sqliteTxCalls = 0;
	$sqRes = CurrencyWriteLock::executeForDialect(
		'sqlite',
		'pw_cur_write_sqlite',
		static function (callable $fn) use (&$sqliteTxCalls): mixed {
			$sqliteTxCalls++;

			return $fn();
		},
		static function (string $sql, array $params) use (&$sqliteSql): null {
			$sqliteSql[] = $sql;

			return null;
		},
		static fn(): string => 'sqlite-ok'
	);
	expect($sqRes)->toBe('sqlite-ok')
		->and($sqliteTxCalls)->toBe(1)
		->and($sqliteSql)->toBe([]);
});

test('Converter rejects future sync dates, avoids duplicate revisions on non-base restore, keeps provider blueprints lazy, and supports --dry-run CLI', function (): void {
	$wire = wire();
	$currency = bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$origUser = $users->getCurrentUser();
	$su = $users->find('roles=superuser, include=all, sort=id')->first();

	$tempItem = null;
	$blueprintHookId = '';
	try {
		if ($su instanceof User && $su->id > 0) {
			$users->setCurrentUser($su);
		}

		// 1. Future effective dates throw \InvalidArgumentException and write zero history rows
		$beforeFutureCount = $entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', effective_date=2099-01-01, include=all');
		expect(static fn() => $currency->syncRates('manual', '2099-01-01'))
			->toThrow(\InvalidArgumentException::class)
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', effective_date=2099-01-01, include=all'))
			->toBe($beforeFutureCount);

		// 2. Ordinary non-base currency revision restore does not create a duplicate extra revision
		$tempCode = 'QRR';
		$stale = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=' . $tempCode . ', include=all');
		if ($stale instanceof EntryItem && $stale->id !== '') {
			$entries->delete($stale->id);
		}
		$tempItem = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => $tempCode,
			'title' => 'Revision Initial Title',
			'symbol' => '¤',
			'minor_units' => 2,
			'exchange_rate' => '1.75000000',
			'spread_percent' => '0.00',
			'rounding_increment' => 1,
			'rate_source' => 'manual',
			'is_base' => 0,
			'sort_order' => 150,
		]);
		$tempItem->status = EntryItem::STATUS_PUBLISHED;
		expect($entries->save($tempItem))->toBeTrue();

		$tempItem->of(false);
		$tempItem->set('title', 'Revision Edited Title');
		expect($entries->save($tempItem))->toBeTrue();

		$revsBefore = $entries->revisions($tempItem->id, 20);
		expect(count($revsBefore))->toBeGreaterThanOrEqual(1);
		$firstRev = end($revsBefore);
		expect($firstRev)->toBeInstanceOf(EntryItem::class);
		$revId = $firstRev instanceof EntryItem ? $firstRev->id : '';

		$restored = $entries->restoreRevision($tempItem->id, $revId);
		expect($restored)->toBeInstanceOf(EntryItem::class)
			->and((string) $restored?->getUnformatted('title'))->toBe('Revision Initial Title');
		$revsAfter = $entries->revisions($tempItem->id, 20);
		expect(count($revsAfter))->toBe(count($revsBefore) + 1);

		// 3. registerExchangeRateProvider() stays lazy before blueprints are materialized
		CurrencyBlueprints::forgetRegistered($entries);
		foreach (CurrencyBlueprints::allTypes() as $bpType) {
			$entries->registry()->unregister($bpType);
		}
		CurrencyBlueprints::registerLazyResolvers($entries);

		$compileCalls = 0;
		$blueprintHookId = $wire->addHookBefore('Currency::resolveBlueprint', static function () use (&$compileCalls): void {
			$compileCalls++;
		});

		$lazyProvider = new class () implements ExchangeRateProviderInterface {
			public function key(): string
			{
				return 'lazy_fx';
			}

			public function label(): string
			{
				return 'Lazy FX Feed';
			}

			public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
			{
				return new ExchangeRateBatch($this->key(), $baseCurrency, $date ?? date('Y-m-d'), ['USD' => '1.12000000']);
			}
		};
		$currency->registerExchangeRateProvider($lazyProvider);
		expect($compileCalls)->toBe(0)
			->and(CurrencyBlueprints::isRegistered($entries))->toBeFalse();

		$settingsBp = $entries->registry()->get(CurrencyBlueprints::TYPE_SETTINGS);
		expect($compileCalls)->toBeGreaterThanOrEqual(1)
			->and(CurrencyBlueprints::isRegistered($entries))->toBeTrue()
			->and(array_keys($settingsBp?->getField('active_provider')?->options ?? []))->toContain('lazy_fx');

		// 4. CLI currency:sync --provider=manual --dry-run --json writes zero history rows
		$beforeHistTotal = $entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all');
		$cmd = new CurrencySyncCommand();
		$out = new \Symfony\Component\Console\Output\BufferedOutput();
		$exitCode = $cmd->run(
			new \Symfony\Component\Console\Input\ArrayInput([
				'--provider' => 'manual',
				'--dry-run' => true,
				'--json' => true,
			]),
			$out
		);
		$json = json_decode(trim($out->fetch()), true, 16, JSON_THROW_ON_ERROR);
		$afterHistTotal = $entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all');

		expect($exitCode)->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
			->and($json['ok'] ?? false)->toBeTrue()
			->and($json['data']['dryRun'] ?? false)->toBeTrue()
			->and(count($json['data']['rates'] ?? []))->toBeGreaterThanOrEqual(3)
			->and($afterHistTotal)->toBe($beforeHistTotal);
	} finally {
		if ($blueprintHookId !== '') {
			$wire->removeHook($blueprintHookId);
		}
		if ($tempItem instanceof EntryItem && $tempItem->id !== '') {
			try {
				$entries->delete($tempItem->id);
			} catch (\Throwable) {
			}
		}
		CurrencyBlueprints::registerLazyResolvers($entries);
		CurrencyBlueprints::register($entries, true);
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('CurrencyEntryGuard unifies CurrencySettings::fromEntries() and currency entry normalization/hydration', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	$settingsItem = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settingsItem)->toBeInstanceOf(EntryItem::class);
	if (!$settingsItem instanceof EntryItem || $settingsItem->isNull()) {
		return;
	}

	$snapshot = [];
	foreach ([
		'active_provider',
		'tcmb_rate_type',
		'sync_interval_hours',
		'visitor_cookie_name',
		'visitor_cookie_days',
		'history_retention_days',
		'allow_visitor_override',
	] as $field) {
		$snapshot[$field] = $settingsItem->getUnformatted($field);
	}

	try {
		// Upper bounds and whitespace normalization match between save guard and CurrencySettings::fromEntries()
		$settingsItem->of(false);
		$settingsItem->set('tcmb_rate_type', '  BANKNOTE_BUYING  ');
		$settingsItem->set('sync_interval_hours', 999);
		$settingsItem->set('visitor_cookie_days', 999);
		$settingsItem->set('history_retention_days', 9999);
		$entries->save($settingsItem);

		$entries->cache()->clearL1();
		$currency->resetState();
		$upperSettings = CurrencySettings::fromEntries($entries);
		expect($upperSettings->tcmbRateType)->toBe('banknote_buying')
			->and($upperSettings->syncIntervalHours)->toBe(168)
			->and($upperSettings->visitorCookieDays)->toBe(365)
			->and($upperSettings->historyRetentionDays)->toBe(3650);

		// Lower bounds match across CurrencyEntryGuard and CurrencySettings::fromEntries()
		$reloadLower = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		expect($reloadLower)->toBeInstanceOf(EntryItem::class);
		if ($reloadLower instanceof EntryItem) {
			$reloadLower->of(false);
			$reloadLower->set('sync_interval_hours', 0);
			$reloadLower->set('visitor_cookie_days', 0);
			$reloadLower->set('history_retention_days', -5);
			$entries->save($reloadLower);
		}

		$entries->cache()->clearL1();
		$currency->resetState();
		$lowerSettings = CurrencySettings::fromEntries($entries);
		expect($lowerSettings->syncIntervalHours)->toBe(1)
			->and($lowerSettings->visitorCookieDays)->toBe(1)
			->and($lowerSettings->historyRetentionDays)->toBe(0);

		// Direct static helper defaults & sanitization parity
		expect(CurrencyEntryGuard::normalizeSyncIntervalHours(null))->toBe(24)
			->and(CurrencyEntryGuard::normalizeSyncIntervalHours(''))->toBe(24)
			->and(CurrencyEntryGuard::normalizeVisitorCookieDays(null))->toBe(30)
			->and(CurrencyEntryGuard::normalizeVisitorCookieDays(''))->toBe(30)
			->and(CurrencyEntryGuard::normalizeHistoryRetentionDays(null))->toBe(365)
			->and(CurrencyEntryGuard::normalizeHistoryRetentionDays(''))->toBe(365)
			->and(CurrencyEntryGuard::normalizeVisitorCookieName('bad cookie!', true, true))->toBe('pw_currency');

		// Currency entry normalization and hydration share minor_units, spread_percent, and rounding_increment bounds
		$staleZzu = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZZU, include=all');
		if ($staleZzu instanceof EntryItem && $staleZzu->id !== '' && !(bool) $staleZzu->getUnformatted('is_base')) {
			$entries->delete($staleZzu);
		}
		$item = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'zzu',
			'title' => 'Guard Parity Unit',
			'minor_units' => 99,
			'exchange_rate' => '1.25',
			'spread_percent' => '2.5',
			'rounding_increment' => 99999,
			'rate_source' => 'manual',
			'sort_order' => 120,
		]);
		$item->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($item);
		$currencyCreatedIds[] = $item->id;

		$currency->resetState();
		$def = $currency->converter()->findCurrency('ZZU', false);
		expect($def)->not->toBeNull()
			->and($def?->minorUnits)->toBe(8)
			->and($def?->exchangeRate)->toBe('1.25000000')
			->and($def?->spreadPercent)->toBe('2.50')
			->and($def?->roundingIncrement)->toBe(10000);
	} finally {
		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && !$restore->isNull()) {
			$restore->of(false);
			foreach ($snapshot as $field => $val) {
				$restore->set($field, $val);
			}
			$entries->save($restore);
		}
		$entries->cache()->clearL1();
		$currency->resetState();
	}
});

test('CurrencyRateSyncService::syncRates() resets updatedCount, historyCount, and skippedCodes on Entries transaction retry', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	$settingsItem = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settingsItem)->toBeInstanceOf(EntryItem::class);
	if (!$settingsItem instanceof EntryItem || $settingsItem->isNull()) {
		return;
	}

	$settingsSnapshot = [
		'last_sync_at' => $settingsItem->getUnformatted('last_sync_at'),
		'last_sync_provider' => $settingsItem->getUnformatted('last_sync_provider'),
		'last_sync_status' => $settingsItem->getUnformatted('last_sync_status'),
	];

	$hookId = '';
	try {
		$staleZzx = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZZX, include=all');
		if ($staleZzx instanceof EntryItem && $staleZzx->id !== '' && !(bool) $staleZzx->getUnformatted('is_base')) {
			$entries->delete($staleZzx);
		}
		$zzx = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'ZZX',
			'title' => 'Retry Sync Test',
			'symbol' => 'ZX',
			'minor_units' => 2,
			'exchange_rate' => '1.00000000',
			'spread_percent' => '0.00',
			'rounding_increment' => 1,
			'rate_source' => 'retry_fx',
			'sort_order' => 150,
		]);
		$zzx->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($zzx);
		$currencyCreatedIds[] = $zzx->id;

		$retryProvider = new class () implements ExchangeRateProviderInterface {
			public function key(): string
			{
				return 'retry_fx';
			}

			public function label(): string
			{
				return 'Retry Test Feed';
			}

			public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
			{
				return new ExchangeRateBatch(
					provider: $this->key(),
					baseCurrency: $baseCurrency,
					effectiveDate: $date ?? '2026-11-24',
					rates: ['ZZX' => '2.50000000'],
				);
			}
		};

		$currency->registerExchangeRateProvider($retryProvider);
		$currency->resetState();

		$dryRunBaseline = $currency->syncRates('retry_fx', null, true);
		expect($dryRunBaseline->updatedCount)->toBe(1)
			->and($dryRunBaseline->skippedCodes)->not->toBeEmpty();

		$injectedDeadlocks = 0;
		$hookId = $wire->addHookBefore('Entries::saveMany', static function (HookEvent $event) use (&$injectedDeadlocks): void {
			if ($injectedDeadlocks > 0) {
				return;
			}
			$items = $event->arguments(0);
			if (!is_iterable($items)) {
				return;
			}
			foreach ($items as $entry) {
				if ($entry instanceof EntryItem && $entry->type === CurrencyBlueprints::TYPE_CURRENCIES) {
					$injectedDeadlocks++;
					throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found; try restarting transaction');
				}
			}
		});

		$syncResult = $currency->syncRates('retry_fx');
		expect($injectedDeadlocks)->toBe(1)
			->and($syncResult->updatedCount)->toBe(1)
			->and($syncResult->historyCount)->toBe(1)
			->and($syncResult->skippedCodes)->toBe($dryRunBaseline->skippedCodes)
			->and(count($syncResult->skippedCodes))->toBe(count(array_unique($syncResult->skippedCodes)));

		$currency->resetState();
		$entries->cache()->clearL1();

		$updatedZzx = $currency->converter()->findCurrency('ZZX', false);
		expect($updatedZzx?->exchangeRate)->toBe('2.50000000')
			->and(CurrencySettings::fromEntries($entries)->lastSyncStatus)->toStartWith('Synced 1 currencies (1 history rows)');
	} finally {
		if ($hookId !== '') {
			$wire->removeHook($hookId);
		}
		$historyRows = $entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', provider=retry_fx, include=all, limit=50');
		/** @var list<string> $historyIds */
		$historyIds = [];
		foreach ($historyRows as $row) {
			if ($row instanceof EntryItem && $row->id !== '') {
				$historyIds[] = $row->id;
			}
		}
		if ($historyIds !== []) {
			$entries->deleteMany($historyIds);
		}
		$restoreSettings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restoreSettings instanceof EntryItem && !$restoreSettings->isNull()) {
			$restoreSettings->of(false);
			foreach ($settingsSnapshot as $k => $v) {
				$restoreSettings->set($k, $v);
			}
			$entries->save($restoreSettings);
		}
		$entries->cache()->clearL1();
		$currency->resetState();
	}
});

test('VisitorCurrencyResolver handles cookie fallback, allow_visitor_override, inactive currencies, custom cookie names, and session cookie collisions', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	$session = $wire->session;

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settings)->toBeInstanceOf(EntryItem::class);

	$origCookie = $_COOKIE;
	try {
		if ($settings instanceof EntryItem && !$settings->isNull()) {
			$settings->of(false);
			$settings->set('allow_visitor_override', 1);
			$settings->set('visitor_cookie_name', 'pw_currency');
			$entries->save($settings);
		}
		$currency->resetState();

		// 1. Cookie read fallback when session key is absent
		$currency->visitor()->clearActiveCurrency();
		$wire->input->cookie->set('pw_currency', 'USD', ['fallback' => false]);
		expect($currency->activeCurrency())->toBe('USD');

		// 1b. Native $input->cookie->remove() immediately invalidates activeCurrency() without stale $_COOKIE replay
		$wire->input->cookie->remove('pw_currency');
		expect($currency->activeCurrency())->toBe('EUR');

		// 2. clearActiveCurrency() removes both session and cookie state without session fallback replay
		$wire->input->cookie->set('pw_currency', 'USD', ['fallback' => false]);
		$currency->visitor()->clearActiveCurrency();
		expect($wire->input->cookie->get('pw_currency'))->toBeNull()
			->and($session->getFor($wire->input->cookie, 'pw_currency'))->toBeNull()
			->and($currency->activeCurrency())->toBe('EUR');

		// 3. Single-set behavior in CLI updates $input->cookie without queuing WireInputDataCookie fallback in session
		expect($currency->setActiveCurrency('gbp'))->toBe('GBP')
			->and($wire->input->cookie->get('pw_currency'))->toBe('GBP')
			->and($session->getFor($wire->input->cookie, 'pw_currency'))->toBeNull();

		// 4. Inactive currency in cookie/session falls back to base and setActiveCurrency rejects it
		$staleInactive = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZQK, include=all');
		if ($staleInactive instanceof EntryItem && $staleInactive->id !== '') {
			$entries->delete($staleInactive);
		}
		$inactive = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'ZQK',
			'title' => 'Test Inactive Krone',
			'symbol' => 'zk',
			'minor_units' => 2,
			'exchange_rate' => '11.50000000',
			'rate_source' => 'manual',
		]);
		$inactive->status = EntryItem::STATUS_UNPUBLISHED;
		$entries->save($inactive);
		$currencyCreatedIds[] = $inactive->id;
		$currency->resetState();

		$currency->visitor()->clearActiveCurrency();
		$wire->input->cookie->set('pw_currency', 'ZQK', ['fallback' => false]);
		expect($currency->activeCurrency())->toBe('EUR')
			->and(static fn() => $currency->setActiveCurrency('ZQK'))->toThrow(\InvalidArgumentException::class);

		// 5. Custom cookie name read/write
		if ($settings instanceof EntryItem) {
			$settings->of(false);
			$settings->set('visitor_cookie_name', 'shop_currency_pref');
			$entries->save($settings);
		}
		$currency->resetState();
		$currency->visitor()->clearActiveCurrency();
		expect($currency->setActiveCurrency('USD'))->toBe('USD')
			->and($wire->input->cookie->get('shop_currency_pref'))->toBe('USD');
		$session->removeFor('Currency', 'visitor_currency');
		expect($currency->activeCurrency())->toBe('USD');
		$currency->visitor()->clearActiveCurrency();
		expect($wire->input->cookie->get('shop_currency_pref'))->toBeNull();

		// 6. allow_visitor_override = false ignores cookie/session and rejects setActiveCurrency
		$wire->input->cookie->set('shop_currency_pref', 'USD', ['fallback' => false]);
		if ($settings instanceof EntryItem) {
			$settings->of(false);
			$settings->set('allow_visitor_override', 0);
			$entries->save($settings);
		}
		$currency->resetState();
		expect($currency->activeCurrency())->toBe('EUR')
			->and(static fn() => $currency->setActiveCurrency('USD'))->toThrow(WireException::class);

		// 7. Session cookie collision guard in VisitorCurrencyResolver
		$sessionCookie = (string) ($session->getCookieNames()[0] ?? 'wires');
		if ($settings instanceof EntryItem) {
			$settings->of(false);
			$settings->set('allow_visitor_override', 1);
			$entries->save($settings);
		}
		$currency->resetState();

		$convRef = new \ReflectionProperty($currency->converter(), 'cachedSettings');
		$convRef->setValue($currency->converter(), new CurrencySettings(
			activeProvider: 'ecb',
			tcmbRateType: 'forex_selling',
			autoSyncEnabled: true,
			syncIntervalHours: 24,
			defaultRoundingMode: \Totoglu\Currency\Domain\RoundingMode::HalfUp,
			allowVisitorOverride: true,
			visitorCookieName: $sessionCookie,
			visitorCookieDays: 30,
			historyRetentionDays: 365,
			lastSyncAt: '',
			lastSyncProvider: '',
			lastSyncStatus: '',
		));
		$_COOKIE[$sessionCookie] = 'USD';
		expect($currency->activeCurrency())->toBe('EUR')
			->and(static fn() => $currency->setActiveCurrency('USD'))->toThrow(WireException::class);
	} finally {
		$_COOKIE = $origCookie;
		$currency->resetState();
		$currency->visitor()->clearActiveCurrency();
	}
});

test('MoneyFormatter normalizes hyphenated LanguageSupport locales and honors show_symbol and show_code options', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	$origUser = $wire->user;
	$origLang = $origUser->language ?? null;
	$languages = $wire->languages;

	$money = Money::fromMajor('1234.50', 'EUR', 2);
	expect($currency->format($money, 'en_US', ['show_symbol' => false, 'show_code' => true]))->toBe('1,234.50 EUR')
		->and($currency->format($money, 'en_US', ['show_symbol' => false, 'show_code' => false]))->toBe('1,234.50');

	$resolveLocale = new \ReflectionMethod($currency->formatter(), 'resolveLocale');
	if ($languages instanceof Languages) {
		$fakeLang = new Language();
		$fakeLang->id = 999999;

		try {
			foreach ([
				'en-gb' => 'en_GB',
				'de-ch' => 'de_CH',
				'pt-br' => 'pt_BR',
				'invalid locale!' => 'en_US',
			] as $langName => $expectedLocale) {
				$fakeLang->name = $langName;
				$origUser->set('language', $fakeLang);
				expect((string) $resolveLocale->invoke($currency->formatter(), null))->toBe($expectedLocale);
			}
		} finally {
			if ($origLang instanceof Language) {
				$origUser->set('language', $origLang);
			}
		}
	}
});

test('SyncExchangeRatesTask schedule and handle cover disabled, manual, not-yet-due, due sync, and failing provider paths', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	$task = new SyncExchangeRatesTask($wire);
	$event = new ScheduleEvent('SyncExchangeRatesTask');
	$task->schedule($event);
	expect($event->getExpression())->toBe('0 * * * *');

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settings)->toBeInstanceOf(EntryItem::class);

	// 1. Disabled auto_sync_enabled -> skips
	if ($settings instanceof EntryItem) {
		$settings->of(false);
		$settings->set('auto_sync_enabled', 0);
		$settings->set('active_provider', 'task_due_fx');
		$settings->set('last_sync_at', '');
		$entries->save($settings);
	}
	$calls = 0;
	$dueProvider = new class ($calls) implements ExchangeRateProviderInterface {
		public function __construct(private int &$calls)
		{
		}

		public function key(): string
		{
			return 'task_due_fx';
		}

		public function label(): string
		{
			return 'Task Due FX';
		}

		public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
		{
			$this->calls++;

			return new ExchangeRateBatch('task_due_fx', $baseCurrency, date('Y-m-d'), ['USD' => '1.14000000']);
		}
	};
	$currency->registerExchangeRateProvider($dueProvider);
	$currency->resetState();
	$task->handle();
	expect($calls)->toBe(0);

	// 2. Manual active_provider -> skips
	if ($settings instanceof EntryItem) {
		$settings->of(false);
		$settings->set('auto_sync_enabled', 1);
		$settings->set('active_provider', 'manual');
		$entries->save($settings);
	}
	$currency->resetState();
	$task->handle();
	expect($calls)->toBe(0);

	// 3. Not-yet-due (synced 10 minutes ago with 24h interval) -> skips
	if ($settings instanceof EntryItem) {
		$settings->of(false);
		$settings->set('auto_sync_enabled', 1);
		$settings->set('active_provider', 'task_due_fx');
		$settings->set('sync_interval_hours', 24);
		$settings->set('last_sync_at', date('Y-m-d H:i:s', time() - 600));
		$entries->save($settings);
	}
	$currency->resetState();
	$task->handle();
	expect($calls)->toBe(0);

	// 4. Due sync (last_sync_at > 24h ago) -> runs syncRates()
	if ($settings instanceof EntryItem) {
		$settings->of(false);
		$settings->set('last_sync_at', date('Y-m-d H:i:s', time() - 90000));
		$entries->save($settings);
	}
	$currency->resetState();
	$task->handle();
	expect($calls)->toBe(1)
		->and($currency->exchangeRate('EUR', 'USD'))->toBe('1.14000000');

	// 5. Failing provider is caught non-fatally and logged
	$failCalls = 0;
	$failProvider = new class ($failCalls) implements ExchangeRateProviderInterface {
		/** @var int */
		private $calls;

		public function __construct(int &$calls)
		{
			$this->calls = &$calls;
		}

		public function key(): string
		{
			return 'task_fail_fx';
		}

		public function label(): string
		{
			return 'Task Fail FX';
		}

		public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
		{
			$this->calls++;
			throw new \RuntimeException('Simulated upstream outage');
		}
	};
	$currency->registerExchangeRateProvider($failProvider);
	if ($settings instanceof EntryItem) {
		$settings->of(false);
		$settings->set('active_provider', 'task_fail_fx');
		$settings->set('last_sync_at', date('Y-m-d H:i:s', time() - 90000));
		$entries->save($settings);
	}
	$currency->resetState();
	expect(static fn() => $task->handle())->not->toThrow(\Throwable::class)
		->and($failCalls)->toBe(1);
});

test('setBaseCurrency rebases proportionally, promotes unpublished bases, rejects unknown codes, and resolves inverse/missing historical rates', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	// Create unpublished currency ZQC at rate 25.00000000 relative to EUR (USD=1.25000000 for clean math)
	$staleZqc = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZQC, include=all');
	if ($staleZqc instanceof EntryItem && $staleZqc->id !== '') {
		$entries->delete($staleZqc);
	}
	$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
	expect($usd)->toBeInstanceOf(EntryItem::class);
	if ($usd instanceof EntryItem) {
		$usd->of(false);
		$usd->set('exchange_rate', '1.25000000');
		$entries->save($usd);
	}

	$zqc = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'ZQC',
		'title' => 'Test Rebase Currency',
		'symbol' => 'Z¢',
		'minor_units' => 2,
		'exchange_rate' => '25.00000000',
		'rate_source' => 'manual',
	]);
	$zqc->status = EntryItem::STATUS_UNPUBLISHED;
	$entries->save($zqc);
	$currencyCreatedIds[] = $zqc->id;
	$currency->resetState();

	// Promote unpublished ZQC -> must publish ZQC, set ZQC=1.00000000, EUR=0.04000000, USD=0.05000000
	$promoted = $currency->converter()->setBaseCurrency('ZQC', true);
	expect($promoted->code)->toBe('ZQC')
		->and($promoted->isBase)->toBeTrue()
		->and($promoted->isActive)->toBeTrue()
		->and($promoted->exchangeRate)->toBe('1.00000000')
		->and($currency->exchangeRate('ZQC', 'EUR'))->toBe('0.04000000')
		->and($currency->exchangeRate('ZQC', 'USD'))->toBe('0.05000000');

	// Unknown currency throws WireException
	expect(static fn() => $currency->converter()->setBaseCurrency('ZZZ', true))->toThrow(WireException::class);

	// Inverse and missing historical rate lookups
	$currency->rateHistory()->record('EUR', 'USD', '1.25000000', 'ecb', '2026-11-10');
	expect($currency->exchangeRate('USD', 'EUR', '2026-11-10'))->toBe('0.80000000')
		->and(static fn() => $currency->exchangeRate('EUR', 'USD', '1999-01-01'))->toThrow(WireException::class);

	// CurrencyWriteLock rejects acquiring MySQL lock inside an uncommitted outer transaction
	expect(static fn() => CurrencyWriteLock::executeForDialect(
		'mysql',
		'pw_cur_write_test',
		static fn(callable $cb): mixed => $cb(),
		static fn(string $sql, array $params = []): mixed => 1,
		static fn(): bool => true,
		null,
		true
	))->toThrow(\RuntimeException::class);
});

test('CurrencyDoctorCommand detects 0-base, 2-base, and unpublished-base states with non-JSON failure details', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	$cmd = new CurrencyDoctorCommand();
	$runDoctor = static function (bool $json) use ($cmd): array {
		$out = new BufferedOutput();
		$code = $cmd->run(new \Symfony\Component\Console\Input\ArrayInput($json ? ['--json' => true] : []), $out);

		return ['code' => $code, 'output' => $out->fetch()];
	};

	$eur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all, limit=1');
	$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
	expect($eur)->toBeInstanceOf(EntryItem::class)
		->and($usd)->toBeInstanceOf(EntryItem::class);

	$guardRef = new \ReflectionMethod($currency->converter(), 'entryGuard');
	/** @var CurrencyEntryGuard $guard */
	$guard = $guardRef->invoke($currency->converter());

	try {
		// 1. 0-base corruption (set via runWithBaseTransition to bypass saveReady guard)
		$guard->runWithBaseTransition(function () use ($entries, $eur): void {
			if ($eur instanceof EntryItem) {
				$eur->of(false);
				$eur->set('is_base', 0);
				$entries->save($eur);
			}
		});
		$resZeroJson = $runDoctor(true);
		$zeroDecoded = json_decode($resZeroJson['output'], true, 16, JSON_THROW_ON_ERROR);
		expect($resZeroJson['code'])->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
			->and($zeroDecoded['data']['baseCurrencyValid'] ?? true)->toBeFalse()
			->and($zeroDecoded['data']['baseCurrencyError'] ?? '')->toContain('No active base currency');

		$resZeroText = $runDoctor(false);
		expect($resZeroText['code'])->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
			->and($resZeroText['output'])->toContain('Base currency: No active base currency');

		// 2. 2-base corruption (bypass exclusive-field sweep by writing directly to entries_index)
		$guard->runWithBaseTransition(function () use ($entries, $eur): void {
			if ($eur instanceof EntryItem) {
				$eur->of(false);
				$eur->set('is_base', 1);
				$entries->save($eur);
			}
		});
		if ($usd instanceof EntryItem) {
			$db = $wire->database;
			$updIdx = $db->prepare("UPDATE `entries_index` SET `val_num` = 1, `ref_id` = '1', `val_str` = '1' WHERE `item_id` = :id AND `field` = 'is_base'");
			$updIdx->bindValue(':id', $usd->id);
			$db->execute($updIdx);
			$entries->cache()->clearL1();
		}
		$resTwoJson = $runDoctor(true);
		$twoDecoded = json_decode($resTwoJson['output'], true, 16, JSON_THROW_ON_ERROR);
		expect($resTwoJson['code'])->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
			->and($twoDecoded['data']['baseCurrencyValid'] ?? true)->toBeFalse()
			->and($twoDecoded['data']['baseCurrencyError'] ?? '')->toContain('Expected exactly 1 base currency');

		if ($usd instanceof EntryItem) {
			$db = $wire->database;
			$resetIdx = $db->prepare("UPDATE `entries_index` SET `val_num` = 0, `ref_id` = '0', `val_str` = '0' WHERE `item_id` = :id AND `field` = 'is_base'");
			$resetIdx->bindValue(':id', $usd->id);
			$db->execute($resetIdx);
			$entries->cache()->clearL1();
		}

		// 3. Unpublished-base corruption (simulate corrupted DB status directly)
		$db = $wire->database;
		if ($eur instanceof EntryItem) {
			$unpubSt = EntryItem::STATUS_UNPUBLISHED;
			$updSt = $db->prepare('UPDATE `entries_items` SET `status` = :st WHERE `id` = :id');
			$updSt->bindValue(':st', $unpubSt, \PDO::PARAM_INT);
			$updSt->bindValue(':id', $eur->id);
			$db->execute($updSt);
			$entries->cache()->clearL1();
		}
		$resUnpubJson = $runDoctor(true);
		$unpubDecoded = json_decode($resUnpubJson['output'], true, 16, JSON_THROW_ON_ERROR);
		expect($resUnpubJson['code'])->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
			->and($unpubDecoded['data']['baseCurrencyValid'] ?? true)->toBeFalse()
			->and($unpubDecoded['data']['baseCurrencyError'] ?? '')->toContain('is not published');
	} finally {
		$db = $wire->database;
		if ($eur instanceof EntryItem) {
			$updSt = $db->prepare('UPDATE `entries_items` SET `status` = :st WHERE `id` = :id');
			$updSt->bindValue(':st', EntryItem::STATUS_PUBLISHED, \PDO::PARAM_INT);
			$updSt->bindValue(':id', $eur->id);
			$db->execute($updSt);
		}
		if ($usd instanceof EntryItem) {
			$resetIdx = $db->prepare("UPDATE `entries_index` SET `val_num` = 0, `ref_id` = '0', `val_str` = '0' WHERE `item_id` = :id AND `field` = 'is_base'");
			$resetIdx->bindValue(':id', $usd->id);
			$db->execute($resetIdx);
		}
		$entries->cache()->clearL1();
		$guard->runWithBaseTransition(function () use ($entries, $eur, $usd): void {
			if ($eur instanceof EntryItem) {
				$guardObj = $entries->get($eur->id) ?? $eur;
				$guardObj->of(false);
				$guardObj->removeStatus(EntryItem::STATUS_UNPUBLISHED | EntryItem::STATUS_TRASH);
				$guardObj->addStatus(EntryItem::STATUS_PUBLISHED);
				$guardObj->set('is_base', 1);
				$guardObj->set('exchange_rate', '1.00000000');
				$entries->save($guardObj);
			}
			if ($usd instanceof EntryItem) {
				$usdFresh = $entries->get($usd->id) ?? $usd;
				$usdFresh->of(false);
				$usdFresh->set('is_base', 0);
				$usdFresh->set('exchange_rate', '1.08540000');
				$entries->save($usdFresh);
			}
		});
	}
});

test('EcbProvider and TcmbProvider reject UTF-16LE XML payloads containing DOCTYPE declarations', function (): void {
	$ecbDoctypeUtf16 = mb_convert_encoding(
		'<?xml version="1.0" encoding="UTF-16LE"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><gesmes:Envelope><Cube/></gesmes:Envelope>',
		'UTF-16LE',
		'UTF-8'
	);
	$tcmbDoctypeUtf16 = mb_convert_encoding(
		'<?xml version="1.0" encoding="UTF-16LE"?><!DOCTYPE Tarih_Date [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Tarih_Date/>',
		'UTF-16LE',
		'UTF-8'
	);

	$ecb = new EcbProvider(createMockTransport(''));
	$tcmb = new TcmbProvider(createMockTransport(''));

	expect(static fn() => $ecb->parseXml($ecbDoctypeUtf16, 'EUR'))->toThrow(\RuntimeException::class)
		->and(static fn() => $tcmb->parseXml($tcmbDoctypeUtf16, 'TRY'))->toThrow(\RuntimeException::class);
});

test('SyncResult normalizes baseCurrency, hookBeforeEntriesRemoveMany inspects Generator duplicate keys, and CurrencySeeds skips trashed currencies', function () use (&$currencyCreatedIds): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	// 1. SyncResult::$baseCurrency is normalized uppercase even if provider returns lowercase base
	$lowerBaseProvider = new class () implements ExchangeRateProviderInterface {
		public function key(): string
		{
			return 'lower_base_fx';
		}

		public function label(): string
		{
			return 'Lower Base FX';
		}

		public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
		{
			return new ExchangeRateBatch(
				provider: 'lower_base_fx',
				baseCurrency: 'eur',
				effectiveDate: $date ?? date('Y-m-d'),
				rates: ['USD' => '1.12000000'],
			);
		}
	};
	$currency->registerExchangeRateProvider($lowerBaseProvider);
	$dryResult = $currency->syncRates('lower_base_fx', null, true);
	expect($dryResult->baseCurrency)->toBe('EUR');
	$pastDate = (new \DateTimeImmutable('-3 days'))->format('Y-m-d');
	try {
		$liveResult = $currency->syncRates('lower_base_fx', $pastDate, false);
		expect($liveResult->baseCurrency)->toBe('EUR');
	} finally {
		foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', provider=lower_base_fx, include=all, limit=20') as $row) {
			if ($row instanceof EntryItem && $row->id !== '') {
				$entries->delete($row);
			}
		}
	}

	// 2. hookBeforeEntriesRemoveMany materializes multi-batch Generator with duplicate numeric key 0
	$staleA = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZGA, include=all');
	if ($staleA instanceof EntryItem && $staleA->id !== '' && !(bool) $staleA->getUnformatted('is_base')) {
		$entries->delete($staleA);
	}
	$itemA = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'ZGA',
		'title' => 'Generator A',
		'symbol' => 'ZA',
		'minor_units' => 2,
		'exchange_rate' => '1.50000000',
		'rate_source' => 'manual',
	]);
	$itemA->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($itemA);
	$currencyCreatedIds[] = $itemA->id;

	$baseItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=1');
	expect($baseItem)->toBeInstanceOf(EntryItem::class);
	if ($baseItem instanceof EntryItem) {
		$duplicateKeyGenerator = (static function () use ($itemA, $baseItem): \Generator {
			yield 0 => $itemA;
			yield 0 => $baseItem;
		})();
		expect(static fn() => $entries->deleteMany($duplicateKeyGenerator))->toThrow(WireException::class);
		expect($entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=ZGA, include=all'))->toBeInstanceOf(EntryItem::class);
	}

	// 3. CurrencySeeds::seed(..., fillMissing: true) recognizes trashed catalog currencies and avoids duplicate creation errors
	$gbp = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=GBP, include=all, limit=1');
	expect($gbp)->toBeInstanceOf(EntryItem::class);
	if ($gbp instanceof EntryItem && !(bool) $gbp->getUnformatted('is_base')) {
		$entries->trash($gbp);
		try {
			$seedResult = CurrencySeeds::seed($entries, true);
			expect($seedResult['created'])->toBe(0)
				->and($seedResult['skipped'])->toBeGreaterThanOrEqual(1);
		} finally {
			$entries->restore($gbp);
			$gbp->of(false);
			$gbp->removeStatus(EntryItem::STATUS_UNPUBLISHED | EntryItem::STATUS_TRASH);
			$gbp->addStatus(EntryItem::STATUS_PUBLISHED);
			$entries->save($gbp);
		}
	}
});

test('Currency::afterSync suppresses dryRun, fires on live sync, and Currency::resolveBlueprint customizes definitions', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	$afterSyncResults = [];
	$afterSyncHookId = $wire->addHookAfter('Currency::afterSync', static function (HookEvent $event) use (&$afterSyncResults): void {
		$arg = $event->arguments(0);
		if ($arg instanceof \Totoglu\Currency\Value\SyncResult) {
			$afterSyncResults[] = $arg;
		}
	});

	$bpHookId = '';
	try {
		$currency->syncRates('manual', null, true);
		expect($afterSyncResults)->toHaveCount(0);

		$liveResult = $currency->syncRates('manual', null, false);
		expect($afterSyncResults)->toHaveCount(1)
			->and($afterSyncResults[0]->provider)->toBe($liveResult->provider);

		$bpHookId = $wire->addHookAfter('Currency::resolveBlueprint', static function (HookEvent $event): void {
			if ((string) $event->arguments(0) === CurrencyBlueprints::TYPE_CURRENCIES && is_array($event->return)) {
				$def = $event->return;
				$def['revisions'] = 12;
				$event->return = $def;
			}
		});
		CurrencyBlueprints::register($entries, true);
		$bp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
		expect($bp)->not->toBeNull()
			->and($bp->revisions)->toBe(12);
	} finally {
		if ($afterSyncHookId !== '') {
			$wire->removeHook($afterSyncHookId);
		}
		if ($bpHookId !== '') {
			$wire->removeHook($bpHookId);
		}
		CurrencyBlueprints::register($entries, true);
		$currency->resetState();
	}
});

test('CLI commands cover currency:list --all, currency:sync error JSON paths, and currency:doctor corrupted base rate', function (): void {
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	$database = $wire->database;

	// 1. currency:list --all returns full seeded catalog (>= 35) vs active-only (4)
	$listTester = new CommandTester(new CurrencyListCommand());
	expect($listTester->execute(['--json' => true]))->toBe(Command::SUCCESS);
	$activeJson = json_decode($listTester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($listTester->execute(['--all' => true, '--json' => true]))->toBe(Command::SUCCESS);
	$allJson = json_decode($listTester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($activeJson['ok'] ?? false)->toBeTrue()
		->and($allJson['ok'] ?? false)->toBeTrue()
		->and(count($allJson['data']['currencies'] ?? []))->toBeGreaterThanOrEqual(35)
		->and(count($allJson['data']['currencies'] ?? []))->toBeGreaterThan(count($activeJson['data']['currencies'] ?? []));

	// 2. currency:sync error paths (unknown provider + future date) return SYNC_FAILED + FAILURE exit code
	$syncTester = new CommandTester(new CurrencySyncCommand());
	expect($syncTester->execute(['--provider' => 'invalid_fx', '--json' => true]))->toBe(Command::FAILURE);
	$badProvider = json_decode($syncTester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($badProvider['ok'] ?? true)->toBeFalse()
		->and($badProvider['error']['code'] ?? null)->toBe('SYNC_FAILED');

	expect($syncTester->execute(['--provider' => 'manual', '--date' => '2099-01-01', '--json' => true]))->toBe(Command::FAILURE);
	$futureDate = json_decode($syncTester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
	expect($futureDate['ok'] ?? true)->toBeFalse()
		->and($futureDate['error']['code'] ?? null)->toBe('SYNC_FAILED');

	// 3. currency:doctor detects corrupted base currency exchange_rate !== 1.00000000
	$baseItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=1');
	expect($baseItem)->toBeInstanceOf(EntryItem::class);
	if ($baseItem instanceof EntryItem && $baseItem->id !== '') {
		$origRawStmt = $database->prepare('SELECT `data` FROM `entries_items` WHERE `id` = :id');
		$origRawStmt->bindValue(':id', $baseItem->id);
		$database->execute($origRawStmt);
		$origJson = (string) $origRawStmt->fetchColumn();
		$decoded = json_decode($origJson, true);
		expect(is_array($decoded))->toBeTrue();

		try {
			$corrupted = $decoded;
			$corrupted['exchange_rate'] = '2.50000000';
			$upd = $database->prepare('UPDATE `entries_items` SET `data` = :data WHERE `id` = :id');
			$upd->bindValue(':data', json_encode($corrupted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$upd->bindValue(':id', $baseItem->id);
			$database->execute($upd);
			$entries->clearCache();

			$doctorTester = new CommandTester(new CurrencyDoctorCommand());
			expect($doctorTester->execute(['--json' => true]))->toBe(Command::FAILURE);
			$docJson = json_decode($doctorTester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
			expect($docJson['data']['healthy'] ?? true)->toBeFalse()
				->and($docJson['data']['baseCurrencyValid'] ?? true)->toBeFalse()
				->and((string) ($docJson['data']['baseCurrencyError'] ?? ''))->toContain('has invalid exchange_rate');
		} finally {
			$restore = $database->prepare('UPDATE `entries_items` SET `data` = :data WHERE `id` = :id');
			$restore->bindValue(':data', $origJson);
			$restore->bindValue(':id', $baseItem->id);
			$database->execute($restore);
			$entries->clearCache();
			wire('currency')->resetState();
		}
	}
});

