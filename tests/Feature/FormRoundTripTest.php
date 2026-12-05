<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Feature;

use ProcessWire\HookEvent;
use ProcessWire\Inertia;
use ProcessWire\ProcessCurrency;
use ProcessWire\User;
use ProcessWire\Users;
use ProcessWire\Entries;
use ProcessWire\WirePermissionException;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Entries\Entity\EntryItem;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * Decode Inertia page/island props emitted by ProcessCurrency GET/validation renders.
 *
 * @return array<string, mixed>
 */
function currencyRtDecodePageProps(string $html): array
{
	$trimmed = trim($html);
	if ($trimmed !== '') {
		if (str_starts_with($trimmed, '{')) {
			/** @var mixed $json */
			$json = json_decode($trimmed, true);
			if (is_array($json) && isset($json['props']) && is_array($json['props'])) {
				/** @var array<string, mixed> $props */
				$props = $json['props'];
				return $props;
			}
		}

		$prev = libxml_use_internal_errors(true);
		try {
			$dom = new \DOMDocument('1.0', 'UTF-8');
			$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
			$xpath = new \DOMXPath($dom);

			foreach (['data-react-island', 'data-inertia-island'] as $attr) {
				$nodes = $xpath->query('//*[@' . $attr . ']/@data-props');
				if ($nodes instanceof \DOMNodeList && $nodes->length > 0) {
					/** @var mixed $decoded */
					$decoded = json_decode((string) ($nodes->item(0)?->nodeValue ?? ''), true);
					if (is_array($decoded)) {
						/** @var array<string, mixed> $decoded */
						return $decoded;
					}
				}
			}

			$pageNodes = $xpath->query('//*[@data-page]/@data-page');
			if ($pageNodes instanceof \DOMNodeList && $pageNodes->length > 0) {
				/** @var mixed $decoded */
				$decoded = json_decode((string) ($pageNodes->item(0)?->nodeValue ?? ''), true);
				if (is_array($decoded) && isset($decoded['props']) && is_array($decoded['props'])) {
					/** @var array<string, mixed> $props */
					$props = $decoded['props'];
					return $props;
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
			if (isset($pageObject['props']) && is_array($pageObject['props'])) {
				/** @var array<string, mixed> $props */
				$props = $pageObject['props'];
				return $props;
			}
		}
	}

	throw new \RuntimeException('Malformed Inertia payload in rendered HTML.');
}

/**
 * Flatten serialized SchemaForm fields keyed by field name (walking nested tabs/children cleanly).
 *
 * @param array<int|string, mixed> $nodesOrSchema
 * @return array<string, array<string, mixed>>
 */
function currencyRtIndexSchemaFields(array $nodesOrSchema): array
{
	$indexed = [];
	$walk = static function (array $items) use (&$walk, &$indexed): void {
		foreach ($items as $node) {
			if (!is_array($node)) {
				continue;
			}
			if (isset($node['tabs']) && is_array($node['tabs'])) {
				foreach ($node['tabs'] as $tab) {
					if (is_array($tab) && isset($tab['fields']) && is_array($tab['fields'])) {
						$walk($tab['fields']);
					}
				}
			}
			if (isset($node['name']) && is_string($node['name']) && $node['name'] !== '') {
				$indexed[$node['name']] = $node;
			}
			foreach (['fields', 'children'] as $childKey) {
				if (isset($node[$childKey]) && is_array($node[$childKey])) {
					$walk($node[$childKey]);
				}
			}
		}
	};

	if (isset($nodesOrSchema['tabs']) && is_array($nodesOrSchema['tabs'])) {
		foreach ($nodesOrSchema['tabs'] as $tab) {
			if (is_array($tab) && isset($tab['fields']) && is_array($tab['fields'])) {
				$walk($tab['fields']);
			}
		}
	}
	if (isset($nodesOrSchema['fields']) && is_array($nodesOrSchema['fields'])) {
		$walk($nodesOrSchema['fields']);
	} elseif (!isset($nodesOrSchema['tabs'])) {
		$walk($nodesOrSchema);
	}

	return $indexed;
}

/**
 * Execute a ProcessCurrency controller callback while capturing any Session::redirect target.
 *
 * @return array{html: string, redirect: ?string}
 */
function currencyRtCaptureController(callable $fn, bool $isPost = false): array
{
	$wire = wire();
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	if ($isPost) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
	} else {
		unset($_SERVER['REQUEST_METHOD']);
	}

	$redirectTarget = null;
	$hookId = $wire->addHookBefore('Session::redirect', static function (HookEvent $event) use (&$redirectTarget): void {
		$redirectTarget = (string) $event->arguments(0);
		$event->replace = true;
		$event->return = null;
	});

	try {
		$html = (string) $fn();
		return ['html' => $html, 'redirect' => $redirectTarget];
	} finally {
		$wire->removeHook($hookId);
		if ($origMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $origMethod;
		}
	}
}

beforeEach(function (): void {
	bootCurrencyForTesting();

	/** @var Users $users */
	$users = wire('users');
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}
});

afterEach(function (): void {
	$wire = wire();
	$wire->input->get->removeAll();
	$wire->input->post->removeAll();
	/** @var Entries $entries */
	$entries = $wire->entries;
	$entries->cache()->clearL1();
	wire('currency')->resetState();
});

test('Settings form save-and-reload round-trip persists every field and validates cookie name', function (): void {
	$wire = wire();
	$currency = bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var ProcessCurrency $process */
	$process = $wire->modules->get('ProcessCurrency');
	$session = $wire->session;

	$settingsEntry = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settingsEntry)->toBeInstanceOf(EntryItem::class);
	if (!$settingsEntry instanceof EntryItem) {
		return;
	}

	$snapshot = [
		'active_provider' => (string) $settingsEntry->getUnformatted('active_provider'),
		'tcmb_rate_type' => (string) $settingsEntry->getUnformatted('tcmb_rate_type'),
		'auto_sync_enabled' => (int) (bool) $settingsEntry->getUnformatted('auto_sync_enabled'),
		'sync_interval_hours' => (int) $settingsEntry->getUnformatted('sync_interval_hours'),
		'default_rounding_mode' => (string) $settingsEntry->getUnformatted('default_rounding_mode'),
		'allow_visitor_override' => (int) (bool) $settingsEntry->getUnformatted('allow_visitor_override'),
		'visitor_cookie_name' => (string) $settingsEntry->getUnformatted('visitor_cookie_name'),
		'visitor_cookie_days' => (int) $settingsEntry->getUnformatted('visitor_cookie_days'),
		'history_retention_days' => (int) $settingsEntry->getUnformatted('history_retention_days'),
	];

	try {
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();

		// 1. Reject invalid visitor_cookie_name without corrupting persisted settings
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencySettings',
			'submit_save_settings' => 'Save',
			'active_provider' => 'ecb',
			'_auto_sync_enabled_' => '1',
			'auto_sync_enabled' => '1',
			'sync_interval_hours' => '24',
			'default_rounding_mode' => 'half_up',
			'_allow_visitor_override_' => '1',
			'allow_visitor_override' => '1',
			'visitor_cookie_name' => 'bad cookie!',
			'visitor_cookie_days' => '30',
			'history_retention_days' => '365',
		]);

		$invalidRes = currencyRtCaptureController(static fn(): string => $process->executeSettings(), true);
		expect($invalidRes['redirect'])->toBeNull();
		$invalidProps = currencyRtDecodePageProps($invalidRes['html']);
		/** @var array<string, mixed> $invalidErrors */
		$invalidErrors = is_array($invalidProps['formSchema']['errors'] ?? null) ? $invalidProps['formSchema']['errors'] : [];
		expect($invalidErrors)->toHaveKey('visitor_cookie_name');

		// 2. Submit updated valid settings across every editable control (including TCMB & 0 retention)
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencySettings',
			'submit_save_settings' => 'Save',
			'active_provider' => 'tcmb',
			'tcmb_rate_type' => 'banknote_buying',
			'_auto_sync_enabled_' => '1',
			'sync_interval_hours' => '12',
			'default_rounding_mode' => 'half_even',
			'_allow_visitor_override_' => '1',
			'visitor_cookie_name' => 'shop_fx_ccy',
			'visitor_cookie_days' => '45',
			'history_retention_days' => '0',
		]);

		$saveRes = currencyRtCaptureController(static fn(): string => $process->executeSettings(), true);
		expect($saveRes['redirect'])->toContain('/settings/');

		$entries->cache()->clearL1();
		$currency->resetState();

		$reloadedDb = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		expect($reloadedDb)->toBeInstanceOf(EntryItem::class);
		if ($reloadedDb instanceof EntryItem) {
			expect((string) $reloadedDb->getUnformatted('active_provider'))->toBe('tcmb')
				->and((string) $reloadedDb->getUnformatted('tcmb_rate_type'))->toBe('banknote_buying')
				->and((bool) $reloadedDb->getUnformatted('auto_sync_enabled'))->toBeFalse()
				->and((int) $reloadedDb->getUnformatted('sync_interval_hours'))->toBe(12)
				->and((string) $reloadedDb->getUnformatted('default_rounding_mode'))->toBe('half_even')
				->and((bool) $reloadedDb->getUnformatted('allow_visitor_override'))->toBeFalse()
				->and((string) $reloadedDb->getUnformatted('visitor_cookie_name'))->toBe('shop_fx_ccy')
				->and((int) $reloadedDb->getUnformatted('visitor_cookie_days'))->toBe(45)
				->and((int) $reloadedDb->getUnformatted('history_retention_days'))->toBe(0);
		}

		// Reload form via GET and inspect every field value hydrated to SchemaForm
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$getRes = currencyRtCaptureController(static fn(): string => $process->executeSettings());
		expect($getRes['redirect'])->toBeNull();
		$reloadProps = currencyRtDecodePageProps($getRes['html']);
		/** @var array<string, mixed> $reloadSettingsForm */
		$reloadSettingsForm = is_array($reloadProps['formSchema'] ?? null) ? $reloadProps['formSchema'] : [];
		$fields = currencyRtIndexSchemaFields($reloadSettingsForm);

		expect((string) ($fields['active_provider']['value'] ?? ''))->toBe('tcmb')
			->and((string) ($fields['tcmb_rate_type']['value'] ?? ''))->toBe('banknote_buying')
			->and((string) ($fields['auto_sync_enabled']['value'] ?? ''))->toBe('0')
			->and((string) ($fields['sync_interval_hours']['value'] ?? ''))->toBe('12')
			->and((string) ($fields['default_rounding_mode']['value'] ?? ''))->toBe('half_even')
			->and((string) ($fields['allow_visitor_override']['value'] ?? ''))->toBe('0')
			->and((string) ($fields['visitor_cookie_name']['value'] ?? ''))->toBe('shop_fx_ccy')
			->and((string) ($fields['visitor_cookie_days']['value'] ?? ''))->toBe('45')
			->and((string) ($fields['history_retention_days']['value'] ?? ''))->toBe('0');

		// 3. Toggle booleans ON and submit blank visitor_cookie_name -> defaults cleanly to pw_currency
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->post->removeAll();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencySettings',
			'submit_save_settings' => 'Save',
			'active_provider' => 'ecb',
			'_auto_sync_enabled_' => '1',
			'auto_sync_enabled' => '1',
			'sync_interval_hours' => '24',
			'default_rounding_mode' => 'half_up',
			'_allow_visitor_override_' => '1',
			'allow_visitor_override' => '1',
			'visitor_cookie_name' => '   ',
			'visitor_cookie_days' => '30',
			'history_retention_days' => '90',
		]);
		$secondSave = currencyRtCaptureController(static fn(): string => $process->executeSettings(), true);
		expect($secondSave['redirect'])->toContain('/settings/');

		$entries->cache()->clearL1();
		$currency->resetState();
		$reloadedSecond = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		expect((string) ($reloadedSecond?->getUnformatted('visitor_cookie_name') ?? ''))->toBe('pw_currency')
			->and((bool) ($reloadedSecond?->getUnformatted('auto_sync_enabled') ?? false))->toBeTrue()
			->and((bool) ($reloadedSecond?->getUnformatted('allow_visitor_override') ?? false))->toBeTrue();
	} finally {
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$restoreItem = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restoreItem instanceof EntryItem) {
			$restoreItem->of(false);
			foreach ($snapshot as $key => $val) {
				$restoreItem->set($key, $val);
			}
			$entries->save($restoreItem);
		}
		$entries->cache()->clearL1();
		$currency->resetState();
	}
});

test('Currency create and edit form save-and-reload round-trip preserves decimals, toggles, integers, and is_base', function (): void {
	$wire = wire();
	$currency = bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var ProcessCurrency $process */
	$process = $wire->modules->get('ProcessCurrency');
	$session = $wire->session;

	$createdId = '';
	try {
		// Remove any leftover PEN from interrupted runs
		$existingPen = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=PEN, include=all, limit=1');
		if ($existingPen instanceof EntryItem) {
			$entries->delete($existingPen);
		}

		// 1. Render Add form via GET and submit new PEN currency (status=published via EntryEditor)
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$addGet = currencyRtCaptureController(static fn(): string => $process->executeEdit());
		expect($addGet['redirect'])->toBeNull();

		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencyEdit',
			'submit_save_currency' => 'Save',
			'code' => 'PEN',
			'title' => 'Peruvian Sol RoundTrip',
			'symbol' => 'S/',
			'minor_units' => '2',
			'exchange_rate' => '4.025',
			'spread_percent' => '1.5',
			'rounding_increment' => '5',
			'rate_source' => 'manual',
			'sort_order' => '25',
		]);

		$createRes = currencyRtCaptureController(static fn(): string => $process->executeEdit(), true);
		expect($createRes['redirect'])->not->toBeNull();
		if (is_string($createRes['redirect']) && preg_match('/[?&]id=([^&]+)/', $createRes['redirect'], $m) === 1) {
			$createdId = urldecode($m[1]);
		}

		$entries->cache()->clearL1();
		$currency->resetState();
		$dbCreated = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=PEN, include=all, limit=1');
		expect($dbCreated)->toBeInstanceOf(EntryItem::class);
		if (!$dbCreated instanceof EntryItem) {
			return;
		}
		$createdId = (string) $dbCreated->id;

		expect((string) $dbCreated->getUnformatted('code'))->toBe('PEN')
			->and((string) $dbCreated->getUnformatted('title'))->toBe('Peruvian Sol RoundTrip')
			->and((string) $dbCreated->getUnformatted('symbol'))->toBe('S/')
			->and((int) $dbCreated->getUnformatted('minor_units'))->toBe(2)
			->and((string) $dbCreated->getUnformatted('exchange_rate'))->toBe('4.02500000')
			->and((string) $dbCreated->getUnformatted('spread_percent'))->toBe('1.50')
			->and((int) $dbCreated->getUnformatted('rounding_increment'))->toBe(5)
			->and((string) $dbCreated->getUnformatted('rate_source'))->toBe('manual')
			->and((bool) $dbCreated->getUnformatted('is_base'))->toBeFalse()
			->and($dbCreated->isPublished())->toBeTrue()
			->and((int) $dbCreated->getUnformatted('sort_order'))->toBe(25);

		// Reload Edit form via GET (?id=...) and verify hydrated SchemaForm fields
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$wire->input->get->set('id', $createdId);
		$reloadCreate = currencyRtCaptureController(static fn(): string => $process->executeEdit());
		$createProps = currencyRtDecodePageProps($reloadCreate['html']);
		/** @var array<string, mixed> $createFormSchema */
		$createFormSchema = is_array($createProps['formSchema'] ?? null) ? $createProps['formSchema'] : [];
		$fields = currencyRtIndexSchemaFields($createFormSchema);

		expect((string) ($fields['code']['value'] ?? ''))->toBe('PEN')
			->and((string) ($fields['title']['value'] ?? ''))->toBe('Peruvian Sol RoundTrip')
			->and((string) ($fields['exchange_rate']['value'] ?? ''))->toBe('4.02500000')
			->and((string) ($fields['spread_percent']['value'] ?? ''))->toBe('1.50')
			->and((string) ($fields['rounding_increment']['value'] ?? ''))->toBe('5')
			->and((string) ($fields['rate_source']['value'] ?? ''))->toBe('manual')
			->and($fields)->not->toHaveKey('is_base')
			->and($fields)->not->toHaveKey('is_active')
			->and((string) ($fields['sort_order']['value'] ?? ''))->toBe('25');

		// 2. Reject attempted is_base spoof ('1') with WirePermissionException
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->get->set('id', $createdId);
		$wire->input->post->removeAll();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencyEdit',
			'submit_save_currency' => 'Save',
			'code' => 'PEN',
			'title' => 'Spoof Attempt',
			'symbol' => 'PEN',
			'minor_units' => '0',
			'exchange_rate' => '4.125',
			'spread_percent' => '0.75',
			'rounding_increment' => '1',
			'rate_source' => 'auto',
			'_is_base_' => '1',
			'is_base' => '1',
			'sort_order' => '30',
		]);
		expect(static fn(): array => currencyRtCaptureController(static fn(): string => $process->executeEdit(), true))
			->toThrow(WirePermissionException::class);

		// 3. Edit existing currency with native unpublished status + rate_source=auto and verify persistence across reload
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$wire->input->get->set('id', $createdId);
		$wire->input->post->removeAll();
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'_InputfieldForm' => 'ProcessCurrencyEdit',
			'submit_save_currency' => 'Save',
			'code' => 'PEN',
			'title' => 'Peruvian Sol Updated',
			'symbol' => 'S/.',
			'minor_units' => '0',
			'exchange_rate' => '4.125',
			'spread_percent' => '0.75',
			'rounding_increment' => '1',
			'rate_source' => 'auto',
			'_entries_item_status' => (string) (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED),
			'sort_order' => '30',
		]);
		$editRes = currencyRtCaptureController(static fn(): string => $process->executeEdit(), true);
		expect($editRes['redirect'])->toContain('id=' . urlencode($createdId));

		$entries->cache()->clearL1();
		$currency->resetState();
		$reloadedEntry = $entries->get($createdId);
		expect($reloadedEntry?->hasStatus(EntryItem::STATUS_UNPUBLISHED))->toBeTrue()
			->and($currency->converter()->findCurrency('PEN', true))->toBeNull();

		$wire->input->get->set('id', $createdId);
		$wire->input->post->removeAll();
		$reloadEdit = currencyRtCaptureController(static fn(): string => $process->executeEdit());
		$editProps = currencyRtDecodePageProps($reloadEdit['html']);
		/** @var array<string, mixed> $editedFormSchema */
		$editedFormSchema = is_array($editProps['formSchema'] ?? null) ? $editProps['formSchema'] : [];
		$editedFields = currencyRtIndexSchemaFields($editedFormSchema);

		expect((string) ($editedFields['title']['value'] ?? ''))->toBe('Peruvian Sol Updated')
			->and((string) ($editedFields['symbol']['value'] ?? ''))->toBe('S/.')
			->and((string) ($editedFields['minor_units']['value'] ?? ''))->toBe('0')
			->and((string) ($editedFields['exchange_rate']['value'] ?? ''))->toBe('4.12500000')
			->and((string) ($editedFields['spread_percent']['value'] ?? ''))->toBe('0.75')
			->and((string) ($editedFields['rounding_increment']['value'] ?? ''))->toBe('1')
			->and((string) ($editedFields['rate_source']['value'] ?? ''))->toBe('auto')
			->and($editedFields)->not->toHaveKey('is_base')
			->and((string) ($editedFields['_entries_item_status']['value'] ?? ''))->toBe((string) (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED))
			->and((string) ($editedFields['sort_order']['value'] ?? ''))->toBe('30');
	} finally {
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		if ($createdId !== '') {
			$target = $entries->get($createdId);
			if ($target instanceof EntryItem && !(bool) $target->getUnformatted('is_base')) {
				$entries->delete($target);
			}
		}
		$fallback = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=PEN, include=all, limit=1');
		if ($fallback instanceof EntryItem && !(bool) $fallback->getUnformatted('is_base')) {
			$entries->delete($fallback);
		}
		$entries->cache()->clearL1();
		$currency->resetState();
	}
});
