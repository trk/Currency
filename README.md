# Currency

> **Documentation:** [docs.totoglu.com/currency/](https://docs.totoglu.com/currency/)

Multi-currency pricing, exact minor-unit `Money` arithmetic, arbitrary-precision decimal math, exchange-rate synchronization, historical rate auditing, and visitor currency resolution for ProcessWire 3.

## Requirements

- **PHP** `>= 8.4` (`ext-bcmath`, `ext-curl`, `ext-dom`, `ext-libxml`, `ext-simplexml`, PDO transactions on MySQL/MariaDB, PostgreSQL, or SQLite)
- **ProcessWire** `>= 3.0.271`
- **Required Modules**: `Inertia`, `React`, `Entries`

> [!NOTE]
> Installing PHP `ext-intl` is recommended for locale-aware `NumberFormatter` output. Without it, `MoneyFormatter` falls back to a `PHP_INT_MIN`-safe string formatter.

## Installation

Install the package with Composer or place it in `site/modules/Currency/`, then install `Currency` in ProcessWire (**Modules > Refresh > Install**).

```bash
composer require trk/processwire-currency
php vendor/bin/wire module:install --name=Currency
```

On installation, `Currency::___install()` runs idempotently to:
1. Install the companion `ProcessCurrency` admin module under **Setup > Currencies**.
2. Create permissions: `currency-view`, `currency-manage`, and `currency-admin`.
3. Register the `currency-settings`, `currency-currencies`, and `currency-rate-history` blueprints (`CurrencyBlueprints`) and seed singleton settings plus the 35-currency ECB + TCMB catalog (`EUR` base with `USD`, `GBP`, and `TRY` published; 31 additional currencies unpublished by default).

> [!IMPORTANT]
> `Currency` uses `autoload => false` and `singular => true` so unrelated frontend requests pay zero boot cost. Call `Currency::requireInstance($this)` (or `$this->wire()->modules->get('Currency')`) before accessing `$this->wire()->currency` on cold requests.

## Quick Start

### Constructing & Calculating Exact Minor-Unit `Money`

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Value\Money;

$currency = Currency::requireInstance($this);

// Create Money from a decimal string or integer minor units (never pass float to fromMajor)
$price = $currency->money('19.99', 'EUR');
$fee = Money::fromMinor(250, 'EUR');

$total = $price->add($fee);
$discounted = $total->percentage('15', RoundingMode::HalfUp);

// Largest-remainder integer allocation preserves exact minor-unit sum
$shares = $total->allocate([1, 2, 1]);

// Format according to locale and currency definition
echo $currency->format($total, 'de_DE');
```

### Converting & Historical FX Lookups

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

$currency = Currency::requireInstance($this);
$eur = $currency->money('100.00', 'EUR');

// Current conversion with currency spread and cash rounding increment applied
$result = $currency->convert($eur, 'USD');
echo $currency->format($result->converted);

// Historical exchange rate lookup on or before YYYY-MM-DD (cross-rates derived automatically)
$rate = $currency->exchangeRate('USD', 'GBP', '2026-01-15', applySpread: false);
$historical = $currency->convert($eur, 'USD', '2026-01-15');
```

### Visitor Currency Resolution

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

$currency = Currency::requireInstance($this);

// Checks session first, then visitor cookie, falling back to baseCurrency()->code
$activeCode = $currency->activeCurrency();

// Persist visitor selection into session and an HttpOnly, SameSite=Lax cookie
$currency->setActiveCurrency('USD');
```

## Configuration

`CurrencyBlueprints` registers three hidden `Entries` blueprints lazily via `Entries`:

### `currency-settings` (Singleton)

| Field | Type | Default | Description |
| --- | --- | --- | --- |
| `active_provider` | `segmented` | `'ecb'` | Default rate sync feed for `auto` currencies (`ecb`, `tcmb`, `manual`, or custom provider key) |
| `tcmb_rate_type` | `select` | `'forex_selling'` | TCMB XML column (`forex_buying`, `forex_selling`, `banknote_buying`, `banknote_selling`) |
| `auto_sync_enabled` | `toggle` | `true` | Enables hourly scheduled checks via `SyncExchangeRatesTask` |
| `sync_interval_hours` | `integer` | `24` | Minimum hours between automatic scheduled syncs (`1..168`) |
| `default_rounding_mode` | `select` | `'half_up'` | Default `RoundingMode` (`half_up`, `half_even`, `half_down`, `ceil`, `floor`) |
| `allow_visitor_override` | `toggle` | `true` | Enables reading and writing visitor currency cookies via `VisitorCurrencyResolver` |
| `visitor_cookie_name` | `text` | `'pw_currency'` | Cookie name matching `/^[a-zA-Z0-9_-]{1,64}$/` and rejecting reserved session, `*_csrf`, `XSRF-TOKEN`, `PHPSESSID`, and `__Host-`/`__Secure-` names |
| `visitor_cookie_days` | `integer` | `30` | Visitor cookie TTL in days (`1..365`) |
| `history_retention_days` | `integer` | `365` | Historical FX retention window in days (`0..3650`; `0` disables pruning) |
| `last_sync_at` | `datetime` | `''` | Read-only local timestamp (`Y-m-d H:i:s`) of the last completed live sync |
| `last_sync_provider` | `text` | `''` | Read-only provider key of the last completed live sync |
| `last_sync_status` | `text` | `''` | Read-only status string of the last completed live sync |

### `currency-currencies` (Collection)

Stores managed currency definitions (`code`, `title`, `symbol`, `minor_units` `0..8`, `exchange_rate` locked to `1.00000000` on the base currency, non-negative `spread_percent`, `rounding_increment` in minor units such as `1`, `5`, `10`, `50`, `100`, `rate_source` `'auto'`, `'manual'`, `'ecb'`, `'tcmb'`, or a custom provider key, hidden `is_base`, and `sort_order`). Active availability uses native `EntryItem` publish status (`STATUS_PUBLISHED` vs `STATUS_UNPUBLISHED`).

### `currency-rate-history` (Locked Collection)

Stores immutable daily FX audit snapshots (`pair`, `base_currency`, `quote_currency`, exact 8-decimal-place `rate_decimal` text, `provider`, `effective_date` `YYYY-MM-DD`, `fetched_at`) with `locked: true`, `revisions: 0`, and `sluggable: false`.

## Hooks & Events

`Currency` exposes two hookable methods and a custom provider registry:

- **`Currency::resolveBlueprint(string $type, array $definition): array`**: Customize `currency-settings`, `currency-currencies`, or `currency-rate-history` blueprint definitions before `Entries` compiles them.
- **`Currency::afterSync(SyncResult $result): void`**: Fires immediately after `syncRates()` persists updated exchange rates and records batch history.

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Value\SyncResult;

$wire->addHookAfter('Currency::afterSync', function (HookEvent $event): void {
	/** @var SyncResult $result */
	$result = $event->arguments(0);
	$event->wire()->log->save(
		'currency',
		"Synced {$result->updatedCount} currencies ({$result->historyCount} history rows) via {$result->provider}."
	);
});
```

Register custom FX feed drivers with `Currency::requireInstance($this)->registerExchangeRateProvider($provider)`.

## CLI & Scheduled Sync

All commands under `commands/` (`Totoglu\Currency\Commands`) support `--json`:

```bash
php vendor/bin/wire currency:sync [-p|--provider=ecb|tcmb|manual] [-d|--date=YYYY-MM-DD] [--dry-run] [--json]
php vendor/bin/wire currency:list [-a|--all] [--json]
php vendor/bin/wire currency:doctor [--json]
```

| Artifact | Purpose |
| --- | --- |
| `currency:sync` | Fetch rates from the active or specified provider, update non-manual entries (`manual` records history only), and persist historical snapshots. Past-date backfills leave spot rates untouched; `--dry-run` validates without writing. |
| `currency:list` | List active currencies, or include inactive ones with `-a`/`--all`. |
| `currency:doctor` | Verify Currency blueprints, RBAC permissions, compiled `dist/` bundles, base currency validity, and item counts; exits non-zero when unhealthy. |
| `schedule/SyncExchangeRatesTask.php` | Hourly `ProcessWire\SyncExchangeRatesTask` that calls `syncRates()` when `autoSyncEnabled` is true, provider is not `manual`, and `max(60, (syncIntervalHours * 3600) - 300)` seconds have elapsed. |

## Security & Permissions

- **Role-Based Access Control (`CurrencyAccess`)**: Enforces `currency-view`, `currency-manage`, and `currency-admin`, rejecting numeric permission names (`ctype_digit`) and malformed identifiers (`[a-zA-Z0-9_-]+`).
- **Admin Hardening (`ProcessCurrency`)**: Enforces `$config->demo` write guards (`403` JSON / `WirePermissionException`) on `./sync/`, `./convert/`, and `./set-base/`, rejects `GET` with HTTP `405` (`Allow: POST`), sets `Cache-Control: private, no-store` on JSON responses, bridges multi-source CSRF tokens (`POST`, JSON body, `X-CSRF-TOKEN`, `X-XSRF-TOKEN`, `X-<TOKEN_NAME>`, `_token`) into `$session->CSRF->validate()`, caps JSON payloads at `262,144` bytes, blocks `Entries::cloneItem` and base-currency mutation/deletion/revision-overwrite across hooks, and sanitizes `return_to` against iteratively decoded traversal and scheme injection.
- **Visitor Cookie Isolation (`VisitorCurrencyResolver`)**: Rejects unknown, inactive, or reserved cookie names and reads/writes cookies strictly through `$input->cookie` (`httponly: true`, `samesite: 'Lax'`, `secure: (bool) $config->https`, `fallback: false`).
- **Outbound HTTP SSRF Protection (`WireHttpTransport`)**: Requires `ext-curl`, permits `https://` only, rejects embedded credentials, control bytes, backslashes, and trailing-dot or local hostnames, validates `A` and `AAAA` DNS records, pins resolved IPs via `CURL_IPRESOLVE_V4` / `CURL_IPRESOLVE_V6` + `CURLOPT_RESOLVE` across up to 3 manual redirects, unwraps IPv4-mapped IPv6 (`::ffff:a.b.c.d`) addresses, restricts IPv6 strictly to IANA Global Unicast `2000::/3` (excluding documentation `2001:db8::/32` & `3fff::/20`, Teredo, ORCHID, benchmarking, and 6to4), strips cross-origin auth headers, and streams with a 5 MiB (`5_242_880`-byte) cap.
- **XML XXE & Storage Integrity**: `EcbProvider` and `TcmbProvider` enforce the 5 MiB XML cap, reject NUL bytes and `<!DOCTYPE`/`<!ENTITY` declarations, and parse with `LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA`. `RateHistoryRepository` escapes selectors with `$sanitizer->selectorValue()`, `CurrencyWriteLock` coordinates concurrent writes across MySQL, PostgreSQL, and SQLite, and CSV exports neutralize formula cells via `EntryPorter::sanitizeCsvFormulaCell()`.

## Admin Workspace & Documentation

`ProcessCurrency` mounts at **Setup > Currencies** and registers into `React`'s optional Workspace Hub (`currency`), dashboard widget catalog (`currency-overview`), and global command search (`currency`):

- **Overview (`./`)**: Base currency badge, sync summary, active-currency KPIs, live conversion calculator (`./convert/`), **Sync Exchange Rates Now** (`./sync/`), and active currencies table with current rates and editor links.
- **Currencies (`./currencies/`)**: `CurrenciesDataProvider`-backed `DataViewport` (`currency:currencies`) sorted by `sort_order`, with `Source` (`rate_source`) Popover filter, native `Status` filter, `★ Base` badge in the `Code` column, and row action menus.
- **Rate History (`./history/`)**: Read-only `RateHistoryDataProvider` `DataViewport` (`currency:history`) over `currency-rate-history` with `provider` filter, pair search, and formula-safe CSV/JSON export.
- **Settings (`./settings/`) & Editor (`./edit/?id=...`)**: Delegated via `$entries->recordEditor()->handle()` (`Entries/RecordEditor`) with revision history, lock/unlock, inline `?modal=1` rendering, and the `Currency/CurrencyActionBar` `<ConfirmDialog>` island for confirmation-gated base promotion (`./set-base/`).

- [API Reference](API.md): Public PHP methods, DTOs, `Money`, `DecimalMath`, and `Entries` storage contracts
- [Architecture Guide](docs/ARCHITECTURE.md): Layering boundaries, rounding/allocation pipeline, FX sync, and SSRF/XXE defenses
- [Agent Skill](.agents/skills/pw-currency/SKILL.md): Concise consumer playbook for ProcessWire integrations
