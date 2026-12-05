<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

/**
 * Immutable summary returned by `CurrencyConverter::syncRates()`.
 */
final readonly class SyncResult
{
	/**
	 * @param list<string> $skippedCodes
	 * @param array<string, string> $rates
	 */
	public function __construct(
		public string $provider,
		public string $baseCurrency,
		public string $effectiveDate,
		public int $updatedCount,
		public int $historyCount,
		public array $skippedCodes = [],
		public array $rates = [],
		public string $syncedAt = '',
	) {
	}

	/**
	 * @return array{
	 *     provider: string,
	 *     baseCurrency: string,
	 *     effectiveDate: string,
	 *     updatedCount: int,
	 *     historyCount: int,
	 *     skippedCodes: list<string>,
	 *     rates: array<string, string>,
	 *     syncedAt: string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'provider' => $this->provider,
			'baseCurrency' => $this->baseCurrency,
			'effectiveDate' => $this->effectiveDate,
			'updatedCount' => $this->updatedCount,
			'historyCount' => $this->historyCount,
			'skippedCodes' => $this->skippedCodes,
			'rates' => $this->rates,
			'syncedAt' => $this->syncedAt,
		];
	}
}
