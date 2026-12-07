<?php

declare(strict_types=1);

namespace Totoglu\Currency\Provider;

use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Http\WireHttpTransport;
use Totoglu\Currency\Support\CurrencyDate;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\Money;

/**
 * Central Bank of Turkey (TCMB) daily XML exchange rate provider.
 *
 * Parses `<Tarih_Date><Currency>` feeds with `LIBXML_NONET`, enforces XXE guards,
 * normalizes `<Unit>` multipliers (e.g. `100` for JPY), and computes exact cross rates.
 */
final class TcmbProvider implements ExchangeRateProviderInterface
{
	public const string DEFAULT_TODAY_URL = 'https://www.tcmb.gov.tr/kurlar/today.xml';
	private const int MAX_HISTORICAL_LOOKBACK_DAYS = 5;

	/**
	 * @var array<string, string>
	 */
	private const array RATE_TAG_MAP = [
		'forex_buying' => 'ForexBuying',
		'forex_selling' => 'ForexSelling',
		'banknote_buying' => 'BanknoteBuying',
		'banknote_selling' => 'BanknoteSelling',
	];

	private string $rateType;

	public function __construct(
		private readonly HttpTransportInterface $transport,
		string $rateType = 'forex_selling',
		private readonly string $endpointUrl = self::DEFAULT_TODAY_URL,
	) {
		$norm = strtolower(trim($rateType));
		$this->rateType = isset(self::RATE_TAG_MAP[$norm]) ? $norm : 'forex_selling';
	}

	public function key(): string
	{
		return 'tcmb';
	}

	public function label(): string
	{
		return 'Central Bank of Turkey (TCMB)';
	}

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
	{
		$targetBase = Money::normalizeCurrencyCode($baseCurrency);
		$cleanDate = ($date !== null && trim($date) !== '') ? CurrencyDate::normalize($date) : null;
		if ($cleanDate === null || $this->endpointUrl !== self::DEFAULT_TODAY_URL) {
			return $this->fetchSingleUrl($this->endpointUrl, $targetBase, $cleanDate);
		}

		$dt = new \DateTimeImmutable($cleanDate);

		if ($cleanDate === date('Y-m-d')) {
			return $this->fetchSingleUrl(self::DEFAULT_TODAY_URL, $targetBase, $cleanDate);
		}

		$cursor = $dt;
		for ($attempt = 0; $attempt < self::MAX_HISTORICAL_LOOKBACK_DAYS; $attempt++) {
			while ((int) $cursor->format('N') >= 6) {
				$cursor = $cursor->modify('-1 day');
			}

			$url = sprintf(
				'https://www.tcmb.gov.tr/kurlar/%s/%s.xml',
				$cursor->format('Ym'),
				$cursor->format('dmY')
			);

			$response = $this->transport->get($url, [
				'Accept' => 'application/xml, text/xml',
			]);

			if ($response->isSuccess()) {
				return $this->parseXml($response->body, $targetBase, $cursor->format('Y-m-d'));
			}

			if ($response->statusCode !== 404) {
				throw new \RuntimeException(sprintf(
					'TCMB exchange rate feed returned HTTP %d.',
					$response->statusCode
				));
			}

			$cursor = $cursor->modify('-1 day');
		}

		throw new \RuntimeException('TCMB exchange rate feed returned HTTP 404.');
	}

	/**
	 * Parse TCMB XML directly into an `ExchangeRateBatch` rebased to `$baseCurrency`.
	 */
	public function parseXml(string $xml, string $baseCurrency, ?string $fallbackDate = null): ExchangeRateBatch
	{
		$targetBase = Money::normalizeCurrencyCode($baseCurrency);
		$normFallback = ($fallbackDate !== null && trim($fallbackDate) !== '')
			? CurrencyDate::normalize($fallbackDate)
			: null;
		if (str_contains($xml, "\0")) {
			throw new \RuntimeException('Refusing XML payload containing NUL bytes.');
		}
		$trimmed = trim($xml);
		if ($trimmed === '') {
			throw new \RuntimeException('TCMB exchange rate XML payload is empty.');
		}
		if (strlen($trimmed) > WireHttpTransport::MAX_RESPONSE_BYTES) {
			throw new \RuntimeException('TCMB exchange rate XML payload exceeds 5 MiB size limit.');
		}
		if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
			throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
		}

		$prevInternal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		try {
			$dom = new \DOMDocument('1.0', 'UTF-8');
			$loaded = $dom->loadXML($trimmed, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA);
			if (!$loaded) {
				throw new \RuntimeException('Unable to parse TCMB exchange rate XML.');
			}
			if ($dom->doctype !== null) {
				throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
			}
			foreach ($dom->childNodes as $docChild) {
				if ($docChild->nodeType === XML_DOCUMENT_TYPE_NODE) {
					throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
				}
			}
			$root = simplexml_import_dom($dom);
			if (!$root instanceof \SimpleXMLElement) {
				throw new \RuntimeException('Unable to parse TCMB exchange rate XML.');
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prevInternal);
		}

		$effectiveDate = $this->resolveEffectiveDate($root, $normFallback);
		$tag = self::RATE_TAG_MAP[$this->rateType];

		/** @var array<string, string> $tryPerUnit Value of 1 unit of currency in TRY */
		$tryPerUnit = ['TRY' => '1.000000000000'];

		foreach ($root->Currency as $node) {
			$attrs = $node->attributes();
			$rawCode = '';
			if ($attrs !== null) {
				$rawCode = (string) ($attrs['CurrencyCode'] ?? $attrs['Kod'] ?? '');
			}
			$code = strtoupper(trim($rawCode));
			if (preg_match('/^[A-Z]{3}$/', $code) !== 1 || $code === 'TRY') {
				continue;
			}

			// TCMB publishes "Unit CODE = Rate TRY" (e.g. 100 JPY = 22.15 TRY -> 1 JPY = 0.2215 TRY)
			try {
				$unitRaw = str_replace(',', '.', trim((string) ($node->Unit ?? '1')));
				if (preg_match('/^\d+(?:\.\d+)?$/', $unitRaw) !== 1 || DecimalMath::compare($unitRaw, '0') <= 0) {
					continue;
				}

				$rawRate = str_replace(',', '.', trim((string) ($node->{$tag} ?? '')));
				if (preg_match('/^\d+(?:\.\d+)?$/', $rawRate) !== 1 || DecimalMath::compare($rawRate, '0') <= 0) {
					continue;
				}

				$tryPerCode = DecimalMath::divide($rawRate, $unitRaw, 12, RoundingMode::HalfUp);
				if (DecimalMath::compare($tryPerCode, '0') <= 0) {
					continue;
				}
			} catch (\InvalidArgumentException) {
				continue;
			}

			$tryPerUnit[$code] = $tryPerCode;
		}

		if (count($tryPerUnit) <= 1) {
			throw new \RuntimeException("TCMB XML contained no valid rates for '{$this->rateType}'.");
		}

		if (!isset($tryPerUnit[$targetBase])) {
			throw new \RuntimeException("Base currency '{$targetBase}' was not present in TCMB XML feed.");
		}

		$tryPerBase = $tryPerUnit[$targetBase];
		$rates = [];
		foreach ($tryPerUnit as $code => $tryPerCode) {
			// 1 BASE = (tryPerBase / tryPerCode) CODE
			$rates[$code] = $code === $targetBase
				? '1.00000000'
				: DecimalMath::divide($tryPerBase, $tryPerCode, 8, RoundingMode::HalfUp);
		}

		ksort($rates);

		return new ExchangeRateBatch(
			provider: $this->key(),
			baseCurrency: $targetBase,
			effectiveDate: $effectiveDate,
			rates: $rates,
		);
	}

	private function fetchSingleUrl(string $url, string $targetBase, ?string $fallbackDate): ExchangeRateBatch
	{
		$response = $this->transport->get($url, [
			'Accept' => 'application/xml, text/xml',
		]);

		if (!$response->isSuccess()) {
			throw new \RuntimeException(sprintf(
				'TCMB exchange rate feed returned HTTP %d.',
				$response->statusCode
			));
		}

		return $this->parseXml($response->body, $targetBase, $fallbackDate);
	}

	private function resolveEffectiveDate(\SimpleXMLElement $root, ?string $fallbackDate): string
	{
		$attrs = $root->attributes();
		if ($attrs !== null) {
			$usDate = trim((string) ($attrs['Date'] ?? ''));
			if ($usDate !== '') {
				$dt = \DateTimeImmutable::createFromFormat('!m/d/Y', $usDate);
				if ($dt instanceof \DateTimeImmutable && $dt->format('m/d/Y') === $usDate) {
					return $dt->format('Y-m-d');
				}
			}

			$trDate = trim((string) ($attrs['Tarih'] ?? ''));
			if ($trDate !== '') {
				$dt = \DateTimeImmutable::createFromFormat('!d.m.Y', $trDate);
				if ($dt instanceof \DateTimeImmutable && $dt->format('d.m.Y') === $trDate) {
					return $dt->format('Y-m-d');
				}
			}
		}

		if ($fallbackDate !== null && CurrencyDate::isValid($fallbackDate)) {
			return $fallbackDate;
		}

		return date('Y-m-d');
	}
}
