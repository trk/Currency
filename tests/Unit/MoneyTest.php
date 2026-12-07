<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Unit;

use ProcessWire\Currency;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\Money;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

test('parses exact major and minor decimal representations without float drift', function (): void {
	$eur = Money::fromMajor('19.99', 'eur');
	expect($eur->amountMinor)->toBe(1999)
		->and($eur->currency)->toBe('EUR')
		->and($eur->minorUnits)->toBe(2)
		->and($eur->toMajorString())->toBe('19.99')
		->and($eur->toDecimalFloat())->toBe(19.99);

	$neg = Money::fromMajor('-0.05', 'USD');
	expect($neg->amountMinor)->toBe(-5)
		->and($neg->isNegative())->toBeTrue()
		->and($neg->toMajorString())->toBe('-0.05');

	$half = Money::fromMajor('.5', 'GBP');
	expect($half->amountMinor)->toBe(50)
		->and($half->toMajorString())->toBe('0.50');

	$trailingZeros = Money::fromMajor('10.5000', 'EUR');
	expect($trailingZeros->amountMinor)->toBe(1050)
		->and($trailingZeros->toMajorString())->toBe('10.50');

	$jpy = Money::fromMajor('1250', 'JPY');
	expect($jpy->amountMinor)->toBe(1250)
		->and($jpy->minorUnits)->toBe(0)
		->and($jpy->toMajorString())->toBe('1250');

	$bhd = Money::fromMajor('12.345', 'BHD');
	expect($bhd->amountMinor)->toBe(12345)
		->and($bhd->minorUnits)->toBe(3)
		->and($bhd->toMajorString())->toBe('12.345');

	$zero = Money::zero('CHF');
	expect($zero->isZero())->toBeTrue()
		->and($zero->isPositive())->toBeFalse()
		->and($zero->isNegative())->toBeFalse()
		->and($zero->toMajorString())->toBe('0.00');

	// Reject precision beyond currency minor units unless explicit RoundingMode is passed
	expect(fn() => Money::fromMajor('10.125', 'EUR'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMajor('abc', 'EUR'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMinor(100, 'EU'))->toThrow(\InvalidArgumentException::class);

	$roundedExplicit = Money::fromMajor('10.125', 'EUR', null, RoundingMode::HalfEven);
	expect($roundedExplicit->amountMinor)->toBe(1012);
});

test('enforces currency and scale matching on arithmetic and comparison operations', function (): void {
	$a = Money::fromMajor('100.25', 'EUR');
	$b = Money::fromMajor('49.75', 'EUR');
	$usd = Money::fromMajor('50.00', 'USD');
	$customScale = Money::fromMinor(1000, 'EUR', 3);

	expect($a->add($b)->amountMinor)->toBe(15000)
		->and($a->subtract($b)->amountMinor)->toBe(5050)
		->and($a->compare($b))->toBe(1)
		->and($b->compare($a))->toBe(-1)
		->and($a->compare($a))->toBe(0)
		->and($a->equals(Money::fromMinor(10025, 'EUR')))->toBeTrue()
		->and($a->equals($usd))->toBeFalse()
		->and($a->negate()->amountMinor)->toBe(-10025)
		->and($a->negate()->abs()->amountMinor)->toBe(10025);

	expect(fn() => $a->add($usd))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $a->subtract($usd))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $a->compare($usd))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $a->add($customScale))->toThrow(\InvalidArgumentException::class);
});

test('supports multiply, percentage, applyIncrement, and all 5 rounding modes deterministically', function (): void {
	// 105 minor * 0.1 = 10.5 minor
	$base = Money::fromMinor(105, 'EUR');
	expect($base->multiply('0.1', RoundingMode::HalfUp)->amountMinor)->toBe(11)
		->and($base->multiply('0.1', RoundingMode::HalfEven)->amountMinor)->toBe(10)
		->and($base->multiply('0.1', RoundingMode::HalfDown)->amountMinor)->toBe(10)
		->and($base->multiply('0.1', RoundingMode::Ceil)->amountMinor)->toBe(11)
		->and($base->multiply('0.1', RoundingMode::Floor)->amountMinor)->toBe(10);

	// 115 minor * 0.1 = 11.5 minor (HalfEven rounds to 12)
	expect(Money::fromMinor(115, 'EUR')->multiply('0.1', RoundingMode::HalfEven)->amountMinor)->toBe(12);

	// Negative rounding symmetry (-105 * 0.1 = -10.5)
	$neg = Money::fromMinor(-105, 'EUR');
	expect($neg->multiply('0.1', RoundingMode::HalfUp)->amountMinor)->toBe(-11)
		->and($neg->multiply('0.1', RoundingMode::HalfEven)->amountMinor)->toBe(-10)
		->and($neg->multiply('0.1', RoundingMode::HalfDown)->amountMinor)->toBe(-10)
		->and($neg->multiply('0.1', RoundingMode::Ceil)->amountMinor)->toBe(-10)
		->and($neg->multiply('0.1', RoundingMode::Floor)->amountMinor)->toBe(-11);

	// Percentage (e.g. 19% VAT on 100.00 EUR, 2.5% fee on 10.00 EUR)
	expect(Money::fromMajor('100.00', 'EUR')->percentage('19')->amountMinor)->toBe(1900)
		->and(Money::fromMajor('10.00', 'EUR')->percentage(2.5)->amountMinor)->toBe(25)
		->and(Money::fromMajor('19.99', 'EUR')->percentage('18', RoundingMode::HalfUp)->amountMinor)->toBe(360);

	// Cash increment rounding (0.05 CHF = 5 minor units)
	expect(Money::fromMinor(103, 'CHF')->applyIncrement(5, RoundingMode::HalfUp)->amountMinor)->toBe(105)
		->and(Money::fromMinor(102, 'CHF')->applyIncrement(5, RoundingMode::HalfUp)->amountMinor)->toBe(100)
		->and(Money::fromMinor(103, 'CHF')->applyIncrement(5, RoundingMode::Floor)->amountMinor)->toBe(100)
		->and(Money::fromMinor(101, 'CHF')->applyIncrement(5, RoundingMode::Ceil)->amountMinor)->toBe(105)
		->and(Money::fromMinor(105, 'CHF')->applyIncrement(10, RoundingMode::HalfEven)->amountMinor)->toBe(100)
		->and(fn() => $base->applyIncrement(0))->toThrow(\InvalidArgumentException::class);
});

test('allocates amounts with largest-remainder distribution guaranteeing zero lost minor units', function (): void {
	// 1.00 EUR split 3 equal ways
	$parts = Money::fromMajor('1.00', 'EUR')->allocate([1, 1, 1]);
	expect(array_map(static fn(Money $m): int => $m->amountMinor, $parts))->toBe([34, 33, 33])
		->and(array_sum(array_map(static fn(Money $m): int => $m->amountMinor, $parts)))->toBe(100);

	// Negative split preserves exact sum
	$negParts = Money::fromMajor('-1.00', 'EUR')->allocate([1, 1, 1]);
	expect(array_map(static fn(Money $m): int => $m->amountMinor, $negParts))->toBe([-34, -33, -33])
		->and(array_sum(array_map(static fn(Money $m): int => $m->amountMinor, $negParts)))->toBe(-100);

	// Single penny distributed across weighted ratios
	$penny = Money::fromMinor(1, 'USD')->allocate([20, 50, 30]);
	expect(array_map(static fn(Money $m): int => $m->amountMinor, $penny))->toBe([0, 1, 0]);

	// Fractional decimal ratios across odd minor units
	$odd = Money::fromMajor('100.01', 'EUR')->allocate([0.333, 0.333, 0.334]);
	$oddSum = array_sum(array_map(static fn(Money $m): int => $m->amountMinor, $odd));
	expect($oddSum)->toBe(10001);

	// Zero amount returns matching count of zero Money objects
	$zeroParts = Money::zero('EUR')->allocate([1, 2, 3]);
	expect(count($zeroParts))->toBe(3)
		->and($zeroParts[0]->amountMinor)->toBe(0);

	expect(fn() => Money::fromMajor('10.00', 'EUR')->allocate([]))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMajor('10.00', 'EUR')->allocate([1, -1]))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMajor('10.00', 'EUR')->allocate([0, 0]))->toThrow(\InvalidArgumentException::class);
});

test('validates strict integer minor amounts on Currency::money(..., isMinor: true)', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');

	expect($currency->money(1999, 'EUR', true)->amountMinor)->toBe(1999)
		->and($currency->money('1999', 'EUR', true)->amountMinor)->toBe(1999)
		->and($currency->money('-250', 'EUR', true)->amountMinor)->toBe(-250)
		->and($currency->money('+45', 'EUR', true)->amountMinor)->toBe(45)
		->and($currency->money('0000', 'EUR', true)->amountMinor)->toBe(0)
		->and(fn() => $currency->money('19.99', 'EUR', true))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $currency->money('19,99', 'EUR', true))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $currency->money('abc', 'EUR', true))->toThrow(\InvalidArgumentException::class)
		->and(fn() => $currency->money('', 'EUR', true))->toThrow(\InvalidArgumentException::class);
});

test('bounds scientific exponents and compares arbitrary-precision decimals beyond 12 decimal places', function (): void {
	// Guard against memory exhaustion via huge scientific notation exponents or digit strings
	expect(fn() => DecimalMath::parseDecimal('1e999999999'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => DecimalMath::parseDecimal('1e-999999999'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMajor('1e101', 'EUR'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => Money::fromMajor('1e-101', 'EUR'))->toThrow(\InvalidArgumentException::class)
		->and(fn() => DecimalMath::parseDecimal(str_repeat('9', 129)))->toThrow(\InvalidArgumentException::class)
		->and(fn() => DecimalMath::pow10(257))->toThrow(\InvalidArgumentException::class)
		->and(fn() => DecimalMath::scaleByPow10('1', 257))->toThrow(\InvalidArgumentException::class);

	// Exact comparison beyond 12 decimal places (must not truncate/round tiny deltas to 0)
	expect(DecimalMath::compare('0.0000000000001', '0'))->toBe(1)
		->and(DecimalMath::compare('0', '0.0000000000001'))->toBe(-1)
		->and(DecimalMath::compare('1.2', '1.199999999999999'))->toBe(1)
		->and(DecimalMath::compare('-2', '-1'))->toBe(-1)
		->and(DecimalMath::compare('1.50000000000000', '1.5'))->toBe(0);
});

test('remains immune to global bcscale(), handles PHP_INT_MIN formatting, and enforces minor-unit bounds', function (): void {
	/** @var Currency $currency */
	$currency = wire('currency');

	bcscale(2);
	try {
		// Exact multiples with bcscale(2) must compute remainder '0', never '0.00'
		expect(DecimalMath::roundBigIntDivision('4', '2', RoundingMode::Ceil))->toBe('2')
			->and(DecimalMath::roundBigIntDivision('-4', '2', RoundingMode::Floor))->toBe('-2');

		$split = Money::fromMinor(200, 'EUR')->allocate([1, 1]);
		expect([$split[0]->amountMinor, $split[1]->amountMinor])->toBe([100, 100]);
	} finally {
		bcscale(0);
	}

	expect(static fn (): int => DecimalMath::convertMinor(100, 2, 9, '1.0'))->toThrow(\InvalidArgumentException::class)
		->and(static fn (): string => DecimalMath::formatScaledInt('100', -1))->toThrow(\InvalidArgumentException::class);

	// PHP_INT_MIN formatting (standard & accounting) never throws on abs()
	$minEur = Money::fromMinor(PHP_INT_MIN, 'EUR', 2);
	$formattedMin = $currency->format($minEur, 'en_US');
	$formattedMinAcct = $currency->format($minEur, 'en_US', ['accounting' => true]);
	expect(str_starts_with($formattedMin, '-'))->toBeTrue()
		->and(str_starts_with($formattedMinAcct, '('))->toBeTrue()
		->and(str_ends_with($formattedMinAcct, ')'))->toBeTrue();

	// >15-digit minor amount uses exact fallback formatting without binary64 cent drift
	$largeUsd = Money::fromMinor(9_007_199_254_740_991, 'USD', 2);
	expect($currency->format($largeUsd, 'en_US', ['symbol_override' => '$']))->toBe('$90,071,992,547,409.91')
		->and($currency->format($largeUsd, 'de_DE', ['symbol_override' => '$']))->toBe('$90.071.992.547.409,91')
		->and($currency->format($largeUsd, 'fr_FR', ['symbol_override' => '€']))->toBe('€90 071 992 547 409,91');

	// CurrencyDate::isValid strictly rejects trailing newlines and invalid calendar dates
	expect(\Totoglu\Currency\Support\CurrencyDate::isValid('2026-01-15'))->toBeTrue()
		->and(\Totoglu\Currency\Support\CurrencyDate::isValid("2026-01-15\n"))->toBeFalse()
		->and(\Totoglu\Currency\Support\CurrencyDate::isValid('2026-02-30'))->toBeFalse();
});


test('supports 8-decimal precision arithmetic and rejects raw float inputs on Money::fromMajor()', function (): void {
	$btcA = Money::fromMajor('0.12345678', 'XBT', 8);
	$btcB = Money::fromMajor('0.87654322', 'XBT', 8);

	expect($btcA->amountMinor)->toBe(12_345_678)
		->and($btcA->minorUnits)->toBe(8)
		->and($btcA->add($btcB)->toMajorString())->toBe('1.00000000')
		->and($btcA->multiply('2', RoundingMode::HalfUp)->toMajorString())->toBe('0.24691356');

	$parts = $btcA->allocate([1, 1, 1]);
	expect($parts[0]->amountMinor + $parts[1]->amountMinor + $parts[2]->amountMinor)->toBe(12_345_678);

	$callWithFloat = static function (): Money {
		/** @phpstan-ignore-next-line */
		return Money::fromMajor(12.34, 'EUR');
	};
	expect($callWithFloat)->toThrow(\TypeError::class);
});
