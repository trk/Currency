<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Feature;

use ProcessWire\HookEvent;
use ProcessWire\ProcessCurrency;
use ProcessWire\React;
use ProcessWire\Role;
use ProcessWire\User;
use ProcessWire\Users;
use ProcessWire\Currency;
use ProcessWire\Entries;
use ProcessWire\WireException;
use ProcessWire\WirePermissionException;
use Totoglu\Currency\Http\WireHttpTransport;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Currency\Support\CurrencyWorkspaceManager;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Provider\EntriesDataProvider;
use Totoglu\React\Contract\ReactDataProviderInterface;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * @var int $currencySecOriginalUserId
 */
$currencySecOriginalUserId = 0;

beforeEach(function () use (&$currencySecOriginalUserId): void {
	bootCurrencyForTesting();

	/** @var Users $users */
	$users = wire('users');
	$currencySecOriginalUserId = (int) wire('user')->id;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}
});

afterEach(function () use (&$currencySecOriginalUserId): void {
	/** @var Users $users */
	$users = wire('users');
	if ($currencySecOriginalUserId > 0) {
		$orig = $users->get($currencySecOriginalUserId);
		if ($orig instanceof User && $orig->id > 0) {
			$users->setCurrentUser($orig);
		}
	}

	/** @var Entries $entries */
	$entries = wire('entries');
	$entries->cache()->clearL1();
	gc_collect_cycles();
});

test('enforces SSRF and HTTPS-only outbound validation on WireHttpTransport', function (): void {
	$transport = new WireHttpTransport();
	wire($transport);

	$blockedUrls = [
		'http://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml',
		'https://127.0.0.1/rates.xml',
		'https://0.0.0.1/rates.xml',
		'https://100.64.0.1/rates.xml',
		'https://100.127.255.254/rates.xml',
		'https://198.18.0.1/rates.xml',
		'https://[::ffff:100.64.0.1]/rates.xml',
		'https://[::ffff:127.0.0.1]/rates.xml',
		'https://[fd00::1]/rates.xml',
		'https://[fe80::1]/rates.xml',
		'https://169.254.169.254/latest/meta-data/',
		'https://10.0.0.5/internal.xml',
		'https://192.168.1.10/rates.xml',
		'https://[::1]/rates.xml',
		'https://localhost/rates.xml',
		'https://service.internal/rates.xml',
		'https://site.local/rates.xml',
		'https://dev.test/rates.xml',
		'https://bad.invalid/rates.xml',
		'https://hidden.onion/rates.xml',
		'https://admin:secret@www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml',
		'file:///etc/passwd',
	];

	foreach ($blockedUrls as $url) {
		expect(WireHttpTransport::isSafePublicHttpsUrl($url))->toBeFalse("URL should be rejected: {$url}")
			->and(fn() => $transport->get($url))->toThrow(\InvalidArgumentException::class);
	}

	expect(WireHttpTransport::isSafePublicHttpsUrl('https://100.128.0.1/rates.xml'))->toBeTrue();

	// Verify injected DNS resolution enforces SSRF checks on resolved A/AAAA IPs (including mixed public+private & empty DNS)
	$badDnsCases = [
		'loopback' => ['127.0.0.1'],
		'rfc1918' => ['10.0.0.5'],
		'cgnat' => ['100.64.0.1'],
		'link-local' => ['169.254.169.254'],
		'v4-mapped-v6' => ['::ffff:100.64.0.1'],
		'ula-v6' => ['fd00::1'],
		'mixed-public-private' => ['80.90.16.91', '10.0.0.1'],
		'empty' => [],
	];

	foreach ($badDnsCases as $label => $resolvedIps) {
		$guardedTransport = new WireHttpTransport(static fn(string $host): array => $resolvedIps);
		wire($guardedTransport);
		expect(fn() => $guardedTransport->get("https://{$label}.example.com/rates.xml"))
			->toThrow(\InvalidArgumentException::class);
	}
});

test('enforces 3-tier RBAC, rejects guest and numeric-id bypasses, and guards currency-rate-history EntriesDataProvider', function (): void {
	/** @var Users $users */
	$users = wire('users');
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	expect($superuser)->toBeInstanceOf(User::class);
	$guest = $users->getGuestUser();
	expect($guest)->toBeInstanceOf(User::class);

	try {
		if ($guest instanceof User) {
			$users->setCurrentUser($guest);
		}
		expect(CurrencyAccess::canView($guest))->toBeFalse()
			->and(CurrencyAccess::canManage($guest))->toBeFalse()
			->and(CurrencyAccess::canAdmin($guest))->toBeFalse()
			->and(CurrencyAccess::hasSafePermission($guest, '37'))->toBeFalse()
			->and(CurrencyAccess::hasSafePermission($guest, Currency::PERMISSION_ADMIN))->toBeFalse()
			->and(ProcessCurrency::checkAccess(['user' => $guest]))->toBeFalse()
			->and(fn() => CurrencyAccess::assertView($guest))->toThrow(WirePermissionException::class)
			->and(fn() => CurrencyAccess::assertManage($guest))->toThrow(WirePermissionException::class)
			->and(fn() => CurrencyAccess::assertAdmin($guest))->toThrow(WirePermissionException::class);

		// Non-privileged authenticated user lacking currency-* permissions must be rejected by currency-rate-history EntriesDataProvider
		$provider = new EntriesDataProvider(CurrencyBlueprints::TYPE_RATE_HISTORY);
		wire($provider);
		$noPermUser = null;
		try {
			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
			$staleNoPerm = $users->get('name=currency-no-perm-test-user');
			if ($staleNoPerm instanceof User && $staleNoPerm->id > 0) {
				$users->delete($staleNoPerm);
			}
			$noPermUser = $users->add('currency-no-perm-test-user');
			$noPermUser->pass = 'Str0ng#Pass!9876';
			$users->save($noPermUser);
			$users->setCurrentUser($noPermUser);
			expect(static fn () => $provider->query(['limit' => 25]))->toThrow(WirePermissionException::class);
		} finally {
			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
			if ($noPermUser instanceof User && $noPermUser->id > 0) {
				$users->delete($noPermUser);
			}
		}

		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
			expect(CurrencyAccess::canView($superuser))->toBeTrue()
				->and(CurrencyAccess::canManage($superuser))->toBeTrue()
				->and(CurrencyAccess::canAdmin($superuser))->toBeTrue()
				->and(ProcessCurrency::checkAccess(['user' => $superuser]))->toBeTrue()
				->and(CurrencyAccess::hasSafePermission($superuser, '37'))->toBeFalse()
				->and($provider->isLocked())->toBeTrue();
		}
	} finally {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
	}
});

test('prevents base currency RBAC bypass and protects executeConvert and executeSetBase permissions', function (): void {
	$defs = CurrencyBlueprints::definitions();
	expect($defs[CurrencyBlueprints::TYPE_CURRENCIES]['fields']['is_base']['readOnly'] ?? false)->toBeTrue();

	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');
	/** @var Users $users */
	$users = wire('users');
	$roles = wire('roles');
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$guest = $users->getGuestUser();

	// Direct EntryItem save cannot flip non-base USD to base=1 or unset EUR base=0 without setBaseCurrency()
	$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
	$eur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all, limit=1');
	expect($usd)->toBeInstanceOf(EntryItem::class)
		->and($eur)->toBeInstanceOf(EntryItem::class);

	if ($usd instanceof EntryItem) {
		$usd->of(false);
		$usd->set('is_base', 1);
		expect(fn() => $entries->save($usd))->toThrow(WireException::class);
	}
	if ($eur instanceof EntryItem) {
		$eur->of(false);
		$eur->set('is_base', 0);
		expect(fn() => $entries->save($eur))->toThrow(WireException::class);
	}
	$entries->cache()->clearL1();
	$currency->resetState();
	expect($currency->baseCurrency()->code)->toBe('EUR');

	// Guest requests to executeConvert() and executeSetBase() must propagate 403 WirePermissionException instead of 422
	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();
	try {
		if ($guest instanceof User) {
			$users->setCurrentUser($guest);
		}
		expect(fn() => $proc->___executeConvert())->toThrow(WirePermissionException::class)
			->and(fn() => $proc->___executeSetBase())->toThrow(WirePermissionException::class);
	} finally {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
	}

	// currency-manage role without currency-admin cannot execute ./set-base/
	$tempRole = null;
	$tempUser = null;

	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		$staleTempUser = $users->get('name=currency-temp-manager-user');
		if ($staleTempUser instanceof User && $staleTempUser->id > 0) {
			$users->delete($staleTempUser);
		}
		$staleTempRole = $roles->get('name=currency-temp-manager');
		if ($staleTempRole instanceof Role && $staleTempRole->id > 0) {
			$roles->delete($staleTempRole);
		}
		$tempRole = $roles->add('currency-temp-manager');
		$tempRole->addPermission(Currency::PERMISSION_VIEW);
		$tempRole->addPermission(Currency::PERMISSION_MANAGE);
		$roles->save($tempRole);

		$tempUser = $users->add('currency-temp-manager-user');
		$tempUser->pass = 'Str0ng#Pass!9876';
		$tempUser->addRole($tempRole);
		$users->save($tempUser);

		$users->setCurrentUser($tempUser);
		expect(CurrencyAccess::canManage($tempUser))->toBeTrue()
			->and(CurrencyAccess::canAdmin($tempUser))->toBeFalse()
			->and(fn() => $proc->___executeSetBase())->toThrow(WirePermissionException::class);
	} finally {
		try {
			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
		} catch (\Throwable) {
		}
		if ($tempUser instanceof User && $tempUser->id > 0) {
			try {
				$users->delete($tempUser);
			} catch (\Throwable) {
			}
		}
		if ($tempRole instanceof Role && $tempRole->id > 0) {
			try {
				$roles->delete($tempRole);
			} catch (\Throwable) {
			}
		}
	}
});

test('protects executeSync endpoint with manage RBAC, POST method guard, and CSRF validation', function (): void {
	$wire = wire();
	/** @var Users $users */
	$users = $wire->users;
	$roles = $wire->roles;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$guest = $users->getGuestUser();

	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();

	$viewRole = null;
	$viewUser = null;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	try {
		// Guest denied
		if ($guest instanceof User) {
			$users->setCurrentUser($guest);
		}
		expect(fn() => $proc->___executeSync())->toThrow(WirePermissionException::class);

		// View-only user (without currency-manage) denied
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		$staleViewUser = $users->get('name=currency-temp-viewer-user');
		if ($staleViewUser instanceof User && $staleViewUser->id > 0) {
			$users->delete($staleViewUser);
		}
		$staleViewRole = $roles->get('name=currency-temp-viewer');
		if ($staleViewRole instanceof Role && $staleViewRole->id > 0) {
			$roles->delete($staleViewRole);
		}
		$viewRole = $roles->add('currency-temp-viewer');
		$viewRole->addPermission(Currency::PERMISSION_VIEW);
		$roles->save($viewRole);

		$viewUser = $users->add('currency-temp-viewer-user');
		$viewUser->pass = 'Str0ng#Pass!9876';
		$viewUser->addRole($viewRole);
		$users->save($viewUser);

		$users->setCurrentUser($viewUser);
		expect(CurrencyAccess::canView($viewUser))->toBeTrue()
			->and(CurrencyAccess::canManage($viewUser))->toBeFalse()
			->and(fn() => $proc->___executeSync())->toThrow(WirePermissionException::class);

		// Superuser GET rejected (POST required) and POST without CSRF rejected
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		unset($_SERVER['REQUEST_METHOD']);
		expect(fn() => $proc->___executeSync())->toThrow(WireException::class);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$wire->input->post->removeAll();
		expect(fn() => $proc->___executeSync())->toThrow(WireException::class);
	} finally {
		$wire->input->post->removeAll();
		if ($origMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $origMethod;
		}
		try {
			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
		} catch (\Throwable) {
		}
		if ($viewUser instanceof User && $viewUser->id > 0) {
			try {
				$users->delete($viewUser);
			} catch (\Throwable) {
			}
		}
		if ($viewRole instanceof Role && $viewRole->id > 0) {
			try {
				$roles->delete($viewRole);
			} catch (\Throwable) {
			}
		}
	}
});

test('install and uninstall leave zero orphaned tables, blueprints, records, permissions, or caches', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');
	/** @var Entries $entries */
	$entries = wire('entries');
	$database = wire('database');
	$permissions = wire('permissions');
	/** @var Users $users */
	$users = wire('users');
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	try {
		// Verify installed state before uninstall
		expect($database->tableExists('currency_rates_history'))->toBeFalse()
			->and($entries->registry()->has(CurrencyBlueprints::TYPE_RATE_HISTORY))->toBeTrue()
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all'))->toBeGreaterThanOrEqual(4);

		/** @var React $react */
		$react = wire('react');
		expect($react->commandSearch()->has('currency'))->toBeTrue()
			->and($react->workspaces()->has('currency'))->toBeTrue()
			->and($react->widgets()->has('currency-overview'))->toBeTrue()
			->and($react->providers()->has('currency:currencies'))->toBeTrue();

		$currency->___uninstall();

		expect($database->tableExists('currency_rates_history'))->toBeFalse()
			->and($entries->registry()->has(CurrencyBlueprints::TYPE_CURRENCIES))->toBeFalse()
			->and($entries->registry()->has(CurrencyBlueprints::TYPE_SETTINGS))->toBeFalse()
			->and($entries->registry()->has(CurrencyBlueprints::TYPE_RATE_HISTORY))->toBeFalse()
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all'))->toBe(0)
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_SETTINGS . ', include=all'))->toBe(0)
			->and($entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all'))->toBe(0)
			->and($react->commandSearch()->has('currency'))->toBeFalse()
			->and($react->workspaces()->has('currency'))->toBeFalse()
			->and($react->widgets()->has('currency-overview'))->toBeFalse()
			->and($react->providers()->has('currency:currencies'))->toBeFalse();

		foreach (['entries_items', 'entries_index', 'entries_history'] as $entriesTable) {
			$tbl = $database->escapeTable($entriesTable);
			$orphanStmt = $database->prepare("SELECT COUNT(*) FROM `{$tbl}` WHERE `type` IN (:t1, :t2, :t3)");
			$orphanStmt->bindValue(':t1', CurrencyBlueprints::TYPE_CURRENCIES);
			$orphanStmt->bindValue(':t2', CurrencyBlueprints::TYPE_SETTINGS);
			$orphanStmt->bindValue(':t3', CurrencyBlueprints::TYPE_RATE_HISTORY);
			$database->execute($orphanStmt);
			$orphanCount = (int) $orphanStmt->fetchColumn();
			expect($orphanCount)->toBe(0, "Orphaned {$entriesTable} rows remained after uninstall: {$orphanCount}");
		}

		foreach (CurrencyAccess::allPermissions() as $permName) {
			$perm = $permissions->find('name=' . $permName, ['cache' => false])->first();
			expect($perm && $perm->id > 0)->toBeFalse("Orphaned permission remained after uninstall: {$permName}")
				->and($permissions->has($permName))->toBeFalse("Cached permission remained after uninstall: {$permName}");
		}

		// Telemetry must degrade gracefully when zero currencies and no history table exist
		$mgr = new CurrencyWorkspaceManager($entries);
		wire($mgr);
		$emptyTel = $mgr->telemetry();
		expect($emptyTel['baseCode'])->toBe('')
			->and($emptyTel['totalCount'])->toBe(0)
			->and($emptyTel['historyCount'])->toBe(0);
	} finally {
		// Re-install cleanly so subsequent suites and live site remain ready even on failure
		foreach ([
			'currency-admin' => 'Administer Currency settings, base currency selection, and currency deletion',
			'currency-manage' => 'Create/edit currencies, edit spreads, and run exchange rate synchronizations',
			'currency-view' => 'View Currency overview, currency definitions, and exchange rate history',
		] as $permName => $title) {
			if (!$permissions->get('name=' . $permName)?->id) {
				$p = $permissions->add($permName);
				$p->title = $title;
				$permissions->save($p);
			}
		}

		$currency->init();
		$currency->___install();
	}

	/** @var React $reactAfter */
	$reactAfter = wire('react');
	expect($database->tableExists('currency_rates_history'))->toBeFalse()
		->and($entries->registry()->has(CurrencyBlueprints::TYPE_RATE_HISTORY))->toBeTrue()
		->and($currency->baseCurrency()->code)->toBe('EUR')
		->and(count($currency->activeCurrencies()))->toBeGreaterThanOrEqual(4)
		->and(count($currency->converter()->allCurrencies()))->toBeGreaterThanOrEqual(35)
		->and($reactAfter->commandSearch()->has('currency'))->toBeTrue();
});

test('hardens executeSetBase return_to redirects and renders 8dp precision in editor metadata', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$session = $wire->session;

	$origUser = $wire->user;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();

	$capturedRedirect = null;
	$hookId = $wire->addHookBefore('Session::redirect', static function (HookEvent $event) use (&$capturedRedirect): void {
		$capturedRedirect = (string) $event->arguments(0);
		$event->replace = true;
		$event->return = null;
	});

	$tinyItem = null;
	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}

		$adminBase = $currency->adminUrl();
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		// Valid ?ws=1 return_to preserved; backslash, CRLF, .. traversal, and external URLs rejected
		$cases = [
			[$adminBase . '?ws=1', $adminBase . '?ws=1'],
			[$adminBase . '..\\evil', $adminBase],
			[$adminBase . '../other/', $adminBase],
			[$adminBase . "\r\nX-Injected: 1", $adminBase],
			['https://evil.example/phish', $adminBase],
		];

		foreach ($cases as [$inputReturnTo, $expectedRedirect]) {
			$capturedRedirect = null;
			$wire->input->post->removeAll();
			$wire->input->post->setArray([
				$tokenName => $tokenValue,
				'code' => 'EUR',
				'return_to' => $inputReturnTo,
			]);
			expect($proc->___executeSetBase())->toBe('')
				->and($capturedRedirect)->toBe($expectedRedirect);
		}

		// Editor extraInfo renders full 8dp decimal string without 6dp float truncation
		$staleMad = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=MAD, include=all');
		if ($staleMad instanceof EntryItem && $staleMad->id !== '' && !(bool) $staleMad->getUnformatted('is_base')) {
			$entries->delete($staleMad);
		}
		$tinyItem = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'MAD',
			'title' => 'Tiny Rate Test',
			'symbol' => 'MAD',
			'minor_units' => 2,
			'exchange_rate' => '0.00001234',
			'rate_source' => 'manual',
		]);
		$tinyItem->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($tinyItem);

		unset($_SERVER['REQUEST_METHOD']);
		$wire->input->post->removeAll();
		$wire->input->get->set('id', $tinyItem->id);
		$editHtml = $proc->___executeEdit();
		expect($editHtml)->toContain('0.00001234');
	} finally {
		$wire->removeHook($hookId);
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		if ($origMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $origMethod;
		}
		if ($tinyItem instanceof EntryItem) {
			try {
				$entries->delete($tinyItem->id);
			} catch (\Throwable) {
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('WireHttpTransport blocks trailing-dot hostnames, dual-stack private AAAA, multicast/TEST-NET/6to4/discard CIDRs, and resolves cross-origin redirects safely', function (): void {
	$transport = new WireHttpTransport();
	wire($transport);

	$extraBlockedUrls = [
		'https://www.ecb.europa.eu./stats/eurofxref/eurofxref-daily.xml',
		'https://224.0.0.1/rates.xml',
		'https://192.0.0.1/rates.xml',
		'https://192.0.2.1/rates.xml',
		'https://198.51.100.1/rates.xml',
		'https://203.0.113.1/rates.xml',
		'https://[2001::1]/rates.xml',
		'https://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/rates.xml',
		'https://[2001:2::1]/rates.xml',
		'https://[2001:10::1]/rates.xml',
		'https://[2001:20::1]/rates.xml',
		'https://[fec0::1]/rates.xml',
		'https://[2002:7f00:1::1]/rates.xml',
		'https://[100::1]/rates.xml',
	];
	foreach ($extraBlockedUrls as $url) {
		expect(WireHttpTransport::isSafePublicHttpsUrl($url))->toBeFalse("Expected SSRF rejection for {$url}")
			->and(fn() => $transport->get($url))->toThrow(\InvalidArgumentException::class);
	}

	foreach ([['80.90.16.91', '::1'], ['80.90.16.91', 'fc00::1']] as $dualStackIps) {
		$resolver = static fn(string $host): array => $dualStackIps;
		$dualTransport = new WireHttpTransport($resolver);
		wire($dualTransport);
		expect(WireHttpTransport::isSafePublicHttpsUrl('https://dual.example.com/rates.xml', $resolver))->toBeFalse()
			->and(fn() => WireHttpTransport::assertSafePublicHttpsUrl('https://dual.example.com/rates.xml', $resolver))
				->toThrow(\InvalidArgumentException::class)
			->and(fn() => $dualTransport->get('https://dual.example.com/rates.xml'))
				->toThrow(\InvalidArgumentException::class);
	}
});

test('Entries cloneItem is blocked, updateMany triggers hooks, setBaseCurrency preserves locked status, and former-base revision restore preserves active base', function (): void {
	$wire = wire();
	$currency = bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;

	$origUser = $users->getCurrentUser();
	$superuser = $users->get('roles=superuser');
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	$tempId = '';
	$origEur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all');
	$origEurWasLocked = $origEur instanceof EntryItem && $origEur->hasStatus(EntryItem::STATUS_LOCKED);

	try {
		$settingsEntry = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		$baseEntry = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all');
		expect($baseEntry)->toBeInstanceOf(EntryItem::class);

		if ($baseEntry instanceof EntryItem && $baseEntry->id !== '') {
			expect(fn() => $entries->cloneItem($baseEntry->id))->toThrow(WireException::class);
		}
		if ($settingsEntry instanceof EntryItem && $settingsEntry->id !== '') {
			expect(fn() => $entries->cloneItem($settingsEntry->id))->toThrow(WireException::class);
		}
		$histItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', include=all');
		if ($histItem instanceof EntryItem && $histItem->id !== '') {
			expect(fn() => $entries->cloneItem($histItem->id))->toThrow(WireException::class);
		}

		// Former-base revision restore test + locked status preservation on setBaseCurrency()
		$existingTemp = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=QZY, include=all');
		if ($existingTemp instanceof EntryItem && $existingTemp->id !== '') {
			$entries->delete($existingTemp->id);
		}

		$temp = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'qzy',
			'title' => 'Former Base Test',
			'symbol' => '¤',
			'minor_units' => 2,
			'exchange_rate' => '2.00000000',
			'rate_source' => 'manual',
			'is_base' => 0,
		]);
		$temp->status = EntryItem::STATUS_PUBLISHED;
		expect($entries->save($temp))->toBeTrue();
		$tempId = $temp->id;

		// Promote QZY to base and record a locked + published revision where QZY has is_base=1
		$currency->converter()->setBaseCurrency('QZY');
		$tempBase = $entries->get($tempId);
		expect($tempBase)->toBeInstanceOf(EntryItem::class);
		if ($tempBase instanceof EntryItem) {
			$tempBase->of(false);
			$tempBase->set('title', 'Former Base Snapshot');
			$tempBase->addStatus(EntryItem::STATUS_LOCKED);
			expect($entries->save($tempBase))->toBeTrue();
		}
		$qzyRevs = $entries->revisions($tempId, 10);
		$baseRev = null;
		foreach ($qzyRevs as $rev) {
			if ($rev instanceof EntryItem && (bool) $rev->getUnformatted('is_base')) {
				$baseRev = $rev;
				break;
			}
		}
		expect($baseRev)->toBeInstanceOf(EntryItem::class);

		// Promote EUR back to base while keeping QZY locked; STATUS_LOCKED must survive setBaseCurrency()
		$currency->converter()->setBaseCurrency('EUR');
		$qzyAfterEurPromo = $entries->get($tempId);
		expect((bool) $qzyAfterEurPromo?->getUnformatted('is_base'))->toBeFalse()
			->and($qzyAfterEurPromo?->hasStatus(EntryItem::STATUS_LOCKED))->toBeTrue();

		// Restore old QZY revision (which has is_base=1); active EUR base MUST stay is_base=1 without extra repair revisions!
		if ($baseRev instanceof EntryItem) {
			$revsBeforeQzy = count($entries->revisions($tempId, 20));
			$restoredQzy = $entries->restoreRevision($tempId, $baseRev->id);
			expect($restoredQzy)->toBeInstanceOf(EntryItem::class)
				->and(count($entries->revisions($tempId, 20)))->toBe($revsBeforeQzy + 1);
		}
		$entries->cache()->clearL1();
		$currency->resetState();

		$qzyReloaded = $entries->get($tempId);
		$eurReloaded = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all');
		expect((bool) $qzyReloaded?->getUnformatted('is_base'))->toBeFalse()
			->and((bool) $eurReloaded?->getUnformatted('is_base'))->toBeTrue()
			->and($currency->baseCurrency()->code)->toBe('EUR');

		// Unlock QZY and test Entries::updateMany() fires saveReady/saved normalization
		if ($qzyReloaded instanceof EntryItem) {
			$qzyReloaded->of(false);
			$qzyReloaded->removeStatus(EntryItem::STATUS_LOCKED);
			$entries->save($qzyReloaded);
		}
		$updatedCount = $entries->updateMany('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=QZY, include=all', [
			'exchange_rate' => '3.1234',
		]);
		expect($updatedCount)->toBe(1);
		$entries->cache()->clearL1();
		$afterUpdateMany = $entries->get($tempId);
		expect((string) $afterUpdateMany?->getUnformatted('exchange_rate'))->toBe('3.12340000')
			->and($currency->converter()->findCurrency('QZY', false)?->exchangeRate)->toBe('3.12340000');
	} finally {
		if ($currency->baseCurrency()->code !== 'EUR') {
			try {
				$currency->converter()->setBaseCurrency('EUR');
			} catch (\Throwable) {
			}
		}
		$eurCleanup = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all');
		if ($eurCleanup instanceof EntryItem && !$origEurWasLocked && $eurCleanup->hasStatus(EntryItem::STATUS_LOCKED)) {
			$eurCleanup->of(false);
			$eurCleanup->removeStatus(EntryItem::STATUS_LOCKED);
			$entries->save($eurCleanup);
		}
		if ($tempId !== '') {
			try {
				$tempClean = $entries->get($tempId);
				if ($tempClean instanceof EntryItem) {
					$tempClean->of(false);
					$tempClean->removeStatus(EntryItem::STATUS_LOCKED);
					$entries->save($tempClean);
					$entries->delete($tempId);
				}
			} catch (\Throwable) {
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('ProcessCurrency hardens convert payloads, edit ?id= and view-role POSTs, GET 405s, encoded return_to, and CurrencyDoctorCommand exit codes', function (): void {
	$wire = wire();
	$currency = bootCurrencyForTesting();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$roles = $wire->roles;
	$session = $wire->session;
	$origUser = $users->getCurrentUser();
	$superuser = $users->get('roles=superuser');
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	/** @var ProcessCurrency $proc */
	$proc = $wire->modules->get('ProcessCurrency');
	$token = bin2hex(random_bytes(4));
	$viewRole = null;
	$viewUser = null;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	try {
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();

		// 1. executeConvert respects string 'false' for apply_spread and rejects non-scalar arrays safely
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'amount' => '100',
			'from' => 'EUR',
			'to' => 'USD',
			'apply_spread' => 'false',
		]);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$convRes = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($convRes['ok'] ?? false)->toBeTrue()
			->and($convRes['data']['spreadApplied'] ?? null)->toBeFalse();

		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'amount' => ['100'],
			'from' => 'EUR',
			'to' => 'USD',
		]);
		$badPayloadRes = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($badPayloadRes['ok'] ?? true)->toBeFalse();

		// 2. executeEdit rejects invalid/missing ?id= and currency-view POST
		$wire->input->post->removeAll();
		unset($_SERVER['REQUEST_METHOD']);
		$wire->input->get->set('id', 'not-a-valid-uuid');
		expect(fn() => $proc->___executeEdit())->toThrow(WirePermissionException::class);

		$wire->input->get->set('id', '018f0000-0000-7000-8000-000000000000');
		expect(fn() => $proc->___executeEdit())->toThrow(WirePermissionException::class);

		$wire->input->get->removeAll();
		$viewRole = $roles->add('currency-sec-view2-' . $token);
		$viewPerm = $wire->permissions->get(CurrencyAccess::PERMISSION_VIEW);
		if ($viewPerm && $viewPerm->id) {
			$viewRole->addPermission($viewPerm);
		}
		$roles->save($viewRole);

		$viewUser = $users->add('currency-sec-vu2-' . $token);
		$viewUser->addRole('guest');
		$viewUser->addRole($viewRole);
		$viewUser->pass = bin2hex(random_bytes(8));
		$users->save($viewUser);

		$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
		expect($usd)->toBeInstanceOf(EntryItem::class);
		if ($usd instanceof EntryItem) {
			$users->setCurrentUser($viewUser);
			$wire->input->get->set('id', $usd->id);
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$wire->input->post->setArray([$tokenName => $tokenValue, 'title' => 'View Role Tamper']);
			expect(fn() => $proc->___executeEdit())->toThrow(WirePermissionException::class);
		}

		// 3. GET requests to executeSync/executeSetBase fail with Method not allowed; resolveSafeReturnUrl blocks encoded traversal
		$users->setCurrentUser($superuser);
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		unset($_SERVER['REQUEST_METHOD']);
		expect(fn() => $proc->___executeSync())->toThrow(WireException::class)
			->and(fn() => $proc->___executeSetBase())->toThrow(WireException::class);

		$returnUrlMethod = new \ReflectionMethod($proc, 'resolveSafeReturnUrl');
		$adminBase = $currency->adminUrl();
		expect($returnUrlMethod->invoke($proc, $adminBase . '%2e%2e/users/', $adminBase))->toBe($adminBase)
			->and($returnUrlMethod->invoke($proc, 'https://evil.example/steal', $adminBase))->toBe($adminBase)
			->and($returnUrlMethod->invoke($proc, $adminBase . 'currencies/', $adminBase))->toBe($adminBase . 'currencies/');

		// 4. CurrencyDoctorCommand exits FAILURE with ok:false JSON when unhealthy
		$doctorCmd = new \Totoglu\Currency\Commands\CurrencyDoctorCommand();
		$healthyOut = new \Symfony\Component\Console\Output\BufferedOutput();
		$healthyCode = $doctorCmd->run(
			new \Symfony\Component\Console\Input\ArrayInput(['--json' => true]),
			$healthyOut
		);
		$healthyJson = json_decode(trim($healthyOut->fetch()), true, 16, JSON_THROW_ON_ERROR);
		expect($healthyCode)->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
			->and($healthyJson['ok'] ?? false)->toBeTrue();

		$entries->registry()->unregisterLazyResolver('currency');
		$entries->registry()->unregister(CurrencyBlueprints::TYPE_RATE_HISTORY);
		try {
			$unhealthyOut = new \Symfony\Component\Console\Output\BufferedOutput();
			$unhealthyCode = $doctorCmd->run(
				new \Symfony\Component\Console\Input\ArrayInput(['--json' => true]),
				$unhealthyOut
			);
			$unhealthyJson = json_decode(trim($unhealthyOut->fetch()), true, 16, JSON_THROW_ON_ERROR);
			expect($unhealthyCode)->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
				->and($unhealthyJson['ok'] ?? true)->toBeFalse();
		} finally {
			CurrencyBlueprints::registerLazyResolvers($entries);
			CurrencyBlueprints::register($entries, true);
		}
	} finally {
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		if ($origMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $origMethod;
		}
		if ($viewUser instanceof User && $viewUser->id) {
			$users->setCurrentUser($superuser);
			$users->delete($viewUser);
		}
		if ($viewRole instanceof Role && $viewRole->id) {
			$roles->delete($viewRole);
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('enforces base currency, settings validation, revision restore, and React provider factory invariants across Entries', function (): void {
	$wire = wire();
	$currency = Currency::requireInstance($wire);
	$entries = Entries::requireInstance($wire);
	/** @var React $react */
	$react = wire('react');
	expect($react)->toBeInstanceOf(React::class);
	$users = $wire->users;

	$origUser = $wire->user;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	$tempCode = 'QZZ';
	$tempItem = null;

	try {
		// 1. EntriesDataProvider resolves locked currency-rate-history cleanly via React registry
		$resolvedHistoryProvider = $react->providers()->resolve('entries:' . CurrencyBlueprints::TYPE_RATE_HISTORY);
		expect($resolvedHistoryProvider)->toBeInstanceOf(EntriesDataProvider::class)
			->and($resolvedHistoryProvider->isLocked())->toBeTrue();

		// 2. Direct Entries::save() must reject invalid visitor_cookie_name on currency-settings
		$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		$origCookieName = (string) $settings->get('visitor_cookie_name');
		$settings->of(false);
		$settings->set('visitor_cookie_name', 'bad cookie!');
		expect(static fn () => $entries->save($settings))->toThrow(WireException::class);

		$freshSettings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		expect((string) $freshSettings->get('visitor_cookie_name'))->toBe($origCookieName);

		// 3. Base currency cannot be trashed, deleted, or unpublished via Entries or EntriesDataProvider
		$baseItem = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all');
		expect($baseItem)->toBeInstanceOf(EntryItem::class);
		$baseId = $baseItem instanceof EntryItem ? $baseItem->id : '';

		expect(static fn () => $entries->trash($baseId))->toThrow(WireException::class);
		expect(static fn () => $entries->delete($baseId))->toThrow(WireException::class);
		expect(static fn () => $entries->deleteMany([$baseId]))->toThrow(WireException::class);

		$draftBase = $entries->get($baseId);
		expect($draftBase)->toBeInstanceOf(EntryItem::class);
		if ($draftBase instanceof EntryItem) {
			$draftBase->of(false);
			$draftBase->status = EntryItem::STATUS_UNPUBLISHED;
			expect(static fn () => $entries->save($draftBase))->toThrow(WireException::class);
		}

		$dataProvider = new EntriesDataProvider(CurrencyBlueprints::TYPE_CURRENCIES);
		$wire->wire($dataProvider);

		expect(static fn () => $dataProvider->mutate(ReactDataProviderInterface::OP_TRASH, [$baseId]))->toThrow(WireException::class);
		expect(static fn () => $dataProvider->mutate(ReactDataProviderInterface::OP_DELETE, [$baseId]))->toThrow(WireException::class);
		expect(static fn () => $dataProvider->mutate('unpublish', [$baseId]))->toThrow(WireException::class);
		expect(static fn () => $dataProvider->mutate(ReactDataProviderInterface::OP_TOGGLE_STATUS, [$baseId]))->toThrow(WireException::class);

		// 4. Direct restoreRevision() and restoreRevisionFields() preserve base currency invariants
		$existingTemp = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=' . $tempCode . ', include=all');
		if ($existingTemp instanceof EntryItem && $existingTemp->id !== '') {
			$entries->delete($existingTemp->id);
		}

		$tempItem = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => $tempCode,
			'title' => 'Temp Base Restore Initial',
			'symbol' => '¤',
			'minor_units' => 2,
			'exchange_rate' => '2.50000000',
			'rate_source' => 'manual',
			'is_base' => 0,
		]);
		$tempItem->status = EntryItem::STATUS_UNPUBLISHED;
		expect($entries->save($tempItem))->toBeTrue();

		// Create a second revision before promoting QZZ to base
		$tempItem->of(false);
		$tempItem->set('title', 'Temp Base Restore Second');
		$tempItem->status = EntryItem::STATUS_PUBLISHED;
		expect($entries->save($tempItem))->toBeTrue();

		$revs = $entries->revisions($tempItem->id, 10);
		expect(count($revs))->toBeGreaterThanOrEqual(1);
		$preBaseRev = end($revs);
		expect($preBaseRev)->toBeInstanceOf(EntryItem::class);
		$revId = $preBaseRev instanceof EntryItem ? $preBaseRev->id : '';

		// Promote QZZ to active base currency (is_base=1, exchange_rate=1.00000000, STATUS_PUBLISHED)
		$currency->converter()->setBaseCurrency($tempCode);
		$currency->resetState();
		expect($currency->baseCurrency()->code)->toBe($tempCode);

		// Restore full revision and selective fields back from pre-base unpublished snapshot without duplicate repair revisions
		$revsBeforeFull = count($entries->revisions($tempItem->id, 20));
		expect($entries->restoreRevision($tempItem->id, $revId))->toBeInstanceOf(EntryItem::class)
			->and(count($entries->revisions($tempItem->id, 20)))->toBe($revsBeforeFull + 1);
		$afterFull = $entries->get($tempItem->id);
		expect($afterFull)->toBeInstanceOf(EntryItem::class)
			->and((bool) $afterFull?->get('is_base'))->toBeTrue()
			->and((string) $afterFull?->get('exchange_rate'))->toBe('1.00000000')
			->and($afterFull?->isPublished())->toBeTrue();

		expect($entries->restoreRevisionFields($tempItem->id, $revId, ['is_base']))->toBeNull();
		expect($entries->restoreRevisionFields($tempItem->id, $revId, ['exchange_rate']))->toBeInstanceOf(EntryItem::class);
		$afterPartial = $entries->get($tempItem->id);
		expect($afterPartial)->toBeInstanceOf(EntryItem::class)
			->and((bool) $afterPartial?->get('is_base'))->toBeTrue()
			->and((string) $afterPartial?->get('exchange_rate'))->toBe('1.00000000')
			->and($afterPartial?->isPublished())->toBeTrue();
	} finally {
		if ($currency->baseCurrency()->code !== 'EUR') {
			try {
				$currency->converter()->setBaseCurrency('EUR');
			} catch (\Throwable) {
			}
		}
		if ($tempItem instanceof EntryItem && $tempItem->id !== '') {
			try {
				$entries->delete($tempItem->id);
			} catch (\Throwable) {
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});

test('sanitizes historical invalid visitor_cookie_name on currency-settings restore without leaking pending restore flags', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	$database = $wire->database;

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settings)->toBeInstanceOf(EntryItem::class);
	if (!$settings instanceof EntryItem || $settings->isNull()) {
		return;
	}

	$origCookieName = (string) $settings->getUnformatted('visitor_cookie_name');
	$origSyncInterval = (int) $settings->getUnformatted('sync_interval_hours');
	$createdRevIds = [];

	try {
		// Force a distinct settings change so Entries records a fresh revision row to tamper
		$settings->of(false);
		$settings->set('visitor_cookie_name', 'rev_test_cookie');
		$settings->set('sync_interval_hours', $origSyncInterval === 12 ? 24 : 12);
		expect($entries->save($settings))->toBeTrue();

		$revs = $entries->revisions($settings->id, 10);
		expect($revs)->not->toBeEmpty();
		$targetRev = $revs[0];
		expect($targetRev)->toBeInstanceOf(EntryItem::class);
		$revId = $targetRev instanceof EntryItem ? $targetRev->id : '';
		expect($revId)->not->toBe('');
		$createdRevIds[] = $revId;

		$selectStmt = $database->prepare("SELECT `snapshot` FROM `entries_history` WHERE `id` = :id AND `kind` = 'revision' LIMIT 1");
		$selectStmt->bindValue(':id', strtolower($revId), \PDO::PARAM_STR);
		$database->execute($selectStmt);
		$rawSnapshot = (string) $selectStmt->fetchColumn();
		$selectStmt->closeCursor();

		$decoded = json_decode($rawSnapshot, true, 64, JSON_THROW_ON_ERROR);
		expect(is_array($decoded))->toBeTrue();
		$decoded['visitor_cookie_name'] = 'bad cookie!';
		$tamperedJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

		$updStmt = $database->prepare("UPDATE `entries_history` SET `snapshot` = :snapshot WHERE `id` = :id AND `kind` = 'revision'");
		$updStmt->bindValue(':snapshot', $tamperedJson, \PDO::PARAM_STR);
		$updStmt->bindValue(':id', strtolower($revId), \PDO::PARAM_STR);
		$database->execute($updStmt);

		$restored = $entries->restoreRevision($settings->id, $revId);
		expect($restored)->toBeInstanceOf(EntryItem::class)
			->and((string) $restored?->getUnformatted('visitor_cookie_name'))->toBe('pw_currency');

		// Track the newly created restore revision for cleanup
		$afterRevs = $entries->revisions($settings->id, 1);
		if (isset($afterRevs[0]) && $afterRevs[0] instanceof EntryItem && $afterRevs[0]->id !== '') {
			$createdRevIds[] = $afterRevs[0]->id;
		}

		// Immediate direct save with invalid cookie MUST STILL throw WireException (no restore flag leak)
		$entries->cache()->clearL1();
		$fresh = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		$fresh->of(false);
		$fresh->set('visitor_cookie_name', 'still bad!');
		expect(static fn () => $entries->save($fresh))->toThrow(WireException::class);
	} finally {
		$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($restore instanceof EntryItem && !$restore->isNull()) {
			$restore->of(false);
			$restore->set('visitor_cookie_name', $origCookieName !== '' ? $origCookieName : 'pw_currency');
			$restore->set('sync_interval_hours', $origSyncInterval > 0 ? $origSyncInterval : 24);
			try {
				$entries->save($restore);
			} catch (\Throwable) {
			}
		}
		foreach (array_unique($createdRevIds) as $cleanupRevId) {
			$delStmt = $database->prepare("DELETE FROM `entries_history` WHERE `id` = :id AND `kind` = 'revision'");
			$delStmt->bindValue(':id', strtolower($cleanupRevId), \PDO::PARAM_STR);
			$database->execute($delStmt);
		}
		$currency->resetState();
	}
});

test('Entries::publishDraft() enforces Currency saveReady guards on currency-currencies and currency-settings drafts', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	$database = $wire->database;

	$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($usd)->toBeInstanceOf(EntryItem::class)
		->and($settings)->toBeInstanceOf(EntryItem::class);
	if (!$usd instanceof EntryItem || !$settings instanceof EntryItem) {
		return;
	}

	$origUsdTitle = (string) $usd->getUnformatted('title');
	$origCookie = (string) $settings->getUnformatted('visitor_cookie_name');

	try {
		// 1. Draft trying to spoof is_base=1 on non-base USD must be rejected by publishDraft() -> saveReady
		$usdDraft = clone $usd;
		$usdDraft->of(false);
		$usdDraft->set('title', 'USD Spoof Draft');
		expect($entries->saveDraft($usdDraft, ['draft_key' => 'sec-usd-base-spoof']))->toBeTrue();

		$usdRowStmt = $database->prepare("SELECT `id`, `snapshot` FROM `entries_history` WHERE `item_id` = :item_id AND `kind` = 'draft' ORDER BY `created` DESC LIMIT 1");
		$usdRowStmt->bindValue(':item_id', strtolower($usd->id), \PDO::PARAM_STR);
		$database->execute($usdRowStmt);
		$usdDraftRow = $usdRowStmt->fetch(\PDO::FETCH_ASSOC);
		$usdRowStmt->closeCursor();
		expect(is_array($usdDraftRow))->toBeTrue();

		$usdPayload = json_decode((string) ($usdDraftRow['snapshot'] ?? '{}'), true, 64, JSON_THROW_ON_ERROR);
		$usdPayload['is_base'] = 1;
		$updUsd = $database->prepare("UPDATE `entries_history` SET `snapshot` = :snapshot WHERE `id` = :id AND `kind` = 'draft'");
		$updUsd->bindValue(':snapshot', json_encode($usdPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), \PDO::PARAM_STR);
		$updUsd->bindValue(':id', (string) ($usdDraftRow['id'] ?? ''), \PDO::PARAM_STR);
		$database->execute($updUsd);

		expect(static fn () => $entries->publishDraft($usd->id, (string) ($usdDraftRow['id'] ?? '')))->toThrow(WireException::class);

		$entries->cache()->clearL1();
		$liveUsd = $entries->get($usd->id);
		expect((bool) $liveUsd?->getUnformatted('is_base'))->toBeFalse()
			->and((string) $liveUsd?->getUnformatted('title'))->toBe($origUsdTitle)
			->and($currency->baseCurrency()->code)->toBe('EUR');

		// 2. Draft attempting invalid visitor_cookie_name on currency-settings must be rejected by publishDraft() -> saveReady
		$settingsDraft = clone $settings;
		$settingsDraft->of(false);
		$settingsDraft->set('visitor_cookie_name', 'valid_draft_cookie');
		expect($entries->saveDraft($settingsDraft, ['draft_key' => 'sec-settings-bad-cookie']))->toBeTrue();

		$setRowStmt = $database->prepare("SELECT `id`, `snapshot` FROM `entries_history` WHERE `item_id` = :item_id AND `kind` = 'draft' ORDER BY `created` DESC LIMIT 1");
		$setRowStmt->bindValue(':item_id', strtolower($settings->id), \PDO::PARAM_STR);
		$database->execute($setRowStmt);
		$setDraftRow = $setRowStmt->fetch(\PDO::FETCH_ASSOC);
		$setRowStmt->closeCursor();
		expect(is_array($setDraftRow))->toBeTrue();

		$setPayload = json_decode((string) ($setDraftRow['snapshot'] ?? '{}'), true, 64, JSON_THROW_ON_ERROR);
		$setPayload['visitor_cookie_name'] = 'bad draft cookie!';
		$updSet = $database->prepare("UPDATE `entries_history` SET `snapshot` = :snapshot WHERE `id` = :id AND `kind` = 'draft'");
		$updSet->bindValue(':snapshot', json_encode($setPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), \PDO::PARAM_STR);
		$updSet->bindValue(':id', (string) ($setDraftRow['id'] ?? ''), \PDO::PARAM_STR);
		$database->execute($updSet);

		expect(static fn () => $entries->publishDraft($settings->id, (string) ($setDraftRow['id'] ?? '')))->toThrow(WireException::class);

		$entries->cache()->clearL1();
		$liveSettings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		expect((string) $liveSettings->getUnformatted('visitor_cookie_name'))->toBe($origCookie);
	} finally {
		$entries->discardAllDrafts($usd->id);
		$entries->discardAllDrafts($settings->id);
		$currency->resetState();
	}
});

test('failed currency revision restore consumes pending restore tracking so subsequent direct saves still reject invariants', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;
	$database = $wire->database;

	$tempId = '';
	$sampleBefore = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
	$sampleRateBefore = $sampleBefore instanceof EntryItem ? (string) $sampleBefore->getUnformatted('exchange_rate') : null;
	try {
		$stale = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=QZX, include=all');
		if ($stale instanceof EntryItem && $stale->id !== '') {
			$entries->delete($stale->id);
		}

		$temp = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'QZX',
			'title' => 'Failed Restore Guard Test',
			'symbol' => '¤',
			'minor_units' => 2,
			'exchange_rate' => '2.00000000',
			'spread_percent' => '0.00',
			'rate_source' => 'manual',
			'is_base' => 0,
		]);
		$temp->status = EntryItem::STATUS_PUBLISHED;
		expect($entries->save($temp))->toBeTrue();
		$tempId = $temp->id;

		// 1. Failed restore on non-base currency must consume pending restore key immediately
		$temp->of(false);
		$temp->set('title', 'Failed Restore NonBase Revision');
		expect($entries->save($temp))->toBeTrue();

		$nonBaseRevs = $entries->revisions($tempId, 5);
		expect($nonBaseRevs)->not->toBeEmpty();
		$nonBaseRevId = $nonBaseRevs[0]->id;

		$selNb = $database->prepare("SELECT `snapshot` FROM `entries_history` WHERE `id` = :id AND `kind` = 'revision' LIMIT 1");
		$selNb->bindValue(':id', strtolower($nonBaseRevId), \PDO::PARAM_STR);
		$database->execute($selNb);
		$nbData = json_decode((string) $selNb->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
		$selNb->closeCursor();
		$nbData['exchange_rate'] = '0';

		$updNb = $database->prepare("UPDATE `entries_history` SET `snapshot` = :snapshot WHERE `id` = :id AND `kind` = 'revision'");
		$updNb->bindValue(':snapshot', json_encode($nbData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), \PDO::PARAM_STR);
		$updNb->bindValue(':id', strtolower($nonBaseRevId), \PDO::PARAM_STR);
		$database->execute($updNb);

		expect(static fn () => $entries->restoreRevision($tempId, $nonBaseRevId))->toThrow(WireException::class);

		$entries->cache()->clearL1();
		$freshTemp = $entries->get($tempId);
		expect($freshTemp)->toBeInstanceOf(EntryItem::class);
		if ($freshTemp instanceof EntryItem) {
			$freshTemp->of(false);
			$freshTemp->set('is_base', 1);
			expect(static fn () => $entries->save($freshTemp))->toThrow(WireException::class);
		}

		// 2. Failed restore on active base currency (invalid spread_percent) must also consume restore key without leaking
		$currency->converter()->setBaseCurrency('QZX');
		$baseItem = $entries->get($tempId);
		expect($baseItem)->toBeInstanceOf(EntryItem::class);
		if ($baseItem instanceof EntryItem) {
			$baseItem->of(false);
			$baseItem->set('title', 'Failed Restore Base Revision');
			expect($entries->save($baseItem))->toBeTrue();
		}

		$baseRevs = $entries->revisions($tempId, 5);
		expect($baseRevs)->not->toBeEmpty();
		$baseRevId = $baseRevs[0]->id;

		$selBase = $database->prepare("SELECT `snapshot` FROM `entries_history` WHERE `id` = :id AND `kind` = 'revision' LIMIT 1");
		$selBase->bindValue(':id', strtolower($baseRevId), \PDO::PARAM_STR);
		$database->execute($selBase);
		$baseData = json_decode((string) $selBase->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
		$selBase->closeCursor();
		$baseData['spread_percent'] = '-10.00';

		$updBase = $database->prepare("UPDATE `entries_history` SET `snapshot` = :snapshot WHERE `id` = :id AND `kind` = 'revision'");
		$updBase->bindValue(':snapshot', json_encode($baseData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), \PDO::PARAM_STR);
		$updBase->bindValue(':id', strtolower($baseRevId), \PDO::PARAM_STR);
		$database->execute($updBase);

		expect(static fn () => $entries->restoreRevision($tempId, $baseRevId))->toThrow(WireException::class);

		$entries->cache()->clearL1();
		$freshBase = $entries->get($tempId);
		expect($freshBase)->toBeInstanceOf(EntryItem::class);
		if ($freshBase instanceof EntryItem) {
			$freshBase->of(false);
			$freshBase->status = EntryItem::STATUS_UNPUBLISHED;
			expect(static fn () => $entries->save($freshBase))->toThrow(WireException::class);
		}
	} finally {
		if ($currency->baseCurrency()->code !== 'EUR') {
			try {
				$currency->converter()->setBaseCurrency('EUR');
			} catch (\Throwable) {
			}
		}
		if ($tempId !== '') {
			try {
				$entries->delete($tempId);
			} catch (\Throwable) {
			}
		}
		$currency->resetState();
	}

	if ($sampleRateBefore !== null) {
		$sampleAfter = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
		expect($sampleAfter)->toBeInstanceOf(EntryItem::class);
		if ($sampleAfter instanceof EntryItem) {
			expect((string) $sampleAfter->getUnformatted('exchange_rate'))->toBe($sampleRateBefore);
		}
	}
});

test('CurrenciesDataProvider pins type, enforces export RBAC, filters record actions, and blocks inline code edits', function (): void {
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;

	$provider = new \Totoglu\Currency\Provider\CurrenciesDataProvider([
		'type' => CurrencyBlueprints::TYPE_SETTINGS,
		'blueprintType' => CurrencyBlueprints::TYPE_RATE_HISTORY,
	]);
	wire($provider);
	$provider->applyOptions([
		'type' => CurrencyBlueprints::TYPE_RATE_HISTORY,
		'blueprintType' => CurrencyBlueprints::TYPE_SETTINGS,
	]);

	$page = $provider->query(['limit' => 10]);
	expect($page->total)->toBeGreaterThanOrEqual(4);
	foreach ($page->items as $rec) {
		expect($rec->raw)->toBeInstanceOf(EntryItem::class);
		if ($rec->raw instanceof EntryItem) {
			expect($rec->raw->type)->toBe(CurrencyBlueprints::TYPE_CURRENCIES);
		}
	}

	$eur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all, limit=1');
	$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
	expect($eur)->toBeInstanceOf(EntryItem::class)
		->and($usd)->toBeInstanceOf(EntryItem::class);

	if ($eur instanceof EntryItem && $usd instanceof EntryItem) {
		$eurRec = $provider->findById($eur->id);
		$usdRec = $provider->findById($usd->id);
		expect($eurRec)->not->toBeNull()
			->and($usdRec)->not->toBeNull();

		if ($eurRec !== null && $usdRec !== null) {
			$eurKeys = array_map(static fn(array $a): string => $a['key'], $provider->recordActions($eurRec));
			$usdKeys = array_map(static fn(array $a): string => $a['key'], $provider->recordActions($usdRec));

			expect($eurKeys)->not->toContain(ReactDataProviderInterface::OP_DUPLICATE)
				->and($eurKeys)->not->toContain(ReactDataProviderInterface::OP_TOGGLE_STATUS)
				->and($eurKeys)->not->toContain(ReactDataProviderInterface::OP_TRASH)
				->and($eurKeys)->not->toContain(ReactDataProviderInterface::OP_DELETE)
				->and($usdKeys)->not->toContain(ReactDataProviderInterface::OP_DUPLICATE)
				->and($usdKeys)->toContain(ReactDataProviderInterface::OP_TOGGLE_STATUS)
				->and($usdKeys)->toContain(ReactDataProviderInterface::OP_TRASH);
		}

		expect(static fn() => $provider->mutate(ReactDataProviderInterface::OP_UPDATE_FIELD, [$usd->id], ['field' => 'code', 'value' => 'XYZ']))
			->toThrow(WirePermissionException::class);
		expect(static fn() => $provider->mutate(ReactDataProviderInterface::OP_TOGGLE_FIELD, [$usd->id], ['field' => 'code']))
			->toThrow(WirePermissionException::class);
	}

	// Export RBAC: denied for currency-view, allowed for currency-manage
	$roles = $wire->roles;
	$permissions = $wire->permissions;
	$viewRoleName = 'pw-cur-prov-view-role';
	$manageRoleName = 'pw-cur-prov-mgr-role';
	$viewUserName = 'pw-cur-prov-view-user';
	$manageUserName = 'pw-cur-prov-mgr-user';

	$createdRoleIds = [];
	$createdUserIds = [];
	$origUser = $wire->user;

	try {
		foreach ([$viewUserName, $manageUserName] as $uName) {
			$staleUser = $users->get("name={$uName}");
			if ($staleUser instanceof User && $staleUser->id > 0) {
				$users->delete($staleUser);
			}
		}
		foreach ([$viewRoleName, $manageRoleName] as $rName) {
			$staleRole = $roles->get("name={$rName}");
			if ($staleRole instanceof Role && $staleRole->id > 0) {
				$roles->delete($staleRole);
			}
		}

		$viewRole = $roles->add($viewRoleName);
		$viewPerm = $permissions->get('name=' . CurrencyAccess::PERMISSION_VIEW);
		if ($viewPerm && $viewPerm->id) {
			$viewRole->addPermission($viewPerm);
		}
		$roles->save($viewRole);
		$createdRoleIds[] = $viewRole->id;

		$manageRole = $roles->add($manageRoleName);
		$managePerm = $permissions->get('name=' . CurrencyAccess::PERMISSION_MANAGE);
		if ($managePerm && $managePerm->id) {
			$manageRole->addPermission($managePerm);
		}
		$roles->save($manageRole);
		$createdRoleIds[] = $manageRole->id;

		$viewUser = $users->add($viewUserName);
		$viewUser->pass = 'TestPass123456!';
		$viewUser->addRole($viewRole);
		$users->save($viewUser);
		$createdUserIds[] = $viewUser->id;

		$manageUser = $users->add($manageUserName);
		$manageUser->pass = 'TestPass123456!';
		$manageUser->addRole($manageRole);
		$users->save($manageUser);
		$createdUserIds[] = $manageUser->id;

		$users->setCurrentUser($viewUser);
		expect($provider->exportFormats())->toBe([])
			->and(static fn() => $provider->export('csv'))->toThrow(WirePermissionException::class);

		$users->setCurrentUser($manageUser);
		expect($provider->exportFormats())->not->toBe([])
			->and($provider->export('csv')['body'])->toContain('EUR');
	} finally {
		$users->setCurrentUser($origUser);
		foreach ($createdUserIds as $uid) {
			$u = $users->get($uid);
			if ($u instanceof User && $u->id > 0) {
				try {
					$users->delete($u);
				} catch (\Throwable) {
				}
			}
		}
		foreach ($createdRoleIds as $rid) {
			$r = $roles->get($rid);
			if ($r instanceof Role && $r->id > 0) {
				try {
					$roles->delete($r);
				} catch (\Throwable) {
				}
			}
		}
	}
});

test('CurrencyEntryGuard repairs mixed base status bitmasks, rejects session cookie collisions, and discards stale pending restores after pre-save abort', function (): void {
	$wire = wire();
	/** @var Currency $currency */
	$currency = $wire->currency;
	/** @var Entries $entries */
	$entries = $wire->entries;

	// 1. ensureActiveBaseFields() detects mixed STATUS_PUBLISHED | STATUS_UNPUBLISHED and STATUS_TRASH bitmasks
	$eur = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=EUR, include=all, limit=1');
	expect($eur)->toBeInstanceOf(EntryItem::class);
	if ($eur instanceof EntryItem) {
		$clone = clone $eur;
		$clone->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED;
		$guardRef = new \ReflectionMethod($currency->converter(), 'entryGuard');
		/** @var \Totoglu\Currency\Service\CurrencyEntryGuard $guard */
		$guard = $guardRef->invoke($currency->converter());
		expect($guard->ensureActiveBaseFields($clone))->toBeTrue()
			->and($clone->hasStatus(EntryItem::STATUS_UNPUBLISHED))->toBeFalse()
			->and($clone->hasStatus(EntryItem::STATUS_PUBLISHED))->toBeTrue();

		$cloneTrash = clone $eur;
		$cloneTrash->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_TRASH;
		expect($guard->ensureActiveBaseFields($cloneTrash))->toBeTrue()
			->and($cloneTrash->hasStatus(EntryItem::STATUS_TRASH))->toBeFalse()
			->and($cloneTrash->hasStatus(EntryItem::STATUS_PUBLISHED))->toBeTrue();
	}

	// 2. Session cookie collision guard in normalizeSettingsEntryForSave / normalizeVisitorCookieName
	$sessionCookie = (string) ($wire->session->getCookieNames()[0] ?? 'wires');
	expect(static fn() => \Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName($sessionCookie, true, false, [$sessionCookie]))
		->toThrow(WireException::class);
	expect(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName($sessionCookie, true, true, [$sessionCookie]))
		->toBe('pw_currency');

	$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
	expect($settings)->toBeInstanceOf(EntryItem::class);
	if ($settings instanceof EntryItem) {
		$origCookie = (string) $settings->getUnformatted('visitor_cookie_name');
		try {
			$settings->of(false);
			$settings->set('visitor_cookie_name', $sessionCookie);
			expect(static fn() => $entries->save($settings))->toThrow(WireException::class);

			// 3. Pre-save restore abort does NOT leak pending restore state into subsequent normal save
			$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all, limit=1');
			expect($usd)->toBeInstanceOf(EntryItem::class);
			if ($usd instanceof EntryItem) {
				$fakeEvent = new HookEvent();
				$fakeEvent->arguments(0, $usd);
				$currency->hookBeforeEntriesRestoreRevision($fakeEvent);

				$fakeSettingsEvent = new HookEvent();
				$fakeSettingsEvent->arguments(0, $settings);
				$currency->hookBeforeEntriesRestoreRevision($fakeSettingsEvent);

				// Normal save outside restoreRevision() must discard stale pending keys and throw on invalid data
				$usd->of(false);
				$usd->set('is_base', 1);
				expect(static fn() => $entries->save($usd))->toThrow(WireException::class);

				$settingsReload = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
				$settingsReload->of(false);
				$settingsReload->set('visitor_cookie_name', 'bad cookie!');
				expect(static fn() => $entries->save($settingsReload))->toThrow(WireException::class);
			}
		} finally {
			$restore = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
			if ($restore instanceof EntryItem) {
				$restore->of(false);
				$restore->set('visitor_cookie_name', $origCookie !== '' ? $origCookie : 'pw_currency');
				$entries->save($restore);
			}
			$currency->resetState();
		}
	}
});

test('WireHttpTransport rejects backslashes and non-RFC-1123 hostnames', function (): void {
	foreach ([
		'https://www.ecb.europa.eu\\@127.0.0.1/rates.xml',
		'https://evil\\host.example.com/rates.xml',
		'https://_underscore_.example.com/rates.xml',
		'https://bad host.example.com/rates.xml',
		'https://singlelabel/rates.xml',
	] as $invalidUrl) {
		expect(WireHttpTransport::isSafePublicHttpsUrl($invalidUrl))->toBeFalse("Expected rejected URL: {$invalidUrl}");
		expect(static fn() => WireHttpTransport::assertSafePublicHttpsUrl($invalidUrl))
			->toThrow(\InvalidArgumentException::class);
	}
});

test('ProcessCurrency permissionMethod grants access for currency-admin, currency-manage, or currency-view alone', function (): void {
	$wire = wire();
	$users = $wire->users;
	$roles = $wire->roles;
	$modules = $wire->modules;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$previousUser = $wire->user;
	$guest = $users->getGuestUser();

	$modules->refresh();

	$fixtures = [
		['role' => 'currency-only-admin-role', 'user' => 'currency-only-admin-user', 'perm' => Currency::PERMISSION_ADMIN, 'expected' => true],
		['role' => 'currency-only-manage-role', 'user' => 'currency-only-manage-user', 'perm' => Currency::PERMISSION_MANAGE, 'expected' => true],
		['role' => 'currency-only-view-role', 'user' => 'currency-only-view-user', 'perm' => Currency::PERMISSION_VIEW, 'expected' => true],
		['role' => 'currency-only-none-role', 'user' => 'currency-only-none-user', 'perm' => null, 'expected' => false],
	];

	$createdUsers = [];
	$createdRoles = [];

	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}

		expect($modules->hasPermission('ProcessCurrency', $guest, null, true))->toBeFalse();

		foreach ($fixtures as $fixture) {
			$staleUser = $users->get('name=' . $fixture['user']);
			if ($staleUser instanceof User && $staleUser->id > 0) {
				$users->delete($staleUser);
			}
			$staleRole = $roles->get('name=' . $fixture['role']);
			if ($staleRole instanceof Role && $staleRole->id > 0) {
				$roles->delete($staleRole);
			}

			$role = $roles->add($fixture['role']);
			if (is_string($fixture['perm'])) {
				$role->addPermission($fixture['perm']);
			}
			$roles->save($role);
			$createdRoles[] = $role;

			$user = $users->add($fixture['user']);
			$user->pass = 'Str0ng#Pass!9876';
			$user->addRole($role);
			$users->save($user);
			$createdUsers[] = $user;

			$users->setCurrentUser($user);
			expect($modules->hasPermission('ProcessCurrency', $user, null, true))
				->toBe($fixture['expected'], "Failed access expectation for {$fixture['user']}");
			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
		}
	} finally {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		foreach ($createdUsers as $user) {
			if ($user->id > 0) {
				try {
					$users->delete($user);
				} catch (\Throwable) {
				}
			}
		}
		foreach ($createdRoles as $role) {
			if ($role->id > 0) {
				try {
					$roles->delete($role);
				} catch (\Throwable) {
				}
			}
		}
		if ($previousUser instanceof User && $previousUser->id > 0) {
			$users->setCurrentUser($previousUser);
		}
	}
});

test('ProcessCurrency executeEdit and isModalRequest reject non-scalar input without PHP warnings', function (): void {
	$wire = wire();
	$users = $wire->users;
	$input = $wire->input;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$previousUser = $wire->user;
	$capturedWarnings = [];

	set_error_handler(static function (int $severity, string $message) use (&$capturedWarnings): bool {
		$capturedWarnings[] = "[{$severity}] {$message}";

		return false;
	});

	try {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}

		$proc = new ProcessCurrency();
		wire($proc);
		$proc->init();

		$input->get->set('id', ['bad']);

		expect(static fn() => $proc->___executeEdit())->toThrow(WirePermissionException::class)
			->and($capturedWarnings)->toBe([]);

		$input->get->remove('id');
		$isModalMethod = new \ReflectionMethod($proc, 'isModalRequest');

		$input->get->set('modal', ['1']);
		$input->post->set('_rw_modal', ['1']);
		expect($isModalMethod->invoke($proc))->toBeFalse()
			->and($capturedWarnings)->toBe([]);

		$input->get->set('modal', '1');
		expect($isModalMethod->invoke($proc))->toBeTrue()
			->and($capturedWarnings)->toBe([]);
	} finally {
		restore_error_handler();
		$input->get->remove('id');
		$input->get->remove('modal');
		$input->post->remove('_rw_modal');
		if ($previousUser instanceof User && $previousUser->id > 0) {
			$users->setCurrentUser($previousUser);
		}
	}
});

test('WireHttpTransport blocks non-global IPv6 hex CIDR bypasses and 3fff::/20 while allowing Global Unicast IPv6', function (): void {
	$blockedUrls = [
		'https://[::7f00:1]/rates.xml',
		'https://[0000:0000:0000:0000:0000:0000:7f00:0001]/rates.xml',
		'https://[::a00:1]/rates.xml',
		'https://[::a9fe:a9fe]/rates.xml',
		'https://[::ffff:0:7f00:1]/rates.xml',
		'https://[3fff::1]/rates.xml',
		'https://[3fff:0fff::1]/rates.xml',
	];
	foreach ($blockedUrls as $url) {
		expect(WireHttpTransport::isSafePublicHttpsUrl($url))->toBeFalse("Expected blocked IPv6 URL: {$url}");
		expect(static fn() => WireHttpTransport::assertSafePublicHttpsUrl($url))
			->toThrow(\InvalidArgumentException::class);
	}

	// Custom DNS resolver returning ::/96 or ::ffff:0:0:0/96 must also be rejected
	foreach (['::7f00:1', '::ffff:0:7f00:1', '3fff::1'] as $badIp) {
		$transport = new WireHttpTransport(
			dnsResolver: static fn(string $host): array => [$badIp],
		);
		expect(static fn() => $transport->get('https://ipv6-bypass.example.com/rates.xml'))
			->toThrow(\InvalidArgumentException::class);
	}

	// True IANA Global Unicast IPv6 literals (including boundaries immediately outside 3fff::/20) remain allowed
	expect(WireHttpTransport::isSafePublicHttpsUrl('https://[2606:4700:4700::1111]/rates.xml'))->toBeTrue()
		->and(WireHttpTransport::isSafePublicHttpsUrl('https://[3fff:1000::1]/rates.xml'))->toBeTrue()
		->and(WireHttpTransport::isSafePublicHttpsUrl('https://[3ff0::1]/rates.xml'))->toBeTrue();
});

test('CurrencyEntryGuard blocks SessionCSRF binding cookies, XSRF-TOKEN, PHPSESSID, and __Host-/__Secure- prefixes', function (): void {
	$wire = wire();
	$reserved = \Totoglu\Currency\Service\CurrencyEntryGuard::reservedCookieNames($wire);
	$sessionBase = (string) ($wire->session->getCookieNames()[0] ?? 'wire');
	foreach ([$sessionBase . '_csrf', 'XSRF-TOKEN', 'xsrf-token', 'PHPSESSID', '__Host-pw_currency', '__Secure-pw_currency'] as $badName) {
		expect(static fn() => \Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName($badName, true, false, $reserved))
			->toThrow(WireException::class);
		expect(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName($badName, true, true, $reserved))
			->toBe('pw_currency');
	}
});

test('ProcessCurrency executeNavJSON enforces 3-tier RBAC on add and settings items', function (): void {
	$wire = wire();
	$users = $wire->users;
	$roles = $wire->roles;
	$superuser = $users->find('roles=superuser, include=all, sort=id')->first();
	$previousUser = $wire->user;
	$guest = $users->getGuestUser();

	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();

	$createdUsers = [];
	$createdRoles = [];
	try {
		if ($guest instanceof User) {
			$users->setCurrentUser($guest);
			expect(static fn() => $proc->___executeNavJSON(['getArray' => true]))
				->toThrow(WirePermissionException::class);
		}

		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}

		$specs = [
			'view' => ['role' => 'currency-navjson-view-role', 'user' => 'currency-navjson-view-user', 'perm' => Currency::PERMISSION_VIEW, 'hasAdd' => false, 'hasSettings' => false],
			'manage' => ['role' => 'currency-navjson-manage-role', 'user' => 'currency-navjson-manage-user', 'perm' => Currency::PERMISSION_MANAGE, 'hasAdd' => true, 'hasSettings' => false],
			'admin' => ['role' => 'currency-navjson-admin-role', 'user' => 'currency-navjson-admin-user', 'perm' => Currency::PERMISSION_ADMIN, 'hasAdd' => true, 'hasSettings' => true],
		];

		foreach ($specs as $tier => $spec) {
			$staleUser = $users->get('name=' . $spec['user']);
			if ($staleUser instanceof User && $staleUser->id > 0) {
				$users->delete($staleUser);
			}
			$staleRole = $roles->get('name=' . $spec['role']);
			if ($staleRole instanceof Role && $staleRole->id > 0) {
				$roles->delete($staleRole);
			}

			$role = $roles->add($spec['role']);
			$role->addPermission($spec['perm']);
			$roles->save($role);
			$createdRoles[] = $role;

			$user = $users->add($spec['user']);
			$user->pass = 'Str0ng#Pass!9876';
			$user->addRole($role);
			$users->save($user);
			$createdUsers[] = $user;

			$users->setCurrentUser($user);
			$nav = $proc->___executeNavJSON(['getArray' => true]);
			expect($nav)->toBeArray();
			$list = is_array($nav['list'] ?? null) ? $nav['list'] : [];
			$urls = array_map(static fn(mixed $item): string => is_array($item) ? (string) ($item['url'] ?? '') : '', $list);

			if ($spec['hasAdd']) {
				expect($nav['add']['url'] ?? null)->toBe('edit/', "Expected add.url=edit/ for {$tier}");
			} else {
				expect($nav['add'] ?? null)->toBeEmpty("Did not expect add for {$tier}");
			}
			expect(in_array('settings/', $urls, true))->toBe($spec['hasSettings'], "Settings nav mismatch for {$tier}");

			if ($superuser instanceof User && $superuser->id > 0) {
				$users->setCurrentUser($superuser);
			}
		}
	} finally {
		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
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
		if ($previousUser instanceof User && $previousUser->id > 0) {
			$users->setCurrentUser($previousUser);
		}
	}
});

test('enforces demo-mode guards, multi-source CSRF bridging, and non-scalar input hardening', function (): void {
	$currency = bootCurrencyForTesting();
	$wire = wire();
	/** @var Users $users */
	$users = $wire->users;
	$roles = $wire->roles;
	$session = $wire->session;
	$entries = $wire->entries;
	$origUser = $users->getCurrentUser();
	$superuser = $users->get('roles=superuser');
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	$proc = new ProcessCurrency();
	wire($proc);
	$proc->init();

	$origDemo = $wire->config->demo;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$origAccept = $_SERVER['HTTP_ACCEPT'] ?? null;
	$origInertia = $_SERVER['HTTP_X_INERTIA'] ?? null;
	$origXsrf = $_SERVER['HTTP_X_XSRF_TOKEN'] ?? null;
	$origCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
	$origDemoMethod = $_SERVER['PW_DEMO_ORIGINAL_METHOD'] ?? null;

	$manageRole = null;
	$manageUser = null;
	$token = bin2hex(random_bytes(4));

	try {
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();

		// 1. Direct POST in demo mode blocks executeSync, executeSetBase, and executeConvert with 403/WirePermissionException
		$wire->config->demo = true;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		unset($_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_INERTIA']);
		$wire->input->post->setArray([$tokenName => $tokenValue, 'code' => 'USD']);

		expect(static fn() => $proc->___executeSync())->toThrow(WirePermissionException::class, 'Changes are disabled in demo mode.')
			->and(static fn() => $proc->___executeSetBase())->toThrow(WirePermissionException::class, 'Changes are disabled in demo mode.');

		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$syncDemoJson = json_decode($proc->___executeSync(), true, 16, JSON_THROW_ON_ERROR);
		expect($syncDemoJson['ok'] ?? true)->toBeFalse()
			->and($syncDemoJson['error'] ?? '')->toBe('Changes are disabled in demo mode.');

		$convertDemoJson = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($convertDemoJson['ok'] ?? true)->toBeFalse()
			->and($convertDemoJson['error'] ?? '')->toBe('Changes are disabled in demo mode.');

		// 2. Simulated Inertia::enforceDemoModeGuard() (purgeMutatingGlobals -> GET + isDemoModeBlocked=true) still returns 403/WirePermissionException (not 405)
		$proc->inertia()->request->purgeMutatingGlobals();
		expect($proc->inertia()->request->isDemoModeBlocked())->toBeTrue();
		unset($_SERVER['HTTP_ACCEPT']);

		expect(static fn() => $proc->___executeSync())->toThrow(WirePermissionException::class, 'Changes are disabled in demo mode.')
			->and(static fn() => $proc->___executeSetBase())->toThrow(WirePermissionException::class, 'Changes are disabled in demo mode.');

		$convertBlockedJson = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($convertBlockedJson['ok'] ?? true)->toBeFalse()
			->and($convertBlockedJson['error'] ?? '')->toBe('Changes are disabled in demo mode.');

		// Reset demo state for CSRF tests
		$wire->config->demo = false;
		$proc->inertia()->request->resetFake();

		// 3. Multi-source CSRF bridging: valid URL-encoded HTTP_X_XSRF_TOKEN succeeds even when POST body holds stale token
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_X_XSRF_TOKEN'] = rawurlencode($tokenValue);
		$wire->input->post->setArray([
			$tokenName => 'stale-body-token',
			'amount' => '10',
			'from' => 'EUR',
			'to' => 'USD',
		]);
		$bridgedRes = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($bridgedRes['ok'] ?? false)->toBeTrue();

		// 4. Control-char or oversized CSRF header tokens are rejected with WireCSRFException
		$_SERVER['HTTP_X_XSRF_TOKEN'] = $tokenValue . "\r\n";
		$wire->input->post->setArray([
			$tokenName => 'invalid-token',
			'amount' => '10',
			'from' => 'EUR',
			'to' => 'USD',
		]);
		expect(static fn() => $proc->___executeConvert())->toThrow(\ProcessWire\WireCSRFException::class);

		$_SERVER['HTTP_X_XSRF_TOKEN'] = str_repeat('a', 600);
		expect(static fn() => $proc->___executeConvert())->toThrow(\ProcessWire\WireCSRFException::class);
		unset($_SERVER['HTTP_X_XSRF_TOKEN']);

		// 5. Non-scalar hardening on CurrenciesDataProvider::mutate() and CurrencyEntryGuard static normalizers (zero PHP warnings)
		$warnings = [];
		set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
			$warnings[] = $message;

			return true;
		});
		try {
			$provider = new \Totoglu\Currency\Provider\CurrenciesDataProvider();
			wire($provider);
			expect($provider->mutate('update_field', [], ['field' => ['code']]))->toBe(0);

			expect(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeActiveProvider(['ecb']))->toBe('ecb')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeTcmbRateType(['forex_buying']))->toBe('forex_selling')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName(['bad'], true, true))->toBe('pw_currency')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeSyncIntervalHours(['12']))->toBe(24)
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieDays(['15']))->toBe(30)
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeHistoryRetentionDays(['90']))->toBe(365)
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::resolveTitle(['Euro'], 'EUR'))->not->toBe('')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::resolveSymbol(['€'], 'EUR'))->not->toBe('')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeMinorUnits(['2'], 'EUR'))->toBe(2)
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeExchangeRate(['1.2'], 'USD', false, false))->toBe('1.00000000')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeSpreadPercent(['2.5'], 'USD', false))->toBe('0.00')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeRoundingIncrement(['5']))->toBe(1)
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeRateSource(['manual']))->toBe('auto')
				->and(\Totoglu\Currency\Service\CurrencyEntryGuard::normalizeSortOrder(['10']))->toBe(100);

			expect(static fn() => \Totoglu\Currency\Service\CurrencyEntryGuard::normalizeExchangeRate(['1.2'], 'USD', false, true))
				->toThrow(WireException::class)
				->and(static fn() => \Totoglu\Currency\Service\CurrencyEntryGuard::normalizeSpreadPercent(['2.5'], 'USD', true))
				->toThrow(WireException::class)
				->and(static fn() => \Totoglu\Currency\Service\CurrencyEntryGuard::normalizeVisitorCookieName(['bad'], false, false))
				->toThrow(WireException::class);
		} finally {
			restore_error_handler();
		}
		expect($warnings)->toBe([]);

		// 6. executeEdit POST with _entries_delete_confirm='false' does not enter delete branch for currency-manage user
		$manageRole = $roles->add('currency-demo-mgr-' . $token);
		$managePerm = $wire->permissions->get(CurrencyAccess::PERMISSION_MANAGE);
		if ($managePerm && $managePerm->id) {
			$manageRole->addPermission($managePerm);
		}
		$roles->save($manageRole);

		$manageUser = $users->add('currency-demo-mu-' . $token);
		$manageUser->addRole('guest');
		$manageUser->addRole($manageRole);
		$manageUser->pass = bin2hex(random_bytes(8));
		$users->save($manageUser);

		$usd = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=USD, include=all');
		expect($usd)->toBeInstanceOf(EntryItem::class);
		if ($usd instanceof EntryItem) {
			$freshTokenName = (string) $session->CSRF->getTokenName();
			$freshTokenValue = (string) $session->CSRF->getTokenValue();
			$users->setCurrentUser($manageUser);
			$wire->input->get->set('id', $usd->id);
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$wire->input->post->setArray([
				$freshTokenName => $freshTokenValue,
				'_entries_delete_confirm' => 'false',
				'restore_revision_id' => ['not-scalar'],
			]);
			// Should NOT throw WirePermissionException from CurrencyAccess::assertAdmin() delete guard
			$out = $proc->___executeEdit();
			expect($out)->toBeString();
		}
	} finally {
		$wire->config->demo = $origDemo;
		$proc->inertia()->request->resetFake();
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();

		foreach ([
			'REQUEST_METHOD' => $origMethod,
			'HTTP_ACCEPT' => $origAccept,
			'HTTP_X_INERTIA' => $origInertia,
			'HTTP_X_XSRF_TOKEN' => $origXsrf,
			'HTTP_X_CSRF_TOKEN' => $origCsrf,
			'PW_DEMO_ORIGINAL_METHOD' => $origDemoMethod,
		] as $key => $val) {
			if ($val === null) {
				unset($_SERVER[$key]);
			} else {
				$_SERVER[$key] = $val;
			}
		}

		if ($superuser instanceof User && $superuser->id > 0) {
			$users->setCurrentUser($superuser);
		}
		if ($manageUser instanceof User && $manageUser->id > 0) {
			$users->delete($manageUser);
		}
		if ($manageRole instanceof Role && $manageRole->id > 0) {
			$roles->delete($manageRole);
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});


test('supports live ___upgrade(), CurrenciesDataProvider demo guards, debug=false logging, and active tr locale parity', function (): void {
	$currency = bootCurrencyForTesting();
	$wire = wire();
	/** @var Users $users */
	$users = $wire->users;
	$entries = $wire->entries;
	$session = $wire->session;
	$origUser = $users->getCurrentUser();
	$superuser = $users->get('roles=superuser');
	if ($superuser instanceof User && $superuser->id > 0) {
		$users->setCurrentUser($superuser);
	}

	$proc = new ProcessCurrency();
	$wire->wire($proc);
	$proc->init();

	$origDemo = $wire->config->demo;
	$origDebug = $wire->config->debug;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$origAccept = $_SERVER['HTTP_ACCEPT'] ?? null;
	$origInertia = $_SERVER['HTTP_X_INERTIA'] ?? null;
	$origLang = ($wire->languages && $superuser instanceof User) ? $superuser->language : null;

	try {
		// 1. ___upgrade(100, 101) repairs deleted permission, re-registers blueprints, clears cache, preserves currencies
		$viewPerm = $wire->permissions->get('name=' . CurrencyAccess::PERMISSION_VIEW);
		if ($viewPerm instanceof \ProcessWire\Permission && $viewPerm->id > 0) {
			$wire->permissions->delete($viewPerm);
			$wire->pages->uncacheAll();
		}
		CurrencyBlueprints::forgetRegistered($entries);
		$wire->cache->saveFor('Currency', 'upgrade_test_key', 'stale_val', 600);

		$beforeCount = count($currency->converter()->allCurrencies());
		$currency->upgrade(100, 101);

		$restoredPerm = $wire->permissions->get('name=' . CurrencyAccess::PERMISSION_VIEW);
		expect($restoredPerm)->toBeInstanceOf(\ProcessWire\Permission::class)
			->and($restoredPerm->id)->toBeGreaterThan(0)
			->and(CurrencyBlueprints::isRegistered($entries))->toBeTrue()
			->and($wire->cache->getFor('Currency', 'upgrade_test_key'))->toBeNull()
			->and(count($currency->converter()->allCurrencies()))->toBe($beforeCount);

		$doctorCmd = new \Totoglu\Currency\Commands\CurrencyDoctorCommand();
		$doctorOut = new \Symfony\Component\Console\Output\BufferedOutput();
		expect($doctorCmd->run(new \Symfony\Component\Console\Input\ArrayInput(['--json' => true]), $doctorOut))
			->toBe(\Symfony\Component\Console\Command\Command::SUCCESS);

		// 2. CurrenciesDataProvider demo-mode guards block mutate, createQuickRecord, and saveQuickEdit
		$wire->config->demo = true;
		$provider = new \Totoglu\Currency\Provider\CurrenciesDataProvider();
		$wire->wire($provider);
		expect(static fn() => $provider->mutate('delete', ['fake-id']))->toThrow(WirePermissionException::class)
			->and($provider->createQuickRecord('Demo Test'))->toBeNull()
			->and($provider->saveQuickEdit('fake-id', ['title' => 'Demo'])['ok'] ?? true)->toBeFalse();
		$wire->config->demo = false;

		// 3. $config->debug = false returns generic JSON error and logs root cause to 'currency' log
		$wire->config->debug = false;
		$tokenName = (string) $session->CSRF->getTokenName();
		$tokenValue = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		unset($_SERVER['HTTP_X_INERTIA']);

		$failingTransport = new class implements \Totoglu\Currency\Contract\HttpTransportInterface {
			public function get(string $url, array $headers = [], int $timeoutSeconds = 10): \Totoglu\Currency\Value\HttpResponse
			{
				throw new \RuntimeException('INTERNAL_SECRET_DSN_LEAK_MARKER');
			}
		};
		$currency->setHttpTransport($failingTransport);
		$wire->input->post->setArray([
			$tokenName => $tokenValue,
			'provider' => 'ecb',
		]);
		$syncFailJson = json_decode($proc->___executeSync(), true, 16, JSON_THROW_ON_ERROR);
		expect($syncFailJson['ok'] ?? true)->toBeFalse()
			->and((string) ($syncFailJson['error'] ?? ''))->not->toContain('INTERNAL_SECRET_DSN_LEAK_MARKER')
			->and((string) ($syncFailJson['error'] ?? ''))->not->toContain('RuntimeException');

		$recentLogs = $wire->log->getEntries('currency', ['limit' => 5]);
		$logTexts = array_map(static fn(mixed $row): string => is_array($row) ? (string) ($row['text'] ?? '') : '', $recentLogs);
		expect(implode("\n", $logTexts))->toContain('INTERNAL_SECRET_DSN_LEAK_MARKER');
		$currency->setHttpTransport(null);

		// 4. Active non-English language ('tr') prod-parity test
		if ($wire->languages && $superuser instanceof User) {
			$trLang = $wire->languages->get('tr');
			if ($trLang && $trLang->id) {
				$superuser->language = $trLang;
				$translations = $proc->___translations();
				expect($translations['workspace']['title'] ?? '')->toBeString()->not->toBe('')
					->and($proc->___execute())->toBeString()->toContain('Currency/Workspace');

				$wire->input->post->setArray([
					$tokenName => $tokenValue,
					'provider' => 'manual',
				]);
				$trSyncJson = json_decode($proc->___executeSync(), true, 16, JSON_THROW_ON_ERROR);
				expect($trSyncJson['ok'] ?? false)->toBeTrue();

				$wire->input->post->setArray([
					$tokenName => $tokenValue,
					'amount' => '100',
					'from' => 'EUR',
					'to' => 'USD',
				]);
				$trConvJson = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
				expect($trConvJson['ok'] ?? false)->toBeTrue();

				$formattedTr = $currency->format($currency->money('1234.50', 'TRY'));
				expect($formattedTr)->toContain('1.234,50');
			}
		}
	} finally {
		$wire->config->demo = $origDemo;
		$wire->config->debug = $origDebug;
		$currency->setHttpTransport(null);
		$wire->input->post->removeAll();
		if ($origLang && $superuser instanceof User) {
			$superuser->language = $origLang;
		}
		foreach ([
			'REQUEST_METHOD' => $origMethod,
			'HTTP_ACCEPT' => $origAccept,
			'HTTP_X_INERTIA' => $origInertia,
		] as $key => $val) {
			if ($val === null) {
				unset($_SERVER[$key]);
			} else {
				$_SERVER[$key] = $val;
			}
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		$currency->resetState();
	}
});


test('enforces Currencies DataViewport RBAC parity across roles and strips editUrl for trashed currencies', function (): void {
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;
	/** @var \ProcessWire\React $react */
	$react = $wire->react;
	$currency = Currency::requireInstance($wire);
	$origUser = $wire->user;

	$createdUsers = [];
	$createdRoles = [];
	$trashedItem = null;

	$makeUser = static function (string $suffix, string $permName) use ($users, $roles, $permissions, &$createdUsers, &$createdRoles): User {
		$roleName = 'pw-cur-vp-' . $suffix . '-role';
		$userName = 'pw-cur-vp-' . $suffix . '-user';

		$existingUser = $users->get("name={$userName}");
		if ($existingUser instanceof User && $existingUser->id > 0) {
			$users->delete($existingUser, true);
		}
		$existingRole = $roles->get("name={$roleName}");
		if ($existingRole && $existingRole->id > 0) {
			$roles->delete($existingRole, true);
		}

		$role = $roles->add($roleName);
		$perm = $permissions->get($permName);
		if ($perm && $perm->id > 0) {
			$role->addPermission($perm);
		}
		$role->save();
		$createdRoles[] = $role;

		$u = $users->add($userName);
		$u->pass = 'TestPass!2026CurrencyVp';
		$u->addRole($role);
		$u->save();
		$createdUsers[] = $u;

		return $u;
	};

	try {
		CurrencyBlueprints::register($entries);
		$currenciesBp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
		expect($currenciesBp)->not->toBeNull();

		// Create & trash a temporary non-base currency so trashCount > 0 and trashed editUrl can be verified
		$existingTmp = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', code=KMF, include=all, limit=1');
		if ($existingTmp instanceof EntryItem && !$existingTmp->isNull()) {
			$entries->delete($existingTmp);
		}
		$tmpItem = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
			'code' => 'KMF',
			'title' => 'Comorian Franc',
			'symbol' => 'CF',
			'minor_units' => 0,
			'exchange_rate' => '491.96775000',
			'spread_percent' => '0.00',
			'rounding_increment' => 1,
			'rate_source' => 'manual',
			'is_base' => 0,
			'sort_order' => 999,
		]);
		$tmpItem->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($tmpItem);
		$entries->trash($tmpItem);
		$trashedItem = $entries->get($tmpItem->id);
		expect($trashedItem)->toBeInstanceOf(EntryItem::class)
			->and($trashedItem?->isTrash())->toBeTrue();

		// 1. Trashed currency has empty editUrl in CurrenciesDataProvider and Entries::resolveReferenceEditUrl (even as superuser)
		$adminProvider = new \Totoglu\Currency\Provider\CurrenciesDataProvider([
			'editUrl' => $currency->adminUrl('edit/'),
		]);
		$wire->wire($adminProvider);
		$trashedRec = $adminProvider->findById($tmpItem->id);
		expect($trashedRec)->not->toBeNull()
			->and($trashedRec?->editUrl)->toBe('');

		$trashPage = $adminProvider->query(['statusFilter' => 'trash', 'limit' => 50]);
		$foundInTrash = null;
		foreach ($trashPage->items as $rec) {
			if ($rec->id === $tmpItem->id) {
				$foundInTrash = $rec;
				break;
			}
		}
		expect($foundInTrash)->not->toBeNull()
			->and($foundInTrash?->editUrl)->toBe('');

		if ($trashedItem instanceof EntryItem && $currenciesBp !== null) {
			expect($entries->resolveReferenceEditUrl($trashedItem, $currenciesBp))->toBe('');
		}
		expect($adminProvider->resolveQuickEditForm($tmpItem->id))->toBeNull()
			->and($adminProvider->saveQuickEdit($tmpItem->id, ['title' => 'Blocked'])['ok'] ?? true)->toBeFalse();

		$viewUser = $makeUser('view', CurrencyAccess::PERMISSION_VIEW);
		$manageUser = $makeUser('mgr', CurrencyAccess::PERMISSION_MANAGE);
		$adminUser = $makeUser('adm', CurrencyAccess::PERMISSION_ADMIN);

		$mgr = new \Totoglu\Currency\Support\CurrencyWorkspaceManager($entries);
		$wire->wire($mgr);

		// 2. currency-view: locked, non-selectable, zero bulkActions, no trash status/count/query/findById/quick-edit
		$users->setCurrentUser($viewUser);
		$viewProvider = new \Totoglu\Currency\Provider\CurrenciesDataProvider(['editUrl' => $currency->adminUrl('edit/')]);
		$wire->wire($viewProvider);
		$viewVp = $mgr->configureCurrenciesViewport($currency->adminUrl(), $react);
		$viewTrashPage = $viewProvider->query(['statusFilter' => 'trash', 'limit' => 50]);
		expect($viewProvider->isLocked())->toBeTrue()
			->and($viewProvider->statusOptions())->not->toHaveKey('trash')
			->and($viewProvider->inlineEditableFields())->toBe([])
			->and($viewProvider->bulkEditableFields())->toBe([])
			->and($viewProvider->supportsQuickEdit())->toBeFalse()
			->and($viewProvider->query(['limit' => 10])->trashCount)->toBe(0)
			->and($viewTrashPage->total)->toBe(0)
			->and($viewTrashPage->items)->toBe([])
			->and($viewTrashPage->trashCount)->toBe(0)
			->and($viewProvider->findById($tmpItem->id))->toBeNull()
			->and($viewProvider->resolveQuickEditForm($tmpItem->id))->toBeNull()
			->and($viewProvider->saveQuickEdit($tmpItem->id, ['title' => 'Blocked'])['ok'] ?? true)->toBeFalse()
			->and($viewProvider->computeSummaries(['statusFilter' => 'trash']))->toBe([])
			->and($viewVp['locked'] ?? null)->toBeTrue()
			->and($viewVp['selectable'] ?? null)->toBeFalse()
			->and($viewVp['bulkActions'] ?? null)->toBe([])
			->and($viewVp['filters']['status']['options'] ?? [])->not->toHaveKey('trash');

		// 3. currency-manage: unlocked, selectable, publish+draft bulkActions only (no trash), no trash access/export
		$users->setCurrentUser($manageUser);
		$manageProvider = new \Totoglu\Currency\Provider\CurrenciesDataProvider(['editUrl' => $currency->adminUrl('edit/')]);
		$wire->wire($manageProvider);
		$manageVp = $mgr->configureCurrenciesViewport($currency->adminUrl(), $react);
		$manageTrashPage = $manageProvider->query(['statusFilter' => 'trash', 'limit' => 50]);
		expect($manageProvider->isLocked())->toBeFalse()
			->and($manageProvider->statusOptions())->not->toHaveKey('trash')
			->and($manageProvider->supportsQuickEdit())->toBeTrue()
			->and($manageProvider->query(['limit' => 10])->trashCount)->toBe(0)
			->and($manageTrashPage->total)->toBe(0)
			->and($manageTrashPage->items)->toBe([])
			->and($manageTrashPage->trashCount)->toBe(0)
			->and($manageProvider->findById($tmpItem->id))->toBeNull()
			->and($manageProvider->resolveQuickEditForm($tmpItem->id))->toBeNull()
			->and($manageProvider->saveQuickEdit($tmpItem->id, ['title' => 'Blocked'])['ok'] ?? true)->toBeFalse()
			->and($manageProvider->computeSummaries(['statusFilter' => 'trash']))->toBe([])
			->and($manageVp['locked'] ?? null)->toBeFalse()
			->and($manageVp['selectable'] ?? null)->toBeTrue()
			->and($manageVp['bulkActions'] ?? [])->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_PUBLISH)
			->and($manageVp['bulkActions'] ?? [])->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_DRAFT)
			->and($manageVp['bulkActions'] ?? [])->not->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_TRASH)
			->and($manageVp['filters']['status']['options'] ?? [])->not->toHaveKey('trash');
		expect(static fn() => $manageProvider->export('csv', ['statusFilter' => 'trash']))
			->toThrow(WirePermissionException::class);

		// 4. currency-admin: full bulkActions (publish, draft, trash), trash status enabled, Quick Edit blocked on trashed row
		$users->setCurrentUser($adminUser);
		$adminRoleProvider = new \Totoglu\Currency\Provider\CurrenciesDataProvider(['editUrl' => $currency->adminUrl('edit/')]);
		$wire->wire($adminRoleProvider);
		$adminVp = $mgr->configureCurrenciesViewport($currency->adminUrl(), $react);
		expect($adminRoleProvider->isLocked())->toBeFalse()
			->and($adminRoleProvider->statusOptions())->toHaveKey('trash')
			->and($adminRoleProvider->resolveQuickEditForm($tmpItem->id))->toBeNull()
			->and($adminRoleProvider->saveQuickEdit($tmpItem->id, ['title' => 'Blocked'])['ok'] ?? true)->toBeFalse()
			->and($adminVp['locked'] ?? null)->toBeFalse()
			->and($adminVp['selectable'] ?? null)->toBeTrue()
			->and($adminVp['bulkActions'] ?? [])->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_PUBLISH)
			->and($adminVp['bulkActions'] ?? [])->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_DRAFT)
			->and($adminVp['bulkActions'] ?? [])->toHaveKey(\Totoglu\React\Contract\ReactDataProviderInterface::OP_TRASH)
			->and($adminVp['filters']['status']['options'] ?? [])->toHaveKey('trash');

		// 5. RateHistoryDataProvider: locked read-only provider hides trash status/count and rejects trash queries/exports
		$historyProvider = new \Totoglu\Currency\Provider\RateHistoryDataProvider();
		$wire->wire($historyProvider);
		$historyTrashPage = $historyProvider->query(['statusFilter' => 'trash', 'limit' => 10]);
		expect($historyProvider->isLocked())->toBeTrue()
			->and($historyProvider->statusOptions())->not->toHaveKey('trash')
			->and($historyProvider->query(['limit' => 10])->trashCount)->toBe(0)
			->and($historyTrashPage->total)->toBe(0)
			->and($historyTrashPage->items)->toBe([])
			->and($historyTrashPage->trashCount)->toBe(0)
			->and($historyProvider->computeSummaries(['statusFilter' => 'trash']))->toBe([]);
		expect(static fn() => $historyProvider->export('csv', ['statusFilter' => 'trash']))
			->toThrow(WirePermissionException::class);
	} finally {
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		if ($trashedItem instanceof EntryItem && !$trashedItem->isNull()) {
			$entries->delete($trashedItem);
		}
		foreach ($createdUsers as $u) {
			if ($u instanceof User && $u->id > 0) {
				$users->delete($u, true);
			}
		}
		foreach ($createdRoles as $r) {
			if ($r && $r->id > 0) {
				$roles->delete($r, true);
			}
		}
		$currency->resetState();
	}
});


test('exercises workspace/widget callbacks, historical/error convert, live set-base rebasing, mutate RBAC/non-scalar, and editor styleAssets', function (): void {
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	/** @var Users $users */
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;
	/** @var \ProcessWire\React $react */
	$react = $wire->react;
	$currency = Currency::requireInstance($wire);
	$origUser = $wire->user;
	$origMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$origAccept = $_SERVER['HTTP_ACCEPT'] ?? null;
	$origInertia = $_SERVER['HTTP_X_INERTIA'] ?? null;
	$origBaseCode = $currency->baseCurrency()->code;

	$viewRole = null;
	$viewUser = null;
	$styleHookId = null;
	$redirectHookId = null;

	try {
		CurrencyBlueprints::register($entries);

		// 1. Workspace statsCallback & currency-overview widget dataCallback
		$wsDef = $react->workspaces()->get('currency');
		expect($wsDef)->not->toBeNull();
		if ($wsDef !== null && is_callable($wsDef->statsCallback)) {
			$stats = ($wsDef->statsCallback)();
			expect($stats)->toBeArray()->not->toBeEmpty();
		}
		$widgetDef = $react->widgets()->get('currency-overview');
		expect($widgetDef)->not->toBeNull();
		if ($widgetDef !== null && is_callable($widgetDef->dataCallback)) {
			$widgetData = ($widgetDef->dataCallback)();
			expect($widgetData)->toBeArray()
				->and($widgetData['metrics'] ?? [])->toBeArray()->not->toBeEmpty()
				->and($widgetData['actions'] ?? [])->toBeArray()->not->toBeEmpty();
		}

		// 2. ProcessCurrency::___executeConvert() historical date snapshot & unknown currency error path
		$currency->rateHistory()->record('EUR', 'USD', '1.20000000', 'manual', '2025-02-15');
		$proc = new ProcessCurrency();
		$wire->wire($proc);
		$proc->init();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		unset($_SERVER['HTTP_X_INERTIA']);
		$csrfName = (string) $wire->session->CSRF->getTokenName();
		$csrfVal = (string) $wire->session->CSRF->getTokenValue();

		$wire->input->post->removeAll();
		$wire->input->post->set($csrfName, $csrfVal);
		$wire->input->post->set('amount', '100.00');
		$wire->input->post->set('from', 'EUR');
		$wire->input->post->set('to', 'USD');
		$wire->input->post->set('date', '2025-02-15');
		$wire->input->post->set('apply_spread', '0');
		$histRes = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($histRes['ok'] ?? false)->toBeTrue()
			->and($histRes['data']['converted']['amountMajor'] ?? '')->toBe('120.00')
			->and($histRes['data']['effectiveDate'] ?? '')->toBe('2025-02-15');

		$wire->input->post->removeAll();
		$wire->input->post->set($csrfName, $csrfVal);
		$wire->input->post->set('amount', '10.00');
		$wire->input->post->set('from', 'EUR');
		$wire->input->post->set('to', 'ZZZ');
		$errRes = json_decode($proc->___executeConvert(), true, 16, JSON_THROW_ON_ERROR);
		expect($errRes['ok'] ?? true)->toBeFalse();

		// 3. Live non-base ./set-base/ promotion & rebasing (EUR -> USD -> EUR)
		$capturedRedirects = [];
		$redirectHookId = $wire->addHookBefore('Session::redirect', static function (\ProcessWire\HookEvent $event) use (&$capturedRedirects): void {
			$capturedRedirects[] = (string) $event->arguments(0);
			$event->replace = true;
		});

		$wire->input->post->removeAll();
		$wire->input->post->set($csrfName, $csrfVal);
		$wire->input->post->set('code', 'USD');
		$proc->___executeSetBase();
		expect($currency->baseCurrency()->code)->toBe('USD')
			->and($capturedRedirects)->not->toBeEmpty();

		$wire->input->post->removeAll();
		$wire->input->post->set($csrfName, $csrfVal);
		$wire->input->post->set('code', $origBaseCode);
		$proc->___executeSetBase();
		expect($currency->baseCurrency()->code)->toBe($origBaseCode)
			->and(count($capturedRedirects))->toBe(2);

		// 4. CurrenciesDataProvider::mutate() enforces RBAC before DB lookup & ignores non-scalar $ids safely
		$provider = new \Totoglu\Currency\Provider\CurrenciesDataProvider();
		$wire->wire($provider);
		expect($provider->mutate(\Totoglu\React\Contract\ReactDataProviderInterface::OP_PUBLISH, [['bad-array']], []))->toBe(0);

		$roleName = 'pw-cur-mut-view-role';
		$userName = 'pw-cur-mut-view-user';
		$existingU = $users->get("name={$userName}");
		if ($existingU instanceof User && $existingU->id > 0) {
			$users->delete($existingU, true);
		}
		$existingR = $roles->get("name={$roleName}");
		if ($existingR && $existingR->id > 0) {
			$roles->delete($existingR, true);
		}
		$viewRole = $roles->add($roleName);
		$viewPerm = $permissions->get(CurrencyAccess::PERMISSION_VIEW);
		if ($viewPerm && $viewPerm->id > 0) {
			$viewRole->addPermission($viewPerm);
		}
		$viewRole->save();
		$viewUser = $users->add($userName);
		$viewUser->pass = 'TestPass!2026CurrencyMut';
		$viewUser->addRole($viewRole);
		$viewUser->save();

		$users->setCurrentUser($viewUser);
		expect(static fn() => $provider->mutate(\Totoglu\React\Contract\ReactDataProviderInterface::OP_PUBLISH, ['00000000-0000-0000-0000-000000000000'], []))
			->toThrow(WirePermissionException::class);

		// 5. ProcessCurrency::renderDelegatedRecordEditor() enqueues extension styleAssets
		$users->setCurrentUser($origUser);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset($_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_INERTIA']);
		$dummyCss = '/site/modules/Currency/resources/css/entries/Currency.css';
		$styleHookId = $wire->addHookAfter('Entries::collectEditorExtensions', static function (\ProcessWire\HookEvent $event) use ($dummyCss): void {
			$ext = is_array($event->return) ? $event->return : [];
			$headerActions = is_array($ext['headerActions'] ?? null) ? $ext['headerActions'] : [];
			$headerActions[] = [
				'component' => 'Currency/CurrencyActionBar',
				'props' => [],
				'styleAssets' => [$dummyCss],
			];
			$ext['headerActions'] = $headerActions;
			$event->return = $ext;
		});
		$proc->___executeSettings();
		$enqueuedStyles = [];
		foreach ($wire->config->styles as $s) {
			$enqueuedStyles[] = (string) $s;
		}
		expect(implode("\n", $enqueuedStyles))->toContain('resources/css/entries/Currency.css');
	} finally {
		$histRec = $entries->findOne('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY . ', effective_date=2025-02-15, pair=EUR/USD, include=all, limit=1');
		if ($histRec instanceof EntryItem && !$histRec->isNull()) {
			$entries->delete($histRec);
		}
		if (is_string($redirectHookId) && $redirectHookId !== '') {
			$wire->removeHook($redirectHookId);
		}
		if (is_string($styleHookId) && $styleHookId !== '') {
			$wire->removeHook($styleHookId);
		}
		if ($origUser instanceof User && $origUser->id > 0) {
			$users->setCurrentUser($origUser);
		}
		if ($currency->baseCurrency()->code !== $origBaseCode) {
			$currency->setBaseCurrency($origBaseCode, true);
		}
		if ($viewUser instanceof User && $viewUser->id > 0) {
			$users->delete($viewUser, true);
		}
		if ($viewRole && $viewRole->id > 0) {
			$roles->delete($viewRole, true);
		}
		$wire->input->post->removeAll();
		foreach ([
			'REQUEST_METHOD' => $origMethod,
			'HTTP_ACCEPT' => $origAccept,
			'HTTP_X_INERTIA' => $origInertia,
		] as $key => $val) {
			if ($val === null) {
				unset($_SERVER[$key]);
			} else {
				$_SERVER[$key] = $val;
			}
		}
		$currency->resetState();
	}
});
