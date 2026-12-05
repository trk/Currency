---
name: pw-currency
description: "Use when working with ProcessWire Currency (ProcessWire\\Currency / Totoglu\\Currency): integer minor-unit Money arithmetic, largest-remainder allocation, FX conversion with spreads and cash increments, ECB/TCMB/custom rate sync, historical rates, locale formatting, Currency::afterSync/resolveBlueprint hooks, currency:* CLI commands, or Setup > Currencies."
risk: safe
source: processwire-boost
date_added: "2026-12-01"
---

# ProcessWire Currency

Consumer skill for `ProcessWire\Currency`, `ProcessWire\ProcessCurrency`, and `Totoglu\Currency\*`. Keep monetary math strictly in integer minor units (`Money`) and exact decimal strings (`DecimalMath`).

**References:**
- API Reference: `site/modules/Currency/API.md` (exact signatures across `Currency`, `Money`, `DecimalMath`, providers, `CurrencyEntryGuard`, `CurrencyRateSyncService`, and `RateHistoryRepository`)
- Architecture: `site/modules/Currency/docs/ARCHITECTURE.md` (storage layout, rounding pipeline, SSRF/XXE CIDR tables, and admin workspace design)
- README: `site/modules/Currency/README.md` (installation, settings blueprint reference, hooks, and CLI tasks)

## Core Facade (`Currency::requireInstance($this)`)

`Currency` uses `autoload => false` and `singular => true`. Always resolve it via `Currency::requireInstance($this)` (inside `Wire` classes) or `Currency::requireInstance($wire)` (in templates, hooks, or CLI scripts) so cold requests boot the module reliably before accessing `$this->wire()->currency`.

| Method | Signature / Behavior |
| --- | --- |
| Construct money | `money(string\|int $amount, ?string $currency = null, bool $isMinor = false): Money` |
| Convert amount | `convert(Money $money, string $toCurrency, ?string $date = null, bool $applySpread = true): ConversionResult` |
| Historical FX rate | `exchangeRate(string $from, string $to, ?string $date = null, bool $applySpread = false): string` |
| Locale formatting | `format(Money $money, ?string $locale = null, array $options = []): string` |
| Active/base currency | `baseCurrency(): CurrencyDefinition`, `activeCurrencies(): list<CurrencyDefinition>` |
| Visitor resolution | `activeCurrency(): string`, `setActiveCurrency(string $code): string` |
| Policy helpers | `resolveAllowedCurrencies(array $configuredCodes = [], bool $activeOnly = true): list<string>`, `currencyOptions(?array $onlyCodes = null, bool $activeOnly = true): array` |
| Rate sync | `syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult` (past dates record history without altering spot rates; future dates throw) |
| Extensibility | `registerExchangeRateProvider(ExchangeRateProviderInterface $provider): self`, `providerOptions(): array<string, string>`, `setHttpTransport(?HttpTransportInterface $transport): self` |

## Exact `Money` Arithmetic & Formatting

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Value\Money;

$currency = Currency::requireInstance($this);

// Construct from decimal string or minor integer (never pass floats to fromMajor)
$unitPrice = $currency->money('24.50', 'EUR');
$shipping = Money::fromMinor(495, 'EUR');

$subtotal = $unitPrice->multiply('2', RoundingMode::HalfUp)->add($shipping);
$tax = $subtotal->percentage('19', RoundingMode::HalfEven);
$total = $subtotal->add($tax);

// Largest-remainder allocation guarantees sum(parts) === $total->amountMinor
[$sellerShare, $platformShare] = $total->allocate([85, 15]);

// Locale formatting (options: accounting, symbol_override, show_code, show_symbol)
$formatted = $currency->format($total, 'en_US', ['show_code' => true]);
```

### Currency Conversion, Spreads & Cash Increments

`convert()` derives direct, inverse, or cross rates through the managed base currency, multiplies by `1 + ($spreadPercent / 100)` when `$applySpread === true` and source != target, applies `RoundingMode` from `CurrencySettings`, and snaps to `CurrencyDefinition::$roundingIncrement` when `> 1`:

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Value\Money;

$currency = Currency::requireInstance($this);

$eur = Money::fromMinor(10000, 'EUR');
$converted = $currency->convert($eur, 'USD');

// Access Money + FX provenance
$usdMoney = $converted->converted;
$appliedRate = $converted->fxRate;
$effectiveDate = $converted->effectiveDate;

// Query historical rate on or before a specific date (spread omitted by default on exchangeRate)
$pastRate = $currency->exchangeRate('EUR', 'CHF', '2026-01-15', applySpread: false);
```

## Custom Exchange Rate Providers & Hooks

Register custom feed drivers at `init()` or `ready()`, using `Currency::requireInstance($this)->converter()->transport()` (SSRF-hardened `WireHttpTransport`) for outbound HTTPS calls. Customize blueprints via `Currency::resolveBlueprint(string $type, array $definition): array` and react to sync completion via `Currency::afterSync(SyncResult $result): void`:

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Contract\ExchangeRateProviderInterface;
use Totoglu\Currency\Value\ExchangeRateBatch;
use Totoglu\Currency\Value\SyncResult;

final class CustomFxProvider implements ExchangeRateProviderInterface
{
	public function key(): string
	{
		return 'custom_fx';
	}

	public function label(): string
	{
		return 'Custom FX Feed';
	}

	public function fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch
	{
		return new ExchangeRateBatch(
			provider: $this->key(),
			baseCurrency: $baseCurrency,
			effectiveDate: $date ?? gmdate('Y-m-d'),
			rates: ['USD' => '1.08500000'],
		);
	}
}

$currency = Currency::requireInstance($wire);
$currency->registerExchangeRateProvider(new CustomFxProvider());

$wire->addHookAfter('Currency::afterSync', function (HookEvent $event): void {
	/** @var SyncResult $result */
	$result = $event->arguments(0);
	$event->wire()->log->save('currency', "Synced {$result->updatedCount} rates via {$result->provider}");
});

$wire->addHookAfter('Currency::resolveBlueprint', function (HookEvent $event): void {
	$type = (string) $event->arguments(0);
	$def = (array) $event->return;
	if ($type === 'currency-currencies') {
		$event->return = $def;
	}
});
```

## Visitor Currency & Admin Workspace

- `visitor()->activeCurrency()` checks `$session->getFor('Currency', ...)` first, then the `HttpOnly; SameSite=Lax` cookie (`pw_currency` default, scoped to `$config->urls->root`) when `allow_visitor_override` is enabled, falling back to `baseCurrency()->code`.
- `setActiveCurrency(string $code)` validates active currencies before storing in session and cookie.
- **Setup > Currencies (`ProcessCurrency`)** provides Overview (KPIs, converter preview, quick sync, active currencies table with current rates and base `★` badge), a `CurrenciesDataProvider`-backed Currencies `DataViewport` (`currency:currencies`, `rate_source` Popover filter, native `status` filter), a read-only `RateHistoryDataProvider` `DataViewport` (`currency:history`), Settings (`./settings/`), and `./edit/?id=...` via `$entries->recordEditor()->handle()` (with inline `?modal=1` rendering, `Entries::companionI18nProps()` in `inertiaShared()`, and the `Currency/CurrencyActionBar` `<ConfirmDialog>` island for atomic base promotion via `./set-base/`).
- Domain invariants across UI and API writes are enforced via `Entries` hooks: `saveReady`, `saved`, `cloneItem`, `trash`, `delete`, `deleteMany`, `restore`, `emptyTrash`, `restoreRevision`, `restoreRevisionFields`, `collectEditorExtensions`, and `resolveReferenceEditUrl`.

## CLI Commands & Automation

```bash
php vendor/bin/wire currency:sync [-p|--provider=ecb|tcmb|manual] [-d|--date=YYYY-MM-DD] [--dry-run] [--json]
php vendor/bin/wire currency:list [-a|--all] [--json]
php vendor/bin/wire currency:doctor [--json]
```

- `currency:sync --dry-run` fetches and validates provider batches without mutating `currency-currencies`, `currency-rate-history`, or `currency-settings`.
- `currency:doctor` audits blueprint health, RBAC permissions, compiled `dist/` bundles, base currency validity, and item counts, returning `Command::FAILURE` when unhealthy.
- `ProcessWire\SyncExchangeRatesTask` (`schedule/SyncExchangeRatesTask.php`) runs hourly and invokes `syncRates()` when `autoSyncEnabled` is true, `activeProvider !== 'manual'`, and `max(60, ($settings->syncIntervalHours * 3600) - 300)` seconds have elapsed.

## Anti-Patterns & Loophole Closing

- ❌ **Passing PHP `float` to `Money::fromMajor()` or computing prices with `float` math:** Pass exact numeric strings (`'19.99'`) or integer minor units (`Money::fromMinor()`) and compute exclusively through `Money` (`add`, `subtract`, `multiply`, `percentage`, `allocate`, `applyIncrement`) or `DecimalMath`.
- ❌ **Calling `wire('currency')` on cold requests without booting `Currency`:** Because `autoload => false`, resolve via `Currency::requireInstance($this)` so namespaces and hooks are initialized.
- ❌ **Mutating `is_base` directly on `currency-currencies` entries:** Promote base currencies only via `converter()->setBaseCurrency()` or `POST ./set-base/` (`currency-admin` + CSRF) so sibling rates rebase atomically under `CurrencyWriteLock`.
- ❌ **Skipping `CurrencyDate` validation or passing future dates to `syncRates()`:** Validate `YYYY-MM-DD` dates with `CurrencyDate::normalize()`; historical backfills leave spot rates and `lastSyncAt` untouched.
- ❌ **Hand-rolling permission checks or raw `$_COOKIE` access:** Use `CurrencyAccess` (`currency-view`, `currency-manage`, `currency-admin`) and `VisitorCurrencyResolver` (which rejects reserved session/CSRF/`__Host-`/`__Secure-` cookie names).
- ❌ **Fetching external FX XML feeds with raw `file_get_contents()` or `curl`:** Route all outbound HTTPS feed requests through `WireHttpTransport` (SSRF-pinned `https://` + 5 MiB stream cap; see `site/modules/Currency/docs/ARCHITECTURE.md` Section 8 for the full IPv4/IPv6 CIDR table) and reject `<!DOCTYPE` / `<!ENTITY` declarations in custom XML parsers.
