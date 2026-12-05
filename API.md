# Currency

Technical API reference for `ProcessWire\Currency`, `ProcessWire\ProcessCurrency`, `ProcessWire\SyncExchangeRatesTask`, `Totoglu\Currency\*`, and CLI commands under `Totoglu\Currency\Commands`.

## `ProcessWire\Currency`

`class Currency extends WireData implements Module`

Wired at `$this->wire()->currency` / `wire('currency')` (`autoload => false`, `singular => true`, `version => 103`, installs `ProcessCurrency`). Declares pull-discovery metadata in `getModuleInfo()` for `reactCapabilities` (`['workspace', 'icons', 'commandSearch', 'providers']`), `entriesBlueprints` (`['currency-']`), and `entriesHooks` (12 `Entries::*` hook names) so `Entries` and `React` discover Currency blueprints, hooks, workspace navigation, dashboard widgets, icons, command search, and data providers without eagerly booting `Currency` on unrelated requests.

### Constants

- `Currency::PERMISSION_ADMIN` (`'currency-admin'`)
- `Currency::PERMISSION_MANAGE` (`'currency-manage'`)
- `Currency::PERMISSION_VIEW` (`'currency-view'`)
- `Currency::ADMIN_ICONS` (`list<string>`: canonical icon keys registered into `React`'s `IconManager`)

### Static Accessors & Lifecycle

- `Currency::getModuleInfo(): array` (literal-only metadata including `reactCapabilities`, `entriesBlueprints`, and `entriesHooks`)
- `Currency::instance(?Wire $context = null): ?self`
- `Currency::requireInstance(?Wire $context = null): self` (throws `WireException` if unavailable; recommended entry point since `autoload => false`)
- `wired(): void` (registers PSR-4 namespaces and binds `$this->wire('currency', $this)`)
- `init(): void` (registers lazy `Entries` blueprint resolvers, hooks, and deferred `React` providers/admin extensions)
- `___install(): void` / `___upgrade(int|string $fromVersion, int|string $toVersion): void` / `___uninstall(): void` (idempotent install, live upgrade permission/blueprint/seed/cache/icon refresh, and zero-orphan uninstall)
- `resetState(): void` (clears request-scoped service instances and caches while preserving registered custom `ExchangeRateProviderInterface` adapters and `HttpTransportInterface`)
- `adminUrl(string $subPath = ''): string`
- `getModuleScriptAssets(): list<string>`
- `getModuleStyleAssets(): list<string>`

### Service Accessors & Extension Points

- `rateHistory(): RateHistoryRepository`
- `converter(): CurrencyConverter`
- `formatter(): MoneyFormatter`
- `visitor(): VisitorCurrencyResolver`
- `settings(): CurrencySettings`
- `setHttpTransport(?HttpTransportInterface $transport): self`
- `registerExchangeRateProvider(ExchangeRateProviderInterface $provider): self` (validates `[a-z0-9_-]{1,32}` keys, wires providers, and re-registers `CurrencyBlueprints` only when blueprints have already been materialized on `Entries`, leaving lazy resolvers intact otherwise)
- `providerOptions(): array<string, string>` (returns merged `[key => label]` options for built-in and registered custom providers)

### Currency, Conversion & Formatting Facade

- `baseCurrency(): CurrencyDefinition`
- `activeCurrencies(): list<CurrencyDefinition>`
- `resolveAllowedCurrencies(array $configuredCodes = [], bool $activeOnly = true): list<string>` (filters and preserves configured code order against active or all managed definitions; returns all active/managed codes when `$configuredCodes` is empty or none match, or `[]` when no managed currencies exist)
- `currencyOptions(?array $onlyCodes = null, bool $activeOnly = true): array<string, string>` (returns `CODE => Label` option pairs suitable for downstream select/combobox controls)
- `activeCurrency(): string`
- `setActiveCurrency(string $code): string`
- `money(string|int $amount, ?string $currency = null, bool $isMinor = false): Money` (constructs `Money` using the managed currency's `minor_units` when configured, falling back to `IntlCatalog::currencyMinorUnits()`, defaulting `$currency` to `baseCurrency()->code`)
- `exchangeRate(string $from, string $to, ?string $date = null, bool $applySpread = false): string` (returns an 8-decimal-place rate string: `1 $from = rate $to`)
- `convert(Money $money, string $toCurrency, ?string $date = null, bool $applySpread = true): ConversionResult`
- `format(Money $money, ?string $locale = null, array $options = []): string` (options: `accounting?: bool`, `symbol_override?: string`, `show_code?: bool`, `show_symbol?: bool`)
- `syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult` (persists history snapshots under `CurrencyWriteLock`, rejects future dates `> today`, updates currencies configured with `rate_source = 'auto'` or matching the synced provider key on live syncs while leaving `manual`, other provider-pinned currencies, and spot rates on historical backfills untouched, and invokes `afterSync(SyncResult $result)` unless `$dryRun` is true)

### Hookable Methods & Registered Entries Hooks

- `___resolveBlueprint(string $type, array $definition): array`
- `___afterSync(SyncResult $result): void`
- Registered `Entries` lifecycle hooks: `Entries::saveReady`, `Entries::saved`, `Entries::cloneItem`, `Entries::trash`, `Entries::delete`, `Entries::deleteMany`, `Entries::restore`, `Entries::emptyTrash`, `Entries::restoreRevision`, `Entries::restoreRevisionFields`, `Entries::collectEditorExtensions`, and `Entries::resolveReferenceEditUrl` (RBAC-checked edit/settings links for `Referenced By` panels).

## `ProcessWire\ProcessCurrency`

`class ProcessCurrency extends ProcessReact implements Module` (`requires => ['PHP>=8.4', 'ProcessWire>=3.0.271', 'Inertia', 'React', 'Entries', 'Currency']`, `permissionMethod => 'checkAccess'` (`currency-view|currency-manage|currency-admin`), `useNavJSON => true`, mounted at `Setup > Currencies`).

- `ProcessCurrency::getModuleInfo(): array`
- `ProcessCurrency::checkAccess(array $data = []): bool` (requires authenticated non-guest user with `currency-view`, `currency-manage`, or `currency-admin`)
- `inertiaFullPageAdmin(): bool` (returns `true` for `./convert/`, `./sync/`, and `./set-base/` so `AdminProcessExecutor` serves raw JSON responses and handles `303` Inertia redirects cleanly without classic theme wrapping)
- `getModuleScriptAssets(): list<string>` (merges `Currency`'s `dist/ProcessCurrency.js` with `Entries::getEditorScriptAssets()`, deduplicated)
- `getModuleStyleAssets(): list<string>` (merges `Currency`'s `dist/Currency.css` with `Entries::getEditorStyleAssets()`, deduplicated)
- `inertiaShared(): array<string, mixed>` (merges `parent::inertiaShared()` with `Entries::requireInstance($this)->companionI18nProps()`)
- `___translations(): array<string, array<string, string>>` (returns localized labels under `workspace` and `editor` keys, 1-to-1 with `ProcessCurrency.tsx`)
- `___executeNavJSON(array $options = []): string|array`

### HTTP Sub-Routes

| Method | Route | Permission | Description |
| --- | --- | --- | --- |
| `___execute(): string` | `./` | `currency-view` | Overview KPIs, active currencies, and live converter (`Currency/Workspace`) |
| `___executeCurrencies(): string` | `./currencies/` | `currency-view` | `CurrenciesDataProvider`-backed `DataViewport` (`currency:currencies`, `sort: sort_order`, `filters: ['rate_source']`, `saveViewEnabled: false`, `showCreateButton: false`, `AppShell` `recordHeader` CTAs) |
| `___executeHistory(): string` | `./history/` | `currency-view` | `RateHistoryDataProvider`-backed read-only `DataViewport` (`currency:history`, `locked: true`, `sort: -effective_date`, `filters: ['provider']`, `editUrl` stripped, `showCreateButton: false`, `exportEnabled: true`) |
| `___executeSettings(): string` | `./settings/` | `currency-admin` | Global `currency-settings` singleton delegated via `$entries->recordEditor()->handle()` (`Entries/RecordEditor`, `revisions: 10`, lock/unlock, `?modal=1` inline rendering with `showInHeader: false`) |
| `___executeEdit(): string` | `./edit/?id=...` | `currency-view` / `manage` / `admin` (delete) | Currency entry editor delegated via `$entries->recordEditor()->handle()` (`Entries/RecordEditor`, strict `?id=` UUID check, `Currency/CurrencyActionBar` `<ConfirmDialog>` `headerActions` island, `revisions: 10`, `parseBooleanFlag()`-parsed `_entries_delete_confirm` requiring `currency-admin`, scalar-guarded `restore_revision_id`, `is_base` spoof guard, `?modal=1` inline rendering) |
| `___executeSync(): string` | `./sync/` (`POST`) | `currency-manage` + CSRF | Guards `$config->demo` (`403` JSON / `WirePermissionException`), rejects `GET` (`405 Allow: POST`), bridges multi-source CSRF tokens (`POST`, JSON body, `X-CSRF-TOKEN`, `X-XSRF-TOKEN`, `X-<TOKEN_NAME>`, `_token`) into `$session->CSRF->validate()`, synchronizes rates (`provider`, `date`, `%2e%2e`-safe `return_to`), emits `Inertia::JSON_HTML_SAFE_FLAGS` JSON (`Cache-Control: private, no-store`) or `$this->message()`/`error()` + redirect |
| `___executeConvert(): string` | `./convert/` (`POST`) | `currency-view` + CSRF | Guards `$config->demo` (`403` JSON), rejects `GET` (`405 Allow: POST`), validates multi-source CSRF, rejects non-scalar payloads, parses boolean strings via `parseBooleanFlag()`, emits `Cache-Control: private, no-store` JSON envelope (`{ok: true, data: ...}` or `{ok: false, error: ...}`) |
| `___executeSetBase(): string` | `./set-base/` (`POST`) | `currency-admin` + CSRF | Guards `$config->demo` (`WirePermissionException`), rejects `GET` (`405 Allow: POST`), validates multi-source CSRF, promotes `code` cleanly via atomic `saveMany()` and rebases sibling rates |

## Value Objects & Domain Types

### `Totoglu\Currency\Value\Money`

`final readonly class Money`

- **Properties**: `public int $amountMinor`, `public string $currency` (3-letter uppercase ISO 4217), `public int $minorUnits` (`0..8`)
- **Factories**:
  - `Money::fromMinor(int $minor, string $currency, ?int $minorUnits = null): self`
  - `Money::fromMajor(string|int $major, string $currency, ?int $minorUnits = null, ?RoundingMode $roundingMode = null): self` (rejects `float` to prevent IEEE-754 drift)
  - `Money::zero(string $currency, ?int $minorUnits = null): self`
  - `Money::normalizeCurrencyCode(string $currency): string`
- **Operations & Comparison**:
  - `add(self $other): self` / `subtract(self $other): self` (throw `\InvalidArgumentException` on currency or `minorUnits` mismatch)
  - `multiply(string|int|float $factor, RoundingMode $mode = RoundingMode::HalfUp): self`
  - `percentage(string|int|float $percent, RoundingMode $mode = RoundingMode::HalfUp): self`
  - `allocate(array $ratios): list<self>` (largest-remainder integer distribution preserving exact sum `array_sum($parts) === $this->amountMinor`)
  - `applyIncrement(int $incrementMinor, RoundingMode $mode = RoundingMode::HalfUp): self` (cash rounding to nearest multiple of `$incrementMinor`)
  - `abs(): self` / `negate(): self`
  - `compare(self $other): int` / `equals(self $other): bool`
  - `isZero(): bool` / `isPositive(): bool` / `isNegative(): bool`
  - `toMajorString(): string` / `toDecimalFloat(): float`
  - `toArray(): array{amountMinor: int, amountMajor: string, currency: string, minorUnits: int}`

### `Totoglu\Currency\Domain\RoundingMode`

`enum RoundingMode: string`

- **Cases**: `HalfUp = 'half_up'`, `HalfEven = 'half_even'`, `HalfDown = 'half_down'`, `Ceil = 'ceil'`, `Floor = 'floor'`
- **Methods**:
  - `RoundingMode::fromString(string $value, self $default = self::HalfUp): self`

### `Totoglu\Currency\Domain\CurrencySettings`

`final readonly class CurrencySettings`

- **Properties & Defaults**: `activeProvider = 'ecb'`, `tcmbRateType = 'forex_selling'`, `autoSyncEnabled = true`, `syncIntervalHours = 24`, `defaultRoundingMode = RoundingMode::HalfUp`, `allowVisitorOverride = true`, `visitorCookieName = 'pw_currency'`, `visitorCookieDays = 30`, `historyRetentionDays = 365`, `lastSyncAt = ''`, `lastSyncProvider = ''`, `lastSyncStatus = ''`
- **Factory**: `CurrencySettings::fromEntries(Entries $entries): self`

### `Totoglu\Currency\Value\CurrencyDefinition`

`final readonly class CurrencyDefinition implements \Stringable`

- **Properties**: `string $id`, `string $code`, `string $title`, `string $symbol`, `int $minorUnits`, `string $exchangeRate`, `string $spreadPercent`, `int $roundingIncrement`, `string $rateSource`, `bool $isBase`, `bool $isActive`, `int $sortOrder`
- **Methods**: `toArray(): array`, `__toString(): string`

### `Totoglu\Currency\Value\ConversionResult`

`final readonly class ConversionResult`

- **Properties**: `Money $original`, `Money $converted`, `string $fxRate`, `string $provider`, `string $effectiveDate`, `bool $spreadApplied`
- **Methods**: `toArray(): array`

### `Totoglu\Currency\Value\ExchangeRateBatch`

`final readonly class ExchangeRateBatch`

- **Properties**: `string $provider`, `string $baseCurrency`, `string $effectiveDate`, `array<string, string> $rates`
- **Methods**: `rateFor(string $quoteCurrency): ?string`

### `Totoglu\Currency\Value\SyncResult`

`final readonly class SyncResult`

- **Properties**: `string $provider`, `string $baseCurrency`, `string $effectiveDate`, `int $updatedCount`, `int $historyCount`, `list<string> $skippedCodes = []`, `array<string, string> $rates = []`, `string $syncedAt = ''`
- **Methods**: `toArray(): array`

### `Totoglu\Currency\Value\HttpResponse`

`final readonly class HttpResponse`

- **Properties**: `int $statusCode`, `array<string, string> $headers`, `string $body`
- **Methods**: `isSuccess(): bool`

## Contracts & Providers

### `Totoglu\Currency\Contract\ExchangeRateProviderInterface`

- `key(): string`
- `label(): string`
- `fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch`

### `Totoglu\Currency\Contract\HttpTransportInterface`

- `get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse`

### `Totoglu\Currency\Http\WireHttpTransport`

`final class WireHttpTransport extends Wire implements HttpTransportInterface`

- `WireHttpTransport::MAX_RESPONSE_BYTES` (`5_242_880`, 5 MiB streamed write limit via `CURLOPT_WRITEFUNCTION` and body check)
- `__construct(?\Closure $dnsResolver = null)`: optional DNS resolver closure (`fn(string $host): list<string>`) for deterministic SSRF tests.
- `get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse`: requires `ext-curl` (failing closed otherwise), bounded timeout (`1..60s`), `followRedirects => false` (manual hop resolution up to `3` redirects), strips sensitive credentials (`authorization`, `cookie`, `proxy-authorization`) cross-origin, enforces `MAX_RESPONSE_BYTES`, resolves IPv4-first OS addresses pinned via `CURL_IPRESOLVE_V4` + `CURLOPT_RESOLVE` (or `CURL_IPRESOLVE_V6` + `CURLOPT_RESOLVE` when only IPv6 `AAAA` records exist) without falling back to unpinned or unbounded streams.
- `WireHttpTransport::assertSafePublicHttpsUrl(string $url, ?\Closure $dnsResolver = null): void`: validates both resolved `A` and `AAAA` DNS records against public internet targets without trailing dots, backslashes, or embedded credentials. Blocks IPv4 private/reserved ranges, `0.0.0.0/8`, RFC 6598 CGNAT (`100.64.0.0/10`), `192.0.0.0/24`, TEST-NET-1/2/3 (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`), `192.88.99.0/24`, benchmarking (`198.18.0.0/15`), multicast (`224.0.0.0/4`), and reserved (`240.0.0.0/4`). Restricts IPv6 strictly to IANA Global Unicast (`2000::/3`) while unwrapping IPv4-mapped `::ffff:a.b.c.d` addresses and blocking documentation (`2001:db8::/32`, `3fff::/20` RFC 9637), Teredo (`2001::/32`), benchmarking (`2001:2::/48`), ORCHID (`2001:10::/28`, `2001:20::/28`), and 6to4 (`2002::/16`). Throws `\InvalidArgumentException` on failure.
- `WireHttpTransport::isSafePublicHttpsUrl(string $url, ?\Closure $dnsResolver = null): bool`

### Built-in Rate Providers

- `Totoglu\Currency\Provider\EcbProvider`:
  - `EcbProvider::DEFAULT_DAILY_URL` (`'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml'`)
  - `EcbProvider::DEFAULT_HISTORY_90D_URL` (`'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml'`)
  - `__construct(HttpTransportInterface $transport, string $endpointUrl = self::DEFAULT_DAILY_URL)`
  - `key(): string` (`'ecb'`), `label(): string`, `fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch`, `parseXml(string $xml, string $baseCurrency, ?string $targetDate = null): ExchangeRateBatch`
- `Totoglu\Currency\Provider\TcmbProvider`:
  - `TcmbProvider::DEFAULT_TODAY_URL` (`'https://www.tcmb.gov.tr/kurlar/today.xml'`)
  - `__construct(HttpTransportInterface $transport, string $rateType = 'forex_selling', string $endpointUrl = self::DEFAULT_TODAY_URL)`
  - `key(): string` (`'tcmb'`), `label(): string`, `fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch` (skips weekends and looks back up to 5 business days on historical HTTP 404 holidays), `parseXml(string $xml, string $baseCurrency, ?string $fallbackDate = null): ExchangeRateBatch`
- `Totoglu\Currency\Provider\ManualProvider`:
  - `__construct(?Entries $entries = null)`
  - `key(): string` (`'manual'`), `label(): string`, `fetchRates(string $baseCurrency, ?string $date = null): ExchangeRateBatch`

## Core Services

### `Totoglu\Currency\Service\CurrencyConverter`

- `__construct(Entries $entries, RateHistoryRepository $rateHistory)`
- `setTransport(?HttpTransportInterface $transport): self`
- `transport(): HttpTransportInterface`
- `registerProvider(ExchangeRateProviderInterface $provider): self`
- `providerOptions(): array<string, string>`
- `resetCache(): void`
- `settings(): CurrencySettings`
- `provider(?string $key = null): ExchangeRateProviderInterface`
- `baseCurrency(): CurrencyDefinition`
- `activeCurrencies(): list<CurrencyDefinition>`
- `allCurrencies(): list<CurrencyDefinition>`
- `findCurrency(string $code, bool $activeOnly = false): ?CurrencyDefinition`
- `resolveAllowedCurrencies(array $configuredCodes = [], bool $activeOnly = true): list<string>`
- `currencyOptions(?array $onlyCodes = null, bool $activeOnly = true): array<string, string>`
- `setBaseCurrency(string $code, bool $rebaseExistingRates = true): CurrencyDefinition` (delegates to `CurrencyRateSyncService::setBaseCurrency()`)
- `normalizeCurrencyEntryForSave(EntryItem $item, bool $isRevisionRestore = false, ?string $restorePreviousBaseId = null): bool`
- `normalizeSettingsEntryForSave(EntryItem $item, bool $sanitizeInvalidCookie = false): bool`
- `assertCanRemoveEntry(EntryItem $item): void`
- `exchangeRate(string $from, string $to, ?string $date = null, bool $applySpread = false): string` (validates any non-empty `$date` via `CurrencyDate::normalize()` before short-circuiting identity pairs)
- `convert(Money $money, string $toCurrency, ?string $date = null, bool $applySpread = true): ConversionResult` (validates any non-empty `$date` strictly even when `$from === $to`)
- `syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult` (delegates to `CurrencyRateSyncService::syncRates()`)

### `Totoglu\Currency\Service\CurrencyRateSyncService`

`final class CurrencyRateSyncService extends Wire`

- `__construct(Entries $entries, RateHistoryRepository $rateHistory, CurrencyEntryGuard $entryGuard, \Closure $cacheReset, \Closure $settingsResolver, \Closure $providerResolver, \Closure $baseCurrencyResolver)`
- `setBaseCurrency(string $code, bool $rebaseExistingRates = true): CurrencyDefinition` (updates siblings and promoted base atomically under `CurrencyWriteLock::run()` via `Entries::saveMany()`, preserving `STATUS_LOCKED`)
- `syncRates(?string $providerKey = null, ?string $date = null, bool $dryRun = false): SyncResult` (rejects future dates `> today`, executes network fetch outside DB locks, re-validates base currency inside `CurrencyWriteLock::run()`, persists history + dirty non-manual currencies via `saveMany()` + settings metadata + retention pruning; `$dryRun` skips DB writes and historical backfills leave spot rates and `last_sync_*` untouched)

### `Totoglu\Currency\Service\MoneyFormatter`

- `__construct(?CurrencyConverter $converter = null)`
- `format(Money $money, ?string $locale = null, array $options = []): string` (uses PHP `ext-intl` `NumberFormatter` inside float-safe bounds `999_999_999_999_999` minor units when `minorUnits > 0` or `9_007_199_254_740_992` when `minorUnits === 0`, and falls back to `PHP_INT_MIN`-safe, locale-aware string formatting without `abs()` overflows)

### `Totoglu\Currency\Service\VisitorCurrencyResolver`

- `__construct(CurrencyConverter $converter)`
- `activeCurrency(): string` (resolves visitor code session-first, then `$input->cookie` while ignoring reserved session/CSRF cookie names, falling back to `baseCurrency()->code`)
- `setActiveCurrency(string $code): string` (validates active currency, stores in `$session->setFor('Currency', ...)`, rejects reserved session/CSRF/prefix cookie names, and writes `HttpOnly; SameSite=Lax` cookie via `$input->cookie->set(..., ['fallback' => false])`)
- `clearActiveCurrency(): void`

### `Totoglu\Currency\Service\CurrencyEntryGuard`

`final class CurrencyEntryGuard extends Wire`

- `__construct(Entries $entries, \Closure $validProvidersResolver)`
- `isInBaseTransition(): bool`
- `runWithBaseTransition(callable $callback): mixed`
- `runWithKnownBaseId(string $baseId, callable $callback): mixed`
- `ensureActiveBaseFields(EntryItem $baseItem): bool`
- `normalizeCurrencyEntryForSave(EntryItem $item, bool $isRevisionRestore = false, ?string $restorePreviousBaseId = null): bool`
- `normalizeSettingsEntryForSave(EntryItem $item, bool $sanitizeInvalidCookie = false): bool`
- `assertCanRemoveEntry(EntryItem $item): void`
- `hydrateCurrencyDefinition(EntryItem $item): ?CurrencyDefinition`
- `CurrencyEntryGuard::normalizeProviderKey(string $providerKey): string`
- `CurrencyEntryGuard::normalizeActiveProvider(mixed $raw, ?array $validProviders = null): string`
- `CurrencyEntryGuard::normalizeTcmbRateType(mixed $raw): string`
- `CurrencyEntryGuard::reservedCookieNames(ProcessWire $wire): list<string>` (returns ProcessWire session, `*_csrf`, `__Host-*_csrf`, `XSRF-TOKEN`, and `PHPSESSID` names)
- `CurrencyEntryGuard::isReservedCookieName(string $cookieName, array $reservedNames): bool` (rejects reserved names case-insensitively and `__Host-`/`__Secure-` prefixes)
- `CurrencyEntryGuard::normalizeVisitorCookieName(mixed $raw, bool $defaultWhenBlank = false, bool $sanitizeInvalid = false, ?array $forbiddenNames = null): string`
- `CurrencyEntryGuard::normalizeSyncIntervalHours(mixed $raw): int` (clamps `1..168`, default `24`)
- `CurrencyEntryGuard::normalizeVisitorCookieDays(mixed $raw): int` (clamps `1..365`, default `30`)
- `CurrencyEntryGuard::normalizeHistoryRetentionDays(mixed $raw): int` (clamps `0..3650`, default `365`)
- `CurrencyEntryGuard::resolveTitle(mixed $raw, string $code): string`
- `CurrencyEntryGuard::resolveSymbol(mixed $raw, string $code): string`
- `CurrencyEntryGuard::normalizeMinorUnits(mixed $raw, string $code): int` (clamps `0..8`)
- `CurrencyEntryGuard::normalizeExchangeRate(mixed $raw, string $code, bool $isBase, bool $strict = true): string`
- `CurrencyEntryGuard::normalizeSpreadPercent(mixed $raw, string $code, bool $strict = true): string`
- `CurrencyEntryGuard::normalizeRoundingIncrement(mixed $raw): int` (clamps `1..10000`)
- `CurrencyEntryGuard::normalizeRateSource(mixed $raw, string $default = 'auto'): string`
- `CurrencyEntryGuard::normalizeSortOrder(mixed $raw): int` (default `100`)

### `Totoglu\Currency\Provider\CurrenciesDataProvider`

- `final class CurrenciesDataProvider extends Wire implements ReactDataProviderInterface, ReactFieldSchemaProvider, ReactViewsProvider, ReactBulkFieldsProvider, ReactExportProvider, ReactSummaryProvider, ReactQuickEditProvider, ReactRecordActionsProvider, ReactReorderProvider`
- Registered under prefix `currency` (`currency:currencies`), pinning `type => 'currency-currencies'` in `__construct()` and `applyOptions()`.
- Overridden controls: `statusOptions()` omits `'trash'` for non-admins; `isLocked()`, `inlineEditableFields()`, `bulkEditableFields()`, and `supportsQuickEdit()` enforce `CurrencyAccess::canManage()` (and strip `code`); `mutate()`, `createQuickRecord()`, and `saveQuickEdit()` guard `$config->demo` and `CurrencyAccess::canManage()`; `resolveQuickEditForm()` and `saveQuickEdit()` reject trashed records (preventing 403 Quick Edit links and edits on trashed rows); `mutate()` rejects inline `OP_UPDATE_FIELD`/`OP_TOGGLE_FIELD` updates to `code` with `WirePermissionException` and strips `code` from bulk `fields`/`values` payloads; `recordActions()` hides `OP_DUPLICATE` on all rows and `OP_TOGGLE_STATUS` / `OP_TRASH` / `OP_DELETE` on the active base row; `query()`, `findById()`, `computeSummaries()`, and `export()` enforce `CurrencyAccess::canAdmin()` on trash queries/records (`trashCount: 0` and empty results for non-admins; `WirePermissionException` on non-admin trash exports); `decorateRecord()` decorates the base row `code` cell with `★ Base` and strips `editUrl` to `''` on trashed rows; `exportFormats()` and `export()` enforce `CurrencyAccess::canManage()` / `assertManage()`.

### `Totoglu\Currency\Provider\RateHistoryDataProvider`

- `final class RateHistoryDataProvider extends Wire implements ReactDataProviderInterface, ReactFieldSchemaProvider, ReactViewsProvider, ReactExportProvider, ReactSummaryProvider, ReactRecordActionsProvider`
- Registered under prefix `currency` (`currency:history`), pinning `type => 'currency-rate-history'` and `sortable => false`.
- Always locked (`isLocked() === true`), omits `'trash'` from `statusOptions()`, always returns `trashCount: 0`, rejects `statusFilter='trash'` and trashed records across `query()`, `findById()`, `computeSummaries()`, and `export()`, strips `editUrl` (`''`) on all queried/fetched `ReactRecord` objects (preventing 403 links to hidden `ProcessEntries` edit URLs), returns `[]` from `recordActions()`, throws `WirePermissionException` on `mutate()`, and gates `exportFormats()`/`export()` behind `CurrencyAccess::canView()`/`assertView()`.

## Storage & Support Utilities

### `Totoglu\Currency\Storage\CurrencyBlueprints`

- `CurrencyBlueprints::PREFIX` (`'currency-'`)
- `CurrencyBlueprints::TYPE_SETTINGS` (`'currency-settings'`)
- `CurrencyBlueprints::TYPE_CURRENCIES` (`'currency-currencies'`)
- `CurrencyBlueprints::TYPE_RATE_HISTORY` (`'currency-rate-history'`)
- `allTypes(): list<string>`
- `registerLazyResolvers(Entries $entries): void`
- `register(Entries $entries, bool $force = false): void`
- `isRegistered(Entries $entries): bool`
- `forgetRegistered(Entries $entries): void`
- `definitions(?Currency $currencyMod = null): array<string, array<string, mixed>>`

### `Totoglu\Currency\Storage\CurrencySeeds`

- `CurrencySeeds::seed(Entries $entries, bool $fillMissing = false): array{created: int, skipped: int}`

### `Totoglu\Currency\Storage\RateHistoryRepository`

`final class RateHistoryRepository extends Wire`

- `__construct(Entries $entries)`
- `RateHistoryRepository::buildEntryName(string $provider, string $baseCurrency, string $quoteCurrency, string $effectiveDate): string`
- `record(string $baseCurrency, string $quoteCurrency, string $rateDecimal, string $provider, string $effectiveDate, ?string $fetchedAt = null): void`
- `recordBatch(ExchangeRateBatch $batch, ?string $fetchedAt = null): int` (`CurrencyWriteLock` advisory lock/transaction coordination + `$entries->saveMany()`)
- `findRateOnOrBefore(string $baseCurrency, string $quoteCurrency, string $date, ?string $provider = null): ?array{rateDecimal: string, provider: string, effectiveDate: string, fetchedAt: string}`
- `findCrossRateOnOrBefore(string $fromCurrency, string $toCurrency, string $date, ?string $preferredBase = null): ?array{rateDecimal: string, provider: string, effectiveDate: string, fetchedAt: string}` (queries distinct stored base currencies first, supports direct/inverse legs, and prefers matching provider on the second leg)
- `countRows(): int` / `latestFetchedAt(): string` / `pruneOlderThan(int $retentionDays): int` (clamped `<= 36500` days)

### `Totoglu\Currency\Support\CurrencyWriteLock`

- `CurrencyWriteLock::LOCK_PREFIX` (`'pw_cur_write_'`)
- `CurrencyWriteLock::run(Entries $entries, callable $callback): mixed` (re-entrant multi-dialect write lock: MySQL DB-scoped `GET_LOCK` + transaction rejecting uncommitted outer transactions, PostgreSQL `pg_advisory_xact_lock` inside transaction, SQLite/other transaction serialization)
- `CurrencyWriteLock::executeForDialect(string $dialect, string $lockName, callable $transactionRunner, callable $sqlExecutor, callable $callback, ?string $reentrancyKey = null, bool $inOuterTransaction = false): mixed`

### `Totoglu\Currency\Support\CurrencyDate`

- `CurrencyDate::isValid(string $date): bool` (strict `YYYY-MM-DD` calendar check via `checkdate`)
- `CurrencyDate::normalize(string $date): string` (trims and validates `YYYY-MM-DD`; throws `\InvalidArgumentException`)
- `CurrencyDate::resolveOrToday(?string $date = null): string`

### `Totoglu\Currency\Support\CurrencyAccess`

- `CurrencyAccess::PERMISSION_ADMIN`, `PERMISSION_MANAGE`, `PERMISSION_VIEW`
- `allPermissions(): list<string>`
- `canView(?User $user = null): bool` / `canManage(?User $user = null): bool` / `canAdmin(?User $user = null): bool`
- `assertView(?User $user = null): void` / `assertManage(?User $user = null): void` / `assertAdmin(?User $user = null): void`
- `hasSafePermission(User $user, string $permission): bool`

### `Totoglu\Currency\Support\CurrencyWorkspaceManager`

- `__construct(Entries $entries)`
- `navCounts(): array{baseCode: string, activeCount: int, historyCount: int}`
- `telemetry(): array<string, mixed>`
- `buildNavSections(string $activeTab, string $baseUrl, array $telemetry, ?User $user = null): array`
- `buildNavJsonItems(array $telemetry, ?User $user = null): array`
- `configureCurrenciesViewport(string $baseUrl, React $react): array<string, mixed>`
- `configureHistoryViewport(string $baseUrl, React $react): array<string, mixed>`

### `Totoglu\Currency\Support\DecimalMath`

Exact arbitrary-precision `ext-bcmath` decimal calculator with zero binary floating-point rounding drift (bounded to `128` mantissa digits, `[-100, +100]` scientific exponent, and `<= 256` scale shift to prevent memory DoS):

- `DecimalMath::parseDecimal(string|int|float $value): array{sign: int, digits: numeric-string, scale: int}`
- `DecimalMath::toFixed(string|int|float $value, int $scale = 8, RoundingMode $mode = RoundingMode::HalfUp): string`
- `DecimalMath::majorToMinor(string|int $major, int $minorUnits, ?RoundingMode $roundingMode = null): int`
- `DecimalMath::multiplyMinor(int $amountMinor, string|int|float $factor, RoundingMode $mode = RoundingMode::HalfUp): int`
- `DecimalMath::convertMinor(int $amountMinor, int $fromMinorUnits, int $toMinorUnits, string $fxRate, RoundingMode $mode = RoundingMode::HalfUp): int`
- `DecimalMath::multiply(string|int|float $a, string|int|float $b, int $resultScale = 8, RoundingMode $mode = RoundingMode::HalfUp): string`
- `DecimalMath::divide(string|int|float $dividend, string|int|float $divisor, int $resultScale = 8, RoundingMode $mode = RoundingMode::HalfUp): string`
- `DecimalMath::formatMinorAsMajor(int $amountMinor, int $minorUnits): string`
- `DecimalMath::roundBigIntDivision(string $numerator, string $denominator, RoundingMode $mode = RoundingMode::HalfUp): string`
- `DecimalMath::compare(string|int|float $a, string|int|float $b): int`
- `DecimalMath::toSafeInt(string $value): int`
- `DecimalMath::scaleByPow10(string $digits, int $power): string`
- `DecimalMath::pow10(int $power): string`
- `DecimalMath::formatScaledInt(string $scaledInt, int $scale): string`
- `DecimalMath::asNumericString(string $value): string`

## CLI Commands & Scheduled Tasks

| Component | Class | Options / Schedule |
| --- | --- | --- |
| `currency:sync` | `Totoglu\Currency\Commands\CurrencySyncCommand` | `-p\|--provider`, `-d\|--date`, `--dry-run`, `--json` |
| `currency:list` | `Totoglu\Currency\Commands\CurrencyListCommand` | `-a\|--all`, `--json` |
| `currency:doctor` | `Totoglu\Currency\Commands\CurrencyDoctorCommand` | `--json` (returns `Command::FAILURE` and `ok: false` with `data` diagnostics when unhealthy) |
| Cron Task | `ProcessWire\SyncExchangeRatesTask` (`schedule/SyncExchangeRatesTask.php`) | `schedule(Event $schedule): void` (`hourly()`), `handle(): void` (runs when `autoSyncEnabled`, `activeProvider !== 'manual'`, and elapsed `>= max(60, (syncIntervalHours * 3600) - 300)`) |
