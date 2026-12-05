<?php

declare(strict_types=1);

namespace Totoglu\Currency\Service;

use ProcessWire\Entries;
use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\CurrencyDefinition;
use Totoglu\Currency\Value\Money;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\React\Support\IntlCatalog;

/**
 * Canonical field normalizers, Entry save/remove/restore guards, and hydration helpers for `Currency` blueprints.
 */
final class CurrencyEntryGuard extends Wire
{
	/**
	 * @var array<int, true>
	 */
	private static array $activeBaseTransitions = [];

	/**
	 * @var array<int, string>
	 */
	private static array $knownBaseIds = [];

	/**
	 * @param \Closure(): list<string> $validProvidersResolver
	 */
	public function __construct(
		private readonly Entries $entries,
		private readonly \Closure $validProvidersResolver,
	) {
		parent::__construct();
	}

	/**
	 * Return `true` while `setBaseCurrency()` or base revision repair owns an exclusive `is_base` transition.
	 */
	public function isInBaseTransition(): bool
	{
		return isset(self::$activeBaseTransitions[spl_object_id($this->entries)]);
	}

	/**
	 * Execute `$callback` with the base-currency transition guard enabled for this `Entries` instance.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function runWithBaseTransition(callable $callback): mixed
	{
		$entriesId = spl_object_id($this->entries);
		$alreadyActive = isset(self::$activeBaseTransitions[$entriesId]);
		if (!$alreadyActive) {
			self::$activeBaseTransitions[$entriesId] = true;
		}

		try {
			return $callback();
		} finally {
			if (!$alreadyActive) {
				unset(self::$activeBaseTransitions[$entriesId]);
			}
		}
	}

	/**
	 * Execute `$callback` with a pre-resolved active base currency UUID cached for this `Entries` instance.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function runWithKnownBaseId(string $baseId, callable $callback): mixed
	{
		$entriesId = spl_object_id($this->entries);
		$previous = self::$knownBaseIds[$entriesId] ?? null;
		self::$knownBaseIds[$entriesId] = $baseId;

		try {
			return $callback();
		} finally {
			if ($previous === null) {
				unset(self::$knownBaseIds[$entriesId]);
			} else {
				self::$knownBaseIds[$entriesId] = $previous;
			}
		}
	}

	/**
	 * Enforce published status, base flag, and exact `1.00000000` rate on an active base currency entry.
	 *
	 * @return bool `true` if any field or status was repaired on `$baseItem`.
	 */
	public function ensureActiveBaseFields(EntryItem $baseItem): bool
	{
		$needsBaseRepair = !(bool) $baseItem->getUnformatted('is_base')
			|| (string) $baseItem->getUnformatted('exchange_rate') !== '1.00000000'
			|| !$baseItem->hasStatus(EntryItem::STATUS_PUBLISHED)
			|| $baseItem->hasStatus(EntryItem::STATUS_UNPUBLISHED)
			|| $baseItem->hasStatus(EntryItem::STATUS_TRASH);

		if ($needsBaseRepair) {
			$baseItem->of(false);
			$baseItem->removeStatus(EntryItem::STATUS_UNPUBLISHED | EntryItem::STATUS_TRASH);
			$baseItem->addStatus(EntryItem::STATUS_PUBLISHED);
			$baseItem->set('is_base', 1);
			$baseItem->set('exchange_rate', '1.00000000');
		}

		return $needsBaseRepair;
	}

	/**
	 * Normalize and validate a `currency-currencies` `EntryItem` before saving.
	 *
	 * @param bool $isRevisionRestore When `true`, reconciles historical `is_base`, status, and rate
	 *                                invariants against `$restorePreviousBaseId` so single-pass restores commit atomically.
	 * @param string|null $restorePreviousBaseId Active base currency UUID captured before revision restore, if any.
	 * @return bool `true` if any field or status was mutated on `$item`.
	 */
	public function normalizeCurrencyEntryForSave(
		EntryItem $item,
		bool $isRevisionRestore = false,
		?string $restorePreviousBaseId = null,
	): bool {
		if ($item->type !== CurrencyBlueprints::TYPE_CURRENCIES) {
			return false;
		}

		$changed = false;

		$rawCodeVal = $item->getUnformatted('code');
		$rawCode = strtoupper(self::scalarString($rawCodeVal, true, 'code'));
		$code = Money::normalizeCurrencyCode($rawCode);
		if ($rawCodeVal !== $code) {
			$item->set('code', $code);
			$changed = true;
		}
		if (trim($item->name) === '') {
			$item->name = strtolower($code);
			$changed = true;
		}

		if (self::scalarString($item->getUnformatted('title')) === '') {
			$item->set('title', self::resolveTitle('', $code));
			$changed = true;
		}

		if (self::scalarString($item->getUnformatted('symbol')) === '') {
			$item->set('symbol', self::resolveSymbol('', $code));
			$changed = true;
		}

		$rawMinor = $item->getUnformatted('minor_units');
		$minorUnits = self::normalizeMinorUnits($rawMinor, $code);
		if (!is_scalar($rawMinor) || $rawMinor === '' || (string) $rawMinor !== (string) $minorUnits) {
			$item->set('minor_units', $minorUnits);
			$changed = true;
		}

		if ($isRevisionRestore && $restorePreviousBaseId !== null && $restorePreviousBaseId !== '') {
			if (strtolower($restorePreviousBaseId) === strtolower($item->id)) {
				if ($this->ensureActiveBaseFields($item)) {
					$changed = true;
				}
			} elseif ((bool) $item->getUnformatted('is_base')) {
				$item->set('is_base', 0);
				$changed = true;
			}
		}

		$isBase = (bool) $item->getUnformatted('is_base');
		$inBaseTransition = $this->isInBaseTransition();
		if (!$inBaseTransition && !(!$isBase && $item->isNew())) {
			$knownBaseId = self::$knownBaseIds[spl_object_id($this->entries)] ?? null;
			if ($knownBaseId !== null && $knownBaseId !== '') {
				$sameAsExistingBase = strtolower($knownBaseId) === strtolower($item->id);
				if ($isBase && ($item->isNew() || !$sameAsExistingBase)) {
					throw new WireException('Base currency status can only be changed via CurrencyConverter::setBaseCurrency().');
				}
				if (!$isBase && !$item->isNew() && $sameAsExistingBase) {
					throw new WireException('Cannot unset is_base directly on the active base currency; promote another currency via CurrencyConverter::setBaseCurrency().');
				}
			} else {
				$existingBase = $this->entries->findOne(
					'type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=1'
				);
				$hasPersistedBase = $existingBase instanceof EntryItem && !$existingBase->isNull() && !$existingBase->isTrash();
				if ($hasPersistedBase) {
					$sameAsExistingBase = strtolower($existingBase->id) === strtolower($item->id);
					if ($isBase && ($item->isNew() || !$sameAsExistingBase)) {
						throw new WireException('Base currency status can only be changed via CurrencyConverter::setBaseCurrency().');
					}
					if (!$isBase && !$item->isNew() && $sameAsExistingBase) {
						throw new WireException('Cannot unset is_base directly on the active base currency; promote another currency via CurrencyConverter::setBaseCurrency().');
					}
				}
			}
		}

		$rawRateVal = $item->getUnformatted('exchange_rate');
		if ($isBase) {
			if ($item->isTrash()) {
				throw new WireException('Cannot trash the active base currency.');
			}
			if ($item->hasStatus(EntryItem::STATUS_UNPUBLISHED)) {
				throw new WireException('Cannot unpublish the active base currency.');
			}
			if (!$item->hasStatus(EntryItem::STATUS_PUBLISHED)) {
				$item->addStatus(EntryItem::STATUS_PUBLISHED);
				$changed = true;
			}
			if ($rawRateVal !== '1.00000000') {
				$item->set('exchange_rate', '1.00000000');
				$changed = true;
			}
		} else {
			$fixedRate = self::normalizeExchangeRate($rawRateVal, $code, false, true);
			if ($rawRateVal !== $fixedRate) {
				$item->set('exchange_rate', $fixedRate);
				$changed = true;
			}
		}

		$rawSpreadVal = $item->getUnformatted('spread_percent');
		$fixedSpread = self::normalizeSpreadPercent($rawSpreadVal, $code, true);
		if ($rawSpreadVal !== $fixedSpread) {
			$item->set('spread_percent', $fixedSpread);
			$changed = true;
		}

		$rawIncrement = $item->getUnformatted('rounding_increment');
		$increment = self::normalizeRoundingIncrement($rawIncrement);
		if (!is_scalar($rawIncrement) || $rawIncrement === '' || (string) $rawIncrement !== (string) $increment) {
			$item->set('rounding_increment', $increment);
			$changed = true;
		}

		$rawSourceVal = $item->getUnformatted('rate_source');
		$source = self::normalizeRateSource($rawSourceVal, 'auto');
		if ($rawSourceVal !== $source) {
			$item->set('rate_source', $source);
			$changed = true;
		}

		$rawSort = $item->getUnformatted('sort_order');
		$sortOrder = self::normalizeSortOrder($rawSort);
		if (!is_scalar($rawSort) || $rawSort === '' || (string) $rawSort !== (string) $sortOrder) {
			$item->set('sort_order', $sortOrder);
			$changed = true;
		}

		return $changed;
	}

	/**
	 * Normalize and validate a `currency-settings` `EntryItem` before saving.
	 *
	 * @return bool `true` if any setting value was mutated on `$item`.
	 */
	public function normalizeSettingsEntryForSave(EntryItem $item, bool $sanitizeInvalidCookie = false): bool
	{
		if ($item->type !== CurrencyBlueprints::TYPE_SETTINGS) {
			return false;
		}

		$changed = false;

		$validProviders = ($this->validProvidersResolver)();
		$rawProvider = $item->getUnformatted('active_provider');
		$provider = self::normalizeActiveProvider($rawProvider, $validProviders);
		if ($provider !== $rawProvider) {
			$item->set('active_provider', $provider);
			$changed = true;
		}

		$rawRateType = $item->getUnformatted('tcmb_rate_type');
		$rateType = self::normalizeTcmbRateType($rawRateType);
		if ($rateType !== $rawRateType) {
			$item->set('tcmb_rate_type', $rateType);
			$changed = true;
		}

		$rawRounding = $item->getUnformatted('default_rounding_mode');
		$rounding = RoundingMode::fromString(self::scalarString($rawRounding))->value;
		if ($rounding !== $rawRounding) {
			$item->set('default_rounding_mode', $rounding);
			$changed = true;
		}

		$forbiddenCookieNames = self::reservedCookieNames($this->wire());
		$rawCookieVal = $item->getUnformatted('visitor_cookie_name');
		$rawCookie = self::normalizeVisitorCookieName(
			$rawCookieVal,
			(bool) $item->getUnformatted('allow_visitor_override'),
			$sanitizeInvalidCookie,
			$forbiddenCookieNames
		);
		if ($rawCookie !== $rawCookieVal) {
			$item->set('visitor_cookie_name', $rawCookie);
			$changed = true;
		}

		$rawSyncHours = $item->getUnformatted('sync_interval_hours');
		$syncHours = self::normalizeSyncIntervalHours($rawSyncHours);
		if ($syncHours !== $rawSyncHours) {
			$item->set('sync_interval_hours', $syncHours);
			$changed = true;
		}

		$rawCookieDays = $item->getUnformatted('visitor_cookie_days');
		$cookieDays = self::normalizeVisitorCookieDays($rawCookieDays);
		if ($cookieDays !== $rawCookieDays) {
			$item->set('visitor_cookie_days', $cookieDays);
			$changed = true;
		}

		$rawRetention = $item->getUnformatted('history_retention_days');
		$retention = self::normalizeHistoryRetentionDays($rawRetention);
		if ($retention !== $rawRetention) {
			$item->set('history_retention_days', $retention);
			$changed = true;
		}

		return $changed;
	}

	/**
	 * Prevent trashing or deleting protected Currency entries (`is_base` currency or `currency-settings` singleton).
	 */
	public function assertCanRemoveEntry(EntryItem $item): void
	{
		if ($item->type === CurrencyBlueprints::TYPE_CURRENCIES && (bool) $item->getUnformatted('is_base')) {
			throw new WireException('Cannot delete or trash the active base currency.');
		}
		if ($item->type === CurrencyBlueprints::TYPE_SETTINGS) {
			throw new WireException('Cannot delete or trash Currency settings.');
		}
	}

	/**
	 * Hydrate a `currency-currencies` `EntryItem` into an immutable `CurrencyDefinition` snapshot.
	 */
	public function hydrateCurrencyDefinition(EntryItem $item): ?CurrencyDefinition
	{
		$rawCode = strtoupper(self::scalarString($item->getUnformatted('code')));
		if (preg_match('/^[A-Z]{3}$/', $rawCode) !== 1) {
			return null;
		}

		$isBase = (bool) $item->getUnformatted('is_base');
		$isActive = $item->isPublished();

		return new CurrencyDefinition(
			id: $item->id,
			code: $rawCode,
			title: self::resolveTitle($item->getUnformatted('title'), $rawCode),
			symbol: self::resolveSymbol($item->getUnformatted('symbol'), $rawCode),
			minorUnits: self::normalizeMinorUnits($item->getUnformatted('minor_units'), $rawCode),
			exchangeRate: self::normalizeExchangeRate($item->getUnformatted('exchange_rate'), $rawCode, $isBase, false),
			spreadPercent: self::normalizeSpreadPercent($item->getUnformatted('spread_percent'), $rawCode, false),
			roundingIncrement: self::normalizeRoundingIncrement($item->getUnformatted('rounding_increment')),
			rateSource: self::normalizeRateSource($item->getUnformatted('rate_source'), 'auto'),
			isBase: $isBase,
			isActive: $isActive,
			sortOrder: self::normalizeSortOrder($item->getUnformatted('sort_order')),
		);
	}

	/**
	 * Normalize and validate an exchange rate provider key against `/^[a-z0-9_-]{1,32}$/`.
	 */
	public static function normalizeProviderKey(string $providerKey): string
	{
		$key = strtolower(trim($providerKey));
		if (preg_match('/^[a-z0-9_-]{1,32}$/', $key) !== 1) {
			throw new \InvalidArgumentException("Invalid exchange rate provider key '{$providerKey}'; expected 1-32 [a-z0-9_-] characters.");
		}

		return $key;
	}

	/**
	 * Normalize `active_provider`, optionally validating against an allow-list of registered provider keys.
	 *
	 * @param list<string>|null $validProviders
	 */
	public static function normalizeActiveProvider(mixed $raw, ?array $validProviders = null): string
	{
		$provider = strtolower(self::scalarString($raw));
		if ($provider === '') {
			return 'ecb';
		}
		if ($validProviders !== null) {
			return in_array($provider, $validProviders, true) ? $provider : 'ecb';
		}

		try {
			return self::normalizeProviderKey($provider);
		} catch (\InvalidArgumentException) {
			return 'ecb';
		}
	}

	/**
	 * Normalize `tcmb_rate_type` to one of the supported TCMB XML columns.
	 */
	public static function normalizeTcmbRateType(mixed $raw): string
	{
		$rateType = strtolower(self::scalarString($raw));

		return in_array($rateType, ['forex_selling', 'forex_buying', 'banknote_selling', 'banknote_buying'], true)
			? $rateType
			: 'forex_selling';
	}

	/**
	 * Resolve ProcessWire session, CSRF binding, and framework cookie names that `visitor_cookie_name` must never collide with.
	 *
	 * @return list<string>
	 */
	public static function reservedCookieNames(ProcessWire $wire): array
	{
		$baseNames = [];
		foreach ($wire->session->getCookieNames() as $sessionCookie) {
			if (is_string($sessionCookie) && trim($sessionCookie) !== '') {
				$baseNames[] = trim($sessionCookie);
			}
		}
		$cfgSessionName = is_string($wire->config->sessionName) ? trim($wire->config->sessionName) : '';
		$cfgSessionNameSecure = is_string($wire->config->sessionNameSecure) ? trim($wire->config->sessionNameSecure) : '';
		if ($cfgSessionName !== '') {
			$baseNames[] = $cfgSessionName;
			if ($cfgSessionNameSecure === '') {
				$baseNames[] = $cfgSessionName . 's';
			}
		}
		if ($cfgSessionNameSecure !== '') {
			$baseNames[] = $cfgSessionNameSecure;
		}

		$reserved = [
			'XSRF-TOKEN',
			'PHPSESSID',
		];
		foreach (array_values(array_unique($baseNames)) as $name) {
			$reserved[] = $name;
			$reserved[] = $name . '_csrf';
			$reserved[] = '__Host-' . $name . '_csrf';
		}

		return array_values(array_unique($reserved));
	}

	/**
	 * Determine whether a cookie name collides with reserved session/CSRF/framework cookies or restricted browser cookie prefixes.
	 *
	 * @param list<string> $reservedNames
	 */
	public static function isReservedCookieName(string $cookieName, array $reservedNames): bool
	{
		$clean = trim($cookieName);
		if ($clean === '') {
			return false;
		}

		$lower = strtolower($clean);
		if (str_starts_with($lower, '__host-') || str_starts_with($lower, '__secure-')) {
			return true;
		}

		foreach ($reservedNames as $reserved) {
			if ($reserved !== '' && strtolower($reserved) === $lower) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate or sanitize `visitor_cookie_name` against `/^[a-zA-Z0-9_-]{1,64}$/` and reserved session/CSRF cookie names.
	 *
	 * @param list<string>|null $forbiddenNames
	 */
	public static function normalizeVisitorCookieName(
		mixed $raw,
		bool $defaultWhenBlank = false,
		bool $sanitizeInvalid = false,
		?array $forbiddenNames = null,
	): string {
		$cookie = self::scalarString($raw, !$sanitizeInvalid, 'visitor_cookie_name');
		$isInvalidFormat = $cookie !== '' && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $cookie) !== 1;
		$isForbidden = $cookie !== '' && self::isReservedCookieName($cookie, $forbiddenNames ?? []);
		if ($isInvalidFormat || $isForbidden) {
			if (!$sanitizeInvalid) {
				throw new WireException(
					$isForbidden
						? "Visitor cookie name '{$cookie}' collides with a reserved session, CSRF, or browser-prefixed cookie."
						: 'Visitor cookie name may only contain up to 64 letters, numbers, underscores, and hyphens.'
				);
			}
			$cookie = 'pw_currency';
		}

		if ($cookie === '' && $defaultWhenBlank) {
			return 'pw_currency';
		}

		return $cookie;
	}

	/**
	 * Clamp `sync_interval_hours` into `1..168`, defaulting null/blank to `24`.
	 */
	public static function normalizeSyncIntervalHours(mixed $raw): int
	{
		return max(1, min(168, self::scalarInt($raw, 24)));
	}

	/**
	 * Clamp `visitor_cookie_days` into `1..365`, defaulting null/blank to `30`.
	 */
	public static function normalizeVisitorCookieDays(mixed $raw): int
	{
		return max(1, min(365, self::scalarInt($raw, 30)));
	}

	/**
	 * Clamp `history_retention_days` into `0..3650`, defaulting null/blank to `365`.
	 */
	public static function normalizeHistoryRetentionDays(mixed $raw): int
	{
		return max(0, min(3650, self::scalarInt($raw, 365)));
	}

	public static function resolveTitle(mixed $raw, string $code): string
	{
		$title = self::scalarString($raw);
		if ($title !== '') {
			return $title;
		}
		$catalogName = IntlCatalog::currencyName($code);

		return $catalogName !== '' ? $catalogName : $code;
	}

	public static function resolveSymbol(mixed $raw, string $code): string
	{
		$symbol = self::scalarString($raw);
		if ($symbol !== '') {
			return $symbol;
		}
		$catalogSym = IntlCatalog::currencySymbol($code);

		return $catalogSym !== '' ? $catalogSym : $code;
	}

	public static function normalizeMinorUnits(mixed $raw, string $code): int
	{
		return ($raw === null || $raw === '' || !is_scalar($raw))
			? IntlCatalog::currencyMinorUnits($code)
			: max(0, min(8, (int) $raw));
	}

	public static function normalizeExchangeRate(mixed $raw, string $code, bool $isBase, bool $strict = true): string
	{
		if ($isBase) {
			return '1.00000000';
		}

		$rawRate = self::scalarString($raw, $strict, "exchange_rate for {$code}");
		$effective = $rawRate === '' ? '1.00000000' : $rawRate;

		try {
			$fixed = DecimalMath::toFixed($effective, 8, RoundingMode::HalfUp);
		} catch (\InvalidArgumentException $e) {
			if ($strict) {
				throw new WireException("Invalid exchange_rate for {$code}: " . $e->getMessage());
			}

			return '1.00000000';
		}

		if (DecimalMath::compare($fixed, '0') <= 0) {
			if ($strict) {
				throw new WireException("Exchange rate for {$code} must be greater than zero.");
			}

			return '1.00000000';
		}

		return $fixed;
	}

	public static function normalizeSpreadPercent(mixed $raw, string $code, bool $strict = true): string
	{
		$rawSpread = self::scalarString($raw, $strict, "spread_percent for {$code}");
		if ($rawSpread === '') {
			return '0.00';
		}

		try {
			$fixed = DecimalMath::toFixed($rawSpread, 2, RoundingMode::HalfUp);
		} catch (\InvalidArgumentException $e) {
			if ($strict) {
				throw new WireException("Invalid spread_percent for {$code}: " . $e->getMessage());
			}

			return '0.00';
		}

		if (DecimalMath::compare($fixed, '0') < 0) {
			if ($strict) {
				throw new WireException("Spread percent for {$code} must be between 0.00 and 1000.00.");
			}

			return '0.00';
		}

		if (DecimalMath::compare($fixed, '1000') > 0) {
			if ($strict) {
				throw new WireException("Spread percent for {$code} must be between 0.00 and 1000.00.");
			}

			return '1000.00';
		}

		return $fixed;
	}

	public static function normalizeRoundingIncrement(mixed $raw): int
	{
		$parsed = self::scalarInt($raw, 1);

		return max(1, min(10000, $parsed > 0 ? $parsed : 1));
	}

	public static function normalizeRateSource(mixed $raw, string $default = 'auto'): string
	{
		try {
			return self::normalizeProviderKey(self::scalarString($raw));
		} catch (\InvalidArgumentException) {
			return $default;
		}
	}

	public static function normalizeSortOrder(mixed $raw): int
	{
		return self::scalarInt($raw, 100);
	}

	private static function scalarString(mixed $raw, bool $strict = false, string $label = 'value'): string
	{
		if ($raw === null) {
			return '';
		}
		if (is_scalar($raw)) {
			return trim((string) $raw);
		}
		if ($strict) {
			throw new WireException("Invalid {$label}; scalar value expected.");
		}

		return '';
	}

	private static function scalarInt(mixed $raw, int $default): int
	{
		if ($raw === null || $raw === '' || !is_scalar($raw)) {
			return $default;
		}

		return (int) $raw;
	}
}
