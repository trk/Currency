<?php

declare(strict_types=1);

namespace Totoglu\Currency\Domain;

/**
 * Supported rounding strategies for monetary arithmetic, currency conversion, and cash increments.
 */
enum RoundingMode: string
{
	case HalfUp = 'half_up';
	case HalfEven = 'half_even';
	case HalfDown = 'half_down';
	case Ceil = 'ceil';
	case Floor = 'floor';

	/**
	 * Resolve a `RoundingMode` case from string input with safe fallback to `HalfUp`.
	 */
	public static function fromString(string $value, self $default = self::HalfUp): self
	{
		$normalized = strtolower(trim($value));

		return self::tryFrom($normalized) ?? $default;
	}
}
