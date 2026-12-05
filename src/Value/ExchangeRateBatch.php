<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

/**
 * Normalized exchange rate feed batch returned by `ExchangeRateProviderInterface::fetchRates()`.
 */
final readonly class ExchangeRateBatch
{
	/**
	 * @param array<string, string> $rates Uppercase ISO 4217 quote currency code => positive decimal rate relative to `$baseCurrency`
	 */
	public function __construct(
		public string $provider,
		public string $baseCurrency,
		public string $effectiveDate,
		public array $rates,
	) {
	}

	public function rateFor(string $quoteCurrency): ?string
	{
		$upper = strtoupper(trim($quoteCurrency));

		return $this->rates[$upper] ?? null;
	}
}
