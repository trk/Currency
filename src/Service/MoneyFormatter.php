<?php

declare(strict_types=1);

namespace Totoglu\Currency\Service;

use ProcessWire\Language;
use ProcessWire\Wire;
use Totoglu\React\Support\IntlCatalog;
use Totoglu\Currency\Value\Money;

/**
 * Locale-aware monetary formatter backed by `ext-intl` `NumberFormatter` with deterministic fallback.
 */
final class MoneyFormatter extends Wire
{
	/**
	 * @var array<string, string>
	 */
	private const array LANGUAGE_LOCALE_MAP = [
		'default' => 'en_US',
		'en' => 'en_US',
		'tr' => 'tr_TR',
		'de' => 'de_DE',
		'fr' => 'fr_FR',
		'es' => 'es_ES',
		'ru' => 'ru_RU',
		'it' => 'it_IT',
		'nl' => 'nl_NL',
		'pt' => 'pt_PT',
		'ar' => 'ar_SA',
		'ja' => 'ja_JP',
		'zh' => 'zh_CN',
	];

	public function __construct(
		private readonly ?CurrencyConverter $converter = null,
	) {
		parent::__construct();
	}

	/**
	 * Format `$money` for human presentation.
	 *
	 * @param array{
	 *     accounting?: bool,
	 *     symbol_override?: string,
	 *     show_code?: bool,
	 *     show_symbol?: bool
	 * } $options
	 */
	public function format(Money $money, ?string $locale = null, array $options = []): string
	{
		$resolvedLocale = $this->resolveLocale($locale);
		$accounting = !empty($options['accounting']);
		$showCode = !empty($options['show_code']);
		$showSymbol = $options['show_symbol'] ?? true;

		$symbolOverride = isset($options['symbol_override']) && is_string($options['symbol_override'])
			? trim($options['symbol_override'])
			: '';
		if ($symbolOverride === '' && $this->converter !== null) {
			try {
				$def = $this->converter->findCurrency($money->currency, false);
				if ($def !== null && $def->symbol !== '') {
					$symbolOverride = $def->symbol;
				}
			} catch (\Throwable) {
			}
		}
		if ($symbolOverride === '') {
			$catalogSym = IntlCatalog::currencySymbol($money->currency);
			if ($catalogSym !== '') {
				$symbolOverride = $catalogSym;
			}
		}

		$isNegative = $money->isNegative();
		$formatted = '';

		if (!($accounting && $isNegative && $money->amountMinor === PHP_INT_MIN)) {
			$targetMoney = ($accounting && $isNegative) ? $money->abs() : $money;
			$formatted = $this->formatWithIntl(
				$targetMoney,
				$resolvedLocale,
				$showSymbol ? $symbolOverride : '',
				$showSymbol
			);
		}

		if ($formatted === '') {
			$formatted = $this->formatFallback(
				$money,
				$symbolOverride,
				$showSymbol,
				$resolvedLocale,
				$accounting && $isNegative
			);
		}

		if ($accounting && $isNegative) {
			$formatted = '(' . $formatted . ')';
		}

		if ($showCode && !str_contains($formatted, $money->currency)) {
			$formatted .= ' ' . $money->currency;
		}

		return $formatted;
	}

	private function formatWithIntl(
		Money $money,
		string $locale,
		string $symbolOverride,
		bool $showSymbol,
	): string {
		$safeMinorCap = $money->minorUnits > 0 ? 999_999_999_999_999 : 9_007_199_254_740_992;
		if (
			!class_exists(\NumberFormatter::class)
			|| $money->amountMinor < -$safeMinorCap
			|| $money->amountMinor > $safeMinorCap
		) {
			return '';
		}

		try {
			if (!$showSymbol) {
				$fmt = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
				$fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $money->minorUnits);
				$fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $money->minorUnits);
				$res = $fmt->format($money->toDecimalFloat());

				return is_string($res) ? $res : '';
			}

			$fmt = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
			$fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $money->minorUnits);
			$fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $money->minorUnits);

			if ($symbolOverride !== '') {
				$fmt->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $money->currency);
				$fmt->setSymbol(\NumberFormatter::CURRENCY_SYMBOL, $symbolOverride);
				$fmt->setSymbol(\NumberFormatter::INTL_CURRENCY_SYMBOL, $symbolOverride);
				$res = $fmt->format($money->toDecimalFloat());
			} else {
				$res = $fmt->formatCurrency($money->toDecimalFloat(), $money->currency);
			}

			return is_string($res) ? $res : '';
		} catch (\Throwable) {
			return '';
		}
	}

	private function formatFallback(
		Money $money,
		string $symbolOverride,
		bool $showSymbol,
		string $locale = 'en_US',
		bool $stripSign = false,
	): string {
		$majorStr = $money->toMajorString();
		$isNeg = str_starts_with($majorStr, '-');
		$absMajorStr = $isNeg ? substr($majorStr, 1) : $majorStr;
		$parts = explode('.', $absMajorStr, 2);
		[$groupSep, $decimalSep] = self::localeSeparators($locale);
		$intFormatted = preg_replace('/\B(?=(\d{3})+(?!\d))/', $groupSep, $parts[0]) ?? $parts[0];
		$numStr = $money->minorUnits > 0 && isset($parts[1])
			? $intFormatted . $decimalSep . $parts[1]
			: $intFormatted;
		$signPrefix = ($isNeg && !$stripSign) ? '-' : '';

		if (!$showSymbol) {
			return $signPrefix . $numStr;
		}

		$symbol = $symbolOverride !== '' ? $symbolOverride : $money->currency;

		return $signPrefix . $symbol . $numStr;
	}

	/**
	 * @return array{0: string, 1: string} `[groupingSeparator, decimalSeparator]`
	 */
	private static function localeSeparators(string $locale): array
	{
		$lang = strtolower(explode('_', $locale, 2)[0]);

		return match ($lang) {
			'tr', 'de', 'es', 'it', 'nl', 'pt' => ['.', ','],
			'fr', 'ru', 'pl', 'cs', 'sv', 'fi', 'no', 'nb', 'nn' => [' ', ','],
			default => [',', '.'],
		};
	}

	private function resolveLocale(?string $locale): string
	{
		if ($locale !== null) {
			$clean = trim(str_replace('-', '_', $locale));
			if (preg_match('/^[a-zA-Z]{2,3}(?:_[a-zA-Z0-9]{2,8})*$/', $clean) === 1) {
				return $clean;
			}
		}

		$user = $this->wire()->user;
		$userLang = $user->language ?? null;
		if ($userLang instanceof Language && $userLang->id > 0) {
			$rawLangName = trim((string) $userLang->name);
			$langKey = strtolower($rawLangName);
			if (isset(self::LANGUAGE_LOCALE_MAP[$langKey])) {
				return self::LANGUAGE_LOCALE_MAP[$langKey];
			}
			$normalized = str_replace('-', '_', $rawLangName);
			if (preg_match('/^[a-z]{2,3}(?:_[a-z0-9]{2,8})*$/i', $normalized) === 1) {
				$parts = explode('_', $normalized);
				$parts[0] = strtolower($parts[0]);
				if (isset($parts[1]) && strlen($parts[1]) === 2) {
					$parts[1] = strtoupper($parts[1]);
				}

				return implode('_', $parts);
			}
		}

		return 'en_US';
	}
}
