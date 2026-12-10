<?php

declare(strict_types=1);

namespace Totoglu\Currency\Service;

use ProcessWire\Entries;
use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Domain\CurrencySettings;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Storage\RateHistoryRepository;
use Totoglu\Currency\Support\CurrencyDate;
use Totoglu\Currency\Support\CurrencyWriteLock;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\CurrencyDefinition;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\Money;
use Totoglu\Currency\Value\SyncResult;
use Totoglu\Entries\Entity\EntryItem;

/**
 * Coordinates atomic base-currency promotion and FX rate synchronization against `Entries` and rate history.
 */
final class CurrencyRateSyncService extends Wire
{
	/**
	 * @param \Closure(): void $cacheReset
	 * @param \Closure(): CurrencySettings $settingsResolver
	 * @param \Closure(?string): ExchangeRateProviderInterface $providerResolver
	 * @param \Closure(): CurrencyDefinition $baseCurrencyResolver
	 */
	public function __construct(
		private readonly Entries $entries,
		private readonly RateHistoryRepository $rateHistory,
		private readonly CurrencyEntryGuard $entryGuard,
		private readonly \Closure $cacheReset,
		private readonly \Closure $settingsResolver,
		private readonly \Closure $providerResolver,
		private readonly \Closure $baseCurrencyResolver,
	) {
		parent::__construct();
	}

	/**
	 * Promote `$code` to be the exclusive base currency and rebase all sibling exchange rates proportionally.
	 */
	public function setBaseCurrency(string $code, bool $rebaseExistingRates = true): CurrencyDefinition
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Write operations are disabled in demo mode.');
		}
		$targetCode = Money::normalizeCurrencyCode($code);
		CurrencyBlueprints::register($this->entries);
		$sanitizer = $this->wire()->sanitizer;

		CurrencyWriteLock::run($this->entries, function () use ($targetCode, $rebaseExistingRates, $sanitizer): void {
			$this->entries->cache()->clearL1();
			$safeCode = $sanitizer->selectorValue($targetCode);
			$targetItem = $this->entries->findOne(
				'type=' . CurrencyBlueprints::TYPE_CURRENCIES . ", code={$safeCode}, include=all, limit=1"
			);

			if (!$targetItem instanceof EntryItem || $targetItem->isNull() || $targetItem->isTrash()) {
				throw new WireException("Currency '{$targetCode}' was not found.");
			}

			$pivotRate = trim((string) $targetItem->getUnformatted('exchange_rate'));
			if ($pivotRate === '' || DecimalMath::compare($pivotRate, '0') <= 0) {
				$pivotRate = '1.00000000';
			}

			$this->entryGuard->runWithBaseTransition(function () use ($targetItem, $targetCode, $pivotRate, $rebaseExistingRates): void {
				/** @var list<EntryItem> $toSave */
				$toSave = [];
				if ($rebaseExistingRates && !(bool) $targetItem->getUnformatted('is_base')) {
					$others = $this->entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all, limit=500');
					foreach ($others as $other) {
						if (!$other instanceof EntryItem || $other->isNull() || $other->isTrash() || $other->id === $targetItem->id) {
							continue;
						}
						$otherCode = strtoupper(trim((string) $other->getUnformatted('code')));
						$oldRate = trim((string) $other->getUnformatted('exchange_rate'));
						if ($otherCode === $targetCode || $oldRate === '' || DecimalMath::compare($oldRate, '0') <= 0) {
							continue;
						}
						$newRate = DecimalMath::divide($oldRate, $pivotRate, 8, RoundingMode::HalfUp);
						$other->of(false);
						$other->set('is_base', 0);
						$other->set('exchange_rate', $newRate);
						$toSave[] = $other;
					}
				}

				$this->entryGuard->ensureActiveBaseFields($targetItem);
				$toSave[] = $targetItem;

				$this->entries->saveMany($toSave);
			});
		});

		($this->cacheReset)();

		return ($this->baseCurrencyResolver)();
	}

	/**
	 * Synchronize exchange rates from the specified (or configured) provider into `currency-currencies`
	 * and `currency-rate-history`.
	 */
	public function syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Exchange rate sync is disabled in demo mode.');
		}
		CurrencyBlueprints::register($this->entries);
		$requestedDate = ($date !== null && trim($date) !== '') ? CurrencyDate::normalize($date) : null;
		if ($requestedDate !== null && $requestedDate > date('Y-m-d')) {
			throw new \InvalidArgumentException("Effective date '{$requestedDate}' cannot be in the future.");
		}

		$provider = ($this->providerResolver)($providerKey);
		try {
			$resolvedProviderKey = CurrencyEntryGuard::normalizeProviderKey($provider->key());
		} catch (\InvalidArgumentException $e) {
			throw new WireException("Invalid exchange rate provider key '{$provider->key()}'.", 0, $e);
		}

		$base = ($this->baseCurrencyResolver)();
		// Execute outbound network I/O outside database locks/transactions
		$batch = $provider->fetchRates($base->code, $requestedDate);
		$normalizedEffectiveDate = CurrencyDate::normalize($batch->effectiveDate);
		$batchBase = Money::normalizeCurrencyCode($batch->baseCurrency);
		if ($batchBase !== $base->code) {
			throw new WireException(sprintf(
				"Provider '%s' returned base currency '%s' instead of expected base '%s'.",
				$resolvedProviderKey,
				$batch->baseCurrency,
				$base->code
			));
		}

		$syncedAt = date('Y-m-d H:i:s');
		$isHistoricalBackfill = $requestedDate !== null && $requestedDate < date('Y-m-d');
		$updatedCount = 0;
		$historyCount = 0;
		$skippedCodes = [];
		$retentionDays = 0;

		if ($dryRun) {
			if (!$isHistoricalBackfill && $resolvedProviderKey !== 'manual') {
				$items = $this->entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all, limit=500');
				$plan = $this->planCurrencyRateUpdates($items, $batch, $resolvedProviderKey, false);
				$updatedCount = $plan['updatedCount'];
				$skippedCodes = $plan['skippedCodes'];
			}

			return new SyncResult(
				provider: $resolvedProviderKey,
				baseCurrency: $batchBase,
				effectiveDate: $normalizedEffectiveDate,
				updatedCount: $updatedCount,
				historyCount: 0,
				skippedCodes: $skippedCodes,
				rates: $batch->rates,
				syncedAt: $syncedAt,
			);
		}

		CurrencyWriteLock::run($this->entries, function () use (
			$batch,
			$batchBase,
			$normalizedEffectiveDate,
			$resolvedProviderKey,
			$syncedAt,
			$isHistoricalBackfill,
			&$updatedCount,
			&$historyCount,
			&$skippedCodes,
			&$retentionDays
		): void {
			// Reset attempt-scoped accumulators so deadlock retries never double-count or duplicate skipped codes
			$updatedCount = 0;
			$historyCount = 0;
			$skippedCodes = [];
			$retentionDays = 0;

			$this->entries->cache()->clearL1();
			($this->cacheReset)();
			$lockedBase = ($this->baseCurrencyResolver)();
			$lockedSettings = ($this->settingsResolver)();
			if ($batchBase !== $lockedBase->code) {
				throw new WireException(sprintf(
					"Base currency changed to '%s' while syncing '%s' rates for '%s'.",
					$lockedBase->code,
					$resolvedProviderKey,
					$batch->baseCurrency
				));
			}

			$historyCount = $this->rateHistory->recordBatch($batch, $syncedAt);

			if (!$isHistoricalBackfill) {
				if ($resolvedProviderKey !== 'manual') {
					$items = $this->entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all, limit=500');
					$plan = $this->planCurrencyRateUpdates($items, $batch, $resolvedProviderKey, true);
					$updatedCount = $plan['updatedCount'];
					$skippedCodes = $plan['skippedCodes'];

					if ($plan['dirtyItems'] !== []) {
						if ($lockedBase->isBase) {
							$this->entryGuard->runWithKnownBaseId($lockedBase->id, function () use ($plan): void {
								$this->entries->saveMany($plan['dirtyItems']);
							});
						} else {
							$this->entries->saveMany($plan['dirtyItems']);
						}
					}
				}

				$settingsItem = $this->entries->single(CurrencyBlueprints::TYPE_SETTINGS);
				$settingsItem->of(false);
				$settingsItem->removeStatus(EntryItem::STATUS_UNPUBLISHED | EntryItem::STATUS_TRASH);
				$settingsItem->addStatus(EntryItem::STATUS_PUBLISHED);
				$settingsItem->set('last_sync_at', $syncedAt);
				$settingsItem->set('last_sync_provider', $resolvedProviderKey);
				$settingsItem->set(
					'last_sync_status',
					sprintf('Synced %d currencies (%d history rows) for %s', $updatedCount, $historyCount, $normalizedEffectiveDate)
				);
				$this->entries->save($settingsItem);

				$retentionDays = $lockedSettings->historyRetentionDays;
			}
		});

		($this->cacheReset)();

		if (!$isHistoricalBackfill && $retentionDays > 0) {
			try {
				$this->rateHistory->pruneOlderThan($retentionDays);
			} catch (\Throwable $e) {
				$this->wire()->log->save('currency', 'History retention pruning failed: ' . $e->getMessage());
			}
		}

		return new SyncResult(
			provider: $resolvedProviderKey,
			baseCurrency: $batchBase,
			effectiveDate: $normalizedEffectiveDate,
			updatedCount: $updatedCount,
			historyCount: $historyCount,
			skippedCodes: $skippedCodes,
			rates: $batch->rates,
			syncedAt: $syncedAt,
		);
	}

	/**
	 * Plan live exchange-rate updates for non-base, non-manual currencies against `$batch`.
	 *
	 * @param iterable<mixed> $items
	 * @return array{dirtyItems: list<EntryItem>, updatedCount: int, skippedCodes: list<string>}
	 */
	private function planCurrencyRateUpdates(
		iterable $items,
		ExchangeRateBatch $batch,
		string $resolvedProviderKey,
		bool $mutateItems,
	): array {
		/** @var list<EntryItem> $dirtyItems */
		$dirtyItems = [];
		$updatedCount = 0;
		/** @var list<string> $skippedCodes */
		$skippedCodes = [];

		foreach ($items as $item) {
			if (!$item instanceof EntryItem || $item->isNull() || $item->isTrash()) {
				continue;
			}
			$code = strtoupper(trim((string) $item->getUnformatted('code')));
			if (preg_match('/^[A-Z]{3}$/', $code) !== 1 || (bool) $item->getUnformatted('is_base')) {
				continue;
			}

			$curSource = strtolower(trim((string) $item->getUnformatted('rate_source')));
			if ($curSource === '') {
				$curSource = 'auto';
			}
			if ($curSource === 'manual' || ($curSource !== 'auto' && $curSource !== $resolvedProviderKey)) {
				$skippedCodes[] = $code;
				continue;
			}

			$newRate = $batch->rateFor($code);
			if ($newRate === null || DecimalMath::compare($newRate, '0') <= 0) {
				$skippedCodes[] = $code;
				continue;
			}

			if ($mutateItems) {
				$fixedRate = DecimalMath::toFixed($newRate, 8, RoundingMode::HalfUp);
				$currentRate = trim((string) $item->getUnformatted('exchange_rate'));
				if ($currentRate !== $fixedRate) {
					$item->of(false);
					$item->set('exchange_rate', $fixedRate);
					$dirtyItems[] = $item;
				}
			}
			$updatedCount++;
		}

		return [
			'dirtyItems' => $dirtyItems,
			'updatedCount' => $updatedCount,
			'skippedCodes' => $skippedCodes,
		];
	}
}
