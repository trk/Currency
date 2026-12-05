<?php

declare(strict_types=1);

namespace Totoglu\Currency\Domain;

use ProcessWire\Entries;
use Totoglu\Currency\Service\CurrencyEntryGuard;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Entries\Entity\EntryItem;

/**
 * Immutable snapshot of global settings persisted in `currency-settings`.
 */
final readonly class CurrencySettings
{
	public function __construct(
		public string $activeProvider = 'ecb',
		public string $tcmbRateType = 'forex_selling',
		public bool $autoSyncEnabled = true,
		public int $syncIntervalHours = 24,
		public RoundingMode $defaultRoundingMode = RoundingMode::HalfUp,
		public bool $allowVisitorOverride = true,
		public string $visitorCookieName = 'pw_currency',
		public int $visitorCookieDays = 30,
		public int $historyRetentionDays = 365,
		public string $lastSyncAt = '',
		public string $lastSyncProvider = '',
		public string $lastSyncStatus = '',
	) {
	}

	public static function fromEntries(Entries $entries): self
	{
		CurrencyBlueprints::register($entries);
		$item = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if (!$item instanceof EntryItem || $item->isNull()) {
			return new self();
		}

		$rawAutoSync = $item->getUnformatted('auto_sync_enabled');
		$rawVisitorOverride = $item->getUnformatted('allow_visitor_override');

		return new self(
			activeProvider: CurrencyEntryGuard::normalizeActiveProvider($item->getUnformatted('active_provider')),
			tcmbRateType: CurrencyEntryGuard::normalizeTcmbRateType($item->getUnformatted('tcmb_rate_type')),
			autoSyncEnabled: $rawAutoSync === null ? true : (bool) $rawAutoSync,
			syncIntervalHours: CurrencyEntryGuard::normalizeSyncIntervalHours($item->getUnformatted('sync_interval_hours')),
			defaultRoundingMode: RoundingMode::fromString((string) $item->getUnformatted('default_rounding_mode')),
			allowVisitorOverride: $rawVisitorOverride === null ? true : (bool) $rawVisitorOverride,
			visitorCookieName: CurrencyEntryGuard::normalizeVisitorCookieName($item->getUnformatted('visitor_cookie_name'), true, true),
			visitorCookieDays: CurrencyEntryGuard::normalizeVisitorCookieDays($item->getUnformatted('visitor_cookie_days')),
			historyRetentionDays: CurrencyEntryGuard::normalizeHistoryRetentionDays($item->getUnformatted('history_retention_days')),
			lastSyncAt: trim((string) $item->getUnformatted('last_sync_at')),
			lastSyncProvider: trim((string) $item->getUnformatted('last_sync_provider')),
			lastSyncStatus: trim((string) $item->getUnformatted('last_sync_status')),
		);
	}
}
