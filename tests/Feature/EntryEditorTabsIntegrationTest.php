<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Provider\CurrenciesDataProvider;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyWorkspaceManager;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\React\Workspace\WorkspaceDefinition;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootCurrencyForTesting();
});

/**
 * Decode serialized Inertia island props from ProcessCurrency output.
 *
 * @return array<string, mixed>
 */
function currencyTestExtractIslandProps(string $html, string $component): array
{
	if (trim($html) !== '') {
		$trimmed = trim($html);
		if (str_starts_with($trimmed, '{')) {
			$json = json_decode($trimmed, true);
			if (is_array($json) && ($json['component'] ?? '') === $component && is_array($json['props'] ?? null)) {
				return $json['props'];
			}
		}

		$prev = libxml_use_internal_errors(true);
		try {
			$dom = new \DOMDocument('1.0', 'UTF-8');
			$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
			$xpath = new \DOMXPath($dom);

			foreach (['data-react-island', 'data-inertia-island'] as $attr) {
				$nodes = $xpath->query('//*[@' . $attr . '="' . $component . '"]/@data-props');
				if ($nodes instanceof \DOMNodeList && $nodes->length > 0) {
					$decoded = json_decode((string) ($nodes->item(0)?->nodeValue ?? ''), true);
					if (is_array($decoded)) {
						return $decoded;
					}
				}
			}

			$pageNodes = $xpath->query('//*[@data-page]/@data-page');
			if ($pageNodes instanceof \DOMNodeList && $pageNodes->length > 0) {
				$decoded = json_decode((string) ($pageNodes->item(0)?->nodeValue ?? ''), true);
				if (is_array($decoded) && ($decoded['component'] ?? '') === $component && is_array($decoded['props'] ?? null)) {
					return $decoded['props'];
				}
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
		}
	}

	$inertia = wire('inertia');
	if ($inertia instanceof Inertia) {
		$active = $inertia->getActiveResponse();
		if ($active !== null) {
			$pageObject = $active->toPageObject();
			if (($pageObject['component'] ?? '') === $component && is_array($pageObject['props'] ?? null)) {
				return $pageObject['props'];
			}
		}
	}

	return [];
}

/**
 * Index serialized top-level tabs and flat field names from FormSchemaSerializer output.
 *
 * @param array<string, mixed> $formSchema
 * @return array{tabsById: array<string, array<string, mixed>>, fieldNames: list<string>}
 */
function currencyTestIndexFormSchema(array $formSchema): array
{
	$tabsById = [];
	$fieldNames = [];

	$walkFields = static function (array $nodes) use (&$walkFields, &$tabsById, &$fieldNames): void {
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$name = trim((string) ($node['name'] ?? ''));
			if ($name !== '') {
				$fieldNames[] = $name;
			}
			if (($node['kind'] ?? '') === 'tabs' && isset($node['tabs']) && is_array($node['tabs'])) {
				foreach ($node['tabs'] as $tab) {
					if (!is_array($tab)) {
						continue;
					}
					$tabId = trim((string) ($tab['id'] ?? $tab['name'] ?? ''));
					if ($tabId !== '') {
						$tabsById[$tabId] = $tab;
					}
					if (isset($tab['fields']) && is_array($tab['fields'])) {
						$walkFields($tab['fields']);
					}
				}
				continue;
			}
			if (isset($node['fields']) && is_array($node['fields'])) {
				$walkFields($node['fields']);
			}
		}
	};

	if (isset($formSchema['tabs']) && is_array($formSchema['tabs'])) {
		foreach ($formSchema['tabs'] as $tab) {
			if (!is_array($tab)) {
				continue;
			}
			$tabId = trim((string) ($tab['id'] ?? $tab['name'] ?? ''));
			if ($tabId !== '') {
				$tabsById[$tabId] = $tab;
			}
			if (isset($tab['fields']) && is_array($tab['fields'])) {
				$walkFields($tab['fields']);
			}
		}
	}

	if (isset($formSchema['fields']) && is_array($formSchema['fields'])) {
		$walkFields($formSchema['fields']);
	}

	return [
		'tabsById' => $tabsById,
		'fieldNames' => array_values(array_unique($fieldNames)),
	];
}

test('Currency blueprints configure revisions and sluggable=false uniformly', function (): void {
	$wire = wire();
	$entries = Entries::requireInstance($wire);
	CurrencyBlueprints::register($entries, true);

	$settingsBp = $entries->registry()->get(CurrencyBlueprints::TYPE_SETTINGS);
	$currenciesBp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
	$historyBp = $entries->registry()->get(CurrencyBlueprints::TYPE_RATE_HISTORY);
	$currency = Currency::requireInstance($wire);
	/** @var React $react */
	$react = wire('react');
	expect($react)->toBeInstanceOf(React::class);
	$workspaceManager = new CurrencyWorkspaceManager($entries);
	$wire->wire($workspaceManager);
	$viewport = $workspaceManager->configureCurrenciesViewport($currency->adminUrl(), $react);
	$historyViewport = $workspaceManager->configureHistoryViewport($currency->adminUrl(), $react);

	expect($settingsBp)->toBeInstanceOf(Blueprint::class)
		->and($settingsBp?->revisions)->toBe(10)
		->and($settingsBp?->usesSlug())->toBeFalse()
		->and($currenciesBp)->toBeInstanceOf(Blueprint::class)
		->and($currenciesBp?->revisions)->toBe(10)
		->and($currenciesBp?->sluggable)->toBeFalse()
		->and($currenciesBp?->usesSlug())->toBeFalse()
		->and($currenciesBp?->sort)->toBe('sort_order')
		->and($currenciesBp?->layouts)->toBe(['table'])
		->and($currenciesBp?->filters)->toBe(['rate_source'])
		->and($currenciesBp?->views)->toBe([])
		->and($viewport['showCreateButton'] ?? null)->toBeFalse()
		->and($viewport['saveViewEnabled'] ?? null)->toBeFalse()
		->and($viewport['exportEnabled'] ?? null)->toBeFalse()
		->and($viewport['columns'] ?? [])->not->toHaveKey('is_base')
		->and($viewport['columns'] ?? [])->not->toHaveKey('is_active')
		->and($historyBp)->toBeInstanceOf(Blueprint::class)
		->and($historyBp?->locked)->toBeTrue()
		->and($historyBp?->revisions)->toBe(0)
		->and($historyBp?->sluggable)->toBeFalse()
		->and($historyBp?->sort)->toBe('-effective_date')
		->and($historyBp?->layouts)->toBe(['table'])
		->and($historyBp?->filters)->toBe(['provider'])
		->and($historyBp?->views)->toBe([])
		->and($historyViewport['showCreateButton'] ?? null)->toBeFalse()
		->and($historyViewport['saveViewEnabled'] ?? null)->toBeFalse();

	$eurRecord = null;
	foreach ($viewport['records'] ?? [] as $row) {
		if (is_array($row) && ($row['code'] ?? '') === 'EUR') {
			$eurRecord = $row;
			break;
		}
	}
	expect($eurRecord)->toBeArray()
		->and($eurRecord['_cells']['code']['badges'][0]['variant'] ?? null)->toBe('primary')
		->and((string) ($eurRecord['_cells']['code']['badges'][0]['label'] ?? ''))->toContain('★');

	// CurrenciesDataProvider excludes unique `code` from bulkEditableFields() and serialized viewport bulkFieldSchemas
	$currenciesProvider = new CurrenciesDataProvider();
	$wire->wire($currenciesProvider);
	expect($currenciesProvider->bulkEditableFields())->not->toHaveKey('code')
		->and($currenciesProvider->inlineEditableFields())->not->toHaveKey('code')
		->and($viewport['bulkFieldSchemas'] ?? [])->toBeArray()
		->and($viewport['bulkFieldSchemas'] ?? [])->not->toHaveKey('code');

	// CurrenciesDataProvider formats `code` cell with crisp ISO codes for both base and non-base rows
	$queryResult = $currenciesProvider->query(['limit' => 50]);
	$codeCellsByCode = [];
	foreach ($queryResult->items as $rec) {
		$rawCode = $rec->raw instanceof EntryItem ? strtoupper(trim((string) $rec->raw->getUnformatted('code'))) : '';
		if ($rawCode !== '') {
			$codeCellsByCode[$rawCode] = $rec->cells['code'] ?? [];
		}
	}
	expect($codeCellsByCode['EUR']['label'] ?? null)->toBe('EUR')
		->and($codeCellsByCode['EUR']['mono'] ?? null)->toBeTrue()
		->and($codeCellsByCode['EUR']['badges'][0]['label'] ?? null)->toContain('Base')
		->and($codeCellsByCode['USD']['label'] ?? null)->toBe('USD')
		->and($codeCellsByCode['USD']['mono'] ?? null)->toBeTrue()
		->and($codeCellsByCode['USD']['badges'] ?? [])->toBeEmpty();

	// Registered Currency workspace merges & deduplicates Entries editor scripts/styles with Currency module assets
	$workspaceDef = $react->workspaces()->get('currency');
	expect($workspaceDef)->toBeInstanceOf(WorkspaceDefinition::class);
	if ($workspaceDef instanceof WorkspaceDefinition) {
		$expectedScripts = array_values(array_unique(array_merge(
			$currency->getModuleScriptAssets(),
			$entries->getEditorScriptAssets(),
		)));
		$expectedStyles = array_values(array_unique(array_merge(
			$currency->getModuleStyleAssets(),
			$entries->getEditorStyleAssets(),
		)));
		expect($workspaceDef->scripts)->toBe($expectedScripts)
			->and($workspaceDef->styles)->toBe($expectedStyles)
			->and(array_filter($workspaceDef->scripts, static fn (string $url): bool => str_contains($url, 'ProcessCurrency.js')))->not->toBeEmpty()
			->and(array_filter($workspaceDef->scripts, static fn (string $url): bool => str_contains($url, 'EntriesEditor.js')))->not->toBeEmpty()
			->and($entries->getEditorStyleAssets())->not->toBeEmpty();
	}
});

test('ProcessCurrency executeSettings and executeEdit wire EntryEditorTabs and protect base currency on restore/delete', function (): void {
	$wire = wire();
	$users = $wire->users;
	$input = $wire->input;
	$session = $wire->session;
	$entries = Entries::requireInstance($wire);
	CurrencyBlueprints::register($entries, true);

	$origUser = $wire->user;
	$su = $users->find('roles=superuser, include=all, limit=1')->first();
	expect($su)->toBeInstanceOf(User::class);

	$process = new ProcessCurrency();
	wire($process);
	$process->init();

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$createdIds = [];

	try {
		if ($su instanceof User && $su->id > 0) {
			$users->setCurrentUser($su);
		}

		if ($settings->id === '') {
			$settings->status = EntryItem::STATUS_PUBLISHED;
			$entries->save($settings);
		}

		unset($_SERVER['REQUEST_METHOD']);
		$input->get->removeAll();
		$input->post->removeAll();

		// 1. Settings singleton attaches unified Settings tab (no separate Revisions or Delete tab) via Entries/RecordEditor
		$settingsHtml = $process->executeSettings();
		$settingsProps = currencyTestExtractIslandProps($settingsHtml, 'Entries/RecordEditor');
		$settingsSchema = is_array($settingsProps['formSchema'] ?? null) ? $settingsProps['formSchema'] : [];
		$settingsIdx = currencyTestIndexFormSchema($settingsSchema);

		expect($settingsSchema['surface'] ?? null)->toBe('card')
			->and($settingsIdx['tabsById'])->toHaveKey('ProcessEntriesSettings')
			->and($settingsIdx['tabsById'])->not->toHaveKey('ProcessEntriesRevisions')
			->and($settingsIdx['tabsById'])->not->toHaveKey('ProcessEntriesDelete')
			->and($settingsIdx['fieldNames'])->toContain('_entries_revision_note')
			->and($settingsIdx['fieldNames'])->not->toContain('ProcessEntriesDelete');

		// 2. Add currency screen disables slug and omits Revisions/Delete
		$addHtml = $process->executeEdit();
		$addProps = currencyTestExtractIslandProps($addHtml, 'Entries/RecordEditor');
		$addSchema = is_array($addProps['formSchema'] ?? null) ? $addProps['formSchema'] : [];
		$addIdx = currencyTestIndexFormSchema($addSchema);

		expect($addSchema['surface'] ?? null)->toBe('card')
			->and($addIdx['tabsById'])->toHaveKey('ProcessEntriesSettings')
			->and($addIdx['tabsById'])->not->toHaveKey('ProcessEntriesDelete')
			->and($addIdx['fieldNames'])->not->toContain('ProcessEntriesDelete')
			->and($addIdx['fieldNames'])->not->toContain('_entries_item_name');

		// 3. Edit non-base currency exposes Revisions + Delete with _entries_delete_confirm
		do {
			$code = 'Q' . chr(random_int(65, 90)) . chr(random_int(65, 90));
		} while ($entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=' . $wire->sanitizer->selectorValue($code) . ', include=all') !== null);
		$currency = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => $code,
			'title' => 'Currency Tabs Initial',
			'symbol' => '¤',
			'exchange_rate' => 1.5,
			'rate_source' => 'manual',
			'is_base' => 0,
		]);
		$currency->status = EntryItem::STATUS_PUBLISHED;
		expect($entries->save($currency))->toBeTrue();
		$createdIds[] = $currency->id;

		$currency->of(false);
		$currency->set('title', 'Currency Tabs Revised');
		expect($entries->save($currency))->toBeTrue();

		$input->get->set('id', $currency->id);
		$editHtml = $process->executeEdit();
		$editProps = currencyTestExtractIslandProps($editHtml, 'Entries/RecordEditor');
		$editSchema = is_array($editProps['formSchema'] ?? null) ? $editProps['formSchema'] : [];
		$editIdx = currencyTestIndexFormSchema($editSchema);

		$headerActionIslands = is_array($editProps['extensions']['headerActions'] ?? null) ? $editProps['extensions']['headerActions'] : [];
		$headerActionComponents = array_map(static fn(mixed $row): string => is_array($row) ? (string) ($row['component'] ?? '') : '', $headerActionIslands);

		expect($editSchema['surface'] ?? null)->toBe('card')
			->and($editIdx['tabsById'])->toHaveKey('ProcessEntriesSettings')
			->and($editIdx['tabsById'])->not->toHaveKey('ProcessEntriesRevisions')
			->and($editIdx['tabsById'])->not->toHaveKey('ProcessEntriesDelete')
			->and($editIdx['fieldNames'])->toContain('ProcessEntriesDelete')
			->and($editIdx['fieldNames'])->toContain('ProcessEntriesRevisionsList')
			->and($editIdx['fieldNames'])->toContain('_entries_revision_note')
			->and($editIdx['fieldNames'])->not->toContain('_currency_delete_confirm')
			->and(json_encode($editSchema))->toContain('_entries_delete_confirm')
			->and($headerActionComponents)->toContain('Currency/CurrencyActionBar')
			->and($editProps['extensions']['beforeForm'] ?? [])->toBe([]);

		// 4. Base currency editor omits Delete zone and Set Base header action
		$baseItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all');
		if ($baseItem instanceof EntryItem && $baseItem->id !== '') {
			$input->get->set('id', $baseItem->id);
			$baseHtml = $process->executeEdit();
			$baseProps = currencyTestExtractIslandProps($baseHtml, 'Entries/RecordEditor');
			$baseIdx = currencyTestIndexFormSchema(is_array($baseProps['formSchema'] ?? null) ? $baseProps['formSchema'] : []);
			expect($baseIdx['tabsById'])->not->toHaveKey('ProcessEntriesDelete')
				->and($baseIdx['fieldNames'])->not->toContain('ProcessEntriesDelete')
				->and($baseIdx['fieldNames'])->not->toContain('_entries_delete_confirm')
				->and($baseProps['extensions']['headerActions'] ?? [])->toBe([])
				->and($baseProps['extensions']['beforeForm'] ?? [])->toBe([]);
		}

		// 5. Restore + Delete via POST
		$revs = $entries->revisions($currency->id, 10);
		expect(count($revs))->toBeGreaterThanOrEqual(1);
		$oldestRev = end($revs);
		expect($oldestRev)->toBeInstanceOf(EntryItem::class);

		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();

		$redirectTarget = null;
		$redirectHookId = $wire->addHookBefore('Session::redirect', static function (HookEvent $event) use (&$redirectTarget): void {
			$redirectTarget = (string) $event->arguments(0);
			$event->replace = true;
		});

		try {
			$input->get->set('id', $currency->id);
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$input->post->set($tokenName, $tokenValue);
			$input->post->set('restore_revision_id', $oldestRev->id);

			expect($process->executeEdit())->toBe('')
				->and($redirectTarget)->toContain('id=' . rawurlencode($currency->id));

			$restored = $entries->get($currency->id);
			expect((string) $restored?->getUnformatted('title'))->toBe('Currency Tabs Initial')
				->and((bool) $restored?->getUnformatted('is_base'))->toBeFalse();

			// Delete non-base currency via _entries_delete_confirm
			$input->post->remove('restore_revision_id');
			$input->post->set($tokenName, $tokenValue);
			$input->post->set('submit_save_currency', 'Save');
			$input->post->set('_entries_delete_confirm', '1');

			expect($process->executeEdit())->toBe('')
				->and($entries->get($currency->id))->toBeNull();
			$createdIds = [];
		} finally {
			$wire->removeHook($redirectHookId);
		}
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->removeAll();
		$input->post->removeAll();

		foreach ($createdIds as $cid) {
			$stale = $entries->get($cid);
			if ($stale instanceof EntryItem) {
				$entries->delete($stale->id);
			}
		}

		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
	}
});

test('Currencies viewport disables drag-and-drop reorder and editor narrows editEntryUrl callbacks', function (): void {
	$wire = wire();
	bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var React $react */
	$react = $wire->react;
	$process = new ProcessCurrency();
	$wire->wire($process);
	$process->init();

	$mgr = new CurrencyWorkspaceManager($entries);
	$wire->wire($mgr);
	$base = Currency::requireInstance($wire)->adminUrl();

	$viewport = $mgr->configureCurrenciesViewport($base, $react);
	expect($viewport['reorderEnabled'] ?? null)->toBeFalse();

	$currenciesItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all, limit=1');
	$settingsItem = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$historyItem = $entries->create(CurrencyBlueprints::TYPE_RATE_HISTORY);
	$historyItem->id = '018f0000-0000-7000-8000-000000000111';

	$currenciesBp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
	$settingsBp = $entries->registry()->get(CurrencyBlueprints::TYPE_SETTINGS);
	$historyBp = $entries->registry()->get(CurrencyBlueprints::TYPE_RATE_HISTORY);

	expect($currenciesItem)->toBeInstanceOf(EntryItem::class)
		->and($currenciesBp)->toBeInstanceOf(Blueprint::class)
		->and($settingsBp)->toBeInstanceOf(Blueprint::class)
		->and($historyBp)->toBeInstanceOf(Blueprint::class);

	$refMethod = new \ReflectionMethod($process, 'buildEditorTabsOptions');
	/** @var array<string, mixed> $tabsOptions */
	$tabsOptions = $refMethod->invoke(
		$process,
		$entries,
		$currenciesItem,
		$currenciesBp,
		false,
		false,
		false,
		true,
		false
	);
	// Reference edit URLs delegate uniformly to Entries::resolveReferenceEditUrl (no over-broad editEntryUrl override)
	expect(array_key_exists('editEntryUrl', $tabsOptions))->toBeFalse();
});

test('Currency blueprints declare plain-language field descriptions, constraints, subtitles, and lean route telemetry', function (): void {
	$wire = wire();
	$users = $wire->users;
	$entries = Entries::requireInstance($wire);
	CurrencyBlueprints::register($entries, true);

	$defs = CurrencyBlueprints::definitions(Currency::instance($wire));

	$settingsFields = $defs[CurrencyBlueprints::TYPE_SETTINGS]['fields'] ?? [];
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
	] as $editableField) {
		expect(trim((string) ($settingsFields[$editableField]['description'] ?? '')))->not->toBe('');
	}
	expect($settingsFields['tcmb_rate_type']['requiredIf'] ?? null)->toBe('active_provider=tcmb')
		->and($settingsFields['sync_interval_hours']['required'] ?? false)->toBeTrue()
		->and($settingsFields['visitor_cookie_days']['required'] ?? false)->toBeTrue()
		->and($settingsFields['history_retention_days']['required'] ?? false)->toBeTrue();

	$currencyDef = $defs[CurrencyBlueprints::TYPE_CURRENCIES] ?? [];
	expect($currencyDef['labelField'] ?? null)->toBe('code')
		->and($currencyDef['subtitleField'] ?? null)->toBe('title');
	foreach ($currencyDef['columns'] ?? [] as $col) {
		expect(trim((string) ($currencyDef['columnLabels'][$col] ?? '')))->not->toBe('');
	}
	$currencyFields = $currencyDef['fields'] ?? [];
	expect($currencyFields)->not->toHaveKey('is_active')
		->and($currencyFields['rate_source']['default'] ?? null)->toBe('auto')
		->and($currencyFields['rate_source']['label'] ?? null)->toBe('Source')
		->and(array_keys($currencyFields['rate_source']['options'] ?? []))->toContain('auto', 'manual', 'ecb', 'tcmb');
	foreach ([
		'code',
		'title',
		'symbol',
		'minor_units',
		'exchange_rate',
		'spread_percent',
		'rounding_increment',
		'rate_source',
		'is_base',
		'sort_order',
	] as $fieldName) {
		expect(trim((string) ($currencyFields[$fieldName]['description'] ?? '')))->not->toBe('');
	}
	expect($currencyFields['title']['maxLength'] ?? null)->toBe(120)
		->and($currencyFields['symbol']['maxLength'] ?? null)->toBe(16)
		->and($currencyFields['minor_units']['required'] ?? false)->toBeTrue()
		->and($currencyFields['rounding_increment']['required'] ?? false)->toBeTrue()
		->and($currencyFields['rate_source']['required'] ?? false)->toBeTrue()
		->and($currencyFields['sort_order']['min'] ?? null)->toBe(-9999)
		->and($currencyFields['sort_order']['max'] ?? null)->toBe(99999);

	$historyDef = $defs[CurrencyBlueprints::TYPE_RATE_HISTORY] ?? [];
	expect($historyDef['labelField'] ?? null)->toBe('pair')
		->and($historyDef['subtitleField'] ?? null)->toBe('effective_date');
	foreach ($historyDef['columns'] ?? [] as $col) {
		expect(trim((string) ($historyDef['columnLabels'][$col] ?? '')))->not->toBe('');
	}

	// Non-overview routes avoid loading full Currency telemetry lists; overview loads full telemetry + collectionMeta on list routes
	$origUser = $wire->user;
	$su = $users->find('roles=superuser, include=all, limit=1')->first();
	$process = new ProcessCurrency();
	$wire->wire($process);
	$process->init();

	try {
		if ($su instanceof User && $su->id > 0) {
			$users->setCurrentUser($su);
		}

		$overviewProps = currencyTestExtractIslandProps($process->execute(), 'Currency/Workspace');
		$currenciesProps = currencyTestExtractIslandProps($process->executeCurrencies(), 'Currency/Workspace');
		$historyProps = currencyTestExtractIslandProps($process->executeHistory(), 'Currency/Workspace');

		expect($overviewProps['telemetry'])->toBeArray()
			->and($overviewProps['telemetry']['currencies'] ?? [])->not->toBeEmpty()
			->and(array_key_exists('telemetry', $currenciesProps))->toBeTrue()
			->and($currenciesProps['telemetry'])->toBeNull()
			->and($currenciesProps['collectionMeta']['addHref'] ?? '')->toContain('edit/')
			->and(array_key_exists('telemetry', $historyProps))->toBeTrue()
			->and($historyProps['telemetry'])->toBeNull()
			->and($historyProps['collectionMeta']['title'] ?? '')->toBe('Rate History');
	} finally {
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
	}
});

test('Entries::resolveReferenceEditUrl resolves Currency edit and settings URLs with RBAC while preserving non-Currency blueprints', function (): void {
	$wire = wire();
	$users = $wire->users;
	$roles = $wire->roles;
	/** @var Entries $entries */
	$entries = Entries::requireInstance($wire);
	/** @var \ProcessWire\Currency $currency */
	$currency = \ProcessWire\Currency::requireInstance($wire);
	CurrencyBlueprints::register($entries, true);

	$origUser = $wire->user;
	$su = $users->find('roles=superuser, include=all, limit=1')->first();
	$guest = $users->getGuestUser();

	$currenciesBp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
	$settingsBp = $entries->registry()->get(CurrencyBlueprints::TYPE_SETTINGS);
	$historyBp = $entries->registry()->get(CurrencyBlueprints::TYPE_RATE_HISTORY);
	expect($currenciesBp)->toBeInstanceOf(\Totoglu\Entries\Schema\Blueprint::class)
		->and($settingsBp)->toBeInstanceOf(\Totoglu\Entries\Schema\Blueprint::class)
		->and($historyBp)->toBeInstanceOf(\Totoglu\Entries\Schema\Blueprint::class);

	$eur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all, limit=1');
	$settingsItem = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	$dummyHistory = $entries->create(CurrencyBlueprints::TYPE_RATE_HISTORY, [
		'pair' => 'EUR/USD',
		'effective_date' => '2026-01-01',
		'rate_decimal' => '1.08540000',
		'provider' => 'manual',
	]);
	expect($eur)->toBeInstanceOf(EntryItem::class)
		->and($settingsItem)->toBeInstanceOf(EntryItem::class);

	$createdUsers = [];
	$createdRoles = [];
	try {
		if ($su instanceof User && $su->id > 0) {
			$users->setCurrentUser($su);
		}

		// Superuser / currency-admin sees edit URL for currencies, settings URL for settings, empty for rate-history
		expect($entries->resolveReferenceEditUrl($eur, $currenciesBp))->toBe($currency->adminUrl('edit/?id=' . rawurlencode($eur->id)))
			->and($entries->resolveReferenceEditUrl($settingsItem, $settingsBp))->toBe($currency->adminUrl('settings/'))
			->and($entries->resolveReferenceEditUrl($dummyHistory, $historyBp))->toBe('');

		// View-only role sees currency edit URL, but NOT settings URL
		foreach (['currency-ref-view-user', 'currency-ref-none-user'] as $uname) {
			$stale = $users->get('name=' . $uname);
			if ($stale instanceof User && $stale->id > 0) {
				$users->delete($stale);
			}
		}
		foreach (['currency-ref-view-role', 'currency-ref-none-role'] as $rname) {
			$stale = $roles->get('name=' . $rname);
			if ($stale instanceof \ProcessWire\Role && $stale->id > 0) {
				$roles->delete($stale);
			}
		}

		$viewRole = $roles->add('currency-ref-view-role');
		$viewRole->addPermission(\ProcessWire\Currency::PERMISSION_VIEW);
		$roles->save($viewRole);
		$createdRoles[] = $viewRole;

		$viewUser = $users->add('currency-ref-view-user');
		$viewUser->pass = 'Str0ng#Pass!9876';
		$viewUser->addRole($viewRole);
		$users->save($viewUser);
		$createdUsers[] = $viewUser;

		$users->setCurrentUser($viewUser);
		expect($entries->resolveReferenceEditUrl($eur, $currenciesBp))->toBe($currency->adminUrl('edit/?id=' . rawurlencode($eur->id)))
			->and($entries->resolveReferenceEditUrl($settingsItem, $settingsBp))->toBe('')
			->and($entries->resolveReferenceEditUrl($dummyHistory, $historyBp))->toBe('');

		// Guest gets empty URLs for all Currency blueprints
		if ($guest instanceof User) {
			$users->setCurrentUser($guest);
			expect($entries->resolveReferenceEditUrl($eur, $currenciesBp))->toBe('')
				->and($entries->resolveReferenceEditUrl($settingsItem, $settingsBp))->toBe('');
		}
	} finally {
		if ($su instanceof User && $su->id > 0) {
			$users->setCurrentUser($su);
		}
		foreach ($createdUsers as $u) {
			if ($u->id > 0) {
				try {
					$users->delete($u);
				} catch (\Throwable) {
				}
			}
		}
		foreach ($createdRoles as $r) {
			if ($r->id > 0) {
				try {
					$roles->delete($r);
				} catch (\Throwable) {
				}
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
	}
});


test('RateHistoryDataProvider strips editUrl, inertiaShared merges companionI18nProps, and ?modal=1 renders inline', function (): void {
	$wire = wire();
	$currency = Currency::requireInstance($wire);
	$entries = Entries::requireInstance($wire);
	/** @var React $react */
	$react = wire('react');
	$users = $wire->users;
	$origUser = $users->getCurrentUser();
	$su = $users->get('roles=superuser');
	if ($su instanceof User && $su->id > 0) {
		$users->setCurrentUser($su);
	}

	$proc = new ProcessCurrency();
	$wire->wire($proc);
	$proc->init();

	$historyDate = '2026-01-09';
	$historyName = \Totoglu\Currency\Storage\RateHistoryRepository::buildEntryName('ecb', 'EUR', 'USD', $historyDate);
	$createdHistory = null;

	try {
		// 1. RateHistoryDataProvider strips editUrl and recordActions and rejects mutations
		$currency->rateHistory()->record('EUR', 'USD', '1.08120000', 'ecb', $historyDate);
		$createdHistory = $entries->findOne('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', name=' . $wire->sanitizer->selectorValue($historyName) . ', include=all');

		$mgr = new CurrencyWorkspaceManager($entries);
		$wire->wire($mgr);
		$historyViewport = $mgr->configureHistoryViewport($currency->adminUrl(), $react);
		expect($historyViewport['records'] ?? [])->not->toBeEmpty();
		foreach ($historyViewport['records'] ?? [] as $row) {
			expect((string) ($row['_editUrl'] ?? ''))->toBe('')
				->and($row['_actions'] ?? [])->toBe([]);
		}

		$historyProvider = new \Totoglu\Currency\Provider\RateHistoryDataProvider();
		$wire->wire($historyProvider);
		expect($historyProvider->isLocked())->toBeTrue()
			->and(static fn() => $historyProvider->mutate('delete', ['fake-id']))->toThrow(\ProcessWire\WirePermissionException::class);

		// 2. ProcessCurrency::inertiaShared() includes all Entries::companionI18nProps() keys
		$shared = $proc->inertiaShared();
		foreach (array_keys($entries->companionI18nProps()) as $companionKey) {
			expect($shared)->toHaveKey($companionKey);
		}

		// 3. ?modal=1 renders inlineSingle=true, modal=true, and omits header button cloning on settings & edit
		$wire->input->get->set('modal', '1');
		$settingsProps = currencyTestExtractIslandProps($proc->___executeSettings(), 'Entries/RecordEditor');
		expect($settingsProps['modal'] ?? false)->toBeTrue()
			->and($settingsProps['inlineSingle'] ?? false)->toBeTrue()
			->and((string) json_encode($settingsProps['formSchema'] ?? []))->not->toContain('"showInHeader":true')
			->and((string) ($settingsProps['formSchema']['action'] ?? ''))->toContain('modal=1');

		$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
		expect($usd)->toBeInstanceOf(EntryItem::class);
		if ($usd instanceof EntryItem) {
			$wire->input->get->set('id', $usd->id);
			$editProps = currencyTestExtractIslandProps($proc->___executeEdit(), 'Entries/RecordEditor');
			expect($editProps['modal'] ?? false)->toBeTrue()
				->and($editProps['inlineSingle'] ?? false)->toBeTrue()
				->and((string) json_encode($editProps['formSchema'] ?? []))->not->toContain('"showInHeader":true');
		}
	} finally {
		$wire->input->get->removeAll();
		if ($createdHistory instanceof EntryItem && $createdHistory->id !== '') {
			try {
				$entries->delete($createdHistory);
			} catch (\Throwable) {
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
	}
});
