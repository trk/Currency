---
description: "Architecture, dependency boundaries, exact minor-unit invariants, storage schema, and verification rules for the Currency ProcessWire module."
---

# Currency Developer Guidelines (`AGENTS.md`)

## Module Identity & Dependency Boundaries

- **Directory:** `site/modules/Currency/`
- **Main Module:** `ProcessWire\Currency` (`Currency.module.php`, registered at `$wire->currency`, `autoload => false`, `singular => true`, literal-only `getModuleInfo()` pull-discovery keys: `reactCapabilities`, `entriesBlueprints`, `entriesHooks`)
- **Admin Process Module:** `ProcessWire\ProcessCurrency` (`ProcessCurrency.module.php`, `extends ProcessReact`)
- **Strict Dependency Layer:** `Currency` depends strictly on `Inertia`, `React`, and `Entries`. Never add code, classes, blueprint keys, CSS selectors, comments, or tests referencing downstream or sibling modules (`LayeringTest.php` fails on any reference).
- **Scoped Prefixes:** All frontend CSS classes and data hooks use `currency-` / `data-currency-*`.

## Boot & Classloading Rules

- `Totoglu\Currency` (`src/`) and `Totoglu\Currency\Commands` (`commands/`) are registered once inside `Currency::__construct()` and `Currency::wired()` via `$this->wire()->classLoader->addNamespace()`.
- `static getModuleInfo()` must stay literal-only so ProcessWire module metadata scanning never triggers `src/` autoloading prematurely.
- Custom data providers (`currency:currencies` -> `CurrenciesDataProvider`, `currency:history` -> `RateHistoryDataProvider`) always defer via `React::deferProviderRegistration()`. Admin icons, workspace (`currency`), dashboard widget (`currency-overview`), and command search (`currency`) register lazily only when `React::instance($this)->shouldRegisterFieldHooks()` is true.
- Hidden `Entries` blueprints (`currency-settings`, `currency-currencies`, `currency-rate-history`) register lazily under prefix `currency-` via `CurrencyBlueprints::registerLazyResolvers()`.

## Monetary & Decimal Invariants

- Store and compute monetary amounts exclusively in integer minor units inside `Totoglu\Currency\Value\Money` alongside explicit `$minorUnits` (`0..8`) and uppercase ISO 4217 `$currency`.
- `Money::fromMajor(string|int $major, ...)` must accept decimal strings or integers and parse them cleanly via `DecimalMath` without casting to `float` prior to scaling.
- `Money::allocate(array $ratios)` must guarantee exact minor-unit conservation (`sum($parts) === $this->amountMinor`) via largest-remainder allocation.
- Exchange rates (`exchange_rate`, `rate_decimal`) are stored and calculated to 8 decimal places relative to `1` base currency unit using `DecimalMath` (`ext-bcmath`).

## `Entries` Persistence & Lifecycle Invariants

- **Blueprints (`CurrencyBlueprints`):** Keep `hidden => true`, zero collisions with `EntryItem::SYSTEM_KEYS`, `revisions => 10` on editable schemas (`currency-settings`, `currency-currencies`), `sluggable => false`, `sort => 'sort_order'`, `layouts => ['table']`, and `filters => ['rate_source']` on `currency-currencies` (no preset `views`, no `is_active` toggle; active state is managed solely via native `EntryItem::STATUS_PUBLISHED` vs `STATUS_UNPUBLISHED`, and `is_base` stays hidden metadata rendered as a `★ Base` badge inside the `code` cell), using native `FieldDefinition` validation (`maxLength`, `pattern`, `messages`) and column hints (`mono`, `align`). Both `ProcessCurrency::executeSettings()` and `executeEdit()` delegate via `DualSourceEditorSpec` to `$entries->recordEditor()->handle()` (`Entries/RecordEditor` with `inlineSingle: $isModal`, `modal: $isModal`, `showInHeader: !$isModal` for `?modal=1` inline rendering, `_entries_delete_confirm`, and `restore_revision_id`), while `ProcessCurrency::inertiaShared()` merges `Entries::companionI18nProps()` and `Currency::hookCollectEditorExtensions()` injects the `Currency/CurrencyActionBar` `<ConfirmDialog>` React island into `headerActions`.
- **Rate History (`currency-rate-history` + `RateHistoryRepository`):** Stores normalized daily snapshots inside `Entries` (`locked => true`, `revisions => 0`, `sluggable => false`, `rate_decimal` stored as non-indexed exact `text`, `effective_date` stored as `date` `Y-m-d` validated by `CurrencyDate`, `fetched_at` stored as `datetime` `Y-m-d H:i:s`). `CurrencyWriteLock` serializes batch upserts (`RateHistoryRepository`), `setBaseCurrency()`, and `syncRates()` across MySQL (`GET_LOCK` + transaction, rejecting uncommitted outer transactions), PostgreSQL (`pg_advisory_xact_lock` inside transaction), and SQLite (transaction), writing atomically via `$entries->saveMany()` (`STATUS_PUBLISHED | STATUS_LOCKED`) and pruning expired records via `$entries->deleteMany()`.
- **Lifecycle Hooks & Write Invariants (`Currency`):** Hook `Entries::saveReady` / `Entries::saved` (covering `save()`, `saveMany()`, and `updateMany()`), `Entries::cloneItem` (blocking cloning of protected Currency entries), `Entries::trash`, `Entries::delete`, `Entries::deleteMany` (materializing `Traversable`/`Generator` inputs before inspection), `Entries::restore`, `Entries::emptyTrash`, `Entries::restoreRevision`, `Entries::restoreRevisionFields` (capturing active base ID pre-restore so single-pass `saveReady` repair preserves base invariants and clearing pending state cleanly), `Entries::collectEditorExtensions` (`Currency/CurrencyActionBar`), and `Entries::resolveReferenceEditUrl` (RBAC-checked edit/settings links for async and classic `Referenced By` panels).
- **`___uninstall()` Zero-Orphan Policy:** Remove registered hooks, call `$entries->purgeTypes(CurrencyBlueprints::allTypes(), ['currency', CurrencyBlueprints::PREFIX])`, call `CurrencyBlueprints::forgetRegistered($entries)`, delete all `currency-*` permissions, call `$wire->log->delete('currency')`, purge `Currency` `WireCache` and `$session->removeAllFor('Currency')`, call `$wire->fuel->remove('currency')`, `React::forgetDeferredRegistrations($this)`, `React::forgetSharedWorkspace('currency', $this->wire())`, `React::forgetSharedWidget('currency-overview', $this->wire())`, and unregister `'currency'` / `'currency-overview'` from `commandSearch()`, `workspaces()`, `widgets()`, and `providers()->unregisterFactory('currency')` when resolved.

## Security & Outbound HTTP Seams

- Enforce `CurrencyAccess` (`currency-view`, `currency-manage`, `currency-admin`) on every admin route and action (including strict `?id=` UUID/existence checks and pre-CSRF-validated 403 guards for `currency-view` POST / delete / `is_base` spoof). `ProcessCurrency::getModuleInfo()` declares `'permissionMethod' => 'checkAccess'` without `'permission'` so `currency-admin`-only and `currency-manage`-only roles are not blocked by `ModulesLoader::hasPermission()`. Guard named permission lookups against numeric-string IDs.
- Keep `composer.json` free of a hardcoded `"version"` key (Git VCS tags are canonical).
- Guard `$config->demo` (including `Inertia\Request::isDemoModeBlocked()`) on `./sync/`, `./convert/`, and `./set-base/` (`403` JSON / `WirePermissionException`) before method checks, and in `CurrenciesDataProvider` (`mutate()`, `createQuickRecord()`, `saveQuickEdit()`). On those three POST-only action endpoints (`./sync/`, `./convert/`, `./set-base/`), bridge multi-source CSRF tokens (`POST`, JSON body, `HTTP_X_CSRF_TOKEN`, `HTTP_X_XSRF_TOKEN` raw/decoded, `HTTP_X_<TOKEN_NAME>`, `_token`) into unconditional `$this->wire()->session->CSRF->validate()`, reject non-POST calls with HTTP 405 (`Allow: POST`), and emit `Cache-Control: private, no-store` on authenticated JSON responses; `./edit/` and `./settings/` validate form CSRF and `$config->demo` via `$entries->recordEditor()->handle()` (plus explicit `$this->wire()->session->CSRF->validate()` on `./edit/` delete/`is_base` spoof guards). Guard all raw request/entry fields against non-scalar array inputs.
- All outbound HTTP fetches require `ext-curl` and use `HttpTransportInterface` (`WireHttpTransport` by default), enforcing `https://`-only, pinned IPv4/IPv6 DNS validation (IANA `2000::/3` IPv6 allow-list, full IPv4/IPv6 CIDR and redirect rules documented in `docs/ARCHITECTURE.md`), 5 MiB streamed body caps, and XXE-hardened XML parsing (`LIBXML_NONET` + NUL-byte/`DOCTYPE`/`ENTITY` rejection).
- Visitor currency cookies (`VisitorCurrencyResolver`) read session-first, then strictly through `$this->wire()->input->cookie` (`fallback: false`, zero raw `$_COOKIE` access), rejecting reserved ProcessWire session, `*_csrf`, `XSRF-TOKEN`, `PHPSESSID`, and `__Host-`/`__Secure-` cookie names (`CurrencyEntryGuard::reservedCookieNames()`).

## Frontend, Icons & 6-Locale Translation Parity

- Frontend entry `resources/ts/entries/ProcessCurrency.tsx` and CSS `resources/css/entries/Currency.css` compile standalone to `dist/ProcessCurrency.js` (`Currency/Workspace` page + `Currency/CurrencyActionBar` island) and `dist/Currency.css` via `@pw/react/*` globals (`window.ReactWorkspaceRuntime`). Keep `npm --prefix site/modules/Currency run build` warning-free with zero extra chunks, while `ProcessCurrency` merges `$entries->getEditorScriptAssets()`/`StyleAssets()` for delegated `Entries/RecordEditor` navigation.
- Every icon in `Currency::ADMIN_ICONS` and TSX must exist verbatim in `site/modules/React/dist/vector-icons.json`.
- Maintain 1-to-1 key parity between `ProcessCurrency::___translations()` and `ProcessCurrency.tsx` `t()` lookups, plus 100% synchronized `languages/{en,tr,de,fr,es,ru}.csv` translation files (`LanguagePacksTest.php`).
- All PHP test files under `tests/` must begin with `<?php // __(file-not-translatable)` on line 1.

## Sequential Verification Commands

Run module checks sequentially after edits:

```sh
php vendor/bin/wire version --json
php -l site/modules/Currency/Currency.module.php && php -l site/modules/Currency/ProcessCurrency.module.php
composer validate --strict --working-dir=site/modules/Currency
./vendor/bin/phpstan analyse -c site/modules/Currency/phpstan.neon --no-progress --memory-limit=1G
npm --prefix site/modules/Currency run typecheck && npm --prefix site/modules/Currency run test:unit && npm --prefix site/modules/Currency run build
./vendor/bin/pest site/modules/Currency/tests
php vendor/bin/wire boost:validate --module=Currency --strict --json
php vendor/bin/wire currency:doctor --json
php vendor/bin/wire test:e2e --module=Currency --json
```
