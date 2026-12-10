<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Contract\ReactDataProviderInterface;
use Totoglu\React\Icon\IconManager;
use Totoglu\React\Provider\ProviderRegistry;
use Totoglu\React\Workspace\CommandSearchRegistry;
use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Domain\CurrencySettings;
use Totoglu\Currency\Provider\CurrenciesDataProvider;
use Totoglu\Currency\Provider\RateHistoryDataProvider;
use Totoglu\Currency\Service\CurrencyConverter;
use Totoglu\Currency\Service\CurrencyEntryGuard;
use Totoglu\Currency\Service\MoneyFormatter;
use Totoglu\Currency\Service\VisitorCurrencyResolver;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Storage\CurrencySeeds;
use Totoglu\Currency\Storage\RateHistoryRepository;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Currency\Support\CurrencyWorkspaceManager;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\ConversionResult;
use Totoglu\Currency\Value\CurrencyDefinition;
use Totoglu\Currency\Value\Money;
use Totoglu\Currency\Value\SyncResult;
use Totoglu\Entries\Bridge\DualSourceEditorSpec;
use Totoglu\Entries\Entity\EntryCollection;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Storage\EntryHistoryManager;
use Totoglu\Entries\Storage\EntryRepository;

/**
 * @method array<string, mixed> resolveBlueprint(string $type, array<string, mixed> $definition)
 * @method void afterSync(SyncResult $result)
 */
class Currency extends WireData implements Module
{
	public const string PERMISSION_ADMIN = 'currency-admin';
	public const string PERMISSION_MANAGE = 'currency-manage';
	public const string PERMISSION_VIEW = 'currency-view';

	/** @var list<string> */
	public const array ADMIN_ICONS = [
		'adjustments-horizontal',
		'arrows-exchange',
		'calculator',
		'check-circle',
		'clock',
		'code',
		'coins',
		'exchange',
		'file-minus',
		'globe',
		'history',
		'layout-dashboard',
		'refresh',
		'restore',
		'settings',
		'shield-check',
		'sort',
		'star',
		'trash-2',
		'x',
	];

	private ?string $cachedAdminUrl = null;
	private ?CurrencyConverter $converter = null;
	/** @var array<string, ExchangeRateProviderInterface> */
	private array $customProviders = [];
	private ?MoneyFormatter $formatter = null;
	/** @var list<string> */
	private array $hookIds = [];
	private bool $hooksRegistered = false;
	private ?HttpTransportInterface $httpTransport = null;
	private bool $isUninstalling = false;
	/** @var array<string, string|null> */
	private array $pendingRestoreBaseIds = [];
	/** @var array<string, true> */
	private array $pendingRestoreSettingsIds = [];
	private ?RateHistoryRepository $rateHistory = null;
	private ?VisitorCurrencyResolver $visitorResolver = null;

	public static function instance(?Wire $context = null): ?self
	{
		$w = $context !== null ? $context->wire() : ProcessWire::getCurrentInstance();
		if ($w === null) {
			return null;
		}

		$existing = $w->wire('currency');
		if ($existing instanceof self) {
			return $existing;
		}

		$modules = $w->modules;
		if ($modules->isInstalled('Currency')) {
			$mod = $modules->getModule('Currency', ['noPermissionCheck' => true]);

			return $mod instanceof self ? $mod : null;
		}

		return null;
	}

	/**
	 * @throws WireException
	 */
	public static function requireInstance(?Wire $context = null): self
	{
		$inst = self::instance($context);
		if (!$inst instanceof self) {
			throw new WireException('Currency module is not installed.');
		}

		return $inst;
	}

	public function __construct()
	{
		parent::__construct();
		$classLoader = $this->wire()->classLoader;
		$classLoader->addNamespace('Totoglu\\Currency', __DIR__ . '/src/');
		$classLoader->addNamespace('Totoglu\\Currency\\Commands', __DIR__ . '/commands/');
	}

	public function wired(): void
	{
		parent::wired();
		$classLoader = $this->wire()->classLoader;
		$classLoader->addNamespace('Totoglu\\Currency', __DIR__ . '/src/');
		$classLoader->addNamespace('Totoglu\\Currency\\Commands', __DIR__ . '/commands/');
		$this->wire('currency', $this);
	}

	public function init(): void
	{
		$this->wire('currency', $this);
		if (React::instance($this)->shouldRegisterFieldHooks()) {
			IconManager::registerAdminIcons(self::ADMIN_ICONS);
			$this->registerWorkspace();
			$this->registerCommandSearch();
		}

		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			CurrencyBlueprints::registerLazyResolvers($entries);
		}

		$this->registerProviders();
		$this->registerLifecycleHooks();
	}

	public function ___install(): void
	{
		$entries = Entries::requireInstance($this);
		CurrencyBlueprints::register($entries, true);
		CurrencySeeds::seed($entries);

		IconManager::registerAdminIcons(self::ADMIN_ICONS);
		try {
			React::instance($this)->icons()->generateAdminCss();
		} catch (\Throwable) {
		}
	}

	public function ___upgrade(int|string $fromVersion, int|string $toVersion): void
	{
		unset($fromVersion, $toVersion);

		$permissions = $this->wire()->permissions;
		$sanitizer = $this->wire()->sanitizer;
		/** @var array<string, mixed> $info */
		$info = require __DIR__ . '/Currency.info.php';
		$declaredPerms = is_array($info['permissions'] ?? null) ? $info['permissions'] : [];
		$createdPermission = false;
		foreach ($declaredPerms as $rawName => $rawTitle) {
			if (!is_string($rawName) || ctype_digit($rawName)) {
				continue;
			}
			$permName = $sanitizer->pageName($rawName);
			if ($permName === '' || ctype_digit($permName)) {
				continue;
			}
			$existing = $permissions->get('name=' . $sanitizer->selectorValue($permName));
			if ($existing instanceof Permission && $existing->id > 0 && $existing->name === $permName) {
				continue;
			}
			$perm = $permissions->add($permName);
			if ($perm instanceof Permission && $perm->id > 0) {
				if (is_string($rawTitle) && trim($rawTitle) !== '') {
					$perm->title = trim($rawTitle);
				}
				$permissions->save($perm);
				$createdPermission = true;
			}
		}
		if ($createdPermission) {
			$this->wire()->pages->uncacheAll();
		}

		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			CurrencyBlueprints::register($entries, true);
			CurrencySeeds::seed($entries);
		}

		$this->wire()->cache->deleteFor('Currency');
		$this->resetState();

		IconManager::registerAdminIcons(self::ADMIN_ICONS);
		try {
			React::instance($this)->icons()->generateAdminCss();
		} catch (\Throwable) {
		}
	}

	public function ___uninstall(): void
	{
		$this->isUninstalling = true;
		try {
			foreach ($this->hookIds as $hookId) {
				$this->removeHook($hookId);
			}
			$this->hookIds = [];
			$this->hooksRegistered = false;
			$this->pendingRestoreBaseIds = [];
			$this->pendingRestoreSettingsIds = [];

			$entries = Entries::instance($this);
			if ($entries instanceof Entries) {
				CurrencyBlueprints::forgetRegistered($entries);
				$entries->purgeTypes(CurrencyBlueprints::allTypes(), ['currency', CurrencyBlueprints::PREFIX]);
			}

			$permissions = $this->wire()->permissions;
			$sanitizer = $this->wire()->sanitizer;
			$deletedPermissions = false;
			foreach (CurrencyAccess::allPermissions() as $permName) {
				$perm = $permissions->get('name=' . $sanitizer->selectorValue($permName));
				if ($perm instanceof Permission && $perm->id > 0) {
					try {
						$permissions->delete($perm);
						$deletedPermissions = true;
					} catch (\Throwable $e) {
						$this->wire()->log->error("Currency uninstall: failed deleting permission '{$permName}': " . $e->getMessage());
					}
				}
			}
			if ($deletedPermissions) {
				$this->wire()->pages->uncacheAll();
			}

			$this->wire()->log->delete('currency');
			$this->wire()->cache->deleteFor('Currency');
			$this->wire()->session->removeAllFor('Currency');
			React::forgetDeferredRegistrations($this);
			React::forgetSharedWorkspace('currency', $this->wire());
			React::forgetSharedWidget('currency-overview', $this->wire());
			try {
				$react = React::instance($this);
				if ($react->isCommandSearchResolved()) {
					$react->commandSearch()->unregister('currency');
				}
				if ($react->isWorkspacesResolved()) {
					$react->workspaces()->unregister('currency');
				}
				if ($react->isWidgetsResolved()) {
					$react->widgets()->unregister('currency-overview');
				}
				if ($react->isProvidersResolved()) {
					$react->providers()->unregisterFactory('currency');
				}
			} catch (\Throwable) {
			}
			$this->httpTransport = null;
			$this->customProviders = [];
			$this->resetState();
			$this->wire()->fuel->remove('currency');
		} finally {
			$this->isUninstalling = false;
		}
	}

	public function resetState(): void
	{
		if ($this->converter !== null) {
			$this->converter->resetCache();
		}
		$this->converter = null;
		$this->formatter = null;
		$this->visitorResolver = null;
		$this->rateHistory = null;
		$this->cachedAdminUrl = null;
		$this->pendingRestoreBaseIds = [];
		$this->pendingRestoreSettingsIds = [];
	}

	public function rateHistory(): RateHistoryRepository
	{
		if ($this->rateHistory === null) {
			$repo = new RateHistoryRepository(Entries::requireInstance($this));
			$this->wire($repo);
			$this->rateHistory = $repo;
		}

		return $this->rateHistory;
	}

	public function converter(): CurrencyConverter
	{
		if ($this->converter === null) {
			$conv = new CurrencyConverter(
				Entries::requireInstance($this),
				$this->rateHistory()
			);
			$this->wire($conv);
			if ($this->httpTransport !== null) {
				$conv->setTransport($this->httpTransport);
			}
			foreach ($this->customProviders as $provider) {
				$conv->registerProvider($provider);
			}
			$this->converter = $conv;
		}

		return $this->converter;
	}

	public function formatter(): MoneyFormatter
	{
		if ($this->formatter === null) {
			$fmt = new MoneyFormatter($this->converter());
			$this->wire($fmt);
			$this->formatter = $fmt;
		}

		return $this->formatter;
	}

	public function visitor(): VisitorCurrencyResolver
	{
		if ($this->visitorResolver === null) {
			$resolver = new VisitorCurrencyResolver($this->converter());
			$this->wire($resolver);
			$this->visitorResolver = $resolver;
		}

		return $this->visitorResolver;
	}

	public function settings(): CurrencySettings
	{
		return $this->converter()->settings();
	}

	public function setHttpTransport(?HttpTransportInterface $transport): self
	{
		$this->httpTransport = $transport;
		if ($this->converter !== null) {
			$this->converter->setTransport($transport);
		}

		return $this;
	}

	public function registerExchangeRateProvider(ExchangeRateProviderInterface $provider): self
	{
		$key = CurrencyEntryGuard::normalizeProviderKey($provider->key());
		if ($provider instanceof Wire) {
			$this->wire($provider);
		}
		$this->customProviders[$key] = $provider;
		if ($this->converter !== null) {
			$this->converter->registerProvider($provider);
		}

		$entries = Entries::instance($this);
		if ($entries instanceof Entries && CurrencyBlueprints::isRegistered($entries)) {
			CurrencyBlueprints::register($entries, true);
		}

		return $this;
	}

	/**
	 * Return selectable `[key => label]` options for built-in and registered custom exchange rate providers.
	 *
	 * @return array<string, string>
	 */
	public function providerOptions(): array
	{
		return $this->converter()->providerOptions();
	}

	public function baseCurrency(): CurrencyDefinition
	{
		return $this->converter()->baseCurrency();
	}

	/**
	 * @return list<CurrencyDefinition>
	 */
	public function activeCurrencies(): array
	{
		return $this->converter()->activeCurrencies();
	}

	/**
	 * Intersect configured ISO 4217 codes with managed currencies, falling back to all configured codes when empty.
	 *
	 * @param list<string> $configuredCodes
	 * @return list<string>
	 */
	public function resolveAllowedCurrencies(array $configuredCodes = [], bool $activeOnly = true): array
	{
		return $this->converter()->resolveAllowedCurrencies($configuredCodes, $activeOnly);
	}

	/**
	 * Return `CODE => Label` option pairs formatted from managed currencies.
	 *
	 * @param list<string>|null $onlyCodes
	 * @return array<string, string>
	 */
	public function currencyOptions(?array $onlyCodes = null, bool $activeOnly = true): array
	{
		return $this->converter()->currencyOptions($onlyCodes, $activeOnly);
	}

	public function activeCurrency(): string
	{
		return $this->visitor()->activeCurrency();
	}

	public function setActiveCurrency(string $code): string
	{
		return $this->visitor()->setActiveCurrency($code);
	}

	public function money(string|int $amount, ?string $currency = null, bool $isMinor = false): Money
	{
		$code = $currency !== null && trim($currency) !== ''
			? Money::normalizeCurrencyCode($currency)
			: $this->baseCurrency()->code;

		$def = $this->converter()->findCurrency($code, false);
		$minorUnits = $def?->minorUnits;

		if ($isMinor) {
			if (is_int($amount)) {
				return Money::fromMinor($amount, $code, $minorUnits);
			}
			$trimmed = trim($amount);
			if (preg_match('/^([+-])?(\d+)$/', $trimmed, $m) !== 1) {
				throw new \InvalidArgumentException("Minor unit amount '{$amount}' must be an integer or integer string.");
			}
			$digits = ltrim($m[2], '0');
			if ($digits === '') {
				return Money::fromMinor(0, $code, $minorUnits);
			}
			$sign = ($m[1] === '-') ? '-' : '';
			$safe = DecimalMath::asNumericString($sign . $digits);

			return Money::fromMinor(DecimalMath::toSafeInt($safe), $code, $minorUnits);
		}

		return Money::fromMajor($amount, $code, $minorUnits);
	}

	public function exchangeRate(string $from, string $to, ?string $date = null, bool $applySpread = false): string
	{
		return $this->converter()->exchangeRate($from, $to, $date, $applySpread);
	}

	public function convert(Money $money, string $toCurrency, ?string $date = null, bool $applySpread = true): ConversionResult
	{
		return $this->converter()->convert($money, $toCurrency, $date, $applySpread);
	}

	/**
	 * @param array{accounting?: bool, symbol_override?: string, show_code?: bool, show_symbol?: bool} $options
	 */
	public function format(Money $money, ?string $locale = null, array $options = []): string
	{
		return $this->formatter()->format($money, $locale, $options);
	}

	public function syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult
	{
		$result = $this->converter()->syncRates($providerKey, $date, $dryRun);
		if (!$dryRun) {
			$this->afterSync($result);
		}

		return $result;
	}

	public function adminUrl(string $subPath = ''): string
	{
		$cleanSub = ltrim($subPath, '/');
		if ($this->cachedAdminUrl === null) {
			$pages = $this->wire()->pages;
			$modules = $this->wire()->modules;
			$base = rtrim((string) $this->wire()->config->urls->admin, '/') . '/setup/currency/';

			$procId = (int) $modules->getModuleID('ProcessCurrency');
			if ($procId > 0) {
				$adminPage = $pages->findOne("template=admin, process={$procId}, include=all");
				if ($adminPage instanceof Page && $adminPage->id > 0) {
					$base = rtrim((string) $adminPage->url, '/') . '/';
				}
			}

			$this->cachedAdminUrl = $base;
		}

		return $cleanSub !== '' ? ($this->cachedAdminUrl . $cleanSub) : $this->cachedAdminUrl;
	}

	/**
	 * @return list<string>
	 */
	public function getModuleScriptAssets(): array
	{
		$url = $this->resolveModuleAssetUrl('dist/ProcessCurrency.js');

		return $url !== '' ? [$url] : [];
	}

	/**
	 * @return list<string>
	 */
	public function getModuleStyleAssets(): array
	{
		$url = $this->resolveModuleAssetUrl('dist/Currency.css');

		return $url !== '' ? [$url] : [];
	}

	/**
	 * @param array<string, mixed> $definition
	 * @return array<string, mixed>
	 */
	public function ___resolveBlueprint(string $type, array $definition): array
	{
		return $definition;
	}

	public function ___afterSync(SyncResult $result): void
	{
	}

	public function hookBeforeEntriesSaveReady(HookEvent $event): void
	{
		$item = $event->arguments(0);
		if ($item instanceof EntryItem) {
			$this->normalizeEntryForSave($item);
		}
	}

	public function hookBeforeEntriesCloneItem(HookEvent $event): void
	{
		$item = $this->resolveEntryArg($event->arguments(0));
		if ($item instanceof EntryItem && in_array($item->type, CurrencyBlueprints::allTypes(), true)) {
			throw new WireException(sprintf('Cloning protected Currency entries (%s) is not permitted.', $item->type));
		}
	}

	public function hookBeforeEntriesRemove(HookEvent $event): void
	{
		if ($this->isUninstalling) {
			return;
		}

		$this->assertRemovableEntryArg($event->arguments(0));
	}

	public function hookBeforeEntriesRemoveMany(HookEvent $event): void
	{
		if ($this->isUninstalling) {
			return;
		}

		$rawItems = $event->arguments(0);
		if (!is_iterable($rawItems)) {
			return;
		}

		if ($rawItems instanceof \Traversable) {
			$materialized = iterator_to_array($rawItems, false);
			$event->arguments(0, $materialized);
			$rawItems = $materialized;
		}

		/** @var list<string> $pendingIds */
		$pendingIds = [];
		foreach ($rawItems as $item) {
			if ($item instanceof EntryItem) {
				if (in_array($item->type, CurrencyBlueprints::allTypes(), true)) {
					$this->converter()->assertCanRemoveEntry($item);
				}
				continue;
			}
			if (is_string($item)) {
				$clean = trim($item);
				if ($clean !== '') {
					$pendingIds[] = $clean;
				}
			}
		}

		if ($pendingIds === []) {
			return;
		}

		$entries = Entries::instance($this);
		if (!$entries instanceof Entries) {
			return;
		}

		$repository = $entries->repository();
		foreach (array_chunk(array_values(array_unique($pendingIds)), 200) as $chunk) {
			foreach ($repository->getMany($chunk) as $resolved) {
				if (in_array($resolved->type, CurrencyBlueprints::allTypes(), true)) {
					$this->converter()->assertCanRemoveEntry($resolved);
				}
			}
		}
	}

	public function hookBeforeEntriesRestoreRevision(HookEvent $event): void
	{
		$target = $this->resolveEntryArg($event->arguments(0));
		if (!$target instanceof EntryItem) {
			return;
		}
		$targetKey = strtolower($target->id);
		if ($targetKey === '') {
			return;
		}

		if ($target->type === CurrencyBlueprints::TYPE_SETTINGS) {
			$this->pendingRestoreSettingsIds[$targetKey] = true;

			return;
		}

		if ($target->type !== CurrencyBlueprints::TYPE_CURRENCIES) {
			return;
		}

		$entries = Entries::instance($this);
		if (!$entries instanceof Entries) {
			return;
		}

		$activeBase = $entries->findOne(
			'type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=1'
		);
		if ($activeBase instanceof EntryItem && !$activeBase->isNull() && !$activeBase->isTrash()) {
			$this->pendingRestoreBaseIds[$targetKey] = $activeBase->id;
		} elseif ((bool) $target->getUnformatted('is_base')) {
			$this->pendingRestoreBaseIds[$targetKey] = $target->id;
		} else {
			$this->pendingRestoreBaseIds[$targetKey] = null;
		}
	}

	public function hookAfterEntriesRestoreRevision(HookEvent $event): void
	{
		$restored = $event->return;
		$argItem = $this->resolveEntryArg($event->arguments(0));
		$targetKey = '';
		if ($restored instanceof EntryItem && $restored->id !== '') {
			$targetKey = strtolower($restored->id);
		} elseif ($argItem instanceof EntryItem && $argItem->id !== '') {
			$targetKey = strtolower($argItem->id);
		} elseif (is_string($event->arguments(0))) {
			$targetKey = strtolower(trim($event->arguments(0)));
		}

		$hadPendingCurrency = $targetKey !== '' && array_key_exists($targetKey, $this->pendingRestoreBaseIds);
		$hadPendingSettings = $targetKey !== '' && isset($this->pendingRestoreSettingsIds[$targetKey]);
		if ($targetKey !== '') {
			unset($this->pendingRestoreBaseIds[$targetKey], $this->pendingRestoreSettingsIds[$targetKey]);
		}

		if (
			$this->converter !== null
			&& (
				$hadPendingCurrency
				|| $hadPendingSettings
				|| ($restored instanceof EntryItem && $this->isCacheRelevantType($restored->type))
			)
		) {
			$this->converter->resetCache();
		}
	}

	public function hookCollectEditorExtensions(HookEvent $event): void
	{
		$spec = $event->arguments(0);
		if (!$spec instanceof DualSourceEditorSpec) {
			return;
		}
		if ($spec->source->entryBlueprint !== CurrencyBlueprints::TYPE_CURRENCIES || $spec->isCreate) {
			return;
		}

		/** @var array<string, mixed> $context */
		$context = is_array($event->arguments(1)) ? $event->arguments(1) : [];
		$item = $context['item'] ?? null;
		if (!$item instanceof EntryItem || $item->isNull() || $item->id === '') {
			return;
		}

		$isBase = (bool) $item->getUnformatted('is_base');
		$canAdmin = !(bool) $this->wire()->config->demo && CurrencyAccess::canAdmin();
		if ($isBase || !$canAdmin) {
			return;
		}

		$code = strtoupper(trim((string) $item->getUnformatted('code')));
		if ($code === '') {
			return;
		}

		$extensions = is_array($event->return) ? $event->return : [];
		if (!isset($extensions['headerActions']) || !is_array($extensions['headerActions'])) {
			$extensions['headerActions'] = [];
		}

		$base = $this->adminUrl();
		$scriptAssets = $this->getModuleScriptAssets();
		$extensions['headerActions'][] = [
			'component' => 'Currency/CurrencyActionBar',
			'scriptAsset' => $scriptAssets[0] ?? '',
			'props' => [
				'itemId' => $item->id,
				'code' => $code,
				'setBaseUrl' => $base . 'set-base/',
				'returnUrl' => $base . 'edit/?id=' . rawurlencode($item->id),
			],
		];

		$event->return = $extensions;
	}

	public function hookAfterResolveReferenceEditUrl(HookEvent $event): void
	{
		$refEntry = $event->arguments(0);
		$refBp = $event->arguments(1);
		if (!$refEntry instanceof EntryItem || $refEntry->isNull() || !$refBp instanceof Blueprint) {
			return;
		}

		if ($refBp->name === CurrencyBlueprints::TYPE_CURRENCIES) {
			$event->return = ($refEntry->id !== '' && !$refEntry->isTrash() && CurrencyAccess::canView($this->wire()->user))
				? $this->adminUrl('edit/?id=' . rawurlencode($refEntry->id))
				: '';

			return;
		}
		if ($refBp->name === CurrencyBlueprints::TYPE_SETTINGS) {
			$event->return = CurrencyAccess::canAdmin($this->wire()->user)
				? $this->adminUrl('settings/')
				: '';

			return;
		}
		if ($refBp->name === CurrencyBlueprints::TYPE_RATE_HISTORY) {
			$event->return = '';
		}
	}

	public function hookAfterEntriesMutation(HookEvent $event): void
	{
		if ($this->converter === null) {
			return;
		}

		if ($event->method === 'emptyTrash') {
			$arg = $event->arguments(0);
			if ($arg === null || (is_string($arg) && ($arg === '' || $this->isCacheRelevantType($arg)))) {
				$this->converter->resetCache();
			}

			return;
		}

		$item = $event->arguments(0);
		if ($item instanceof EntryItem) {
			if ($this->isCacheRelevantType($item->type)) {
				$this->converter->resetCache();
			}

			return;
		}

		if (is_string($item) && $item !== '') {
			$returned = $event->return;
			if ($returned instanceof EntryItem && !$this->isCacheRelevantType($returned->type)) {
				return;
			}
			$this->converter->resetCache();

			return;
		}

		if ($item instanceof \Generator) {
			$this->converter->resetCache();

			return;
		}

		if (is_iterable($item)) {
			foreach ($item as $entry) {
				if ($entry instanceof EntryItem) {
					if ($this->isCacheRelevantType($entry->type)) {
						$this->converter->resetCache();

						return;
					}
					continue;
				}
				if (is_string($entry) && $entry !== '') {
					$this->converter->resetCache();

					return;
				}
			}
		}
	}

	private function isCacheRelevantType(string $type): bool
	{
		return $type === CurrencyBlueprints::TYPE_CURRENCIES || $type === CurrencyBlueprints::TYPE_SETTINGS;
	}

	private function registerWorkspace(): void
	{
		React::deferModuleRegistration(
			$this,
			function (React $react): void {
				$scripts = $this->getModuleScriptAssets();
				$styles = $this->getModuleStyleAssets();
				$entries = Entries::instance($this);
				if ($entries instanceof Entries) {
					$scripts = array_values(array_unique(array_merge($scripts, $entries->getEditorScriptAssets())));
					$styles = array_values(array_unique(array_merge($styles, $entries->getEditorStyleAssets())));
				}

				$react->workspaces()->register([
					'id' => 'currency',
					'title' => $this->_('Currencies'),
					'description' => $this->_('Configure base currency, exchange rates, spreads, ECB/TCMB synchronization, and rate history.'),
					'icon' => 'coins',
					'category' => $this->_('Commerce & Finance'),
					'process' => 'ProcessCurrency',
					'component' => 'Currency/Workspace',
					'scripts' => $scripts,
					'styles' => $styles,
					'order' => 44,
					'permission' => self::PERMISSION_VIEW,
					'accessCallback' => static fn(User $user): bool => CurrencyAccess::canView($user),
					'statsCallback' => function (): array {
						$entries = Entries::instance($this);
						if (!$entries instanceof Entries) {
							return [];
						}
						$counts = $this->workspaceManager($entries)->navCounts();
						$baseCode = $counts['baseCode'];

						return [
							[
								'label' => $this->_('Base'),
								'value' => $baseCode !== '' ? $baseCode : '—',
								'tone' => 'primary',
							],
							[
								'label' => $this->_('Active'),
								'value' => (string) $counts['activeCount'],
								'tone' => 'success',
							],
						];
					},
				]);
			},
			function (React $react): void {
				$react->registerWidget([
					'id' => 'currency-overview',
					'workspaceId' => 'currency',
					'title' => $this->_('Currencies & Exchange Rates'),
					'subtitle' => $this->_('Active base currency, live FX feeds, and snapshot count'),
					'icon' => 'coins',
					'size' => 'md',
					'order' => 44,
					'permission' => self::PERMISSION_VIEW,
					'accessCallback' => static fn(User $user): bool => CurrencyAccess::canView($user),
					'dataCallback' => function () use ($react): array {
						$entries = Entries::instance($this);
						if (!$entries instanceof Entries) {
							return ['items' => []];
						}
						$counts = $this->workspaceManager($entries)->navCounts();
						$baseCode = $counts['baseCode'];
						$baseUrl = rtrim($react->workspaces()->resolveUrl('currency'), '/') . '/';

						return [
							'metrics' => [
								[
									'label' => $this->_('Base Currency'),
									'value' => $baseCode !== '' ? $baseCode : '—',
									'tone' => 'primary',
									'href' => $baseUrl,
								],
								[
									'label' => $this->_('Active Currencies'),
									'value' => (string) $counts['activeCount'],
									'tone' => 'success',
									'href' => $baseUrl . 'currencies/',
								],
								[
									'label' => $this->_('History Rows'),
									'value' => (string) $counts['historyCount'],
									'tone' => 'muted',
									'href' => $baseUrl . 'history/',
								],
							],
							'actions' => [
								['label' => $this->_('Open Currencies'), 'href' => $baseUrl, 'icon' => 'coins', 'variant' => 'primary'],
								['label' => $this->_('Rate History'), 'href' => $baseUrl . 'history/', 'icon' => 'history', 'variant' => 'outline'],
							],
						];
					},
				]);
			}
		);
	}

	/**
	 * Defer `Currency` custom React `DataViewport` provider registration until `React::registerProviders()` runs.
	 */
	private function registerProviders(): void
	{
		React::deferProviderRegistration($this, function (ProviderRegistry $registry): void {
			$entries = Entries::instance($this);
			if ($entries instanceof Entries) {
				CurrencyBlueprints::register($entries);
			}
			$registry->registerFactory('currency', static function (string $target, array $options): ReactDataProviderInterface {
				return match ($target) {
					'currencies' => new CurrenciesDataProvider($options),
					'history' => new RateHistoryDataProvider($options),
					default => throw new WireException(sprintf("Unknown Currency provider target '%s'.", $target)),
				};
			});
		});
	}

	/**
	 * Defer `Currency` command palette record search registration until `React::commandSearch()` runs.
	 */
	private function registerCommandSearch(): void
	{
		React::deferCommandSearchRegistration(
			$this,
			function (CommandSearchRegistry $registry): void {
				$registry->register(
					'currency',
					fn(string $query, User $user, int $limit): array => $this->searchCommandPaletteRecords($query, $user, $limit),
					[
						'label' => $this->_('Currencies'),
						'permission' => '',
						'order' => 44,
					]
				);
			}
		);
	}

	/**
	 * Search configured Currencies for Command Palette 2.0.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function searchCommandPaletteRecords(string $query, User $user, int $limit): array
	{
		if (!CurrencyAccess::canView($user)) {
			return [];
		}

		$entries = Entries::instance($this);
		if (!$entries instanceof Entries) {
			return [];
		}

		$safeQuery = $this->wire()->sanitizer->selectorValue(trim($query));
		if ($safeQuery === '') {
			return [];
		}

		$cap = min(5, max(1, $limit));
		CurrencyBlueprints::register($entries);
		$baseUrl = rtrim($this->adminUrl(), '/') . '/';
		$groupLabel = $this->_('Currencies');
		$baseBadge = $this->_('Base Currency');
		$currencyBadge = $this->_('Currency');
		$items = [];

		foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ", code|title|name%={$safeQuery}, include=unpublished, sort=sort_order, limit={$cap}") as $item) {
			if ($item->isNull() || $item->isTrash()) {
				continue;
			}
			$code = strtoupper(trim((string) $item->getUnformatted('code')));
			$title = trim(html_entity_decode($item->formatLabel('title'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$symbol = trim((string) $item->getUnformatted('symbol'));
			$rate = trim((string) $item->getUnformatted('exchange_rate'));
			$label = $code !== '' && $title !== ''
				? "{$code} — {$title}"
				: ($code !== '' ? $code : ($title !== '' ? $title : $item->name));
			$subParts = array_values(array_filter([$symbol, $rate], static fn(string $p): bool => $p !== ''));

			$items[] = [
				'id' => 'currency-item-' . $item->id,
				'label' => $label,
				'subtitle' => implode(' · ', $subParts),
				'badge' => (bool) $item->getUnformatted('is_base') ? $baseBadge : $currencyBadge,
				'group' => $groupLabel,
				'icon' => 'coins',
				'href' => $baseUrl . 'edit/?id=' . rawurlencode($item->id),
				'isInertia' => true,
			];
			if (count($items) >= $cap) {
				break;
			}
		}

		return $items;
	}

	private function registerLifecycleHooks(): void
	{
		if ($this->hooksRegistered) {
			return;
		}
		$this->hooksRegistered = true;

		foreach ([
			'Entries::saveReady' => 'hookBeforeEntriesSaveReady',
			'Entries::cloneItem' => 'hookBeforeEntriesCloneItem',
			'Entries::delete' => 'hookBeforeEntriesRemove',
			'Entries::deleteMany' => 'hookBeforeEntriesRemoveMany',
			'Entries::trash' => 'hookBeforeEntriesRemove',
			'Entries::restoreRevision' => 'hookBeforeEntriesRestoreRevision',
			'Entries::restoreRevisionFields' => 'hookBeforeEntriesRestoreRevision',
		] as $beforeTarget => $handler) {
			$hookId = $this->addHookBefore($beforeTarget, $this, $handler);
			if ($hookId !== '') {
				$this->hookIds[] = $hookId;
			}
		}

		foreach ([
			'Entries::saved' => 'hookAfterEntriesMutation',
			'Entries::delete' => 'hookAfterEntriesMutation',
			'Entries::deleteMany' => 'hookAfterEntriesMutation',
			'Entries::trash' => 'hookAfterEntriesMutation',
			'Entries::restore' => 'hookAfterEntriesMutation',
			'Entries::emptyTrash' => 'hookAfterEntriesMutation',
			'Entries::restoreRevision' => 'hookAfterEntriesRestoreRevision',
			'Entries::restoreRevisionFields' => 'hookAfterEntriesRestoreRevision',
			'Entries::collectEditorExtensions' => 'hookCollectEditorExtensions',
			'Entries::resolveReferenceEditUrl' => 'hookAfterResolveReferenceEditUrl',
		] as $afterTarget => $handler) {
			$hookId = $this->addHookAfter($afterTarget, $this, $handler);
			if ($hookId !== '') {
				$this->hookIds[] = $hookId;
			}
		}
	}

	private function normalizeEntryForSave(EntryItem $item): void
	{
		$itemKey = strtolower($item->id);
		$hasPendingRestore = $this->pendingRestoreBaseIds !== [] || $this->pendingRestoreSettingsIds !== [];
		$inRestoreCall = $hasPendingRestore && $this->isInsideRevisionRestoreCall();
		if ($hasPendingRestore && !$inRestoreCall) {
			$this->pendingRestoreBaseIds = [];
			$this->pendingRestoreSettingsIds = [];
		}

		if ($item->type === CurrencyBlueprints::TYPE_CURRENCIES) {
			$isRestore = $inRestoreCall && $itemKey !== '' && array_key_exists($itemKey, $this->pendingRestoreBaseIds);
			$prevBaseId = $isRestore ? $this->pendingRestoreBaseIds[$itemKey] : null;
			if ($isRestore) {
				unset($this->pendingRestoreBaseIds[$itemKey]);
			}
			$this->converter()->normalizeCurrencyEntryForSave($item, $isRestore, $prevBaseId);
		} elseif ($item->type === CurrencyBlueprints::TYPE_SETTINGS) {
			$isRestore = $inRestoreCall && $itemKey !== '' && isset($this->pendingRestoreSettingsIds[$itemKey]);
			if ($isRestore) {
				unset($this->pendingRestoreSettingsIds[$itemKey]);
			}
			$this->converter()->normalizeSettingsEntryForSave($item, $isRestore);
		}
	}

	private function isInsideRevisionRestoreCall(): bool
	{
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25) as $frame) {
			$fn = $frame['function'];
			if ($fn !== 'restoreRevision' && $fn !== 'restoreRevisionFields') {
				continue;
			}
			$cls = $frame['class'] ?? '';
			if (
				$cls === EntryHistoryManager::class
				|| $cls === EntryRepository::class
				|| $cls === Entries::class
				|| $cls === EntryItem::class
				|| $cls === EntryCollection::class
			) {
				return true;
			}
		}

		return false;
	}

	private function assertRemovableEntryArg(mixed $arg): void
	{
		$item = $this->resolveEntryArg($arg);
		if ($item instanceof EntryItem && in_array($item->type, CurrencyBlueprints::allTypes(), true)) {
			$this->converter()->assertCanRemoveEntry($item);
		}
	}

	private function resolveEntryArg(mixed $arg): ?EntryItem
	{
		if ($arg instanceof EntryItem) {
			return $arg;
		}
		if (is_string($arg) && trim($arg) !== '') {
			$entries = Entries::instance($this);

			return $entries instanceof Entries ? $entries->get(trim($arg)) : null;
		}

		return null;
	}

	private function workspaceManager(Entries $entries): CurrencyWorkspaceManager
	{
		$mgr = new CurrencyWorkspaceManager($entries);
		$this->wire($mgr);

		return $mgr;
	}

	private function resolveModuleAssetUrl(string $relPath): string
	{
		$clean = ltrim(str_replace('\\', '/', $relPath), '/');
		$fullPath = __DIR__ . '/' . $clean;
		if (!is_file($fullPath)) {
			return '';
		}
		$base = rtrim((string) $this->wire()->config->urls->siteModules, '/') . '/Currency/';
		$mtime = filemtime($fullPath);

		return $base . $clean . ($mtime !== false ? '?v=' . $mtime : '');
	}
}
