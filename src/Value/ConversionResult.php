<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

/**
 * Immutable currency conversion outcome carrying exact Money values and applied FX metadata.
 */
final readonly class ConversionResult
{
	public function __construct(
		public Money $original,
		public Money $converted,
		public string $fxRate,
		public string $provider,
		public string $effectiveDate,
		public bool $spreadApplied,
	) {
	}

	/**
	 * @return array{
	 *     original: array{amountMinor: int, amountMajor: string, currency: string, minorUnits: int},
	 *     converted: array{amountMinor: int, amountMajor: string, currency: string, minorUnits: int},
	 *     fxRate: string,
	 *     provider: string,
	 *     effectiveDate: string,
	 *     spreadApplied: bool
	 * }
	 */
	public function toArray(): array
	{
		return [
			'original' => $this->original->toArray(),
			'converted' => $this->converted->toArray(),
			'fxRate' => $this->fxRate,
			'provider' => $this->provider,
			'effectiveDate' => $this->effectiveDate,
			'spreadApplied' => $this->spreadApplied,
		];
	}
}
