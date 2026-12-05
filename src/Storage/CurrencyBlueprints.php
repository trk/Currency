<?php

declare(strict_types=1);

namespace Totoglu\Currency\Storage;

use ProcessWire\Currency;
use ProcessWire\Entries;
use Totoglu\React\Support\IntlCatalog;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Support\CurrencyAccess;
use function ProcessWire\__;

/**
 * Registers hidden `Entries` blueprints (`currency-settings`, `currency-currencies`,
 * and `currency-rate-history`) lazily with zero `EntryItem::SYSTEM_KEYS` collisions.
 */
final class CurrencyBlueprints
{
	public const string PREFIX = 'currency-';
	public const string TYPE_SETTINGS = 'currency-settings';
	public const string TYPE_CURRENCIES = 'currency-currencies';
	public const string TYPE_RATE_HISTORY = 'currency-rate-history';

	/**
	 * @var \WeakMap<Entries, bool>|null
	 */
	private static ?\WeakMap $registeredEntries = null;

	/**
	 * @return list<string>
	 */
	public static function allTypes(): array
	{
		return [
			self::TYPE_SETTINGS,
			self::TYPE_CURRENCIES,
			self::TYPE_RATE_HISTORY,
		];
	}

	public static function registerLazyResolvers(Entries $entries): void
	{
		$entries->registry()->registerLazyResolver(
			self::PREFIX,
			static function () use ($entries): void {
				self::register($entries);
			},
			'currency'
		);
	}

	public static function register(Entries $entries, bool $force = false): void
	{
		$prevEncode = __(true, 'entityEncode');
		__(true, 'entityEncode', false);

		try {
			$registry = $entries->registry();
			$currencyMod = Currency::instance($entries);

			foreach (self::definitions($currencyMod) as $type => $def) {
				if (!$force && $registry->has($type)) {
					continue;
				}
				$resolved = $currencyMod instanceof Currency ? $currencyMod->resolveBlueprint($type, $def) : $def;
				$kind = is_string($resolved['kind'] ?? null) ? $resolved['kind'] : 'collection';
				$registry->register($type, $resolved, $kind, true);
			}
			self::$registeredEntries ??= new \WeakMap();
			self::$registeredEntries[$entries] = true;
		} finally {
			__(true, 'entityEncode', is_bool($prevEncode) || is_int($prevEncode) ? $prevEncode : true);
		}
	}

	/**
	 * Return `true` only when `register()` has materialized blueprints on `$entries` (never triggering lazy resolvers).
	 */
	public static function isRegistered(Entries $entries): bool
	{
		return self::$registeredEntries !== null && isset(self::$registeredEntries[$entries]);
	}

	/**
	 * Clear materialization tracking for `$entries` on module uninstall or teardown.
	 */
	public static function forgetRegistered(Entries $entries): void
	{
		if (self::$registeredEntries !== null) {
			unset(self::$registeredEntries[$entries]);
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(?Currency $currencyMod = null): array
	{
		$viewPerms = CurrencyAccess::PERMISSION_ADMIN . '|' . CurrencyAccess::PERMISSION_MANAGE . '|' . CurrencyAccess::PERMISSION_VIEW;
		$managePerms = CurrencyAccess::PERMISSION_ADMIN . '|' . CurrencyAccess::PERMISSION_MANAGE;
		$adminPerms = CurrencyAccess::PERMISSION_ADMIN;
		$extraProviders = [];
		if ($currencyMod instanceof Currency) {
			foreach ($currencyMod->providerOptions() as $key => $label) {
				if (!in_array($key, ['ecb', 'tcmb', 'manual'], true)) {
					$extraProviders[$key] = $label;
				}
			}
		}

		$currencyPermissions = [
			'view' => $viewPerms,
			'create' => $managePerms,
			'edit' => $managePerms,
			'publish' => $managePerms,
			'export' => $managePerms,
			'delete' => $adminPerms,
			'import' => $adminPerms,
		];

		$historyPermissions = [
			'view' => $viewPerms,
			'export' => $viewPerms,
			'create' => $adminPerms,
			'edit' => $adminPerms,
			'publish' => $adminPerms,
			'delete' => $adminPerms,
			'import' => $adminPerms,
		];

		return [
			self::TYPE_SETTINGS => self::settingsSchema($adminPerms, $extraProviders),
			self::TYPE_CURRENCIES => self::currenciesSchema($viewPerms, $currencyPermissions, $extraProviders),
			self::TYPE_RATE_HISTORY => self::rateHistorySchema($viewPerms, $historyPermissions, $extraProviders),
		];
	}

	/**
	 * @param array<string, string> $extraProviders
	 * @return array<string, mixed>
	 */
	private static function settingsSchema(string $adminPerms, array $extraProviders = []): array
	{
		return [
			'title' => __('Currency Settings', __FILE__),
			'kind' => 'single',
			'hidden' => true,
			'permission' => $adminPerms,
			'drafts' => false,
			'revisions' => 10,
			'icon' => 'adjustments-horizontal',
			'fields' => [
				'tab_providers' => [
					'type' => 'tab',
					'label' => __('Exchange Rate Provider', __FILE__),
					'icon' => 'arrows-exchange',
					'entityEncodeLabel' => 2,
				],
				'active_provider' => [
					'type' => 'segmented',
					'label' => __('Active Rate Provider', __FILE__),
					'description' => __('Select the default exchange rate feed used by currencies set to Auto.', __FILE__),
					'default' => 'ecb',
					'required' => true,
					'options' => [
						'ecb' => __('European Central Bank (ECB)', __FILE__),
						'tcmb' => __('Central Bank of Turkey (TCMB)', __FILE__),
						'manual' => __('Manual Rates Only', __FILE__),
					] + $extraProviders,
					'columnWidth' => 100,
				],
				'tcmb_rate_type' => [
					'type' => 'select',
					'label' => __('TCMB Rate Column', __FILE__),
					'description' => __('Choose which Central Bank of Turkey XML column is imported when TCMB is active.', __FILE__),
					'default' => 'forex_selling',
					'requiredIf' => 'active_provider=tcmb',
					'showIf' => 'active_provider=tcmb',
					'options' => [
						'forex_selling' => __('Forex Selling', __FILE__),
						'forex_buying' => __('Forex Buying', __FILE__),
						'banknote_selling' => __('Banknote Selling', __FILE__),
						'banknote_buying' => __('Banknote Buying', __FILE__),
					],
					'columnWidth' => 50,
				],
				'auto_sync_enabled' => [
					'type' => 'toggle',
					'label' => __('Enable Scheduled Rate Synchronization', __FILE__),
					'description' => __('Automatically refresh exchange rates in the background on the configured schedule.', __FILE__),
					'default' => 1,
					'columnWidth' => 50,
				],
				'sync_interval_hours' => [
					'type' => 'integer',
					'label' => __('Sync Interval (Hours)', __FILE__),
					'description' => __('Minimum number of hours between scheduled exchange rate synchronizations (1–168).', __FILE__),
					'default' => 24,
					'required' => true,
					'min' => 1,
					'max' => 168,
					'columnWidth' => 50,
				],
				'default_rounding_mode' => [
					'type' => 'select',
					'label' => __('Default Rounding Mode', __FILE__),
					'description' => __('Rounding rule applied when converting amounts between currencies.', __FILE__),
					'default' => RoundingMode::HalfUp->value,
					'required' => true,
					'options' => [
						RoundingMode::HalfUp->value => __('Half Up (Standard Commercial)', __FILE__),
						RoundingMode::HalfEven->value => __('Half Even (Bankers Rounding)', __FILE__),
						RoundingMode::HalfDown->value => __('Half Down', __FILE__),
						RoundingMode::Ceil->value => __('Ceiling (Toward +Infinity)', __FILE__),
						RoundingMode::Floor->value => __('Floor (Toward -Infinity)', __FILE__),
					],
					'columnWidth' => 50,
				],
				'tab_visitor' => [
					'type' => 'tab',
					'label' => __('Display & History', __FILE__),
					'icon' => 'globe',
					'entityEncodeLabel' => 2,
				],
				'allow_visitor_override' => [
					'type' => 'toggle',
					'label' => __('Allow Visitor Display Currency Selection', __FILE__),
					'description' => __('Let site visitors switch their display currency via cookie or session preference.', __FILE__),
					'default' => 1,
					'columnWidth' => 34,
				],
				'visitor_cookie_name' => [
					'type' => 'text',
					'label' => __('Visitor Currency Cookie Name', __FILE__),
					'description' => __('Cookie name used to remember a visitor\'s selected display currency.', __FILE__),
					'default' => 'pw_currency',
					'maxLength' => 64,
					'pattern' => '^[a-zA-Z0-9_-]{1,64}$',
					'messages' => [
						'pattern' => __('Only letters, numbers, underscores, and hyphens are allowed (max 64 chars).', __FILE__),
					],
					'columnWidth' => 33,
				],
				'visitor_cookie_days' => [
					'type' => 'integer',
					'label' => __('Cookie Lifetime (Days)', __FILE__),
					'description' => __('Number of days the visitor currency preference cookie remains valid (1–365).', __FILE__),
					'default' => 30,
					'required' => true,
					'min' => 1,
					'max' => 365,
					'columnWidth' => 33,
				],
				'history_retention_days' => [
					'type' => 'integer',
					'label' => __('Rate History Retention (Days, 0 = Unlimited)', __FILE__),
					'description' => __('How many days to keep daily rate snapshots before pruning (0 keeps history indefinitely).', __FILE__),
					'default' => 365,
					'required' => true,
					'min' => 0,
					'max' => 3650,
					'columnWidth' => 50,
				],
				'last_sync_at' => [
					'type' => 'datetime',
					'label' => __('Last Synchronization Timestamp', __FILE__),
					'dateOutputFormat' => 'Y-m-d H:i:s',
					'timeInputFormat' => 'H:i:s',
					'readOnly' => true,
					'columnWidth' => 50,
				],
				'last_sync_provider' => [
					'type' => 'text',
					'label' => __('Last Sync Provider', __FILE__),
					'readOnly' => true,
					'columnWidth' => 50,
				],
				'last_sync_status' => [
					'type' => 'text',
					'label' => __('Last Sync Status', __FILE__),
					'readOnly' => true,
					'columnWidth' => 50,
				],
			],
		];
	}

	/**
	 * @param array<string, string> $permissions
	 * @param array<string, string> $extraProviders
	 * @return array<string, mixed>
	 */
	private static function currenciesSchema(string $viewPerms, array $permissions, array $extraProviders = []): array
	{
		return [
			'title' => __('Currencies', __FILE__),
			'addLabel' => __('New Currency', __FILE__),
			'kind' => 'collection',
			'hidden' => true,
			'permission' => $viewPerms,
			'permissions' => $permissions,
			'drafts' => false,
			'sluggable' => false,
			'revisions' => 10,
			'icon' => 'coins',
			'labelField' => 'code',
			'subtitleField' => 'title',
			'sort' => 'sort_order',
			'layouts' => ['table'],
			'filters' => ['rate_source'],
			'unique' => ['code'],
			'columns' => [
				'code',
				'title',
				'symbol',
				'exchange_rate',
				'spread_percent',
				'rate_source',
			],
			'columnLabels' => [
				'code' => __('Code', __FILE__),
				'title' => __('Name', __FILE__),
				'symbol' => __('Symbol', __FILE__),
				'exchange_rate' => __('Exchange Rate', __FILE__),
				'spread_percent' => __('Spread (%)', __FILE__),
				'rate_source' => __('Source', __FILE__),
			],
			'fields' => [
				'code' => [
					'type' => 'combobox',
					'label' => __('ISO 4217 Code', __FILE__),
					'description' => __('Three-letter ISO 4217 currency code used for pricing, conversions, and rate feeds.', __FILE__),
					'required' => true,
					'unique' => true,
					'index' => true,
					'mono' => true,
					'options' => IntlCatalog::currencyOptions([], [], ['EUR', 'USD', 'GBP', 'TRY', 'CHF', 'JPY']),
					'clearable' => false,
					'columnWidth' => 50,
				],
				'title' => [
					'type' => 'text',
					'label' => __('Currency Name', __FILE__),
					'description' => __('Display name shown in admin lists and storefront currency selectors.', __FILE__),
					'required' => true,
					'maxLength' => 120,
					'index' => true,
					'columnWidth' => 50,
				],
				'symbol' => [
					'type' => 'text',
					'label' => __('Symbol', __FILE__),
					'description' => __('Currency symbol displayed next to formatted prices (e.g., €, $, £, ₺).', __FILE__),
					'required' => true,
					'maxLength' => 16,
					'columnWidth' => 34,
				],
				'minor_units' => [
					'type' => 'integer',
					'label' => __('Minor Units', __FILE__),
					'description' => __('Number of decimal places for this currency (e.g., 2 for EUR/USD, 0 for JPY).', __FILE__),
					'default' => 2,
					'required' => true,
					'min' => 0,
					'max' => 8,
					'columnWidth' => 33,
				],
				'sort_order' => [
					'type' => 'integer',
					'label' => __('Sort Order', __FILE__),
					'description' => __('Display order in currency lists and dropdowns (lower numbers appear first).', __FILE__),
					'default' => 100,
					'min' => -9999,
					'max' => 99999,
					'index' => true,
					'columnWidth' => 33,
				],
				'rate_source' => [
					'type' => 'select',
					'label' => __('Source', __FILE__),
					'description' => __('Choose Auto to follow the active provider in Settings, Manual for a fixed rate, or select a specific provider.', __FILE__),
					'default' => 'auto',
					'required' => true,
					'index' => true,
					'options' => [
						'auto' => __('Auto', __FILE__),
						'manual' => __('Manual', __FILE__),
						'ecb' => __('ECB', __FILE__),
						'tcmb' => __('TCMB', __FILE__),
					] + $extraProviders,
					'columnWidth' => 34,
				],
				'exchange_rate' => [
					'type' => 'text',
					'label' => __('Exchange Rate (8dp vs Base)', __FILE__),
					'description' => __('Value of 1 Base Currency unit in this currency (e.g., 1.08540000).', __FILE__),
					'required' => true,
					'default' => '1.00000000',
					'mono' => true,
					'align' => 'right',
					'pattern' => '^\d+(?:\.\d{1,12})?$',
					'messages' => [
						'pattern' => __('Enter a positive decimal rate (e.g., 1.08540000).', __FILE__),
					],
					'columnWidth' => 33,
				],
				'spread_percent' => [
					'type' => 'text',
					'label' => __('Conversion Spread (%)', __FILE__),
					'description' => __('Optional percentage markup applied when converting into this currency.', __FILE__),
					'default' => '0.00',
					'mono' => true,
					'align' => 'right',
					'pattern' => '^\d{1,4}(?:\.\d{1,4})?$',
					'messages' => [
						'pattern' => __('Enter a non-negative spread percentage up to 1000.00.', __FILE__),
					],
					'columnWidth' => 33,
				],
				'rounding_increment' => [
					'type' => 'integer',
					'label' => __('Rounding Increment (Minor Units)', __FILE__),
					'description' => __('Cash rounding step in minor units (e.g., 1 for 0.01, 5 for 0.05 CHF).', __FILE__),
					'default' => 1,
					'required' => true,
					'min' => 1,
					'max' => 10000,
					'columnWidth' => 50,
				],
				'is_base' => [
					'type' => 'toggle',
					'label' => __('Base Currency', __FILE__),
					'description' => __('Indicates the active base currency; promote another currency via the header action to change it.', __FILE__),
					'default' => 0,
					'exclusive' => true,
					'readOnly' => true,
					'collapsed' => 4,
					'index' => true,
					'columnWidth' => 50,
				],
			],
		];
	}

	/**
	 * @param array<string, string> $permissions
	 * @param array<string, string> $extraProviders
	 * @return array<string, mixed>
	 */
	private static function rateHistorySchema(string $viewPerms, array $permissions, array $extraProviders = []): array
	{
		return [
			'title' => __('Rate History', __FILE__),
			'kind' => 'collection',
			'hidden' => true,
			'locked' => true,
			'permission' => $viewPerms,
			'permissions' => $permissions,
			'drafts' => false,
			'sluggable' => false,
			'revisions' => 0,
			'icon' => 'history',
			'labelField' => 'pair',
			'subtitleField' => 'effective_date',
			'sort' => '-effective_date',
			'layouts' => ['table'],
			'filters' => ['provider'],
			'columns' => [
				'effective_date',
				'pair',
				'rate_decimal',
				'provider',
				'fetched_at',
			],
			'columnLabels' => [
				'effective_date' => __('Effective Date', __FILE__),
				'pair' => __('Pair', __FILE__),
				'rate_decimal' => __('Exchange Rate', __FILE__),
				'provider' => __('Provider', __FILE__),
				'fetched_at' => __('Fetched At', __FILE__),
			],
			'fields' => [
				'pair' => [
					'type' => 'text',
					'label' => __('Pair', __FILE__),
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'mono' => true,
					'columnWidth' => 25,
				],
				'base_currency' => [
					'type' => 'text',
					'label' => __('Base Currency', __FILE__),
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'mono' => true,
					'columnWidth' => 25,
				],
				'quote_currency' => [
					'type' => 'text',
					'label' => __('Quote Currency', __FILE__),
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'mono' => true,
					'columnWidth' => 25,
				],
				'rate_decimal' => [
					'type' => 'text',
					'label' => __('Exchange Rate', __FILE__),
					'required' => true,
					'readOnly' => true,
					'index' => false,
					'mono' => true,
					'align' => 'right',
					'columnWidth' => 25,
				],
				'provider' => [
					'type' => 'select',
					'label' => __('Provider', __FILE__),
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'options' => [
						'ecb' => __('ECB', __FILE__),
						'tcmb' => __('TCMB', __FILE__),
						'manual' => __('Manual', __FILE__),
					] + $extraProviders,
					'columnWidth' => 34,
				],
				'effective_date' => [
					'type' => 'date',
					'label' => __('Effective Date', __FILE__),
					'dateOutputFormat' => 'Y-m-d',
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'mono' => true,
					'columnWidth' => 33,
				],
				'fetched_at' => [
					'type' => 'datetime',
					'label' => __('Fetched At', __FILE__),
					'dateOutputFormat' => 'Y-m-d H:i:s',
					'timeInputFormat' => 'H:i:s',
					'required' => true,
					'readOnly' => true,
					'index' => true,
					'mono' => true,
					'columnWidth' => 33,
				],
			],
		];
	}
}
