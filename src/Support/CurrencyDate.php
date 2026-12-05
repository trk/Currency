<?php

declare(strict_types=1);

namespace Totoglu\Currency\Support;

/**
 * Shared ISO calendar date (`YYYY-MM-DD`) validation and normalization helpers.
 */
final class CurrencyDate
{
	public static function isValid(string $date): bool
	{
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $matches) !== 1) {
			return false;
		}

		return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
	}

	public static function normalize(string $date): string
	{
		$trimmed = trim($date);
		if (!self::isValid($trimmed)) {
			throw new \InvalidArgumentException("Invalid effective date '{$date}'; expected YYYY-MM-DD.");
		}

		return $trimmed;
	}

	public static function resolveOrToday(?string $date = null): string
	{
		if ($date === null || trim($date) === '') {
			return date('Y-m-d');
		}

		return self::normalize($date);
	}
}
