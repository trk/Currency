<?php declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Http\WireHttpTransport;
use Totoglu\Currency\Value\ExchangeRateBatch;

/**
 * Aegean Voyages — Custom Exchange Rate Provider Example.
 *
 * Registers a custom treasury feed implementing ExchangeRateProviderInterface
 * using Currency's SSRF-hardened WireHttpTransport.
 */
final class AegeanTreasuryRateProvider implements ExchangeRateProviderInterface
{
	public function __construct(
		private readonly HttpTransportInterface $transport,
		private readonly string $endpointUrl = 'https://rates.aegeanvoyages.example/v1/daily.json',
	) {
	}

	public function key(): string
	{
		return 'aegean_treasury';
	}

	public function label(): string
	{
		return 'Aegean Treasury Daily Feed';
	}

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
	{
		$effectiveDate = $date ?: gmdate('Y-m-d');
		$url = $this->endpointUrl . '?base=' . rawurlencode($baseCurrency) . '&date=' . rawurlencode($effectiveDate);
		$response = $this->transport->get($url, ['Accept' => 'application/json'], timeoutSeconds: 10);

		if (!$response->isSuccess()) {
			throw new \RuntimeException('Treasury rate feed returned HTTP ' . $response->statusCode);
		}

		$decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
		$rates = [];
		foreach (($decoded['rates'] ?? []) as $code => $value) {
			$rates[strtoupper((string) $code)] = (string) $value;
		}

		return new ExchangeRateBatch(
			provider: $this->key(),
			baseCurrency: strtoupper($baseCurrency),
			effectiveDate: (string) ($decoded['date'] ?? $effectiveDate),
			rates: $rates,
		);
	}
}

// Register in site/init.php or a companion module's init()
$currency = Currency::requireInstance($wire);
$currency->registerExchangeRateProvider(new AegeanTreasuryRateProvider(new WireHttpTransport()));
