import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {
	attachRuntimeErrorTracker,
	getAdminUrl,
	runWirePhp,
} from '../../../../../tests/e2e/helpers';

async function assertWcagClean(
	page: Page,
	includeSelector: string,
	contextLabel: string,
): Promise<void> {
	const results = await new AxeBuilder({ page })
		.include(includeSelector)
		.exclude('input.sr-only[type="file"][tabindex="-1"]')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.analyze();
	expect(results.violations, `WCAG 2.1 AA violations on ${contextLabel}`).toEqual([]);
}

test.describe('Currency Workspace, Calculator, Viewports & Settings', () => {
	let initialHistoryIds: string[] = [];
	let historySnapshotCaptured = false;

	test.beforeAll(() => {
		const res = runWirePhp<{ ids: string[] }>(`
			$currency = \\ProcessWire\\Currency::requireInstance($wire);
			$entries = $wire->entries;
			$existingIds = [];
			foreach ($entries->find('type=currency-rate-history, include=all, limit=1000') as $row) {
				if ($row->id !== '') {
					$existingIds[] = $row->id;
				}
			}
			$currency->rateHistory()->record('EUR', 'USD', '1.08540000', 'ecb', date('Y-m-d'));
			echo json_encode(['ids' => $existingIds]);
		`);
		initialHistoryIds = Array.isArray(res.ids) ? res.ids : [];
		historySnapshotCaptured = true;
	});

	test.afterAll(() => {
		if (!historySnapshotCaptured) {
			return;
		}
		runWirePhp(`
			$entries = $wire->entries;
			$keep = array_flip(json_decode(${JSON.stringify(JSON.stringify(initialHistoryIds))}, true) ?: []);
			$toDelete = [];
			foreach ($entries->find('type=currency-rate-history, include=all, limit=1000') as $row) {
				if ($row->id !== '' && !isset($keep[$row->id])) {
					$toDelete[] = $row;
				}
			}
			if ($toDelete !== []) {
				$entries->deleteMany($toDelete);
			}
			$entries->clearCache();
			\\ProcessWire\\Currency::requireInstance($wire)->resetState();
			echo 'true';
		`);
	});

	test('1. renders Setup > Currencies Overview, Workspace Hub (?ws=1), Converter Preview, Currencies, History, and Settings cleanly', async ({
		page,
	}) => {
		test.setTimeout(180_000);
		const tracker = attachRuntimeErrorTracker(page);
		await page.setViewportSize({ width: 1440, height: 900 });

		// Overview in classic admin shell
		await page.goto(getAdminUrl('setup/currency/'), { waitUntil: 'domcontentloaded' });
		const root = page.locator('[data-currency-workspace-root]');
		await expect(root).toBeVisible({ timeout: 15_000 });
		await expect(root).toContainText('EUR');
		await expect(root.locator('[data-currency-converter-card]')).toBeVisible();
		await assertWcagClean(page, '[data-currency-workspace-root]', 'Currency Overview');

		// SPA navigation from Overview -> Edit (USD) -> Currencies Back link without full page reload
		await page.evaluate(() => {
			(window as unknown as { __pwCurrencySpaMarker?: string }).__pwCurrencySpaMarker = 'alive';
		});
		await root.getByRole('link', { name: 'USD' }).click();
		await expect(page.locator('[data-rw-record-header] [data-currency-action-bar]')).toBeVisible({ timeout: 30_000 });
		expect(
			await page.evaluate(() => (window as unknown as { __pwCurrencySpaMarker?: string }).__pwCurrencySpaMarker),
		).toBe('alive');
		await page.locator('[data-rw-record-header]').getByRole('link', { name: 'Back' }).click();
		await expect(page.locator('[data-rw-record-header] [data-currency-add-btn]')).toBeVisible({ timeout: 30_000 });
		await expect(page.locator('main [data-rw-viewport-table]')).toBeVisible({ timeout: 30_000 });
		expect(
			await page.evaluate(() => (window as unknown as { __pwCurrencySpaMarker?: string }).__pwCurrencySpaMarker),
		).toBe('alive');
		await page.goto(getAdminUrl('setup/currency/'), { waitUntil: 'domcontentloaded' });
		await expect(root).toBeVisible({ timeout: 15_000 });

		// Overview Active Currencies table shows Code (+ ★ Base), Currency, Exchange Rate, Source without Spread/Increment/Edit/Set Base
		const overviewTable = root.locator('table');
		await expect(overviewTable.locator('tbody tr').first()).toContainText('EUR');
		await expect(overviewTable.locator('tbody tr').first()).toContainText('Base');
		await expect(overviewTable.locator('tbody tr').first()).toContainText('1.00000000');
		await expect(overviewTable.locator('tbody tr').filter({ hasText: 'USD' }).first()).toContainText(/\d+\.\d{8}/);
		await expect(overviewTable.locator('thead')).toContainText('Exchange Rate');
		await expect(overviewTable.locator('thead')).not.toContainText('Spread');
		await expect(overviewTable.locator('thead')).not.toContainText('Increment');
		await expect(overviewTable.getByRole('button', { name: /Set Base/ })).toHaveCount(0);
		await expect(overviewTable.getByRole('link', { name: /^Edit/ })).toHaveCount(0);

		// Live currency converter preview
		await page.locator('#currency-calc-amount').fill('100.00');
		await page.locator('#currency-calc-from').selectOption('EUR');
		await page.locator('#currency-calc-to').selectOption('USD');
		await page.getByRole('button', { name: 'Convert Preview' }).click();
		await expect(page.locator('[data-currency-converter-result]')).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('[data-currency-converter-result]')).toContainText('$');

		// Workspace Hub shell (?ws=1)
		await page.goto(getAdminUrl('setup/currency/?ws=1'), { waitUntil: 'domcontentloaded' });
		await expect(page.locator('[data-currency-workspace-root]')).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('#app [data-rw-app-shell][data-rw-shell-layout="sidebar"]').first()).toBeVisible();
		await expect(page.locator('#app aside[aria-label="Workspace navigation"]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-sidebar]').first()).toBeVisible();
		await expect(page.getByRole('link', { name: 'New Currency' })).toHaveAttribute('href', /[?&]ws=1/);
		await expect(page.getByRole('link', { name: 'USD' })).toHaveAttribute('href', /[?&]ws=1/);
		await assertWcagClean(page, '#app', 'Currency Workspace Hub (?ws=1)');

		// Currencies DataViewport (recordHeader CTA, Save View hidden, all seeded currencies visible, Base ★ in Code column)
		await page.goto(getAdminUrl('setup/currency/currencies/'), { waitUntil: 'domcontentloaded' });
		await expect(page.locator('main')).toContainText('EUR', { timeout: 15_000 });
		await expect(page.locator('main')).toContainText('★ Base');
		await expect(page.locator('main')).toContainText('CHF');
		await expect(page.locator('main')).not.toContainText('USD ($) — US Dollar');
		await expect(page.locator('[data-rw-record-header] [data-currency-add-btn]')).toBeVisible();
		await expect(page.locator('[data-rw-record-header] [data-currency-add-btn]')).toContainText('New Currency');
		await expect(page.getByRole('button', { name: 'Save View' })).toHaveCount(0);

		// Row action menu filtering: EUR (base) omits Duplicate/Unpublish/Move to Trash; USD omits Duplicate
		const eurRowActions = page
			.locator('[data-currency-workspace-root] table tbody tr')
			.filter({ hasText: 'EUR' })
			.first()
			.locator('[data-rw-row-actions-trigger]');
		await eurRowActions.click();
		const eurMenu = page.getByRole('menu');
		await expect(eurMenu).toBeVisible();
		await expect(eurMenu.getByRole('menuitem', { name: 'Edit', exact: true })).toBeVisible();
		await expect(eurMenu.getByRole('menuitem', { name: 'Duplicate' })).toHaveCount(0);
		await expect(eurMenu.getByRole('menuitem', { name: /Unpublish|Publish/ })).toHaveCount(0);
		await expect(eurMenu.getByRole('menuitem', { name: 'Move to Trash' })).toHaveCount(0);
		await page.keyboard.press('Escape');
		await expect(eurMenu).toBeHidden();

		const usdRowActions = page
			.locator('[data-currency-workspace-root] table tbody tr')
			.filter({ hasText: 'USD' })
			.first()
			.locator('[data-rw-row-actions-trigger]');
		await usdRowActions.click();
		const usdMenu = page.getByRole('menu');
		await expect(usdMenu).toBeVisible();
		await expect(usdMenu.getByRole('menuitem', { name: 'Edit', exact: true })).toBeVisible();
		await expect(usdMenu.getByRole('menuitem', { name: 'Move to Trash' })).toBeVisible();
		await expect(usdMenu.getByRole('menuitem', { name: 'Duplicate' })).toHaveCount(0);
		await page.keyboard.press('Escape');
		await expect(usdMenu).toBeHidden();

		// React v0.3.9 Popover select filter workflow + WCAG verification
		const filterTrigger = page.locator('[data-rw-viewport-filter-trigger]').first();
		await expect(filterTrigger).toBeVisible();
		await filterTrigger.click();
		const filterPopover = page.locator('[data-rw-viewport-filter-popover]').first();
		await expect(filterPopover).toBeVisible();
		await assertWcagClean(page, '[data-rw-viewport-filter-popover]', 'Currency Viewport Filter Popover');
		const sourceSelect = filterPopover.locator('select[aria-label="Source"]');
		await sourceSelect.selectOption('auto');
		await expect(filterTrigger).toContainText('1', { timeout: 10_000 });
		const resetFiltersBtn = filterPopover.locator('[data-rw-viewport-filter-reset]');
		await expect(resetFiltersBtn).toBeVisible();
		await expect(resetFiltersBtn).toBeEnabled({ timeout: 10_000 });
		await resetFiltersBtn.click();
		await expect(filterPopover).toBeHidden();
		await expect(filterTrigger).not.toContainText('1', { timeout: 10_000 });
		await expect(filterTrigger).toBeEnabled({ timeout: 10_000 });
		await expect(page.locator('main')).toContainText('EUR', { timeout: 10_000 });

		await assertWcagClean(page, '[data-currency-workspace-root]', 'Currency Currencies Viewport');

		// Rate History read-only DataViewport (must never link to hidden ProcessEntries edit URL)
		await page.goto(getAdminUrl('setup/currency/history/'), { waitUntil: 'domcontentloaded' });
		await expect(page.locator('main')).toContainText('EUR/USD', { timeout: 15_000 });
		await expect(page.locator('a[href*="setup/entries/edit"]')).toHaveCount(0);
		await assertWcagClean(page, '[data-currency-workspace-root]', 'Currency Rate History Viewport');

		// Settings singleton
		await page.goto(getAdminUrl('setup/currency/settings/'), { waitUntil: 'domcontentloaded' });
		await expect(page.locator('main')).toContainText('Save', { timeout: 15_000 });
		await assertWcagClean(page, '.entries-workspace-root', 'Currency Settings');

		// 320px mobile reflow + WCAG verification on Overview
		await page.setViewportSize({ width: 320, height: 800 });
		await page.goto(getAdminUrl('setup/currency/'), { waitUntil: 'domcontentloaded' });
		await expect(page.locator('[data-currency-workspace-root]')).toBeVisible({ timeout: 15_000 });
		const mobileOverflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
		expect(mobileOverflow).toBeLessThanOrEqual(2);
		await assertWcagClean(page, '[data-currency-workspace-root]', 'Currency Overview Mobile 320px');
		await page.setViewportSize({ width: 1440, height: 900 });

		tracker.assertNoErrors();
	});

	test('2. renders Currency Editor route cleanly with SchemaForm and Set as Base controls', async ({
		page,
	}) => {
		test.setTimeout(60_000);
		const tracker = attachRuntimeErrorTracker(page);
		await page.setViewportSize({ width: 1440, height: 900 });

		const usdInfo = runWirePhp<{ id: string }>(`
			$currency = \\ProcessWire\\Currency::requireInstance($wire);
			$usd = $currency->converter()->findCurrency('USD', false);
			echo json_encode(['id' => $usd ? $usd->id : '']);
		`);
		expect(usdInfo.id).not.toBe('');

		await page.goto(
			getAdminUrl(`setup/currency/edit/?id=${encodeURIComponent(usdInfo.id)}`),
			{ waitUntil: 'domcontentloaded' },
		);

		const editor = page.locator('.entries-workspace-root');
		await expect(editor).toBeVisible({ timeout: 15_000 });
		const recordHeader = page.locator('[data-rw-record-header]');
		await expect(recordHeader).toBeVisible();
		await expect(recordHeader.locator('[data-currency-action-bar]')).toBeVisible();
		const setBaseBtn = recordHeader.getByRole('button', { name: 'Set as Base Currency' });
		await expect(setBaseBtn).toBeVisible();
		await setBaseBtn.click();
		const confirmDialog = page.getByRole('dialog', { name: 'Change Active Base Currency?' });
		await expect(confirmDialog).toBeVisible();
		await expect(confirmDialog).toContainText('USD');
		const acceptBtn = confirmDialog.locator('[data-rw-confirm-accept]');
		await expect(acceptBtn).toBeDisabled();
		await confirmDialog.getByRole('checkbox').click();
		await expect(acceptBtn).toBeEnabled();
		await confirmDialog.getByRole('button', { name: 'Cancel' }).click();
		await expect(confirmDialog).toBeHidden();
		await assertWcagClean(page, '.entries-workspace-root', 'Currency Editor');

		tracker.assertNoErrors();
	});

	test('3. synchronizes rates deterministically via Sync button and JSON endpoint (with optional live ECB/TCMB verification)', async ({
		page,
	}) => {
		test.setTimeout(120_000);
		const tracker = attachRuntimeErrorTracker(page);
		await page.setViewportSize({ width: 1440, height: 900 });

		const snapshot = runWirePhp<{
			settings: Record<string, string>;
			currencies: Record<string, { exchange_rate: string; rate_source: string }>;
			historyIds: string[];
		}>(`
			$entries = $wire->entries;
			$s = $entries->findOne('type=currency-settings, include=all, limit=1');
			$sData = $s ? [
				'active_provider' => (string) $s->getUnformatted('active_provider'),
				'tcmb_rate_type' => (string) $s->getUnformatted('tcmb_rate_type'),
				'last_sync_at' => (string) $s->getUnformatted('last_sync_at'),
				'last_sync_provider' => (string) $s->getUnformatted('last_sync_provider'),
				'last_sync_status' => (string) $s->getUnformatted('last_sync_status'),
			] : [];
			$cData = [];
			foreach (['USD', 'GBP', 'TRY'] as $code) {
				$c = $entries->findOne("type=currency-currencies, code={$code}, include=all, limit=1");
				if ($c) {
					$cData[$code] = [
						'exchange_rate' => (string) $c->getUnformatted('exchange_rate'),
						'rate_source' => (string) $c->getUnformatted('rate_source'),
					];
				}
			}
			$historyIds = [];
			foreach ($entries->find('type=currency-rate-history, include=all, limit=1000') as $row) {
				if ($row->id !== '') {
					$historyIds[] = $row->id;
				}
			}
			echo json_encode(['settings' => $sData, 'currencies' => $cData, 'historyIds' => $historyIds]);
		`);

		try {
			// Deterministic offline manual sync via Sync button + CSRF JSON POST
			runWirePhp(`
				$entries = $wire->entries;
				$s = $entries->findOne('type=currency-settings, include=all, limit=1');
				if ($s) {
					$s->of(false);
					$s->set('active_provider', 'manual');
					$entries->save($s);
				}
				$entries->clearCache();
				\\ProcessWire\\Currency::requireInstance($wire)->resetState();
				echo 'true';
			`);

			await page.goto(getAdminUrl('setup/currency/currencies/'), { waitUntil: 'domcontentloaded' });
			const syncBtn = page.locator('[data-currency-sync-btn]');
			await expect(syncBtn).toBeVisible({ timeout: 15_000 });

			const [manualSyncResponse] = await Promise.all([
				page.waitForResponse(
					(res) => res.url().includes('/setup/currency/sync/') && res.request().method() === 'POST',
					{ timeout: 15_000 },
				),
				syncBtn.click(),
			]);
			expect(manualSyncResponse.status()).toBeLessThan(400);

			const manualAlert = page.locator('main [role="alert"]').filter({ hasText: 'Synchronized' }).first();
			await expect(manualAlert).toBeVisible({ timeout: 15_000 });
			await expect(manualAlert).toContainText('Synchronized');
			await expect(manualAlert).toContainText('MANUAL');

			// Raw JSON POST without X-Requested-With header using manual provider
			const csrfPair = await page.evaluate(() => {
				const rt = (
					window as unknown as {
						ReactWorkspaceRuntime?: { getCsrfToken?: () => { name: string; value: string } };
					}
				).ReactWorkspaceRuntime;
				const token = rt?.getCsrfToken?.();
				return token?.name && token?.value ? [token.name, token.value] : ['', ''];
			});
			expect(csrfPair[0]).not.toBe('');
			expect(csrfPair[1]).not.toBe('');

			const manualJsonRes = await page.evaluate(
				async ([url, k, v]) => {
					const r = await fetch(url, {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
						body: JSON.stringify({ [k]: v, provider: 'manual' }),
					});
					return {
						status: r.status,
						contentType: r.headers.get('content-type') || '',
						body: await r.text(),
					};
				},
				[getAdminUrl('setup/currency/sync/'), csrfPair[0], csrfPair[1]],
			);
			expect(manualJsonRes.status).toBe(200);
			expect(manualJsonRes.contentType).toContain('application/json');

			const manualJson = JSON.parse(manualJsonRes.body) as {
				ok?: boolean;
				data?: { provider?: string; historyCount?: number };
			};
			expect(manualJson.ok).toBe(true);
			expect(manualJson.data?.provider).toBe('manual');
			expect(manualJson.data?.historyCount).toBeGreaterThanOrEqual(4);

			await page.goto(getAdminUrl('setup/currency/history/'), { waitUntil: 'domcontentloaded' });
			await expect(page.locator('main tbody')).toContainText('Manual', { timeout: 15_000 });

			// Optional live internet ECB + TCMB verification gated behind PW_E2E_LIVE_FX=1
			if (process.env.PW_E2E_LIVE_FX === '1') {
				runWirePhp(`
					$entries = $wire->entries;
					$s = $entries->findOne('type=currency-settings, include=all, limit=1');
					if ($s) {
						$s->of(false);
						$s->set('active_provider', 'ecb');
						$entries->save($s);
					}
					foreach (['USD' => ['0.50000000', 'auto'], 'GBP' => ['0.50000000', 'auto'], 'TRY' => ['10.00000000', 'tcmb']] as $code => [$rate, $src]) {
						$c = $entries->findOne("type=currency-currencies, code={$code}, include=all, limit=1");
						if ($c) {
							$c->of(false);
							$c->set('exchange_rate', $rate);
							$c->set('rate_source', $src);
							$entries->save($c);
						}
					}
					$entries->clearCache();
					\\ProcessWire\\Currency::requireInstance($wire)->resetState();
					echo 'true';
				`);

				await page.goto(getAdminUrl('setup/currency/currencies/'), { waitUntil: 'domcontentloaded' });
				const currenciesTable = page.locator('[data-currency-workspace-root] table');
				await expect(currenciesTable).toContainText('0.50000000', { timeout: 15_000 });

				const [ecbSyncResponse] = await Promise.all([
					page.waitForResponse(
						(res) => res.url().includes('/setup/currency/sync/') && res.request().method() === 'POST',
						{ timeout: 15_000 },
					),
					syncBtn.click(),
				]);
				expect(ecbSyncResponse.status()).toBeLessThan(400);

				const alert = page.locator('main [role="alert"]').filter({ hasText: 'Synchronized' }).first();
				await expect(alert).toBeVisible({ timeout: 15_000 });
				await expect(alert).toContainText('Synchronized');
				await expect(alert).toContainText('ECB');

				const usdRow = currenciesTable.locator('tbody tr').filter({ hasText: 'USD' }).first();
				const gbpRow = currenciesTable.locator('tbody tr').filter({ hasText: 'GBP' }).first();
				await expect(usdRow).not.toContainText('0.50000000');
				await expect(gbpRow).not.toContainText('0.50000000');

				const tcmbRes = await page.evaluate(
					async ([url, k, v]) => {
						const r = await fetch(url, {
							method: 'POST',
							headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
							body: JSON.stringify({ [k]: v, provider: 'tcmb' }),
						});
						return {
							status: r.status,
							contentType: r.headers.get('content-type') || '',
							body: await r.text(),
						};
					},
					[getAdminUrl('setup/currency/sync/'), csrfPair[0], csrfPair[1]],
				);
				expect(tcmbRes.status).toBe(200);
				expect(tcmbRes.contentType).toContain('application/json');

				const tcmbJson = JSON.parse(tcmbRes.body) as {
					ok?: boolean;
					data?: { provider?: string; updatedCount?: number };
				};
				expect(tcmbJson.ok).toBe(true);
				expect(tcmbJson.data?.provider).toBe('tcmb');
				expect(tcmbJson.data?.updatedCount).toBeGreaterThanOrEqual(3);

				await page.goto(getAdminUrl('setup/currency/'), { waitUntil: 'domcontentloaded' });
				await expect(page.locator('[data-currency-workspace-root] table')).toContainText('TCMB', {
					timeout: 15_000,
				});
			}

			tracker.assertNoErrors();
		} finally {
			runWirePhp(`
				$entries = $wire->entries;
				$snap = json_decode(${JSON.stringify(JSON.stringify(snapshot))}, true);
				if (is_array($snap['settings'] ?? null)) {
					$s = $entries->findOne('type=currency-settings, include=all, limit=1');
					if ($s) {
						$s->of(false);
						foreach ($snap['settings'] as $k => $v) {
							$s->set($k, $v);
						}
						$entries->save($s);
					}
				}
				if (is_array($snap['currencies'] ?? null)) {
					foreach ($snap['currencies'] as $code => $attrs) {
						$c = $entries->findOne("type=currency-currencies, code={$code}, include=all, limit=1");
						if ($c && is_array($attrs)) {
							$c->of(false);
							foreach ($attrs as $k => $v) {
								$c->set($k, $v);
							}
							$entries->save($c);
						}
					}
				}
				$keepHistory = array_flip(is_array($snap['historyIds'] ?? null) ? $snap['historyIds'] : []);
				$toDelete = [];
				foreach ($entries->find('type=currency-rate-history, include=all, limit=1000') as $row) {
					if ($row->id !== '' && !isset($keepHistory[$row->id])) {
						$toDelete[] = $row;
					}
				}
				if ($toDelete !== []) {
					$entries->deleteMany($toDelete);
				}
				$entries->clearCache();
				\\ProcessWire\\Currency::requireInstance($wire)->resetState();
				echo 'true';
			`);
		}
	});
});
