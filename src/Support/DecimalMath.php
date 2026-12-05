<?php

declare(strict_types=1);

namespace Totoglu\Currency\Support;

use Totoglu\Currency\Domain\RoundingMode;

/**
 * Arbitrary-precision decimal and rational arithmetic helpers backed by integer string math.
 *
 * Eliminates IEEE-754 floating-point drift across monetary parsing, conversion rates,
 * spreads, percentages, allocations, and rounding modes.
 */
final class DecimalMath
{
	private const int MAX_DECIMAL_EXPONENT = 100;
	private const int MAX_DECIMAL_DIGITS = 128;
	private const int MAX_POW10 = 256;

	/**
	 * Parse a decimal or scientific-notation input into normalized unsigned digits, sign, and scale.
	 *
	 * @return array{sign: int, digits: numeric-string, scale: int}
	 */
	public static function parseDecimal(string|int|float $value): array
	{
		if (is_int($value)) {
			if ($value < 0) {
				$raw = substr((string) $value, 1);

				return [
					'sign' => -1,
					'digits' => self::stripLeadingZeros($raw),
					'scale' => 0,
				];
			}

			return [
				'sign' => 1,
				'digits' => self::stripLeadingZeros((string) $value),
				'scale' => 0,
			];
		}

		if (is_float($value)) {
			if (!is_finite($value)) {
				throw new \InvalidArgumentException('Non-finite float values cannot be represented as exact decimals.');
			}
			$str = (string) $value;
		} else {
			$str = trim($value);
		}

		if ($str === '') {
			throw new \InvalidArgumentException('Decimal value cannot be empty.');
		}

		if (preg_match('/^([+-])?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $str, $m) !== 1) {
			throw new \InvalidArgumentException("Invalid decimal representation '{$str}'.");
		}

		$sign = (($m[1] ?? '') === '-') ? -1 : 1;
		$intPart = ($m[2] ?? '') !== '' ? $m[2] : '0';
		$fracPart = ($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '');
		if ((strlen($intPart) + strlen($fracPart)) > self::MAX_DECIMAL_DIGITS) {
			throw new \InvalidArgumentException('Decimal precision exceeds supported digit bounds.');
		}

		$exp = 0;
		if (($m[5] ?? '') !== '') {
			$expRaw = $m[5];
			$expDigits = ltrim($expRaw, '+-0');
			if (strlen($expDigits) > 3) {
				throw new \InvalidArgumentException('Decimal exponent exceeds supported bounds.');
			}
			$exp = (int) $expRaw;
			if (abs($exp) > self::MAX_DECIMAL_EXPONENT) {
				throw new \InvalidArgumentException('Decimal exponent exceeds supported bounds.');
			}
		}

		$combined = $intPart . $fracPart;
		$scale = strlen($fracPart);

		if ($exp > 0) {
			if ($exp >= $scale) {
				$shiftRight = $exp - $scale;
				if ($shiftRight > self::MAX_POW10) {
					throw new \InvalidArgumentException('Decimal exponent exceeds supported bounds.');
				}
				$combined .= str_repeat('0', $shiftRight);
				$scale = 0;
			} else {
				$scale -= $exp;
			}
		} elseif ($exp < 0) {
			$scale += abs($exp);
		}

		if ($scale > self::MAX_POW10) {
			throw new \InvalidArgumentException('Decimal scale exceeds supported bounds.');
		}

		// Trim insignificant trailing fractional zeros while keeping integer zero intact
		while ($scale > 0 && str_ends_with($combined, '0')) {
			$combined = substr($combined, 0, -1);
			$scale--;
		}

		$digits = self::stripLeadingZeros($combined);
		if ($digits === '0') {
			return [
				'sign' => 1,
				'digits' => '0',
				'scale' => 0,
			];
		}

		return [
			'sign' => $sign,
			'digits' => $digits,
			'scale' => $scale,
		];
	}

	/**
	 * Convert a parsed or raw decimal string into a fixed-scale formatted string.
	 */
	public static function toFixed(
		string|int|float $value,
		int $scale = 8,
		RoundingMode $mode = RoundingMode::HalfUp,
	): string {
		if ($scale < 0 || $scale > 18) {
			throw new \InvalidArgumentException("Scale {$scale} out of supported range [0..18].");
		}

		$parsed = self::parseDecimal($value);
		if ($parsed['digits'] === '0') {
			return $scale === 0 ? '0' : '0.' . str_repeat('0', $scale);
		}

		$signedDigits = self::asNumericString(($parsed['sign'] < 0 ? '-' : '') . $parsed['digits']);
		$diff = $scale - $parsed['scale'];

		if ($diff >= 0) {
			$scaled = self::scaleByPow10($signedDigits, $diff);
		} else {
			$den = self::pow10(abs($diff));
			$scaled = self::roundBigIntDivision($signedDigits, $den, $mode);
		}

		return self::formatScaledInt($scaled, $scale);
	}

	/**
	 * Scale a major decimal value to exact integer minor units.
	 */
	public static function majorToMinor(
		string|int $major,
		int $minorUnits,
		?RoundingMode $roundingMode = null,
	): int {
		if ($minorUnits < 0 || $minorUnits > 8) {
			throw new \InvalidArgumentException("Minor units {$minorUnits} out of supported range [0..8].");
		}

		$parsed = self::parseDecimal($major);
		if ($parsed['digits'] === '0') {
			return 0;
		}

		if ($roundingMode === null && $parsed['scale'] > $minorUnits) {
			throw new \InvalidArgumentException(
				sprintf("Major amount '%s' exceeds precision of %d decimal places.", (string) $major, $minorUnits)
			);
		}

		$signedDigits = self::asNumericString(($parsed['sign'] < 0 ? '-' : '') . $parsed['digits']);
		$diff = $minorUnits - $parsed['scale'];

		if ($diff >= 0) {
			$scaled = self::scaleByPow10($signedDigits, $diff);
		} else {
			$den = self::pow10(abs($diff));
			$scaled = self::roundBigIntDivision($signedDigits, $den, $roundingMode ?? RoundingMode::HalfUp);
		}

		return self::toSafeInt($scaled);
	}

	/**
	 * Multiply an integer minor amount by a decimal factor and round back to minor units.
	 */
	public static function multiplyMinor(
		int $amountMinor,
		string|int|float $factor,
		RoundingMode $mode = RoundingMode::HalfUp,
	): int {
		if ($amountMinor === 0) {
			self::parseDecimal($factor);

			return 0;
		}

		$parsed = self::parseDecimal($factor);
		if ($parsed['digits'] === '0') {
			return 0;
		}

		$signedAmount = self::asNumericString((string) $amountMinor);
		$signedFactorDigits = self::asNumericString(($parsed['sign'] < 0 ? '-' : '') . $parsed['digits']);
		$num = self::asNumericString(bcmul($signedAmount, $signedFactorDigits, 0));
		$den = self::pow10($parsed['scale']);
		$rounded = self::roundBigIntDivision($num, $den, $mode);

		return self::toSafeInt($rounded);
	}

	/**
	 * Convert minor units between currencies using an exact FX rate string.
	 */
	public static function convertMinor(
		int $amountMinor,
		int $fromMinorUnits,
		int $toMinorUnits,
		string $fxRate,
		RoundingMode $mode = RoundingMode::HalfUp,
	): int {
		if ($fromMinorUnits < 0 || $fromMinorUnits > 8 || $toMinorUnits < 0 || $toMinorUnits > 8) {
			throw new \InvalidArgumentException(
				"Minor units out of supported range [0..8] ({$fromMinorUnits} -> {$toMinorUnits})."
			);
		}

		if ($amountMinor === 0) {
			$parsedRate = self::parseDecimal($fxRate);
			if ($parsedRate['sign'] < 0 || $parsedRate['digits'] === '0') {
				throw new \InvalidArgumentException("Exchange rate '{$fxRate}' must be positive.");
			}

			return 0;
		}

		$parsed = self::parseDecimal($fxRate);
		if ($parsed['sign'] < 0 || $parsed['digits'] === '0') {
			throw new \InvalidArgumentException("Exchange rate '{$fxRate}' must be positive.");
		}

		$signedAmount = self::asNumericString((string) $amountMinor);
		$num = self::asNumericString(bcmul($signedAmount, $parsed['digits'], 0));
		$unitShift = $toMinorUnits - $fromMinorUnits;

		if ($unitShift > 0) {
			$num = self::scaleByPow10($num, $unitShift);
			$denPow = $parsed['scale'];
		} else {
			$denPow = $parsed['scale'] + abs($unitShift);
		}

		$den = self::pow10($denPow);
		$rounded = self::roundBigIntDivision($num, $den, $mode);

		return self::toSafeInt($rounded);
	}

	/**
	 * Multiply two decimal strings and round to `$resultScale`.
	 */
	public static function multiply(
		string|int|float $a,
		string|int|float $b,
		int $resultScale = 8,
		RoundingMode $mode = RoundingMode::HalfUp,
	): string {
		if ($resultScale < 0 || $resultScale > 18) {
			throw new \InvalidArgumentException("Scale {$resultScale} out of supported range [0..18].");
		}

		$pa = self::parseDecimal($a);
		$pb = self::parseDecimal($b);
		if ($pa['digits'] === '0' || $pb['digits'] === '0') {
			return self::formatScaledInt('0', $resultScale);
		}

		$sign = $pa['sign'] * $pb['sign'];
		$prod = self::asNumericString(bcmul($pa['digits'], $pb['digits'], 0));
		if ($sign < 0) {
			$prod = self::asNumericString('-' . $prod);
		}

		$totalScale = $pa['scale'] + $pb['scale'];
		$shift = $resultScale - $totalScale;

		if ($shift >= 0) {
			$scaled = self::scaleByPow10($prod, $shift);
		} else {
			$scaled = self::roundBigIntDivision($prod, self::pow10(abs($shift)), $mode);
		}

		return self::formatScaledInt($scaled, $resultScale);
	}

	/**
	 * Divide `$dividend` by `$divisor` and round to `$resultScale`.
	 */
	public static function divide(
		string|int|float $dividend,
		string|int|float $divisor,
		int $resultScale = 8,
		RoundingMode $mode = RoundingMode::HalfUp,
	): string {
		if ($resultScale < 0 || $resultScale > 18) {
			throw new \InvalidArgumentException("Scale {$resultScale} out of supported range [0..18].");
		}

		$pa = self::parseDecimal($dividend);
		$pb = self::parseDecimal($divisor);
		if ($pb['digits'] === '0') {
			throw new \InvalidArgumentException('Division by zero in DecimalMath::divide().');
		}
		if ($pa['digits'] === '0') {
			return self::formatScaledInt('0', $resultScale);
		}

		$sign = $pa['sign'] * $pb['sign'];
		$shift = $resultScale + $pb['scale'] - $pa['scale'];
		$num = $pa['digits'];
		$den = $pb['digits'];

		if ($shift >= 0) {
			$num = self::scaleByPow10($num, $shift);
		} else {
			$den = self::scaleByPow10($den, abs($shift));
		}

		if ($sign < 0) {
			$num = self::asNumericString('-' . $num);
		}

		$rounded = self::roundBigIntDivision($num, $den, $mode);

		return self::formatScaledInt($rounded, $resultScale);
	}

	/**
	 * Format an integer minor amount into an exact major decimal string without float casting.
	 */
	public static function formatMinorAsMajor(int $amountMinor, int $minorUnits): string
	{
		if ($minorUnits < 0 || $minorUnits > 8) {
			throw new \InvalidArgumentException("Minor units {$minorUnits} out of supported range [0..8].");
		}

		return self::formatScaledInt(self::asNumericString((string) $amountMinor), $minorUnits);
	}

	/**
	 * Perform exact integer division `$numerator / $denominator` (`$denominator > 0`) rounded by `$mode`.
	 *
	 * @param numeric-string $numerator
	 * @param numeric-string $denominator
	 * @return numeric-string
	 */
	public static function roundBigIntDivision(
		string $numerator,
		string $denominator,
		RoundingMode $mode = RoundingMode::HalfUp,
	): string {
		if (bccomp($denominator, '0', 0) <= 0) {
			throw new \InvalidArgumentException('Denominator must be strictly positive.');
		}
		if (bccomp($numerator, '0', 0) === 0) {
			return '0';
		}

		$isNeg = str_starts_with($numerator, '-');
		$absNum = self::asNumericString($isNeg ? substr($numerator, 1) : $numerator);

		$quot = self::asNumericString(bcdiv($absNum, $denominator, 0));
		$rem = self::asNumericString(bcmod($absNum, $denominator, 0));

		if ($rem !== '0') {
			$twiceRem = self::asNumericString(bcmul($rem, '2', 0));
			$cmp = bccomp($twiceRem, $denominator, 0);
			$lastDigit = (int) substr($quot, -1);

			$incrementAbs = match ($mode) {
				RoundingMode::HalfUp => $cmp >= 0,
				RoundingMode::HalfDown => $cmp > 0,
				RoundingMode::HalfEven => $cmp > 0 || ($cmp === 0 && ($lastDigit % 2) === 1),
				RoundingMode::Ceil => !$isNeg,
				RoundingMode::Floor => $isNeg,
			};

			if ($incrementAbs) {
				$quot = self::asNumericString(bcadd($quot, '1', 0));
			}
		}

		if ($quot === '0') {
			return '0';
		}

		return self::asNumericString(($isNeg ? '-' : '') . $quot);
	}

	/**
	 * Compare two decimal numbers (`-1`, `0`, or `1`).
	 */
	public static function compare(string|int|float $a, string|int|float $b): int
	{
		$pa = self::parseDecimal($a);
		$pb = self::parseDecimal($b);

		$aZero = $pa['digits'] === '0';
		$bZero = $pb['digits'] === '0';
		if ($aZero && $bZero) {
			return 0;
		}
		if ($aZero) {
			return $pb['sign'] > 0 ? -1 : 1;
		}
		if ($bZero) {
			return $pa['sign'] > 0 ? 1 : -1;
		}
		if ($pa['sign'] !== $pb['sign']) {
			return $pa['sign'] <=> $pb['sign'];
		}

		$maxScale = max($pa['scale'], $pb['scale']);
		$sa = self::scaleByPow10($pa['digits'], $maxScale - $pa['scale']);
		$sb = self::scaleByPow10($pb['digits'], $maxScale - $pb['scale']);
		$cmp = bccomp($sa, $sb, 0);

		return $pa['sign'] < 0 ? -$cmp : $cmp;
	}

	/**
	 * Convert a scaled integer string into an integer with 64-bit bounds verification.
	 *
	 * @param numeric-string $value
	 */
	public static function toSafeInt(string $value): int
	{
		$minStr = self::asNumericString((string) PHP_INT_MIN);
		$maxStr = self::asNumericString((string) PHP_INT_MAX);

		if (bccomp($value, $minStr, 0) < 0 || bccomp($value, $maxStr, 0) > 0) {
			throw new \OverflowException("Monetary value '{$value}' exceeds 64-bit integer minor bounds.");
		}

		return (int) $value;
	}

	/**
	 * @param numeric-string $digits
	 * @return numeric-string
	 */
	public static function scaleByPow10(string $digits, int $power): string
	{
		if ($power > self::MAX_POW10) {
			throw new \InvalidArgumentException("Power of 10 exponent {$power} exceeds supported bounds.");
		}
		if ($power <= 0 || bccomp($digits, '0', 0) === 0) {
			return $digits;
		}

		return self::asNumericString($digits . str_repeat('0', $power));
	}

	/**
	 * @return numeric-string
	 */
	public static function pow10(int $power): string
	{
		if ($power > self::MAX_POW10) {
			throw new \InvalidArgumentException("Power of 10 exponent {$power} exceeds supported bounds.");
		}
		if ($power <= 0) {
			return '1';
		}

		return self::asNumericString('1' . str_repeat('0', $power));
	}

	/**
	 * @param numeric-string $scaledInt
	 */
	public static function formatScaledInt(string $scaledInt, int $scale): string
	{
		if ($scale < 0) {
			throw new \InvalidArgumentException("Scale {$scale} cannot be negative.");
		}
		if ($scale === 0) {
			return $scaledInt === '-0' ? '0' : $scaledInt;
		}

		$isNeg = str_starts_with($scaledInt, '-');
		$abs = $isNeg ? substr($scaledInt, 1) : $scaledInt;
		$padded = str_pad($abs, $scale + 1, '0', STR_PAD_LEFT);
		$intPart = substr($padded, 0, -$scale);
		$fracPart = substr($padded, -$scale);
		$prefix = ($isNeg && trim($abs, '0') !== '') ? '-' : '';

		return $prefix . $intPart . '.' . $fracPart;
	}

	/**
	 * @return numeric-string
	 */
	private static function stripLeadingZeros(string $digits): string
	{
		$trimmed = ltrim($digits, '0');

		return self::asNumericString($trimmed === '' ? '0' : $trimmed);
	}

	/**
	 * Narrow a validated numeric string for PHPStan Level 8 `bcmath` calls.
	 *
	 * @return numeric-string
	 */
	public static function asNumericString(string $value): string
	{
		if (!is_numeric($value)) {
			throw new \InvalidArgumentException("Expected numeric string, got '{$value}'.");
		}

		return $value;
	}
}
