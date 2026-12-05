# Aegean Voyages — Currency Real-World Starter Pack

Production-ready PHP examples demonstrating `trk/processwire-currency` for **Aegean Voyages** (`aegeanvoyages.example`), a Mediterranean yacht charter platform pricing charters in EUR with multi-currency display in USD, GBP, and TRY.

## Files

| File | What It Demonstrates |
| --- | --- |
| `charter-pricing-and-allocation.php` | Exact integer minor-unit arithmetic (`Money::fromMajor()`, `fromMinor()`, `add()`, `percentage()`, `allocate()`, `applyIncrement()`), spot & historical `exchangeRate()`, `convert()`, and locale-aware `format()` options. |
| `visitor-currency-switcher.php` | Session + `HttpOnly; SameSite=Lax` cookie currency switcher (`activeCurrency()`, `setActiveCurrency()`, `clearActiveCurrency()`, `currencyOptions()`, `resolveAllowedCurrencies()`). |
| `custom-rate-provider.php` | Implementing `ExchangeRateProviderInterface` with `WireHttpTransport` (SSRF-protected HTTPS) and registering it via `$currency->registerExchangeRateProvider()`. |
