<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Icon\IconManager;
use Totoglu\React\Inertia\ProcessReact;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Currency\Support\CurrencyWorkspaceManager;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Entries\Bridge\DualSourceEditorSpec;
use Totoglu\Entries\Bridge\RecordSourceConfig;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Schema\Blueprint;

class ProcessCurrency extends ProcessReact
{
	private const int MAX_JSON_BODY_BYTES = 131072;

	private ?CurrencyWorkspaceManager $cachedWorkspaceManager = null;

	/**
	 * @param array<string, mixed> $data
	 */
	public static function checkAccess(array $data = []): bool
	{
		$user = isset($data['user']) && $data['user'] instanceof User ? $data['user'] : null;
		Currency::instance($user);

		return CurrencyAccess::canView($user);
	}

	public function init(): void
	{
		parent::init();

		Currency::requireInstance($this);
		IconManager::registerAdminIcons(Currency::ADMIN_ICONS);
		$isInertiaOrAjax = $this->wire()->config->ajax
			|| strtolower(trim((string) ($_SERVER['HTTP_X_INERTIA'] ?? ''))) === 'true';
		if (!$isInertiaOrAjax) {
			try {
				$this->react()->icons()->ensureAdminCss();
			} catch (\Throwable) {
			}
		}

		$entries = Entries::requireInstance($this);
		CurrencyBlueprints::register($entries);
	}

	public function inertiaFullPageAdmin(): bool
	{
		$input = $this->wire()->input;
		$seg1 = strtolower(trim((string) $input->urlSegment1));
		if (in_array($seg1, ['convert', 'sync', 'set-base'], true)) {
			return true;
		}

		return parent::inertiaFullPageAdmin();
	}

	/**
	 * @return list<string>
	 */
	public function getModuleScriptAssets(): array
	{
		$assets = Currency::instance($this)?->getModuleScriptAssets() ?? [];
		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			foreach ($entries->getEditorScriptAssets() as $editorScript) {
				if (!in_array($editorScript, $assets, true)) {
					$assets[] = $editorScript;
				}
			}
		}

		return $assets;
	}

	/**
	 * @return list<string>
	 */
	public function getModuleStyleAssets(): array
	{
		$assets = Currency::instance($this)?->getModuleStyleAssets() ?? [];
		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			foreach ($entries->getEditorStyleAssets() as $editorStyle) {
				if (!in_array($editorStyle, $assets, true)) {
					$assets[] = $editorStyle;
				}
			}
		}

		return $assets;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function inertiaShared(): array
	{
		return array_merge(
			parent::inertiaShared(),
			Entries::requireInstance($this)->companionI18nProps(),
		);
	}

	/**
	 * Static UI translation catalog exposed to `ProcessCurrency.tsx` (`i18n.ProcessCurrency`).
	 *
	 * @return array<string, mixed>
	 */
	public function ___translations(): array
	{
		return Inertia::withoutEntityEncoding(fn(): array => [
			'workspace' => [
				'title' => $this->_('Currencies'),
				'addCurrency' => $this->_('New Currency'),
				'syncNow' => $this->_('Sync Exchange Rates Now'),
				'syncing' => $this->_('Syncing...'),
				'syncFailed' => $this->_('Exchange rate synchronization failed.'),
				'statBaseCurrency' => $this->_('Base Currency'),
				'statBaseCaption' => $this->_('Default anchor ({title})'),
				'statActiveCurrencies' => $this->_('Active Currencies'),
				'statActiveCaption' => $this->_('{total} total configured'),
				'statProvider' => $this->_('Active Provider'),
				'statProviderAuto' => $this->_('Scheduled sync enabled'),
				'statProviderManual' => $this->_('Manual rate updates'),
				'statLastSync' => $this->_('Last Synchronization'),
				'statLastSyncNever' => $this->_('Never synced'),
				'statHistoryCaption' => $this->_('{count} history snapshots'),
				'converterTitle' => $this->_('Live Currency Converter'),
				'converterDesc' => $this->_('Preview exact decimal FX conversion with optional spread and cash increment rounding.'),
				'converterAmount' => $this->_('Amount'),
				'converterFrom' => $this->_('From'),
				'converterTo' => $this->_('To'),
				'converterSwap' => $this->_('Swap Currencies'),
				'converterDate' => $this->_('Historical Date (Optional)'),
				'converterApplySpread' => $this->_('Apply currency spread markup'),
				'converterSubmit' => $this->_('Convert Preview'),
				'converterConverting' => $this->_('Converting...'),
				'convertFailed' => $this->_('Conversion failed.'),
				'converterResultRate' => $this->_('Applied Rate: 1 {from} = {rate} {to}'),
				'converterMeta' => $this->_('Provider: {provider} · Effective: {date}'),
				'converterSpreadBadge' => $this->_('Spread Applied'),
				'converterNoSpreadBadge' => $this->_('Mid-Market'),
				'tableTitle' => $this->_('Active Currencies'),
				'noCurrencies' => $this->_('No currencies configured yet.'),
				'colCode' => $this->_('Code'),
				'colName' => $this->_('Currency'),
				'colRate' => $this->_('Exchange Rate'),
				'colSource' => $this->_('Source'),
				'badgeBase' => $this->_('Base'),
				'sourceAuto' => $this->_('Auto'),
				'sourceManual' => $this->_('Manual'),
				'setBaseFailed' => $this->_('Failed to update base currency.'),
			],
			'editor' => [
				'setBaseButton' => $this->_('Set as Base Currency'),
				'setBaseConfirmTitle' => $this->_('Change Active Base Currency?'),
				'setBaseConfirmDesc' => $this->_('Promoting {code} to base currency sets its rate to 1.00000000 and recalculates sibling exchange rates.'),
			],
		]);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return string|array<string, mixed>
	 */
	public function ___executeNavJSON(array $options = []): string|array
	{
		CurrencyAccess::assertView();
		$entries = Entries::requireInstance($this);
		$mgr = $this->workspaceManager($entries);
		$navOptions = $options;
		if (CurrencyAccess::canManage() && !(bool) $this->wire()->config->demo) {
			$navOptions['add'] = 'edit/';
			$navOptions['addLabel'] = $this->_('New Currency');
			$navOptions['addIcon'] = 'plus';
		} else {
			$navOptions['add'] = null;
		}

		return $this->buildAdminNavJSONFromSections(
			$mgr->buildNavSections('', '', $mgr->navCounts(), $this->wire()->user),
			$navOptions,
		);
	}

	public function ___execute(): string
	{
		return $this->renderWorkspaceTab('overview');
	}

	public function ___executeCurrencies(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertView();
			$entries = Entries::requireInstance($this);
			CurrencyBlueprints::register($entries);
			$base = $this->adminRootUrl();
			$bp = $entries->registry()->get(CurrencyBlueprints::TYPE_CURRENCIES);
			$isDemo = (bool) $this->wire()->config->demo;
			$canCreate = !$isDemo && $bp instanceof Blueprint && $entries->can($bp, 'create');

			return $this->renderWorkspaceTab('currencies', [
				'collectionMeta' => [
					'title' => $bp instanceof Blueprint ? $bp->title : $this->_('Currencies'),
					'addLabel' => ($bp instanceof Blueprint && $bp->addLabel !== '') ? $bp->addLabel : $this->_('New Currency'),
					'addHref' => $canCreate ? $base . 'edit/' : '',
					'canSync' => !$isDemo && CurrencyAccess::canManage(),
				],
				'viewport' => $this->workspaceManager($entries)->configureCurrenciesViewport($base, $this->react()),
			]);
		});
	}

	public function ___executeHistory(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertView();
			$entries = Entries::requireInstance($this);
			CurrencyBlueprints::register($entries);
			$base = $this->adminRootUrl();
			$bp = $entries->registry()->get(CurrencyBlueprints::TYPE_RATE_HISTORY);

			return $this->renderWorkspaceTab('history', [
				'collectionMeta' => [
					'title' => $bp instanceof Blueprint ? $bp->title : $this->_('Rate History'),
					'addLabel' => '',
					'addHref' => '',
					'canSync' => !(bool) $this->wire()->config->demo && CurrencyAccess::canManage(),
				],
				'viewport' => $this->workspaceManager($entries)->configureHistoryViewport($base, $this->react()),
			]);
		});
	}

	public function ___executeSettings(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertAdmin();
			$entries = Entries::requireInstance($this);
			$currencyMod = Currency::requireInstance($this);
			CurrencyBlueprints::register($entries);

			$type = CurrencyBlueprints::TYPE_SETTINGS;
			$blueprint = $entries->registry()->get($type);
			if (!$blueprint instanceof Blueprint) {
				throw new WireException('Currency settings blueprint is unavailable.');
			}

			$item = $entries->single($type);
			$isDemo = (bool) $this->wire()->config->demo;
			$isNew = $item->id === '';
			$isItemLocked = !$isNew && $item->hasStatus(EntryItem::STATUS_LOCKED);
			$isLockedView = $isDemo || $blueprint->locked || $isItemLocked;
			$base = $this->adminRootUrl();
			$input = $this->wire()->input;
			$isModal = $this->isModalRequest();
			$mgr = $this->workspaceManager($entries);

			$this->safeHeadline($this->_('Settings'));

			$spec = new DualSourceEditorSpec(
				source: new RecordSourceConfig(
					mode: 'entry',
					entryBlueprint: $type,
				),
				baseUrl: $base . 'settings/' . ($isModal ? '?modal=1' : ''),
				returnUrl: $base,
				workspace: $this->buildWorkspaceNavContext('settings', $base, $mgr, $mgr->navCounts()),
				header: [
					'title' => $this->_('Settings'),
					'icon' => 'settings',
					'backHref' => $base,
					'backLabel' => $this->_('Back'),
				],
				editorOptions: [
					'formId' => 'ProcessCurrencySettings',
					'formClass' => 'InputfieldFormConfirm',
					'submitName' => 'submit_save_settings',
					'submitLabel' => $this->_('Save'),
					'submitIcon' => 'check',
					'submitClass' => 'ui-priority-primary head_button_clone pw-head-button',
					'submitActions' => [],
					'showInHeader' => !$isModal,
					'canView' => true,
					'canEdit' => !$isDemo,
					'editorTabs' => $this->buildEditorTabsOptions($entries, $item, $blueprint, $isNew, true, $isLockedView, !$isDemo, false),
				],
				persistence: [
					'beforeSave' => static function (EntryItem $target): void {
						if ($target->status <= 0) {
							$target->status = EntryItem::STATUS_PUBLISHED;
						}
					},
					'afterSave' => static function () use ($currencyMod): void {
						$currencyMod->resetState();
					},
					'afterMutate' => static function () use ($currencyMod): void {
						$currencyMod->resetState();
					},
				],
				inlineSingle: $isModal,
				modal: $isModal,
			);

			try {
				return $this->renderDelegatedRecordEditor($entries, $spec, $input, $isModal);
			} finally {
				if ($input->requestMethod('POST')) {
					$currencyMod->resetState();
				}
			}
		});
	}

	public function ___executeEdit(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertView();

			$input = $this->wire()->input;
			$entries = Entries::requireInstance($this);
			$currencyMod = Currency::requireInstance($this);
			CurrencyBlueprints::register($entries);

			$type = CurrencyBlueprints::TYPE_CURRENCIES;
			$blueprint = $entries->registry()->get($type);
			if (!$blueprint instanceof Blueprint) {
				throw new WireException('Currency currencies blueprint is unavailable.');
			}

			$rawId = $input->get('id');
			if ($rawId === null || $rawId === '') {
				$rawId = $input->post('id');
			}
			if ($rawId !== null && $rawId !== '' && !is_scalar($rawId)) {
				throw new WirePermissionException($this->_('Invalid currency record identifier.'));
			}
			$id = is_scalar($rawId) ? strtolower(trim((string) $rawId)) : '';
			$item = null;
			if ($id !== '') {
				if (!Uuid::isValid($id)) {
					throw new WirePermissionException($this->_('Invalid currency record identifier.'));
				}
				$found = $entries->get($id);
				if (!$found instanceof EntryItem || $found->isNull() || $found->type !== $type || $found->isTrash()) {
					throw new WirePermissionException($this->_('Requested currency record was not found.'));
				}
				$item = $found;
			}

			$isDemo = (bool) $this->wire()->config->demo;
			$isNew = !$item instanceof EntryItem;
			$canEditRecord = !$isDemo && $entries->can($blueprint, $isNew ? 'create' : 'edit');
			$canDeleteRecord = !$isDemo && !$isNew && CurrencyAccess::canAdmin() && !(bool) $item->getUnformatted('is_base');

			if ($isNew && !$canEditRecord) {
				throw new WirePermissionException($this->_('You do not have permission to create currencies.'));
			}

			if ($input->requestMethod('POST') && !$canEditRecord && !$canDeleteRecord) {
				throw new WirePermissionException($this->_('You do not have permission to modify currencies.'));
			}

			$wasBase = !$isNew && (bool) $item->getUnformatted('is_base');
			$isItemLocked = !$isNew && $item->hasStatus(EntryItem::STATUS_LOCKED);
			$isLockedView = $blueprint->locked || !$canEditRecord || $isItemLocked;

			if ($input->requestMethod('POST')) {
				$rawRestoreId = $input->post('restore_revision_id');
				$isRestorePost = is_scalar($rawRestoreId) && trim((string) $rawRestoreId) !== '';
				$isDeleteRequested = !$isNew && self::parseBooleanFlag($input->post('_entries_delete_confirm'));

				if ($isDeleteRequested) {
					$this->wire()->session->CSRF->validate();
					CurrencyAccess::assertAdmin();
					if ($wasBase) {
						throw new WireException($this->_('Cannot delete the active base currency.'));
					}
				} elseif (!$isRestorePost && !$isLockedView) {
					$postedBaseRaw = $input->post('is_base');
					if ($postedBaseRaw !== null && self::parseBooleanFlag($postedBaseRaw) !== $wasBase) {
						$this->wire()->session->CSRF->validate();
						throw new WirePermissionException('Base currency status can only be changed via Set Base Currency.');
					}
				}
			}

			$codeDisplay = !$isNew ? strtoupper(trim((string) $item->getUnformatted('code'))) : '';
			$titleDisplay = !$isNew ? html_entity_decode($item->formatLabel('title'), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
			$headline = $isNew
				? $this->_('New Currency')
				: ($codeDisplay !== '' ? "{$codeDisplay}" . ($titleDisplay !== '' ? " — {$titleDisplay}" : '') : $this->_('Edit Currency'));
			$this->safeHeadline($headline);

			$isModal = $this->isModalRequest();
			$modalQuery = $isModal ? '&modal=1' : '';
			$base = $this->adminRootUrl();
			$returnUrl = $base . 'currencies/';
			$editBaseUrl = $base . 'edit/';
			$selfUrl = $editBaseUrl . ($isNew ? ($isModal ? '?modal=1' : '') : ('?id=' . rawurlencode($item->id) . $modalQuery));
			$mgr = $this->workspaceManager($entries);
			$placeholderItem = $item instanceof EntryItem ? $item : $entries->create($type);

			$spec = new DualSourceEditorSpec(
				source: new RecordSourceConfig(
					mode: 'entry',
					entryBlueprint: $type,
				),
				recordId: $isNew ? '' : $item->id,
				isCreate: $isNew,
				baseUrl: $selfUrl,
				returnUrl: $returnUrl,
				entryEditUrlPattern: $editBaseUrl . '?id={id}' . $modalQuery,
				entryCreateUrl: $editBaseUrl . ($isModal ? '?modal=1' : ''),
				workspace: $this->buildWorkspaceNavContext('currencies', $base, $mgr, $mgr->navCounts()),
				header: [
					'title' => $headline,
					'badgeLabel' => $wasBase ? $this->_('Base Currency') : $blueprint->title,
					'icon' => $blueprint->icon ?: 'coins',
					'backHref' => $returnUrl,
					'backLabel' => $this->_('Back'),
				],
				editorOptions: [
					'formId' => 'ProcessCurrencyEdit',
					'formClass' => 'InputfieldFormConfirm',
					'submitName' => 'submit_save_currency',
					'submitLabel' => $this->_('Save'),
					'submitIcon' => 'check',
					'submitClass' => 'ui-priority-primary head_button_clone pw-head-button',
					'submitActions' => $isModal ? [] : [
						['value' => 'exit', 'label' => $this->_('Save + Exit'), 'icon' => 'x'],
					],
					'showInHeader' => !$isModal,
					'canView' => true,
					'canEdit' => $canEditRecord,
					'editorTabs' => $this->buildEditorTabsOptions(
						$entries,
						$placeholderItem,
						$blueprint,
						$isNew,
						false,
						$isLockedView,
						$canEditRecord,
						$canDeleteRecord
					),
				],
				persistence: [
					'beforeSave' => static function (EntryItem $target) use ($wasBase): void {
						if ((bool) $target->getUnformatted('is_base') !== $wasBase) {
							throw new WirePermissionException('Base currency status can only be changed via Set Base Currency.');
						}
						if ($target->status <= 0) {
							$target->status = EntryItem::STATUS_PUBLISHED;
						}
						$target->set('is_base', $wasBase ? 1 : 0);
					},
					'afterSave' => static function () use ($currencyMod): void {
						$currencyMod->resetState();
					},
					'afterMutate' => static function () use ($currencyMod): void {
						$currencyMod->resetState();
					},
				],
				modal: $isModal,
			);

			try {
				return $this->renderDelegatedRecordEditor($entries, $spec, $input, $isModal);
			} finally {
				if ($input->requestMethod('POST')) {
					$currencyMod->resetState();
				}
			}
		});
	}

	public function ___executeSync(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertManage();
			$input = $this->wire()->input;
			$wantsJson = empty($_SERVER['HTTP_X_INERTIA'])
				&& str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

			if ($this->isDemoWriteBlocked()) {
				$demoMsg = $this->_('Changes are disabled in demo mode.');
				if ($wantsJson) {
					return $this->jsonError($demoMsg, 403);
				}
				throw new WirePermissionException($demoMsg);
			}

			if (!$input->requestMethod('POST')) {
				$this->sendMethodNotAllowed();
				throw new WireException('Method not allowed.');
			}

			$payload = $this->readJsonOrPostPayload();
			$providerKey = is_scalar($payload['provider'] ?? null) && trim((string) $payload['provider']) !== ''
				? strtolower(trim((string) $payload['provider']))
				: null;
			$date = is_scalar($payload['date'] ?? null) && trim((string) $payload['date']) !== ''
				? trim((string) $payload['date'])
				: null;
			$returnTo = is_scalar($payload['return_to'] ?? null)
				? trim((string) $payload['return_to'])
				: '';

			$currencyMod = Currency::requireInstance($this);

			try {
				$result = $currencyMod->syncRates($providerKey, $date);
				$msg = sprintf(
					$this->_('Synchronized %1$d currencies (%2$d history rows) from %3$s for %4$s.'),
					$result->updatedCount,
					$result->historyCount,
					strtoupper($result->provider),
					$result->effectiveDate
				);

				if ($wantsJson) {
					return $this->jsonOk($result->toArray());
				}

				$this->message($msg);
			} catch (WirePermissionException | WireCSRFException $e) {
				throw $e;
			} catch (\InvalidArgumentException $e) {
				$this->wire()->log->save('currency', 'FX sync validation failed: ' . $e->getMessage());
				if ($wantsJson) {
					return $this->jsonError($e->getMessage(), 422);
				}
				$this->error($e->getMessage());
			} catch (\Throwable $e) {
				$this->wire()->log->save('currency', 'FX sync failed: ' . $e->getMessage());
				$safeError = $this->_('Exchange rate synchronization failed.');
				if ($wantsJson) {
					return $this->jsonError($safeError, 422);
				}
				$this->error($safeError);
			}

			$base = $this->adminRootUrl();
			$target = $this->resolveSafeReturnUrl($returnTo, $base);
			$this->wire()->session->redirect($target, false);

			return '';
		});
	}

	public function ___executeConvert(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			try {
				CurrencyAccess::assertView();
				if ($this->isDemoWriteBlocked()) {
					return $this->jsonError($this->_('Changes are disabled in demo mode.'), 403);
				}
				if (!$this->wire()->input->requestMethod('POST')) {
					return $this->jsonError('Method not allowed.', 405);
				}

				$payload = $this->readJsonOrPostPayload();
				$amountRaw = is_scalar($payload['amount'] ?? null) ? trim((string) $payload['amount']) : '';
				$from = is_scalar($payload['from'] ?? null) ? strtoupper(trim((string) $payload['from'])) : '';
				$to = is_scalar($payload['to'] ?? null) ? strtoupper(trim((string) $payload['to'])) : '';
				$date = is_scalar($payload['date'] ?? null) && trim((string) $payload['date']) !== ''
					? trim((string) $payload['date'])
					: null;
				$applySpread = array_key_exists('apply_spread', $payload)
					? self::parseBooleanFlag($payload['apply_spread'])
					: true;

				if ($amountRaw === '' || $from === '' || $to === '') {
					return $this->jsonError($this->_('Amount, source currency, and target currency are required.'), 422);
				}

				$currencyMod = Currency::requireInstance($this);
				$money = $currencyMod->money($amountRaw, $from);
				$result = $currencyMod->convert($money, $to, $date, $applySpread);

				return $this->jsonOk([
					'originalFormatted' => $currencyMod->format($result->original),
					'convertedFormatted' => $currencyMod->format($result->converted),
					'original' => $result->original->toArray(),
					'converted' => $result->converted->toArray(),
					'fxRate' => $result->fxRate,
					'provider' => $result->provider,
					'effectiveDate' => $result->effectiveDate,
					'spreadApplied' => $result->spreadApplied,
				]);
			} catch (WirePermissionException | WireCSRFException $e) {
				throw $e;
			} catch (\InvalidArgumentException $e) {
				return $this->jsonError($e->getMessage(), 422);
			} catch (\Throwable $e) {
				$this->wire()->log->save('currency', 'FX conversion failed: ' . $e->getMessage());

				return $this->jsonError($this->_('Conversion failed.'), 422);
			}
		});
	}

	public function ___executeSetBase(): string
	{
		return Inertia::withoutEntityEncoding(function (): string {
			CurrencyAccess::assertAdmin();
			$input = $this->wire()->input;
			if ($this->isDemoWriteBlocked()) {
				throw new WirePermissionException($this->_('Changes are disabled in demo mode.'));
			}
			if (!$input->requestMethod('POST')) {
				$this->sendMethodNotAllowed();
				throw new WireException('Method not allowed.');
			}

			$payload = $this->readJsonOrPostPayload();
			$code = is_scalar($payload['code'] ?? null) ? strtoupper(trim((string) $payload['code'])) : '';
			$returnTo = is_scalar($payload['return_to'] ?? null) ? trim((string) $payload['return_to']) : '';

			$currencyMod = Currency::requireInstance($this);
			try {
				$newBase = $currencyMod->converter()->setBaseCurrency($code, true);
				$this->message(sprintf($this->_('Set %s as active base currency.'), $newBase->code));
			} catch (WirePermissionException | WireCSRFException $e) {
				throw $e;
			} catch (\InvalidArgumentException $e) {
				$this->wire()->log->save('currency', 'Base currency validation failed: ' . $e->getMessage());
				$this->error($e->getMessage());
			} catch (\Throwable $e) {
				$this->wire()->log->save('currency', 'Base currency update failed: ' . $e->getMessage());
				$this->error($this->_('Failed to update base currency.'));
			}

			$base = $this->adminRootUrl();
			$target = $this->resolveSafeReturnUrl($returnTo, $base);
			$this->wire()->session->redirect($target, false);

			return '';
		});
	}

	/**
	 * Handle a delegated `Entries/RecordEditor` request while honoring `?modal=1` inline rendering.
	 */
	private function renderDelegatedRecordEditor(
		Entries $entries,
		DualSourceEditorSpec $spec,
		WireInput $input,
		bool $isModal,
	): string {
		$result = $entries->recordEditor()->handle($spec, $input);

		if ($result->isUpload()) {
			if (PHP_SAPI !== 'cli' && !headers_sent()) {
				header('Content-Type: ' . (string) ($result->ajaxPayload['contentType'] ?? 'application/json; charset=utf-8'));
				header('X-Content-Type-Options: nosniff');
				header('Cache-Control: private, no-store');
			}

			return (string) ($result->ajaxPayload['json'] ?? '[]');
		}

		if ($result->isRedirect()) {
			if ($result->message !== '') {
				$this->message($result->message);
			}
			if ($result->error !== '') {
				$this->warning($result->error);
			}
			$this->wire()->session->redirect($result->redirectUrl);

			return '';
		}

		if ($result->error !== '') {
			$this->error($result->error);
		} elseif ($result->message !== '') {
			$this->message($result->message);
		}

		$props = $result->inertiaProps ?? [];
		if ($isModal) {
			$props['inlineSingle'] = true;
			$props['modal'] = true;
		}
		if (isset($props['workspace']) && is_array($props['workspace']) && $props['workspace'] !== []) {
			$shared = $this->inertiaShared();
			$sharedWorkspace = $shared['workspace'] ?? [];
			if ($sharedWorkspace instanceof \Closure) {
				$sharedWorkspace = $sharedWorkspace();
			}
			if (is_array($sharedWorkspace) && $sharedWorkspace !== []) {
				$props['workspace'] = array_replace($sharedWorkspace, $props['workspace']);
			}
		}

		$extraStyles = isset($props['styleAssets']) && is_array($props['styleAssets'])
			? array_values(array_filter($props['styleAssets'], static fn(mixed $asset): bool => is_string($asset) && $asset !== ''))
			: [];
		$extraScripts = isset($props['scriptAssets']) && is_array($props['scriptAssets'])
			? array_values(array_filter($props['scriptAssets'], static fn(mixed $asset): bool => is_string($asset) && $asset !== ''))
			: [];
		$react = $this->react();
		$config = $this->wire()->config;
		foreach ($react->resolveInertiaStyleAssets(array_values(array_unique(array_merge($entries->getEditorStyleAssets(), $extraStyles)))) as $cssUrl) {
			$config->styles->add($cssUrl);
		}
		foreach ($react->resolveInertiaScriptAssets(array_values(array_unique(array_merge($entries->getEditorScriptAssets(), $extraScripts)))) as $jsUrl) {
			$config->scripts->add($jsUrl);
		}

		return (string) $this->inertiaRender('Entries/RecordEditor', array_merge($entries->companionI18nProps(), $props));
	}

	/**
	 * @param array<string, mixed> $extraProps
	 */
	private function renderWorkspaceTab(string $activeTab, array $extraProps = []): string
	{
		return Inertia::withoutEntityEncoding(function () use ($activeTab, $extraProps): string {
			CurrencyAccess::assertView();

			$entries = Entries::requireInstance($this);
			CurrencyBlueprints::register($entries);
			$mgr = $this->workspaceManager($entries);

			$base = $this->adminRootUrl();
			$telemetry = $activeTab === 'overview' ? $mgr->telemetry() : null;
			$navData = $telemetry ?? $mgr->navCounts();
			$sections = $mgr->buildNavSections($activeTab, $base, $navData, $this->wire()->user);

			$this->safeHeadline($this->_('Currencies'));

			$isDemo = (bool) $this->wire()->config->demo;
			return (string) $this->inertiaRender('Currency/Workspace', array_merge([
				'activeTab' => $activeTab,
				'demoMode' => $isDemo,
				'baseUrl' => $base,
				'editBaseUrl' => $base . 'edit/',
				'syncUrl' => $isDemo ? '' : $base . 'sync/',
				'convertUrl' => $isDemo ? '' : $base . 'convert/',
				'canManage' => !$isDemo && CurrencyAccess::canManage(),
				'sections' => $sections,
				'collectionMeta' => null,
				'telemetry' => $telemetry,
				'viewport' => null,
			], $extraProps));
		});
	}

	/**
	 * Build `AppShell` workspace context and navigation links for delegated `Entries/RecordEditor` views.
	 *
	 * @param array<string, mixed> $navCounts
	 * @return array<string, mixed>
	 */
	private function buildWorkspaceNavContext(
		string $activeTab,
		string $base,
		CurrencyWorkspaceManager $mgr,
		array $navCounts,
	): array {
		return array_replace(
			$this->react()->buildInertiaSharedContext($this, $this->resolveActiveWorkspaceDefinition()),
			[
				'sections' => $mgr->buildNavSections($activeTab, $base, $navCounts, $this->wire()->user),
				'activeNav' => $activeTab,
			]
		);
	}

	private function isModalRequest(): bool
	{
		$input = $this->wire()->input;
		$modal = $input->get('modal');
		$rwModal = $input->post('_rw_modal');

		return (is_scalar($modal) && (int) $modal === 1)
			|| (is_scalar($rwModal) && (string) $rwModal === '1');
	}

	private function adminRootUrl(): string
	{
		return $this->resolveAdminProcessRootUrl();
	}

	private function sendMethodNotAllowed(): void
	{
		if (PHP_SAPI !== 'cli' && !headers_sent()) {
			http_response_code(405);
			header('Allow: POST');
		}
	}

	private function safeHeadline(string $headline): void
	{
		$clean = trim(strip_tags(html_entity_decode($headline, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
		if ($clean !== '') {
			$this->headline($clean);
		}
	}

	private static function parseBooleanFlag(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return (int) $value !== 0;
		}
		if (is_string($value)) {
			$norm = strtolower(trim($value));
			if (in_array($norm, ['1', 'true', 'on', 'yes'], true)) {
				return true;
			}
			if (in_array($norm, ['', '0', 'false', 'off', 'no'], true)) {
				return false;
			}
		}

		return (bool) $value;
	}

	private function isDemoWriteBlocked(): bool
	{
		return (bool) $this->wire()->config->demo
			&& ($this->wire()->input->requestMethod('POST') || $this->inertia()->request->isDemoModeBlocked());
	}

	/**
	 * Read and CSRF-validate an Inertia JSON request body or standard POST payload.
	 *
	 * @return array<string, mixed>
	 */
	private function readJsonOrPostPayload(): array
	{
		$input = $this->wire()->input;
		$raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_JSON_BODY_BYTES + 1);
		if (strlen($raw) > self::MAX_JSON_BODY_BYTES) {
			throw new WireException('Request payload exceeds size limit.');
		}

		$trimmed = trim($raw);
		if ($trimmed !== '' && (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '['))) {
			try {
				$decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				throw new WireException('Invalid JSON request payload.');
			}
			$payload = is_array($decoded) ? $decoded : [];
		} else {
			$payload = $input->post->getArray();
		}

		$csrf = $this->wire()->session->CSRF;
		$tokenName = (string) $csrf->getTokenName();
		$tokenValue = (string) $csrf->getTokenValue();

		$rawCandidates = [];
		if ($tokenName !== '') {
			$rawCandidates[] = $input->post->get($tokenName);
			if (array_key_exists($tokenName, $payload)) {
				$rawCandidates[] = $payload[$tokenName];
			}
		}
		if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
			$rawCandidates[] = $_SERVER['HTTP_X_CSRF_TOKEN'];
		}
		if (isset($_SERVER['HTTP_X_XSRF_TOKEN']) && is_string($_SERVER['HTTP_X_XSRF_TOKEN'])) {
			$rawCandidates[] = rawurldecode($_SERVER['HTTP_X_XSRF_TOKEN']);
			$rawCandidates[] = $_SERVER['HTTP_X_XSRF_TOKEN'];
		}
		if ($tokenName !== '') {
			$namedHeader = 'HTTP_X_' . strtoupper(str_replace('-', '_', $tokenName));
			if (isset($_SERVER[$namedHeader])) {
				$rawCandidates[] = $_SERVER[$namedHeader];
			}
		}
		if (array_key_exists('_token', $payload)) {
			$rawCandidates[] = $payload['_token'];
		}

		if ($tokenName !== '' && $tokenValue !== '') {
			$matched = null;
			foreach ($rawCandidates as $candidate) {
				if (!is_string($candidate)) {
					continue;
				}
				if (strlen($candidate) > 512 || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
					continue;
				}
				$trimmedCandidate = trim($candidate);
				if ($trimmedCandidate === '') {
					continue;
				}
				if (hash_equals($tokenValue, $trimmedCandidate)) {
					$matched = $trimmedCandidate;
					break;
				}
			}

			if ($matched !== null && $input->post->get($tokenName) !== $matched) {
				$input->post->set($tokenName, $matched);
			}
		}

		$csrf->validate();

		return $payload;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function jsonOk(array $data, int $status = 200): string
	{
		if (PHP_SAPI !== 'cli' && !headers_sent()) {
			http_response_code($status);
			header('Content-Type: application/json; charset=utf-8');
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: private, no-store');
		}

		return (string) json_encode(['ok' => true, 'data' => $data], Inertia::JSON_HTML_SAFE_FLAGS);
	}

	private function jsonError(string $message, int $status = 400): string
	{
		if (PHP_SAPI !== 'cli' && !headers_sent()) {
			http_response_code($status);
			header('Content-Type: application/json; charset=utf-8');
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: private, no-store');
			if ($status === 405) {
				header('Allow: POST');
			}
		}

		return (string) json_encode(['ok' => false, 'error' => $message], Inertia::JSON_HTML_SAFE_FLAGS);
	}

	/**
	 * Build canonical `EntryEditorTabs` options shared by Currency Settings and Editor.
	 *
	 * @return array<string, mixed>
	 */
	private function buildEditorTabsOptions(
		Entries $entries,
		EntryItem $item,
		Blueprint $blueprint,
		bool $isNew,
		bool $isSingle,
		bool $isLockedView,
		bool $canMutate,
		bool $canDelete
	): array {
		return [
			'isNew' => $isNew,
			'isSingle' => $isSingle,
			'readOnly' => $isLockedView,
			'sluggable' => false,
			'revisions' => !$isNew && $blueprint->revisions > 0,
			'deletable' => !$isSingle && $canDelete,
			'canEdit' => $canMutate,
			'canDelete' => !$isSingle && $canDelete,
			'canPublish' => $entries->can($blueprint, 'publish'),
			'showReferences' => !$isSingle,
			'extraInfo' => $this->buildEditorExtraInfo($item, $blueprint->name, $isNew),
		];
	}

	/**
	 * Build currency summary rows rendered inside the Settings tab.
	 *
	 * @return list<array{label: string, value: string}>
	 */
	private function buildEditorExtraInfo(EntryItem $item, string $type, bool $isNew): array
	{
		if ($isNew || $type !== CurrencyBlueprints::TYPE_CURRENCIES) {
			return [];
		}

		$code = strtoupper(trim((string) $item->getUnformatted('code')));
		$rawRate = trim((string) $item->getUnformatted('exchange_rate'));
		$rateFormatted = '0';
		if ($rawRate !== '') {
			try {
				$fixed = DecimalMath::toFixed($rawRate, 8, RoundingMode::HalfUp);
				$trimmed = rtrim(rtrim($fixed, '0'), '.');
				$rateFormatted = $trimmed !== '' ? $trimmed : '0';
			} catch (\InvalidArgumentException) {
				$rateFormatted = $rawRate;
			}
		}
		$source = strtolower(trim((string) $item->getUnformatted('rate_source')));
		$sourceDisplay = match ($source) {
			'', 'auto' => $this->_('Auto'),
			'manual' => $this->_('Manual'),
			default => strtoupper($source),
		};
		$yesLabel = $this->_('Yes');
		$noLabel = $this->_('No');

		return [
			['label' => $this->_('Code'), 'value' => $code !== '' ? $code : '—'],
			['label' => $this->_('Exchange Rate'), 'value' => $rateFormatted],
			['label' => $this->_('Source'), 'value' => $sourceDisplay],
			['label' => $this->_('Base Currency'), 'value' => ((bool) $item->getUnformatted('is_base')) ? $yesLabel : $noLabel],
		];
	}

	private function workspaceManager(Entries $entries): CurrencyWorkspaceManager
	{
		if ($this->cachedWorkspaceManager === null) {
			$mgr = new CurrencyWorkspaceManager($entries);
			$this->wire($mgr);
			$this->cachedWorkspaceManager = $mgr;
		}

		return $this->cachedWorkspaceManager;
	}

	private function resolveSafeReturnUrl(string $returnTo, string $base): string
	{
		$current = $returnTo;
		for ($i = 0; $i < 3; $i++) {
			if (preg_match('/[\x00-\x1F\x7F]/', $current) === 1) {
				return $base;
			}
			$decoded = rawurldecode($current);
			if (
				str_contains($decoded, '..')
				|| str_contains($decoded, '\\')
				|| preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', trim($decoded)) === 1
			) {
				return $base;
			}
			if ($decoded === $current) {
				break;
			}
			$current = $decoded;
		}

		$clean = trim($returnTo);
		if ($clean === '' || !str_starts_with($clean, $base)) {
			return $base;
		}

		return $clean;
	}
}
