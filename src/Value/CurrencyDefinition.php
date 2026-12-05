<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

/**
 * Immutable snapshot of a configured currency record from `currency-currencies`.
 */
final readonly class CurrencyDefinition implements \Stringable
{
	public function __construct(
		public string $id,
		public string $code,
		public string $title,
		public string $symbol,
		public int $minorUnits,
		public string $exchangeRate,
		public string $spreadPercent,
		public int $roundingIncrement,
		public string $rateSource,
		public bool $isBase,
		public bool $isActive,
		public int $sortOrder,
	) {
	}

	/**
	 * @return array{
	 *     id: string,
	 *     code: string,
	 *     title: string,
	 *     symbol: string,
	 *     minorUnits: int,
	 *     exchangeRate: string,
	 *     spreadPercent: string,
	 *     roundingIncrement: int,
	 *     rateSource: string,
	 *     isBase: bool,
	 *     isActive: bool,
	 *     sortOrder: int
	 * }
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'code' => $this->code,
			'title' => $this->title,
			'symbol' => $this->symbol,
			'minorUnits' => $this->minorUnits,
			'exchangeRate' => $this->exchangeRate,
			'spreadPercent' => $this->spreadPercent,
			'roundingIncrement' => $this->roundingIncrement,
			'rateSource' => $this->rateSource,
			'isBase' => $this->isBase,
			'isActive' => $this->isActive,
			'sortOrder' => $this->sortOrder,
		];
	}

	public function __toString(): string
	{
		return $this->code;
	}
}
