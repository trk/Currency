<?php

declare(strict_types=1);

namespace Totoglu\Currency\Provider;

use ProcessWire\Wire;
use ProcessWire\Entries;
use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyDate;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\Money;
use Totoglu\Entries\Entity\EntryItem;

/**
 * Manual exchange rate provider reading stored currency rates from `currency-currencies`.
 */
final class ManualProvider extends Wire implements ExchangeRateProviderInterface
{
	public function __construct(
		private readonly ?Entries $entries = null,
	) {
		parent::__construct();
	}

	public function key(): string
	{
		return 'manual';
	}

	public function label(): string
	{
		return $this->_('Manual Rates');
	}

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
	{
		$targetBase = Money::normalizeCurrencyCode($baseCurrency);
		$effectiveDate = CurrencyDate::resolveOrToday($date);

		$entries = $this->entries ?? Entries::requireInstance($this);
		CurrencyBlueprints::register($entries);

		$storedRates = [];
		$storedBase = '';
		$items = $entries->find('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', sort=sort_order, limit=500');

		foreach ($items as $item) {
			if (!$item instanceof EntryItem || $item->isNull() || $item->isTrash() || !$item->isPublished()) {
				continue;
			}
			$code = strtoupper(trim((string) $item->getUnformatted('code')));
			if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
				continue;
			}
			$isBase = (bool) $item->getUnformatted('is_base');
			if ($isBase) {
				$storedBase = $code;
				$storedRates[$code] = '1.00000000';
				continue;
			}
			$rawRate = trim((string) $item->getUnformatted('exchange_rate'));
			if ($rawRate === '') {
				continue;
			}
			try {
				$fixed = DecimalMath::toFixed($rawRate, 8, RoundingMode::HalfUp);
			} catch (\InvalidArgumentException) {
				continue;
			}
			if (DecimalMath::compare($fixed, '0') > 0) {
				$storedRates[$code] = $fixed;
			}
		}

		if ($storedRates === []) {
			return new ExchangeRateBatch(
				provider: $this->key(),
				baseCurrency: $targetBase,
				effectiveDate: $effectiveDate,
				rates: [$targetBase => '1.00000000'],
			);
		}

		$sourceBase = $storedBase !== '' ? $storedBase : $targetBase;
		if (!isset($storedRates[$sourceBase])) {
			$storedRates[$sourceBase] = '1.00000000';
		}

		if ($sourceBase === $targetBase) {
			$rebased = $storedRates;
		} else {
			if (!isset($storedRates[$targetBase])) {
				throw new \RuntimeException("Target base currency '{$targetBase}' is not configured in manual rates.");
			}
			$divisor = $storedRates[$targetBase];
			$rebased = [];
			foreach ($storedRates as $code => $rate) {
				$rebased[$code] = $code === $targetBase
					? '1.00000000'
					: DecimalMath::divide($rate, $divisor, 8, RoundingMode::HalfUp);
			}
		}

		ksort($rebased);

		return new ExchangeRateBatch(
			provider: $this->key(),
			baseCurrency: $targetBase,
			effectiveDate: $effectiveDate,
			rates: $rebased,
		);
	}
}
