<?php

declare(strict_types=1);

namespace Totoglu\Currency\Storage;

use ProcessWire\Entries;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\React\Support\IntlCatalog;

/**
 * Idempotent starter currency and settings initializer for `Currency`.
 */
final class CurrencySeeds
{
	/**
	 * Ordered catalog of ECB + TCMB supported currencies.
	 * Starter entries (`EUR`, `USD`, `GBP`, `TRY`) are published by default; remaining currencies start unpublished.
	 *
	 * @var list<string>
	 */
	private const array CATALOG_CODES = [
		'EUR',
		'USD',
		'GBP',
		'TRY',
		'CHF',
		'JPY',
		'CAD',
		'AUD',
		'NZD',
		'SEK',
		'NOK',
		'DKK',
		'PLN',
		'CZK',
		'HUF',
		'RON',
		'BGN',
		'ISK',
		'CNY',
		'HKD',
		'SGD',
		'KRW',
		'INR',
		'IDR',
		'MYR',
		'PHP',
		'THB',
		'BRL',
		'MXN',
		'ZAR',
		'ILS',
		'SAR',
		'AED',
		'KWD',
		'QAR',
	];

	/**
	 * Initial exchange rates and sort positions for default published starter currencies.
	 *
	 * @var array<string, array{exchange_rate: string, is_base: int, sort_order: int}>
	 */
	private const array STARTER_DEFAULTS = [
		'EUR' => ['exchange_rate' => '1.00000000', 'is_base' => 1, 'sort_order' => 10],
		'USD' => ['exchange_rate' => '1.08540000', 'is_base' => 0, 'sort_order' => 20],
		'GBP' => ['exchange_rate' => '0.85420000', 'is_base' => 0, 'sort_order' => 30],
		'TRY' => ['exchange_rate' => '37.41500000', 'is_base' => 0, 'sort_order' => 40],
	];

	/**
	 * Seed default settings singleton and standard ECB + TCMB currency catalog.
	 *
	 * @return array{created: int, skipped: int}
	 */
	public static function seed(Entries $entries, bool $fillMissing = false): array
	{
		CurrencyBlueprints::register($entries);

		$settings = $entries->single(CurrencyBlueprints::TYPE_SETTINGS);
		if ($settings->isNew()) {
			$settings->of(false);
			$settings->status = EntryItem::STATUS_PUBLISHED;
			$settings->set('active_provider', 'ecb');
			$settings->set('tcmb_rate_type', 'forex_selling');
			$settings->set('auto_sync_enabled', 1);
			$settings->set('sync_interval_hours', 24);
			$settings->set('default_rounding_mode', 'half_up');
			$settings->set('allow_visitor_override', 1);
			$settings->set('visitor_cookie_name', 'pw_currency');
			$settings->set('visitor_cookie_days', 30);
			$settings->set('history_retention_days', 365);
			$entries->save($settings);
		}

		$existingCount = $entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=unpublished');
		if ($existingCount > 0 && !$fillMissing) {
			return ['created' => 0, 'skipped' => $existingCount];
		}

		$existingCodes = [];
		foreach ($entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', include=all, limit=500') as $existingItem) {
			if (!$existingItem instanceof EntryItem || $existingItem->isNull()) {
				continue;
			}
			$existingCode = strtoupper(trim((string) $existingItem->getUnformatted('code')));
			if ($existingCode !== '') {
				$existingCodes[$existingCode] = true;
			}
		}

		$created = 0;
		$skipped = 0;
		$extraSortOrder = 100;
		/** @var list<EntryItem> $toCreate */
		$toCreate = [];

		foreach (self::CATALOG_CODES as $code) {
			$isStarter = isset(self::STARTER_DEFAULTS[$code]);
			$sortOrder = $isStarter ? self::STARTER_DEFAULTS[$code]['sort_order'] : $extraSortOrder;
			if (!$isStarter) {
				$extraSortOrder += 10;
			}

			if (isset($existingCodes[$code])) {
				$skipped++;
				continue;
			}

			$title = IntlCatalog::currencyName($code);
			$symbol = IntlCatalog::currencySymbol($code);
			$minorUnits = IntlCatalog::currencyMinorUnits($code);

			$row = [
				'code' => $code,
				'title' => $title !== '' ? $title : $code,
				'symbol' => $symbol !== '' ? $symbol : $code,
				'minor_units' => $minorUnits,
				'exchange_rate' => $isStarter ? self::STARTER_DEFAULTS[$code]['exchange_rate'] : '1.00000000',
				'spread_percent' => '0.00',
				'rounding_increment' => $code === 'CHF' ? 5 : 1,
				'rate_source' => 'auto',
				'is_base' => ($existingCount === 0 && $isStarter) ? self::STARTER_DEFAULTS[$code]['is_base'] : 0,
				'sort_order' => $sortOrder,
			];

			$item = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, $row);
			$item->name = strtolower($code);
			$item->status = ($isStarter && ($existingCount === 0 || !$fillMissing))
				? EntryItem::STATUS_PUBLISHED
				: EntryItem::STATUS_UNPUBLISHED;
			$toCreate[] = $item;
			$created++;
		}

		if ($toCreate !== []) {
			$entries->saveMany($toCreate);
		}

		return ['created' => $created, 'skipped' => $skipped];
	}
}
