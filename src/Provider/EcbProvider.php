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
 * European Central Bank (ECB) `eurofxref-daily.xml` reference rate provider.
 *
 * Parses ECB XML securely with `LIBXML_NONET`, enforces XXE guards, and converts cross rates cleanly via EUR base.
 */
final class EcbProvider implements ExchangeRateProviderInterface
{
	public const string DEFAULT_DAILY_URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
	public const string DEFAULT_HISTORY_90D_URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml';

	public function __construct(
		private readonly HttpTransportInterface $transport,
		private readonly string $endpointUrl = self::DEFAULT_DAILY_URL,
	) {
	}

	public function key(): string
	{
		return 'ecb';
	}

	public function label(): string
	{
		return 'European Central Bank (ECB)';
	}

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
	{
		$targetBase = Money::normalizeCurrencyCode($baseCurrency);
		$cleanDate = ($date !== null && trim($date) !== '') ? CurrencyDate::normalize($date) : null;
		$url = $this->resolveUrl($cleanDate);
		$response = $this->transport->get($url, [
			'Accept' => 'application/xml, text/xml',
		]);

		if (!$response->isSuccess()) {
			throw new \RuntimeException(sprintf(
				'ECB exchange rate feed returned HTTP %d.',
				$response->statusCode
			));
		}

		return $this->parseXml($response->body, $targetBase, $cleanDate);
	}

	/**
	 * Parse ECB XML (`eurofxref-daily.xml` or `eurofxref-hist-90d.xml`) into an `ExchangeRateBatch` for `$baseCurrency`.
	 */
	public function parseXml(string $xml, string $baseCurrency, ?string $targetDate = null): ExchangeRateBatch
	{
		$targetBase = Money::normalizeCurrencyCode($baseCurrency);
		if (str_contains($xml, "\0")) {
			throw new \RuntimeException('Refusing XML payload containing NUL bytes.');
		}
		$trimmed = trim($xml);
		if ($trimmed === '') {
			throw new \RuntimeException('ECB exchange rate XML payload is empty.');
		}
		if (strlen($trimmed) > WireHttpTransport::MAX_RESPONSE_BYTES) {
			throw new \RuntimeException('ECB exchange rate XML payload exceeds 5 MiB size limit.');
		}
		if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
			throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
		}

		$normTargetDate = ($targetDate !== null && trim($targetDate) !== '')
			? CurrencyDate::normalize($targetDate)
			: null;

		$prevInternal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		try {
			$dom = new \DOMDocument('1.0', 'UTF-8');
			$loaded = $dom->loadXML($trimmed, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA);
			if (!$loaded) {
				throw new \RuntimeException('Unable to parse ECB exchange rate XML.');
			}
			if ($dom->doctype !== null) {
				throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
			}
			foreach ($dom->childNodes as $docChild) {
				if ($docChild->nodeType === XML_DOCUMENT_TYPE_NODE) {
					throw new \RuntimeException('Refusing XML payload containing DOCTYPE or ENTITY declarations.');
				}
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prevInternal);
		}

		/** @var array<string, array<string, string>> $byDate */
		$byDate = [];
		foreach ($dom->getElementsByTagName('Cube') as $cube) {
			if (!$cube instanceof \DOMElement) {
				continue;
			}
			$timeAttr = trim($cube->getAttribute('time'));
			if ($timeAttr === '' || !CurrencyDate::isValid($timeAttr)) {
				continue;
			}

			$eurQuotes = ['EUR' => '1.000000000000'];
			foreach ($cube->childNodes as $child) {
				if (!$child instanceof \DOMElement || $child->localName !== 'Cube') {
					continue;
				}
				$code = strtoupper(trim($child->getAttribute('currency')));
				$rateRaw = str_replace(',', '.', trim($child->getAttribute('rate')));
				if (preg_match('/^[A-Z]{3}$/', $code) !== 1 || $code === 'EUR') {
					continue;
				}
				if (preg_match('/^\d+(?:\.\d+)?$/', $rateRaw) !== 1) {
					continue;
				}
				try {
					$fixedRate = DecimalMath::toFixed($rateRaw, 12, RoundingMode::HalfUp);
				} catch (\InvalidArgumentException) {
					continue;
				}
				if (DecimalMath::compare($fixedRate, '0') <= 0) {
					continue;
				}
				$eurQuotes[$code] = $fixedRate;
			}

			if (count($eurQuotes) > 1) {
				$byDate[$timeAttr] = $eurQuotes;
			}
		}

		if ($byDate === []) {
			throw new \RuntimeException('ECB XML contained no dated currency rate nodes.');
		}

		krsort($byDate);
		$chosenDate = '';
		$eurRates = [];

		if ($normTargetDate !== null) {
			if (isset($byDate[$normTargetDate])) {
				$chosenDate = $normTargetDate;
				$eurRates = $byDate[$normTargetDate];
			} else {
				foreach ($byDate as $dtStr => $dayRates) {
					if ($dtStr <= $normTargetDate) {
						$chosenDate = $dtStr;
						$eurRates = $dayRates;
						break;
					}
				}
			}

			if ($chosenDate === '') {
				throw new \RuntimeException("ECB exchange rate feed contains no rates on or before '{$normTargetDate}'.");
			}
		} else {
			$firstKey = array_key_first($byDate);
			if ($firstKey === null) {
				throw new \RuntimeException('ECB exchange rate date selection failed.');
			}
			$chosenDate = $firstKey;
			$eurRates = $byDate[$firstKey];
		}

		if (!isset($eurRates[$targetBase])) {
			throw new \RuntimeException("Base currency '{$targetBase}' was not present in ECB XML feed.");
		}

		$eurToBase = $eurRates[$targetBase];
		$rates = [];
		foreach ($eurRates as $code => $eurToCode) {
			// 1 BASE = (eurToCode / eurToBase) CODE
			$rates[$code] = $code === $targetBase
				? '1.00000000'
				: DecimalMath::divide($eurToCode, $eurToBase, 8, RoundingMode::HalfUp);
		}

		ksort($rates);

		return new ExchangeRateBatch(
			provider: $this->key(),
			baseCurrency: $targetBase,
			effectiveDate: $chosenDate,
			rates: $rates,
		);
	}

	private function resolveUrl(?string $date): string
	{
		if ($date === null || trim($date) === '' || $this->endpointUrl !== self::DEFAULT_DAILY_URL) {
			return $this->endpointUrl;
		}

		if (trim($date) === date('Y-m-d')) {
			return self::DEFAULT_DAILY_URL;
		}

		return self::DEFAULT_HISTORY_90D_URL;
	}
}
