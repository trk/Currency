<?php

declare(strict_types=1);

namespace Totoglu\Currency\Storage;

use ProcessWire\Entries;
use ProcessWire\Wire;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Service\CurrencyEntryGuard;
use Totoglu\Currency\Support\CurrencyDate;
use Totoglu\Currency\Support\CurrencyWriteLock;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\Money;
use Totoglu\Entries\Entity\EntryItem;

/**
 * `Entries`-backed storage repository for `currency-rate-history` daily FX snapshots.
 */
final class RateHistoryRepository extends Wire
{
	public function __construct(
		private readonly Entries $entries,
	) {
		parent::__construct();
	}

	public static function buildEntryName(
		string $provider,
		string $baseCurrency,
		string $quoteCurrency,
		string $effectiveDate,
	): string {
		$prov = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($provider))) ?? '';
		if ($prov === '') {
			$prov = 'manual';
		}

		return strtolower("{$prov}-{$baseCurrency}-{$quoteCurrency}-{$effectiveDate}");
	}

	/**
	 * Insert or update a single historical exchange rate snapshot entry.
	 */
	public function record(
		string $baseCurrency,
		string $quoteCurrency,
		string $rateDecimal,
		string $provider,
		string $effectiveDate,
		?string $fetchedAt = null,
	): void {
		CurrencyBlueprints::register($this->entries);
		$base = Money::normalizeCurrencyCode($baseCurrency);
		$quote = Money::normalizeCurrencyCode($quoteCurrency);
		$rate = DecimalMath::toFixed($rateDecimal, 8, RoundingMode::HalfUp);
		if (DecimalMath::compare($rate, '0') <= 0) {
			throw new \InvalidArgumentException("Historical exchange rate must be positive, got '{$rateDecimal}'.");
		}
		$prov = $this->normalizeProvider($provider);
		$date = CurrencyDate::normalize($effectiveDate);
		$timestamp = $fetchedAt !== null && trim($fetchedAt) !== '' ? trim($fetchedAt) : date('Y-m-d H:i:s');
		$entryName = self::buildEntryName($prov, $base, $quote, $date);

		CurrencyWriteLock::run($this->entries, function () use ($entryName, $base, $quote, $rate, $prov, $date, $timestamp): void {
			$sanitizer = $this->wire()->sanitizer;
			$existing = $this->entries->findOne(
				'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY
				. ', name=' . $sanitizer->selectorValue($entryName)
				. ', include=all'
			);

			$item = $existing instanceof EntryItem && !$existing->isNull()
				? $existing
				: $this->entries->create(CurrencyBlueprints::TYPE_RATE_HISTORY);

			$this->populateItem($item, $entryName, $base, $quote, $rate, $prov, $date, $timestamp);
			$this->entries->save($item);
		});
	}

	/**
	 * Atomically record an entire `ExchangeRateBatch` into `currency-rate-history`.
	 */
	public function recordBatch(ExchangeRateBatch $batch, ?string $fetchedAt = null): int
	{
		if ($batch->rates === []) {
			return 0;
		}

		CurrencyBlueprints::register($this->entries);
		$base = Money::normalizeCurrencyCode($batch->baseCurrency);
		$prov = $this->normalizeProvider($batch->provider);
		$date = CurrencyDate::normalize($batch->effectiveDate);
		$timestamp = $fetchedAt !== null && trim($fetchedAt) !== '' ? trim($fetchedAt) : date('Y-m-d H:i:s');

		/** @var array<string, string> $normalizedRates */
		$normalizedRates = [];
		foreach ($batch->rates as $quoteCode => $rawRate) {
			$quote = Money::normalizeCurrencyCode((string) $quoteCode);
			$rate = DecimalMath::toFixed($rawRate, 8, RoundingMode::HalfUp);
			if (DecimalMath::compare($rate, '0') <= 0) {
				continue;
			}
			$normalizedRates[$quote] = $rate;
		}
		if ($normalizedRates === []) {
			return 0;
		}

		return CurrencyWriteLock::run($this->entries, function () use ($normalizedRates, $base, $prov, $date, $timestamp): int {
			/** @var array<string, string> $entryNamesByQuote */
			$entryNamesByQuote = [];
			foreach ($normalizedRates as $quote => $_rate) {
				$entryNamesByQuote[$quote] = self::buildEntryName($prov, $base, $quote, $date);
			}

			/** @var array<string, EntryItem> $existingByQuote */
			$existingByQuote = [];
			$sanitizer = $this->wire()->sanitizer;
			foreach (array_chunk(array_values($entryNamesByQuote), 200) as $nameChunk) {
				$quotedNames = array_map(
					static fn(string $name): string => $sanitizer->selectorValue($name),
					$nameChunk
				);
				$existingItems = $this->entries->find(
					'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY
					. ', name=' . implode('|', $quotedNames)
					. ', include=all, limit=' . count($nameChunk)
				);
				foreach ($existingItems as $existing) {
					if (!$existing instanceof EntryItem || $existing->isNull()) {
						continue;
					}
					$q = strtoupper(trim((string) $existing->getUnformatted('quote_currency')));
					if ($q !== '' && !isset($existingByQuote[$q])) {
						$existingByQuote[$q] = $existing;
					}
				}
			}

			/** @var list<EntryItem> $toSave */
			$toSave = [];
			foreach ($normalizedRates as $quote => $rate) {
				$entryName = $entryNamesByQuote[$quote];
				$item = $existingByQuote[$quote] ?? $this->entries->create(CurrencyBlueprints::TYPE_RATE_HISTORY);
				$this->populateItem($item, $entryName, $base, $quote, $rate, $prov, $date, $timestamp);
				$toSave[] = $item;
			}

			if ($toSave === []) {
				return 0;
			}

			$this->entries->saveMany($toSave);

			return count($toSave);
		});
	}

	/**
	 * Find the latest historical rate for `base -> quote` on or before `$date`.
	 *
	 * @return array{rateDecimal: string, provider: string, effectiveDate: string, fetchedAt: string}|null
	 */
	public function findRateOnOrBefore(
		string $baseCurrency,
		string $quoteCurrency,
		string $date,
		?string $provider = null,
	): ?array {
		CurrencyBlueprints::register($this->entries);
		$base = Money::normalizeCurrencyCode($baseCurrency);
		$quote = Money::normalizeCurrencyCode($quoteCurrency);
		$normDate = CurrencyDate::normalize($date);
		$pair = "{$base}/{$quote}";

		$sanitizer = $this->wire()->sanitizer;
		$selectorParts = [
			'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY,
			'pair=' . $sanitizer->selectorValue($pair),
			'effective_date<=' . $sanitizer->selectorValue($normDate),
		];
		if ($provider !== null && trim($provider) !== '') {
			$selectorParts[] = 'provider=' . $sanitizer->selectorValue($this->normalizeProvider($provider));
		}
		$selectorParts[] = 'sort=-effective_date';
		$selectorParts[] = 'sort=-fetched_at';
		$selectorParts[] = 'sort=-id';

		$item = $this->entries->findOne(implode(', ', $selectorParts));
		if (!$item instanceof EntryItem || $item->isNull()) {
			return null;
		}

		try {
			$rateDecimal = DecimalMath::toFixed((string) $item->getUnformatted('rate_decimal'), 8, RoundingMode::HalfUp);
		} catch (\InvalidArgumentException) {
			return null;
		}
		if (DecimalMath::compare($rateDecimal, '0') <= 0) {
			return null;
		}

		return [
			'rateDecimal' => $rateDecimal,
			'provider' => (string) $item->getUnformatted('provider'),
			'effectiveDate' => (string) $item->getUnformatted('effective_date'),
			'fetchedAt' => (string) $item->getUnformatted('fetched_at'),
		];
	}

	/**
	 * Attempt a single-hop historical cross-rate lookup via any common base present on or before `$date`.
	 *
	 * @return array{rateDecimal: string, provider: string, effectiveDate: string, fetchedAt: string}|null
	 */
	public function findCrossRateOnOrBefore(
		string $fromCurrency,
		string $toCurrency,
		string $date,
		?string $preferredBase = null,
	): ?array {
		CurrencyBlueprints::register($this->entries);
		$from = Money::normalizeCurrencyCode($fromCurrency);
		$to = Money::normalizeCurrencyCode($toCurrency);
		$normDate = CurrencyDate::normalize($date);
		$sanitizer = $this->wire()->sanitizer;

		$distinctBases = $this->entries->distinct(
			'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY
			. ', effective_date<=' . $sanitizer->selectorValue($normDate),
			'base_currency'
		);

		/** @var array<string, true> $availableBases */
		$availableBases = [];
		foreach ($distinctBases as $rawBase) {
			$code = strtoupper(trim((string) $rawBase));
			if (preg_match('/^[A-Z]{3}$/', $code) === 1) {
				$availableBases[$code] = true;
			}
		}
		if ($availableBases === []) {
			return null;
		}

		/** @var list<string> $candidates */
		$candidates = [];
		if ($preferredBase !== null && trim($preferredBase) !== '') {
			$normPreferred = Money::normalizeCurrencyCode($preferredBase);
			if (isset($availableBases[$normPreferred])) {
				$candidates[] = $normPreferred;
			}
		}
		foreach (['EUR', 'TRY', 'USD', 'GBP'] as $fallbackBase) {
			if (isset($availableBases[$fallbackBase]) && !in_array($fallbackBase, $candidates, true)) {
				$candidates[] = $fallbackBase;
			}
		}
		foreach (array_keys($availableBases) as $extraBase) {
			if (!in_array($extraBase, $candidates, true)) {
				$candidates[] = $extraBase;
			}
		}

		foreach ($candidates as $pivot) {
			$pivotToFrom = $pivot === $from
				? ['rateDecimal' => '1.00000000', 'provider' => 'pivot', 'effectiveDate' => $normDate, 'fetchedAt' => '']
				: $this->findRateOnOrBefore($pivot, $from, $normDate);
			if ($pivotToFrom === null) {
				continue;
			}

			if ($pivot === $to) {
				$pivotToTo = ['rateDecimal' => '1.00000000', 'provider' => 'pivot', 'effectiveDate' => $normDate, 'fetchedAt' => ''];
			} else {
				$preferredSecondProvider = ($pivot !== $from && $pivotToFrom['provider'] !== '' && $pivotToFrom['provider'] !== 'pivot')
					? $pivotToFrom['provider']
					: null;
				$pivotToTo = $preferredSecondProvider !== null
					? ($this->findRateOnOrBefore($pivot, $to, $normDate, $preferredSecondProvider) ?? $this->findRateOnOrBefore($pivot, $to, $normDate))
					: $this->findRateOnOrBefore($pivot, $to, $normDate);
			}
			if ($pivotToTo === null) {
				continue;
			}

			$crossRate = DecimalMath::divide($pivotToTo['rateDecimal'], $pivotToFrom['rateDecimal'], 8, RoundingMode::HalfUp);
			$effective = $pivot === $from
				? $pivotToTo['effectiveDate']
				: ($pivot === $to
					? $pivotToFrom['effectiveDate']
					: min($pivotToFrom['effectiveDate'], $pivotToTo['effectiveDate']));
			$provider = $pivot === $from
				? $pivotToTo['provider']
				: ($pivotToTo['provider'] !== 'pivot' ? $pivotToTo['provider'] : $pivotToFrom['provider']);

			return [
				'rateDecimal' => $crossRate,
				'provider' => $provider,
				'effectiveDate' => $effective,
				'fetchedAt' => $pivotToTo['fetchedAt'] ?: $pivotToFrom['fetchedAt'],
			];
		}

		return null;
	}

	public function countRows(): int
	{
		CurrencyBlueprints::register($this->entries);

		return $this->entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY);
	}

	public function latestFetchedAt(): string
	{
		CurrencyBlueprints::register($this->entries);
		$latest = $this->entries->findOne(
			'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY
			. ', sort=-fetched_at, sort=-id'
		);

		return $latest instanceof EntryItem && !$latest->isNull()
			? trim((string) $latest->getUnformatted('fetched_at'))
			: '';
	}

	public function pruneOlderThan(int $retentionDays): int
	{
		if ($retentionDays <= 0) {
			return 0;
		}

		CurrencyBlueprints::register($this->entries);
		$clampedDays = min(36500, $retentionDays);
		$cutoff = (new \DateTimeImmutable('today'))->modify("-{$clampedDays} days")->format('Y-m-d');
		$selCutoff = $this->wire()->sanitizer->selectorValue($cutoff);

		$deleted = 0;
		for ($iter = 0; $iter < 100; $iter++) {
			$expired = $this->entries->find(
				'type=' . CurrencyBlueprints::TYPE_RATE_HISTORY
				. ', effective_date<' . $selCutoff
				. ', sort=effective_date, include=all, limit=250'
			);

			/** @var list<EntryItem> $items */
			$items = [];
			foreach ($expired as $item) {
				if ($item instanceof EntryItem && $item->id !== '') {
					$items[] = $item;
				}
			}

			if ($items === []) {
				break;
			}

			$count = $this->entries->deleteMany($items);
			$deleted += $count;
			if ($count === 0) {
				break;
			}
		}

		return $deleted;
	}

	private function populateItem(
		EntryItem $item,
		string $entryName,
		string $base,
		string $quote,
		string $rate,
		string $provider,
		string $effectiveDate,
		string $fetchedAt,
	): void {
		$item->of(false);
		$item->name = $entryName;
		$item->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_LOCKED;
		$item->set('pair', "{$base}/{$quote}");
		$item->set('base_currency', $base);
		$item->set('quote_currency', $quote);
		$item->set('rate_decimal', $rate);
		$item->set('provider', $provider);
		$item->set('effective_date', $effectiveDate);
		$item->set('fetched_at', $fetchedAt);
	}

	private function normalizeProvider(string $provider): string
	{
		try {
			return CurrencyEntryGuard::normalizeProviderKey($provider);
		} catch (\InvalidArgumentException) {
			$clean = strtolower(trim($provider));
			$clean = preg_replace('/[^a-z0-9_-]/', '', $clean) ?? '';

			return $clean !== '' ? substr($clean, 0, 32) : 'manual';
		}
	}
}
