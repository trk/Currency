<?php

declare(strict_types=1);

namespace Totoglu\Currency\Service;

use ProcessWire\Wire;
use ProcessWire\Entries;
use ProcessWire\WireException;
use Totoglu\React\Support\IntlCatalog;
use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Domain\CurrencySettings;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Http\WireHttpTransport;
use Totoglu\Currency\Provider\EcbProvider;
use Totoglu\Currency\Provider\ManualProvider;
use Totoglu\Currency\Provider\TcmbProvider;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Storage\RateHistoryRepository;
use Totoglu\Currency\Support\CurrencyDate;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\ConversionResult;
use Totoglu\Currency\Value\CurrencyDefinition;
use Totoglu\Currency\Value\Money;
use Totoglu\Currency\Value\SyncResult;
use Totoglu\Entries\Entity\EntryItem;

/**
 * Core exchange rate resolution, multi-currency conversion, and provider synchronization service.
 */
final class CurrencyConverter extends Wire
{
	private ?HttpTransportInterface $transport = null;

	/**
	 * @var array<string, ExchangeRateProviderInterface>
	 */
	private array $customProviders = [];

	/**
	 * @var list<CurrencyDefinition>|null
	 */
	private ?array $cachedCurrencies = null;

	private ?CurrencySettings $cachedSettings = null;

	private ?CurrencyEntryGuard $entryGuard = null;

	private ?CurrencyRateSyncService $syncService = null;

	public function __construct(
		private readonly Entries $entries,
		private readonly RateHistoryRepository $rateHistory,
	) {
		parent::__construct();
	}

	public function setTransport(?HttpTransportInterface $transport): self
	{
		$this->transport = $transport;

		return $this;
	}

	public function transport(): HttpTransportInterface
	{
		if ($this->transport === null) {
			$t = new WireHttpTransport();
			$this->wire($t);
			$this->transport = $t;
		}

		return $this->transport;
	}

	public function registerProvider(ExchangeRateProviderInterface $provider): self
	{
		$key = CurrencyEntryGuard::normalizeProviderKey($provider->key());
		if ($provider instanceof Wire) {
			$this->wire($provider);
		}
		$this->customProviders[$key] = $provider;

		return $this;
	}

	/**
	 * Return selectable `[key => label]` options covering built-in and registered custom providers.
	 *
	 * @return array<string, string>
	 */
	public function providerOptions(): array
	{
		$options = [
			'ecb' => $this->_('European Central Bank (ECB)'),
			'tcmb' => $this->_('Central Bank of Turkey (TCMB)'),
			'manual' => $this->_('Manual Rates Only'),
		];
		foreach ($this->customProviders as $key => $provider) {
			$label = trim($provider->label());
			$options[$key] = $label !== '' ? $label : strtoupper($key);
		}

		return $options;
	}

	public function resetCache(): void
	{
		$this->cachedCurrencies = null;
		$this->cachedSettings = null;
	}

	public function settings(): CurrencySettings
	{
		if ($this->cachedSettings === null) {
			$this->cachedSettings = CurrencySettings::fromEntries($this->entries);
		}

		return $this->cachedSettings;
	}

	public function provider(?string $key = null): ExchangeRateProviderInterface
	{
		$settings = $this->settings();
		$resolvedKey = strtolower(trim($key ?? $settings->activeProvider));
		if ($resolvedKey === '') {
			$resolvedKey = 'ecb';
		}

		if (isset($this->customProviders[$resolvedKey])) {
			return $this->customProviders[$resolvedKey];
		}

		return match ($resolvedKey) {
			'manual' => $this->wireManualProvider(),
			'tcmb' => new TcmbProvider($this->transport(), $settings->tcmbRateType),
			'ecb' => new EcbProvider($this->transport()),
			default => throw new WireException("Unknown exchange rate provider '{$resolvedKey}'."),
		};
	}

	/**
	 * Return the active base currency definition (`is_base=1`), falling back to the first active currency.
	 */
	public function baseCurrency(): CurrencyDefinition
	{
		$all = $this->allCurrencies();
		foreach ($all as $def) {
			if ($def->isBase && $def->isActive) {
				return $def;
			}
		}
		foreach ($all as $def) {
			if ($def->isBase) {
				return $def;
			}
		}
		foreach ($all as $def) {
			if ($def->isActive) {
				return $def;
			}
		}
		if ($all !== []) {
			return $all[0];
		}

		throw new WireException('No currencies configured in Currency.');
	}

	/**
	 * Return all active currencies ordered by `sortOrder` ASC, `code` ASC.
	 *
	 * @return list<CurrencyDefinition>
	 */
	public function activeCurrencies(): array
	{
		$active = [];
		foreach ($this->allCurrencies() as $def) {
			if ($def->isActive) {
				$active[] = $def;
			}
		}

		return $active;
	}

	/**
	 * Return all configured non-trashed currencies ordered by `sortOrder` ASC, `code` ASC.
	 *
	 * @return list<CurrencyDefinition>
	 */
	public function allCurrencies(): array
	{
		if ($this->cachedCurrencies !== null) {
			return $this->cachedCurrencies;
		}

		CurrencyBlueprints::register($this->entries);
		$items = $this->entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', sort=sort_order, include=all, limit=500');
		$list = [];
		$guard = $this->entryGuard();

		foreach ($items as $item) {
			if (!$item instanceof EntryItem || $item->isNull() || $item->isTrash()) {
				continue;
			}
			$def = $guard->hydrateCurrencyDefinition($item);
			if ($def !== null) {
				$list[] = $def;
			}
		}

		usort($list, static function (CurrencyDefinition $a, CurrencyDefinition $b): int {
			if ($a->isBase !== $b->isBase) {
				return $a->isBase ? -1 : 1;
			}
			if ($a->sortOrder !== $b->sortOrder) {
				return $a->sortOrder <=> $b->sortOrder;
			}

			return strcmp($a->code, $b->code);
		});

		$this->cachedCurrencies = $list;

		return $list;
	}

	public function findCurrency(string $code, bool $activeOnly = false): ?CurrencyDefinition
	{
		$upper = Money::normalizeCurrencyCode($code);
		$pool = $activeOnly ? $this->activeCurrencies() : $this->allCurrencies();
		foreach ($pool as $def) {
			if ($def->code === $upper) {
				return $def;
			}
		}

		return null;
	}

	/**
	 * Intersect configured ISO 4217 codes with configured currencies, preserving configured order and
	 * falling back to all configured codes when empty or when no valid intersection remains.
	 *
	 * @param list<string> $configuredCodes
	 * @return list<string>
	 */
	public function resolveAllowedCurrencies(array $configuredCodes = [], bool $activeOnly = true): array
	{
		$defs = $activeOnly ? $this->activeCurrencies() : $this->allCurrencies();
		$validMap = [];
		foreach ($defs as $def) {
			$validMap[$def->code] = true;
		}
		$allValid = array_keys($validMap);
		if ($allValid === []) {
			return [];
		}

		if ($configuredCodes === []) {
			return $allValid;
		}

		$matched = [];
		foreach ($configuredCodes as $rawCode) {
			$upper = strtoupper(trim((string) $rawCode));
			if (preg_match('/^[A-Z]{3}$/', $upper) === 1 && isset($validMap[$upper]) && !isset($matched[$upper])) {
				$matched[$upper] = true;
			}
		}

		return $matched !== [] ? array_keys($matched) : $allValid;
	}

	/**
	 * Build `CODE => Label` option pairs for currency selection controls from configured currencies.
	 *
	 * @param list<string>|null $onlyCodes
	 * @return array<string, string>
	 */
	public function currencyOptions(?array $onlyCodes = null, bool $activeOnly = true): array
	{
		$defs = $activeOnly ? $this->activeCurrencies() : $this->allCurrencies();
		$byCode = [];
		foreach ($defs as $def) {
			$byCode[$def->code] = $def;
		}
		if ($byCode === []) {
			return [];
		}

		$orderedCodes = ($onlyCodes !== null && $onlyCodes !== [])
			? $this->resolveAllowedCurrencies($onlyCodes, $activeOnly)
			: array_keys($byCode);

		$options = [];
		foreach ($orderedCodes as $code) {
			$def = $byCode[$code] ?? null;
			if ($def === null) {
				continue;
			}
			$title = trim($def->title) !== '' ? trim($def->title) : $code;
			$sym = trim($def->symbol);
			$options[$code] = ($sym !== '' && $sym !== $code)
				? "{$code} — {$title} ({$sym})"
				: "{$code} — {$title}";
		}

		return $options;
	}

	/**
	 * Promote `$code` to be the exclusive base currency and rebase all sibling exchange rates proportionally.
	 */
	public function setBaseCurrency(string $code, bool $rebaseExistingRates = true): CurrencyDefinition
	{
		return $this->syncService()->setBaseCurrency($code, $rebaseExistingRates);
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
		return $this->entryGuard()->normalizeCurrencyEntryForSave($item, $isRevisionRestore, $restorePreviousBaseId);
	}

	/**
	 * Normalize and validate a `currency-settings` `EntryItem` before saving.
	 *
	 * @return bool `true` if any setting value was mutated on `$item`.
	 */
	public function normalizeSettingsEntryForSave(EntryItem $item, bool $sanitizeInvalidCookie = false): bool
	{
		return $this->entryGuard()->normalizeSettingsEntryForSave($item, $sanitizeInvalidCookie);
	}

	/**
	 * Prevent trashing or deleting protected Currency entries (`is_base` currency or `currency-settings` singleton).
	 */
	public function assertCanRemoveEntry(EntryItem $item): void
	{
		$this->entryGuard()->assertCanRemoveEntry($item);
	}

	/**
	 * Resolve the 8dp exchange rate (`1 $from = rate $to`) for spot or historical date lookup.
	 */
	public function exchangeRate(
		string $from,
		string $to,
		?string $date = null,
		bool $applySpread = false,
	): string {
		$resolved = $this->resolveRateDetails($from, $to, $date, $applySpread);

		return $resolved['fxRate'];
	}

	/**
	 * Convert `$money` into `$toCurrency` with exact decimal FX math, optional spread, and target increment rounding.
	 */
	public function convert(
		Money $money,
		string $toCurrency,
		?string $date = null,
		bool $applySpread = true,
	): ConversionResult {
		$toUpper = Money::normalizeCurrencyCode($toCurrency);
		$settings = $this->settings();
		$normalizedDate = ($date !== null && trim($date) !== '')
			? CurrencyDate::normalize($date)
			: null;

		if ($money->currency === $toUpper) {
			return new ConversionResult(
				original: $money,
				converted: $money,
				fxRate: '1.00000000',
				provider: 'identity',
				effectiveDate: $normalizedDate ?? date('Y-m-d'),
				spreadApplied: false,
			);
		}

		$details = $this->resolveRateDetails($money->currency, $toUpper, $normalizedDate, $applySpread);
		$targetDef = $this->findCurrency($toUpper, false);
		$toMinorUnits = $targetDef !== null ? $targetDef->minorUnits : IntlCatalog::currencyMinorUnits($toUpper);
		$increment = $targetDef !== null ? $targetDef->roundingIncrement : 1;

		$convertedMinor = DecimalMath::convertMinor(
			$money->amountMinor,
			$money->minorUnits,
			$toMinorUnits,
			$details['fxRate'],
			$settings->defaultRoundingMode
		);

		$converted = Money::fromMinor($convertedMinor, $toUpper, $toMinorUnits);
		if ($increment > 1) {
			$converted = $converted->applyIncrement($increment, $settings->defaultRoundingMode);
		}

		return new ConversionResult(
			original: $money,
			converted: $converted,
			fxRate: $details['fxRate'],
			provider: $details['provider'],
			effectiveDate: $details['effectiveDate'],
			spreadApplied: $details['spreadApplied'],
		);
	}

	/**
	 * Synchronize exchange rates from the specified (or configured) provider into `currency-currencies`
	 * and `currency-rate-history`.
	 */
	public function syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult
	{
		return $this->syncService()->syncRates($providerKey, $date, $dryRun);
	}

	/**
	 * @return array{fxRate: string, provider: string, effectiveDate: string, spreadApplied: bool}
	 */
	private function resolveRateDetails(
		string $from,
		string $to,
		?string $date,
		bool $applySpread,
	): array {
		$fromCode = Money::normalizeCurrencyCode($from);
		$toCode = Money::normalizeCurrencyCode($to);
		$settings = $this->settings();
		$cleanDate = ($date !== null && trim($date) !== '')
			? CurrencyDate::normalize($date)
			: '';

		if ($fromCode === $toCode) {
			return [
				'fxRate' => '1.00000000',
				'provider' => 'identity',
				'effectiveDate' => $cleanDate !== '' ? $cleanDate : date('Y-m-d'),
				'spreadApplied' => false,
			];
		}

		$toDef = $this->findCurrency($toCode, false);

		if ($cleanDate !== '') {
			$hist = $this->rateHistory->findRateOnOrBefore($fromCode, $toCode, $cleanDate);
			if ($hist === null) {
				$inverse = $this->rateHistory->findRateOnOrBefore($toCode, $fromCode, $cleanDate);
				if ($inverse !== null) {
					$hist = [
						'rateDecimal' => DecimalMath::divide('1', $inverse['rateDecimal'], 8, RoundingMode::HalfUp),
						'provider' => $inverse['provider'],
						'effectiveDate' => $inverse['effectiveDate'],
						'fetchedAt' => $inverse['fetchedAt'],
					];
				}
			}
			if ($hist === null) {
				$baseCode = null;
				try {
					$baseCode = $this->baseCurrency()->code;
				} catch (WireException) {
				}
				$hist = $this->rateHistory->findCrossRateOnOrBefore($fromCode, $toCode, $cleanDate, $baseCode);
			}
			if ($hist === null) {
				throw new WireException("No historical exchange rate found for {$fromCode}/{$toCode} on or before {$cleanDate}.");
			}

			$rawRate = $hist['rateDecimal'];
			$provider = $hist['provider'];
			$effectiveDate = $hist['effectiveDate'];
		} else {
			$fromDef = $this->findCurrency($fromCode, false);
			if ($fromDef === null) {
				throw new WireException("Source currency '{$fromCode}' is not configured.");
			}
			if ($toDef === null) {
				throw new WireException("Target currency '{$toCode}' is not configured.");
			}

			$rawRate = DecimalMath::divide($toDef->exchangeRate, $fromDef->exchangeRate, 8, RoundingMode::HalfUp);
			$rawSource = $toDef->isBase ? $fromDef->rateSource : $toDef->rateSource;
			$provider = $rawSource === 'auto' ? $settings->activeProvider : $rawSource;
			$effectiveDate = date('Y-m-d');
		}

		$fxRate = $rawRate;
		$spreadApplied = false;

		if ($applySpread && $toDef !== null && DecimalMath::compare($toDef->spreadPercent, '0') > 0) {
			$spreadNum = DecimalMath::asNumericString(DecimalMath::toFixed($toDef->spreadPercent, 4, RoundingMode::HalfUp));
			$hundredPlus = DecimalMath::asNumericString(bcadd('100.0000', $spreadNum, 4));
			$factor = DecimalMath::divide($hundredPlus, '100', 10, RoundingMode::HalfUp);
			$fxRate = DecimalMath::multiply($rawRate, $factor, 8, $settings->defaultRoundingMode);
			$spreadApplied = true;
		}

		return [
			'fxRate' => $fxRate,
			'provider' => $provider,
			'effectiveDate' => $effectiveDate,
			'spreadApplied' => $spreadApplied,
		];
	}

	private function entryGuard(): CurrencyEntryGuard
	{
		if ($this->entryGuard === null) {
			$guard = new CurrencyEntryGuard(
				$this->entries,
				fn(): array => array_keys($this->providerOptions()),
			);
			$this->wire($guard);
			$this->entryGuard = $guard;
		}

		return $this->entryGuard;
	}

	private function syncService(): CurrencyRateSyncService
	{
		if ($this->syncService === null) {
			$sync = new CurrencyRateSyncService(
				$this->entries,
				$this->rateHistory,
				$this->entryGuard(),
				fn() => $this->resetCache(),
				fn(): CurrencySettings => $this->settings(),
				fn(?string $key = null): ExchangeRateProviderInterface => $this->provider($key),
				fn(): CurrencyDefinition => $this->baseCurrency(),
			);
			$this->wire($sync);
			$this->syncService = $sync;
		}

		return $this->syncService;
	}

	private function wireManualProvider(): ManualProvider
	{
		$p = new ManualProvider($this->entries);
		$this->wire($p);

		return $p;
	}
}
