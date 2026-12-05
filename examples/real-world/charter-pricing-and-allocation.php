<?php declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Value\Money;

/**
 * Aegean Voyages — Exact Charter Pricing, Allocation & Multi-Currency Conversion.
 *
 * Demonstrates integer minor-unit arithmetic, largest-remainder allocation
 * (deposit vs. final balance), cash-increment rounding, spot/historical FX
 * conversion, and locale-aware formatting.
 */
$currency = Currency::requireInstance($wire);

// 1. Construct exact Money values (never pass float to fromMajor())
$baseCharter = Money::fromMajor('14700.00', 'EUR');
$apaProvisioning = $baseCharter->percentage('30', RoundingMode::HalfUp);
$charterSubtotal = $baseCharter->add($apaProvisioning);

// 2. Allocate exact minor units across 30% deposit and 70% balance (zero cent loss)
[$depositEur, $balanceEur] = $charterSubtotal->allocate([30, 70]);

// 3. Apply 500 minor-unit (5.00 EUR) cash-rounding increment for display quotes
$roundedQuote = $depositEur->applyIncrement(500, RoundingMode::HalfUp);

// 4. Convert to visitor currency with spread applied and fetch historical rate
$usdConversion = $currency->convert($charterSubtotal, 'USD', date: null, applySpread: true);
$historicalRate = $currency->exchangeRate('EUR', 'TRY', date: '2026-06-01', applySpread: false);

// 5. Format in locale-aware, accounting, and ISO-code styles
$formattedEn = $currency->format($usdConversion->converted, 'en_US', ['show_code' => true]);
$formattedCredit = $currency->format($depositEur->negate(), 'en_US', ['accounting' => true]);
$formattedCustom = $currency->format($balanceEur, 'de_DE', ['symbol_override' => 'EUR ', 'show_symbol' => true]);
