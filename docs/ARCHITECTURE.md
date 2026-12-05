# Currency Architecture

Local technical architecture reference for `ProcessWire\Currency`, `ProcessWire\ProcessCurrency`, and `Totoglu\Currency\*`.

## 1. Layer Position & Dependency Isolation

`Currency` sits strictly above the UI and structured-data foundation layer:

```text
Inertia -> React -> Entries -> Currency
```

`Currency` maintains strict one-way boundaries:
- **Upward consumers depend on `$wire->currency`**: `Currency` exposes domain-agnostic monetary value objects, arbitrary-precision conversion math, historical FX queries, locale formatting, and visitor preferences.
- **Zero downward or lateral awareness**: No class, configuration key, CSS selector (`data-currency-*`), blueprint, or documentation inside `Currency` references any higher-layer or sibling domain module.
- **Arbitrary-precision `ext-bcmath` math core**: `Money`, `DecimalMath`, and `RoundingMode` execute via exact `ext-bcmath` integer/string arithmetic with zero IEEE-754 floating-point drift on calculations.

```mermaid
flowchart TD
    PCU["ProcessCurrency (Setup > Currencies)"] --> CU["Currency ($wire->currency)"]
    CU --> EN["Entries Module (YAML/PHP Blueprints)"]
    EN --> RC["React Module (AppShell & DataViewport)"]
    RC --> IN["Inertia Module"]
    IN --> PW["ProcessWire Core (3.0.271+)"]
    CU --> ECB["EcbProvider (XML FX Feed)"]
    CU --> TCMB["TcmbProvider (XML FX Feed)"]
    ECB --> HT["WireHttpTransport (HTTPS + SSRF Guard)"]
    TCMB --> HT
    CU --> RH["RateHistoryRepository (currency-rate-history)"]
    RH --> EN
```

## 2. Directory & Artifact Layout

| Path | Responsibility |
| --- | --- |
| `Currency.module.php` | Lazy singleton facade (`$wire->currency`, `autoload => false`), pull-discovery metadata (`reactCapabilities`, `entriesBlueprints`, `entriesHooks`), lazy PSR-4 loader, `Entries` hook integration, and deferred React Hub/widget/search/provider registration |
| `ProcessCurrency.module.php` | Process controller (`Setup > Currencies`), `Currency/Workspace` Inertia page, demo-guarded and CSRF-protected JSON/POST actions (`sync`, `convert`, `set-base`), and delegated `$entries->recordEditor()->handle()` (supporting `?modal=1` inline rendering) for `./settings/` and `./edit/` |
| `src/Contract/` | `ExchangeRateProviderInterface` and `HttpTransportInterface` |
| `src/Domain/` | `RoundingMode` (`enum: string`) and immutable `CurrencySettings` snapshot |
| `src/Http/WireHttpTransport.php` | SSRF-hardened `https://` client requiring `ext-curl` with trailing-dot/backslash rejection, `A`+`AAAA` validation, `CURL_IPRESOLVE_V4` / `CURL_IPRESOLVE_V6` + `CURLOPT_RESOLVE` pinning, IANA `2000::/3` IPv6 allow-listing, cross-origin credential stripping, `CURLOPT_WRITEFUNCTION` 5 MiB limit, and manual redirect checks |
| `src/Provider/` | `CurrenciesDataProvider`, `RateHistoryDataProvider`, `EcbProvider`, `TcmbProvider`, and `ManualProvider` |
| `src/Service/` | `CurrencyConverter`, `CurrencyEntryGuard`, `CurrencyRateSyncService`, `MoneyFormatter`, and `VisitorCurrencyResolver` |
| `src/Storage/` | `CurrencyBlueprints` (`currency-settings`, `currency-currencies`, `currency-rate-history`), `CurrencySeeds`, `RateHistoryRepository` |
| `src/Support/` | `CurrencyAccess` (RBAC), `CurrencyDate` (ISO calendar validation), `CurrencyWriteLock` (multi-dialect locking/transactions), `CurrencyWorkspaceManager` (navigation/counts/telemetry/viewports), `DecimalMath` |
| `src/Value/` | Immutable DTOs: `Money`, `CurrencyDefinition`, `ConversionResult`, `ExchangeRateBatch`, `SyncResult`, `HttpResponse` |
| `commands/` | Console commands: `CurrencySyncCommand`, `CurrencyListCommand`, `CurrencyDoctorCommand` |
| `schedule/SyncExchangeRatesTask.php` | Hourly `ProcessWire\SyncExchangeRatesTask` checking `autoSyncEnabled` and `syncIntervalHours` (with 300s cron jitter tolerance) |
| `resources/ts/entries/ProcessCurrency.tsx` | React 19 `Currency/Workspace` Inertia page and `Currency/CurrencyActionBar` extension island |

## 3. Boot, Pull-Discovery & Uninstall Lifecycle

1. **Static Pull-Discovery (`Currency::getModuleInfo()`)**:
   - Exposes literal-only `reactCapabilities` (`['workspace', 'icons', 'commandSearch', 'providers']`), `entriesBlueprints` (`['currency-']`), and `entriesHooks` (12 `Entries::*` hook names) keys so `Entries` and `React` can discover Currency assets, hooks, and workspace capabilities without booting `Currency` on unrelated requests.
2. **`Currency::__construct()` / `wired()`**:
   - Registers two namespaces once via `$this->wire()->classLoader->addNamespace()`: `Totoglu\Currency` -> `src/` and `Totoglu\Currency\Commands` -> `commands/`.
   - In `wired()`, binds `$this->wire('currency', $this)`.
3. **`Currency::init()`**:
   - Calls `CurrencyBlueprints::registerLazyResolvers($entries)` so `currency-settings`, `currency-currencies`, and `currency-rate-history` blueprints compile only when first requested.
   - Registers `Entries` hooks once per instance (`hooksRegistered`):
     - `Entries::saveReady` (`Before`): covers `save()`, `saveMany()`, and `updateMany()`, normalizing codes, validating ISO 4217 rules, blocking unpublishing/deactivating `is_base`, locking base `exchange_rate = '1.00000000'`, and normalizing `currency-settings`.
     - `Entries::cloneItem` (`Before`): rejects cloning protected Currency entries across all 3 blueprints.
     - `Entries::trash`, `Entries::delete`, `Entries::deleteMany` (`Before`): materializes `Traversable`/`Generator` inputs before inspecting elements and rejects trashing or deleting the active base currency or settings singleton.
     - `Entries::restoreRevision`, `Entries::restoreRevisionFields` (`Before` & `After`): captures active base currency ID before restore, reconciles invariants in a single pass during `Entries::saveReady`, and clears pending restore state and request caches afterward.
     - `Entries::collectEditorExtensions` (`After`): injects the `Currency/CurrencyActionBar` `headerActions` island for non-base `currency-currencies` edits when `CurrencyAccess::canAdmin()`.
     - `Entries::resolveReferenceEditUrl` (`After`): resolves RBAC-checked `./edit/?id=...` or `./settings/` links for `Referenced By` panels.
     - `Entries::saved`, `Entries::delete`, `Entries::deleteMany`, `Entries::trash`, `Entries::restore`, `Entries::emptyTrash`, `Entries::restoreRevision`, `Entries::restoreRevisionFields` (`After`): resets initialized `CurrencyConverter` request caches when `currency-currencies` or `currency-settings` entries change.
   - Calls `registerProviders()` unconditionally (deferring `currency:currencies` -> `CurrenciesDataProvider` and `currency:history` -> `RateHistoryDataProvider` via `React::deferProviderRegistration()`).
   - When `React::instance($this)->shouldRegisterFieldHooks()` is true, registers admin icon keys (`IconManager::registerAdminIcons(self::ADMIN_ICONS)`), workspace/widget (`React::deferModuleRegistration()`), and global command search (`React::deferCommandSearchRegistration()`), keeping standard frontend requests free of React boot overhead.
4. **`Currency::___uninstall()` (Zero-Orphan Cleanup)**:
   - Detaches all registered hooks, calls `$entries->purgeTypes(CurrencyBlueprints::allTypes(), ['currency', CurrencyBlueprints::PREFIX])`, calls `CurrencyBlueprints::forgetRegistered($entries)`, removes `currency-*` permissions, deletes `$wire->log->delete('currency')`, flushes `$wire->cache->deleteFor('Currency')` and `$wire->session->removeAllFor('Currency')`, calls `$wire->fuel->remove('currency')`, calls `React::forgetDeferredRegistrations($this)`, `React::forgetSharedWorkspace('currency', $this->wire())`, `React::forgetSharedWidget('currency-overview', $this->wire())`, and unregisters `'currency'` / `'currency-overview'` from resolved `commandSearch()`, `workspaces()`, `widgets()`, and `providers()->unregisterFactory('currency')`.

## 4. Storage Architecture

`Currency` stores all configuration, entities, and historical FX snapshots purely inside `Entries` blueprints (zero custom entity or history SQL tables):

- **`currency-settings`** (hidden singleton, 10 revisions): Stores provider selection, `sync_interval_hours`, `default_rounding_mode`, visitor override/cookie settings, `history_retention_days`, and read-only `last_sync_*` metadata.
- **`currency-currencies`** (hidden collection, 10 revisions, `sort: sort_order`, `layouts: ['table']`, `filters: ['rate_source']`): Stores `code`, `title`, `symbol`, `minor_units` (`0..8`), `exchange_rate` (relative to base currency), `spread_percent`, `rounding_increment`, `rate_source` (`'auto'`, `'manual'`, `'ecb'`, `'tcmb'`, or custom provider key), hidden `is_base`, and `sort_order`. Active vs. inactive availability uses native `EntryItem` publish status (`STATUS_PUBLISHED` / `STATUS_UNPUBLISHED`), and `CurrenciesDataProvider` renders the active base indicator (`★ Base`) inside the `code` cell. Exactly one currency holds `is_base = true` (`exchange_rate = '1.00000000'`).
- **`currency-rate-history`** (hidden locked collection, `revisions: 0`, `sluggable: false`, `sort: -effective_date`, `filters: ['provider']`): Stores normalized daily FX snapshots (`pair`, `base_currency`, `quote_currency`, non-indexed 8dp `rate_decimal` text, `provider`, `effective_date`, `fetched_at`). `CurrencyWriteLock` serializes upserts via MySQL `GET_LOCK` + transaction, PostgreSQL `pg_advisory_xact_lock`, or SQLite transaction isolation, writing atomically via `$entries->saveMany()`; the admin table runs on `RateHistoryDataProvider` (`currency:history`), which delegates queries and CSV/JSON exports to `EntriesDataProvider` while stripping `editUrl`, returning empty `recordActions()`, enforcing `CurrencyAccess::canView()`/`assertView()`, and throwing `WirePermissionException` on `mutate()`.

## 5. Exact Precision Math, Conversion & Rounding Pipeline

1. **Integer Minor-Unit `Money`**:
   - Every monetary amount is stored as an immutable signed PHP integer `$amountMinor` paired with uppercase 3-letter `$currency` and integer `$minorUnits` (`0..8`).
   - `Money::fromMajor()` parses strings/integers via `DecimalMath::parseDecimal()` directly into integer digits and explicitly rejects PHP `float` values.
2. **Arbitrary-Precision `DecimalMath`**:
   - Multiplies, divides, scales, compares, and rounds signed decimal strings using `ext-bcmath` numeric strings and big-integer division (`roundBigIntDivision()`), supporting `RoundingMode::HalfUp`, `HalfEven`, `HalfDown`, `Ceil`, and `Floor` without `float` rounding drift.
3. **Conversion & 2-Step Rounding Pipeline**:
   - `CurrencyConverter::exchangeRate($from, $to, $date, $applySpread)` resolves direct, inverse, or cross-rates (`from -> base -> to`):
     - When `$date === null`: divides `$to->exchangeRate` by `$from->exchangeRate` at 8 decimal places.
     - When `$date !== null`: queries `RateHistoryRepository::findRateOnOrBefore()` (direct and inverse lookup) and `findCrossRateOnOrBefore()` across stored historical base currencies.
   - Spread calculation (when `$applySpread === true` and `$from !== $to`): multiplies the raw converted factor by `1 + ($spreadPercent / 100)`.
   - Rounding step:
     1. Apply the active `RoundingMode` (from `CurrencySettings::$defaultRoundingMode`) during minor-unit scaling (`DecimalMath::convertMinor()`).
     2. If target `CurrencyDefinition::$roundingIncrement > 1` (e.g., `5`, `10`, `50`, `100` minor units), snap to the nearest increment via `Money::applyIncrement()`.
4. **Largest-Remainder `allocate()`**:
   - Distributes indivisible integer remainders deterministically by largest fractional deficit (ties broken by input order), guaranteeing `sum(parts) === original.amountMinor`.
5. **Base Currency Promotion (`CurrencyRateSyncService::setBaseCurrency()`)**:
   - Computes proportionally rebased sibling rates and promotes the target base atomically inside `CurrencyWriteLock::run()` (which manages the underlying transaction and rejects uncommitted outer transactions on MySQL to avoid `GET_LOCK` implicit-commit hazards) in one `Entries::saveMany()` batch while preserving `EntryItem::STATUS_LOCKED` and resetting request caches.

## 6. Exchange Rate Sync Flow

```mermaid
sequenceDiagram
    participant Caller as CLI / Admin / Cron
    participant WC as "Currency (syncRates)"
    participant Conv as "CurrencyConverter"
    participant Sync as "CurrencyRateSyncService"
    participant Prov as "ExchangeRateProviderInterface"
    participant Http as "WireHttpTransport (SSRF Guard)"
    participant DB as "Entries & RateHistoryRepository"

    Caller->>WC: syncRates(providerKey, date)
    WC->>Conv: syncRates(providerKey, date)
    Conv->>Sync: syncRates(providerKey, date)
    Sync->>Prov: fetchRates(baseCurrency, date)
    Prov->>Http: get(httpsEndpoint)
    Http-->>Prov: HttpResponse (XML validated vs XXE)
    Prov-->>Sync: ExchangeRateBatch
    Sync->>DB: CurrencyWriteLock::run() -> recordBatch() + live saveMany()
    Sync->>DB: update settings last_sync_at/provider/status on live syncs
    Sync-->>Conv: SyncResult
    Conv-->>WC: SyncResult
    WC->>WC: ___afterSync(SyncResult)
```

## 7. Admin Workspace (`ProcessCurrency`)

- **Inertia Controller**: Extends `Totoglu\React\Inertia\ProcessReact`, deriving sidebar sections and `NavJSON` dropdown items from `CurrencyWorkspaceManager` and lightweight `navCounts()`.
- **Dual-Mode Endpoints**: `inertiaFullPageAdmin()` returns `true` for `./convert/`, `./sync/`, and `./set-base/` so `AdminProcessExecutor` serves raw JSON responses and handles `303` Inertia redirects cleanly without classic theme wrapping; `Currency/Workspace` renders `./`, `./currencies/`, and `./history/`, while `./settings/` and `./edit/` delegate directly to `$entries->recordEditor()->handle()` (`Entries/RecordEditor`).
- **Unified Entry Editing (`DualSourceEditorSpec` + `CurrencyActionBar`)**: Both `./edit/?id=...` and `./settings/` construct a `DualSourceEditorSpec` handled through `$entries->recordEditor()->handle()` (`Entries/RecordEditor`, `revisions: 10`, lock/unlock, inline `?modal=1` rendering with `showInHeader: false`, and native ProcessWire notices), while `ProcessCurrency::inertiaShared()` merges `Entries::companionI18nProps()` and `Currency::hookCollectEditorExtensions()` injects the `Currency/CurrencyActionBar` `<ConfirmDialog>` `headerActions` island for confirmation-gated base promotion (`./set-base/`).

## 8. Security Boundaries

| Surface | Control |
| --- | --- |
| **RBAC Permissions** | `CurrencyAccess::hasSafePermission()` rejects numeric strings (`ctype_digit`) and checks `[a-zA-Z0-9_-]+`; gates `./settings/`, `./set-base/`, and `./edit/` deletions behind `currency-admin`, `./edit/` saves and `./sync/` behind `currency-manage` (blocking `currency-view` POSTs and create attempts without `?id=` with 403, and rejecting invalid or unknown `?id=` values), and `./`, `./currencies/`, `./history/`, `./convert/` behind `currency-view`. |
| **Demo Mode, CSRF & Request Bounds** | `./sync/`, `./convert/`, and `./set-base/` guard `$config->demo` (including `Inertia\Request::isDemoModeBlocked()`) with `403` JSON / `WirePermissionException` before method checks, and `CurrenciesDataProvider` enforces `$config->demo` guards on `mutate()`, `createQuickRecord()`, and `saveQuickEdit()`. Each POST-only action endpoint (`./sync/`, `./convert/`, `./set-base/`) bridges multi-source CSRF tokens (`POST`, JSON body, `HTTP_X_CSRF_TOKEN`, `HTTP_X_XSRF_TOKEN` raw/decoded, `HTTP_X_<TOKEN_NAME>`, `_token`, rejecting `> 512` bytes or control bytes) into unconditional `$session->CSRF->validate()`, rejects non-POST calls with HTTP `405` (`Allow: POST`), emits `Cache-Control: private, no-store` on JSON responses, enforces `is_scalar()` guards + `parseBooleanFlag()`, and caps JSON payloads at `262,144` bytes; `./edit/` and `./settings/` validate form CSRF and `$config->demo` via `$entries->recordEditor()->handle()` (plus explicit `$session->CSRF->validate()` on `./edit/` delete/`is_base` guards). |
| **Open-Redirect & Config Validation** | `./sync/` and `./set-base/` validate `return_to` via iterative `rawurldecode()` checks (blocking `%2e%2e`, `\`, scheme/protocol prefixes, and control bytes); `visitor_cookie_name` is constrained to `/^[a-zA-Z0-9_-]{1,64}$/` and rejects reserved ProcessWire session, `*_csrf`, `XSRF-TOKEN`, `PHPSESSID`, and `__Host-`/`__Secure-` cookie names (`CurrencyEntryGuard::reservedCookieNames()`). |
| **Input & Decimal DoS Bounds** | `DecimalMath` bounds mantissas to `128` digits, scientific exponents to `[-100, +100]`, minor units to `[0..8]`, and powers of 10 to `<= 256`, passing explicit `scale: 0` on every `bcmod()` call. |
| **SSRF Hardening (`WireHttpTransport`)** | Requires `ext-curl` (failing closed without an unpinned fallback) and permits `https://` URLs only; rejects userinfo credentials, control bytes, backslashes, trailing-dot hosts, and local/reserved hostnames; validates both `A` and `AAAA` DNS records on `assertSafePublicHttpsUrl()`/`isSafePublicHttpsUrl()` and pins IPv4-first OS lookups via `CURL_IPRESOLVE_V4` + `CURLOPT_RESOLVE` (or `CURL_IPRESOLVE_V6` + `CURLOPT_RESOLVE` for IPv6-only hosts) across up to `MAX_REDIRECTS = 3` manual hops against `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`, `0.0.0.0/8`, CGNAT `100.64.0.0/10`, `192.0.0.0/24`, TEST-NET-1/2/3 (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`), `192.88.99.0/24`, benchmarking (`198.18.0.0/15`, `2001:2::/48`), multicast (`224.0.0.0/4`), reserved (`240.0.0.0/4`), and restricts IPv6 strictly to IANA Global Unicast `2000::/3` (unwrapping IPv4-mapped `::ffff:a.b.c.d` and blocking `::/96`, `::ffff:0:0:0/96`, `64:ff9b::/96`, `100::/64`, ULA, link-local, site-local, multicast, Teredo `2001::/32`, ORCHID/v2 `2001:10::/28` & `2001:20::/28`, documentation `2001:db8::/32` & `3fff::/20`, 6to4 `2002::/16`); strips `Authorization`/`Cookie`/`Proxy-Authorization` cross-origin and enforces a 5 MiB (`5_242_880`) body cap. |
| **XML XXE Defense** | `EcbProvider` and `TcmbProvider` enforce 5 MiB XML limits, reject NUL bytes and `<!DOCTYPE` / `<!ENTITY` declarations (including DOM-level entity checks), guard scientific notation and zero divisors per XML node, validate ISO dates via `CurrencyDate`, and parse strictly with `LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOCDATA`. |
| **Visitor Cookie Safety** | `VisitorCurrencyResolver` checks session first, then validates active managed codes, rejects reserved session/CSRF/prefix cookie names, and reads/writes strictly via `$input->cookie` scoped to `$config->urls->root` with `httponly: true`, `samesite: 'Lax'`, `secure: (bool) $config->https`, and `fallback: false`. |
| **Query, Lock & CSV Injection** | `RateHistoryRepository` escapes selectors with `$sanitizer->selectorValue()`, `CurrencyWriteLock` serializes concurrent writes across MySQL, PostgreSQL, and SQLite, and `RateHistoryDataProvider` (delegating to `EntriesDataProvider`) enforces `CurrencyAccess::canView()`/`assertView()`, strips `editUrl` and row actions, rejects mutations with `WirePermissionException`, and neutralizes CSV cells with `EntryPorter::sanitizeCsvFormulaCell()`. |
