<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

use Totoglu\React\Support\IntlCatalog;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Support\DecimalMath;

/**
 * Immutable monetary value object storing exact integer minor units alongside ISO 4217 currency code and scale.
 */
final readonly class Money
{
	public int $amountMinor;
	public string $currency;
	public int $minorUnits;

	private function __construct(int $amountMinor, string $currency, int $minorUnits)
	{
		$normCurrency = self::normalizeCurrencyCode($currency);
		if ($minorUnits < 0 || $minorUnits > 8) {
			throw new \InvalidArgumentException("Minor units {$minorUnits} out of supported range [0..8].");
		}

		$this->amountMinor = $amountMinor;
		$this->currency = $normCurrency;
		$this->minorUnits = $minorUnits;
	}

	/**
	 * Construct `Money` from exact integer minor units (e.g., `1999` for `19.99 EUR` or `1000` for `1000 JPY`).
	 */
	public static function fromMinor(int $minor, string $currency, ?int $minorUnits = null): self
	{
		$norm = self::normalizeCurrencyCode($currency);
		$resolvedUnits = $minorUnits ?? IntlCatalog::currencyMinorUnits($norm);

		return new self($minor, $norm, $resolvedUnits);
	}

	/**
	 * Construct `Money` from an exact major decimal string or integer without float conversion.
	 */
	public static function fromMajor(
		string|int $major,
		string $currency,
		?int $minorUnits = null,
		?RoundingMode $roundingMode = null,
	): self {
		$norm = self::normalizeCurrencyCode($currency);
		$resolvedUnits = $minorUnits ?? IntlCatalog::currencyMinorUnits($norm);
		$minor = DecimalMath::majorToMinor($major, $resolvedUnits, $roundingMode);

		return new self($minor, $norm, $resolvedUnits);
	}

	/**
	 * Construct a zero-amount `Money` instance for `$currency`.
	 */
	public static function zero(string $currency, ?int $minorUnits = null): self
	{
		return self::fromMinor(0, $currency, $minorUnits);
	}

	public function add(self $other): self
	{
		$this->assertSameCurrency($other);
		$sum = DecimalMath::asNumericString(bcadd(
			DecimalMath::asNumericString((string) $this->amountMinor),
			DecimalMath::asNumericString((string) $other->amountMinor),
			0
		));

		return new self(DecimalMath::toSafeInt($sum), $this->currency, $this->minorUnits);
	}

	public function subtract(self $other): self
	{
		$this->assertSameCurrency($other);
		$diff = DecimalMath::asNumericString(bcsub(
			DecimalMath::asNumericString((string) $this->amountMinor),
			DecimalMath::asNumericString((string) $other->amountMinor),
			0
		));

		return new self(DecimalMath::toSafeInt($diff), $this->currency, $this->minorUnits);
	}

	public function multiply(string|int|float $factor, RoundingMode $mode = RoundingMode::HalfUp): self
	{
		$minor = DecimalMath::multiplyMinor($this->amountMinor, $factor, $mode);

		return new self($minor, $this->currency, $this->minorUnits);
	}

	/**
	 * Calculate `$percent`% of this monetary amount (e.g., `percentage('18')` or `percentage(2.5)`).
	 */
	public function percentage(string|int|float $percent, RoundingMode $mode = RoundingMode::HalfUp): self
	{
		$parsed = DecimalMath::parseDecimal($percent);
		if ($parsed['digits'] === '0') {
			return self::zero($this->currency, $this->minorUnits);
		}

		$signedAmount = DecimalMath::asNumericString((string) $this->amountMinor);
		$signedDigits = DecimalMath::asNumericString(($parsed['sign'] < 0 ? '-' : '') . $parsed['digits']);
		$num = DecimalMath::asNumericString(bcmul($signedAmount, $signedDigits, 0));
		$den = DecimalMath::pow10($parsed['scale'] + 2);
		$rounded = DecimalMath::roundBigIntDivision($num, $den, $mode);

		return new self(DecimalMath::toSafeInt($rounded), $this->currency, $this->minorUnits);
	}

	/**
	 * Distribute this monetary amount across `$ratios` using largest-remainder allocation,
	 * guaranteeing `sum($parts) === $this->amountMinor` with zero lost minor units.
	 *
	 * @param array<int|string, int|float|string> $ratios
	 * @return list<self>
	 */
	public function allocate(array $ratios): array
	{
		if ($ratios === []) {
			throw new \InvalidArgumentException('Allocation ratios cannot be empty.');
		}

		$parsedWeights = [];
		$maxScale = 0;
		foreach ($ratios as $ratio) {
			$parsed = DecimalMath::parseDecimal($ratio);
			if ($parsed['sign'] < 0) {
				throw new \InvalidArgumentException('Allocation ratios cannot be negative.');
			}
			$parsedWeights[] = $parsed;
			if ($parsed['scale'] > $maxScale) {
				$maxScale = $parsed['scale'];
			}
		}

		/** @var list<numeric-string> $intWeights */
		$intWeights = [];
		$totalWeight = DecimalMath::asNumericString('0');
		foreach ($parsedWeights as $parsed) {
			$scaled = DecimalMath::scaleByPow10($parsed['digits'], $maxScale - $parsed['scale']);
			$intWeights[] = $scaled;
			$totalWeight = DecimalMath::asNumericString(bcadd($totalWeight, $scaled, 0));
		}

		if (bccomp($totalWeight, '0', 0) <= 0) {
			throw new \InvalidArgumentException('Sum of allocation ratios must be strictly positive.');
		}

		if ($this->amountMinor === 0) {
			$zeros = [];
			foreach ($intWeights as $_) {
				$zeros[] = self::zero($this->currency, $this->minorUnits);
			}

			return $zeros;
		}

		$isNeg = $this->amountMinor < 0;
		$rawStr = (string) $this->amountMinor;
		$absAmount = DecimalMath::asNumericString(str_starts_with($rawStr, '-') ? substr($rawStr, 1) : $rawStr);

		/** @var list<numeric-string> $shares */
		$shares = [];
		/** @var list<array{index: int, rem: numeric-string}> $remainders */
		$remainders = [];
		$allocatedSum = DecimalMath::asNumericString('0');

		foreach ($intWeights as $idx => $weight) {
			$product = DecimalMath::asNumericString(bcmul($absAmount, $weight, 0));
			$baseShare = DecimalMath::asNumericString(bcdiv($product, $totalWeight, 0));
			$rem = DecimalMath::asNumericString(bcmod($product, $totalWeight, 0));
			$shares[] = $baseShare;
			$remainders[] = ['index' => $idx, 'rem' => $rem];
			$allocatedSum = DecimalMath::asNumericString(bcadd($allocatedSum, $baseShare, 0));
		}

		$leftover = DecimalMath::asNumericString(bcsub($absAmount, $allocatedSum, 0));
		usort($remainders, static function (array $a, array $b): int {
			$cmp = bccomp($b['rem'], $a['rem'], 0);
			if ($cmp !== 0) {
				return $cmp;
			}

			return $a['index'] <=> $b['index'];
		});

		$leftoverInt = DecimalMath::toSafeInt($leftover);
		for ($i = 0; $i < $leftoverInt; $i++) {
			$targetIdx = $remainders[$i]['index'];
			$shares[$targetIdx] = DecimalMath::asNumericString(bcadd($shares[$targetIdx], '1', 0));
		}

		$parts = [];
		foreach ($shares as $share) {
			$signedShare = ($isNeg && $share !== '0') ? DecimalMath::asNumericString('-' . $share) : $share;
			$parts[] = new self(DecimalMath::toSafeInt($signedShare), $this->currency, $this->minorUnits);
		}

		return $parts;
	}

	/**
	 * Round minor units to the nearest multiple of `$incrementMinor` (e.g. `5` for 0.05 CHF cash rounding).
	 */
	public function applyIncrement(int $incrementMinor, RoundingMode $mode = RoundingMode::HalfUp): self
	{
		if ($incrementMinor <= 0) {
			throw new \InvalidArgumentException('Rounding increment must be a positive integer.');
		}
		if ($incrementMinor === 1 || $this->amountMinor === 0) {
			return $this;
		}

		$incStr = DecimalMath::asNumericString((string) $incrementMinor);
		$units = DecimalMath::roundBigIntDivision(
			DecimalMath::asNumericString((string) $this->amountMinor),
			$incStr,
			$mode
		);
		$roundedMinor = DecimalMath::asNumericString(bcmul($units, $incStr, 0));

		return new self(DecimalMath::toSafeInt($roundedMinor), $this->currency, $this->minorUnits);
	}

	public function abs(): self
	{
		if ($this->amountMinor >= 0) {
			return $this;
		}

		return $this->negate();
	}

	public function negate(): self
	{
		if ($this->amountMinor === 0) {
			return $this;
		}

		$neg = DecimalMath::asNumericString(bcsub('0', DecimalMath::asNumericString((string) $this->amountMinor), 0));

		return new self(DecimalMath::toSafeInt($neg), $this->currency, $this->minorUnits);
	}

	public function compare(self $other): int
	{
		$this->assertSameCurrency($other);

		return $this->amountMinor <=> $other->amountMinor;
	}

	public function equals(self $other): bool
	{
		return $this->currency === $other->currency
			&& $this->minorUnits === $other->minorUnits
			&& $this->amountMinor === $other->amountMinor;
	}

	public function isZero(): bool
	{
		return $this->amountMinor === 0;
	}

	public function isPositive(): bool
	{
		return $this->amountMinor > 0;
	}

	public function isNegative(): bool
	{
		return $this->amountMinor < 0;
	}

	public function toMajorString(): string
	{
		return DecimalMath::formatMinorAsMajor($this->amountMinor, $this->minorUnits);
	}

	public function toDecimalFloat(): float
	{
		return (float) $this->toMajorString();
	}

	/**
	 * @return array{amountMinor: int, amountMajor: string, currency: string, minorUnits: int}
	 */
	public function toArray(): array
	{
		return [
			'amountMinor' => $this->amountMinor,
			'amountMajor' => $this->toMajorString(),
			'currency' => $this->currency,
			'minorUnits' => $this->minorUnits,
		];
	}

	private function assertSameCurrency(self $other): void
	{
		if ($this->currency !== $other->currency || $this->minorUnits !== $other->minorUnits) {
			throw new \InvalidArgumentException(sprintf(
				'Currency mismatch: cannot operate on %s (scale %d) and %s (scale %d).',
				$this->currency,
				$this->minorUnits,
				$other->currency,
				$other->minorUnits
			));
		}
	}

	public static function normalizeCurrencyCode(string $currency): string
	{
		$upper = strtoupper(trim($currency));
		if (preg_match('/^[A-Z]{3}$/', $upper) !== 1) {
			throw new \InvalidArgumentException("Invalid ISO 4217 currency code '{$currency}'.");
		}

		return $upper;
	}
}
