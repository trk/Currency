<?php

declare(strict_types=1);

namespace Totoglu\Currency\Contract;

use Totoglu\Currency\Value\ExchangeRateBatch;

/**
 * Pluggable exchange rate feed adapter contract (`manual`, `tcmb`, `ecb`, or custom extensions).
 */
interface ExchangeRateProviderInterface
{
	public function key(): string;

	public function label(): string;

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch;
}
