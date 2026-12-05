import { expect, test } from '@playwright/test';
import {
	attachRuntimeErrorTracker,
	getAdminUrl,
	runWirePhp,
} from '../../../../../tests/e2e/helpers';

test.describe('Currency Form Save-and-Reload Round-Trip E2E', () => {
	test('persists Settings and Currency add/edit values across browser submit and reload', async ({
		page,
	}) => {
		test.setTimeout(240_000);
		const tracker = attachRuntimeErrorTracker(page);
		const originalSettings = runWirePhp<Record<string, unknown>>(`
			$entries = $wire->entries;
			$settings = $entries->findOne('type=currency-settings, include=all, limit=1');
			if (!$settings) {
				echo json_encode(null);
				return;
			}
			echo json_encode([
				'active_provider' => (string) $settings->getUnformatted('active_provider'),
				'tcmb_rate_type' => (string) $settings->getUnformatted('tcmb_rate_type'),
				'auto_sync_enabled' => (int) (bool) $settings->getUnformatted('auto_sync_enabled'),
				'sync_interval_hours' => (int) $settings->getUnformatted('sync_interval_hours'),
				'default_rounding_mode' => (string) $settings->getUnformatted('default_rounding_mode'),
				'allow_visitor_override' => (int) (bool) $settings->getUnformatted('allow_visitor_override'),
				'visitor_cookie_name' => (string) $settings->getUnformatted('visitor_cookie_name'),
				'visitor_cookie_days' => (int) $settings->getUnformatted('visitor_cookie_days'),
				'history_retention_days' => (int) $settings->getUnformatted('history_retention_days'),
			]);
		`);

		try {
			runWirePhp(`
				$existing = $wire->entries->findOne('type=currency-currencies, code=PEN, include=all, limit=1');
				if ($existing && !(bool) $existing->getUnformatted('is_base')) {
					$wire->entries->delete($existing);
				}
				echo 'true';
			`);

			await page.setViewportSize({ width: 1440, height: 900 });

			// 1. Settings save & reload round-trip
			await page.goto(getAdminUrl('setup/currency/settings/'), { waitUntil: 'domcontentloaded' });
			await expect(page.locator('#ProcessCurrencySettings')).toBeVisible({ timeout: 15_000 });

			await page.locator('[data-rw-segment="tcmb"]').click();
			await expect(page.locator('select[name="tcmb_rate_type"]')).toBeVisible();
			await page.locator('select[name="tcmb_rate_type"]').selectOption('banknote_buying');

			await page.locator('[name="auto_sync_enabled"][value="0"]').check({ force: true });
			await page.locator('input[name="sync_interval_hours"]').fill('12');
			await page.locator('select[name="default_rounding_mode"]').selectOption('half_even');
			await page.getByRole('tab', { name: 'Display & History' }).click();
			await page.locator('[name="allow_visitor_override"][value="0"]').check({ force: true });
			await page.locator('input[name="visitor_cookie_name"]').fill('e2e_ccy_cookie');
			await page.locator('input[name="visitor_cookie_days"]').fill('45');
			await page.locator('input[name="history_retention_days"]').fill('0');

			await page.locator('button[type="submit"]:not([name="restore_revision_id"]):visible').first().click();
			await expect(page.locator('main')).toContainText('Saved Currency Settings.', {
				timeout: 60_000,
			});

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(page.locator('input[type="hidden"][name="active_provider"]')).toHaveValue('tcmb', {
				timeout: 15_000,
			});
			await expect(page.locator('select[name="tcmb_rate_type"]')).toHaveValue('banknote_buying');
			await expect(page.locator('[name="auto_sync_enabled"][value="0"]')).toBeChecked();
			await expect(page.locator('input[name="sync_interval_hours"]')).toHaveValue('12');
			await expect(page.locator('select[name="default_rounding_mode"]')).toHaveValue('half_even');
			await page.getByRole('tab', { name: 'Display & History' }).click();
			await expect(page.locator('[name="allow_visitor_override"][value="0"]')).toBeChecked();
			await expect(page.locator('input[name="visitor_cookie_name"]')).toHaveValue('e2e_ccy_cookie');
			await expect(page.locator('input[name="visitor_cookie_days"]')).toHaveValue('45');
			await expect(page.locator('input[name="history_retention_days"]')).toHaveValue('0');

			// 2. New currency creation + edit + reload round-trip
			await page.goto(getAdminUrl('setup/currency/edit/'), { waitUntil: 'domcontentloaded' });
			await expect(page.locator('.entries-workspace-root')).toBeVisible({ timeout: 15_000 });

			const codeInput = page.locator('[data-field-name="code"] input[role="combobox"]').first();
			await codeInput.click();
			await codeInput.fill('PEN');
			const codePopup = page.locator('[data-rw-portal-overlay]:has([role="option"])').last();
			await expect(codePopup).toBeVisible();
			await codePopup.locator('[role="option"]').filter({ hasText: 'PEN' }).first().click();
			await expect(page.locator('input[type="hidden"][name="code"]')).toHaveValue('PEN');

			await page.locator('input[name="title"]').fill('Peruvian Sol E2E');
			await page.locator('input[name="symbol"]').fill('S/');
			await page.locator('input[name="minor_units"]').fill('2');
			await page.locator('input[name="exchange_rate"]').fill('4.02125');
			await page.locator('input[name="spread_percent"]').fill('1.25');
			await page.locator('input[name="rounding_increment"]').fill('5');
			await page.locator('select[name="rate_source"]').selectOption('manual');
			await page.locator('input[name="sort_order"]').fill('35');

			await page.locator('button[type="submit"]:not([name="restore_revision_id"]):visible').first().click();
			await expect(page).toHaveURL(/\/setup\/currency\/edit\/\?id=/, { timeout: 60_000 });
			await expect(page.locator('main')).toContainText('Saved Currencies: PEN', { timeout: 60_000 });

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(page.locator('input[type="hidden"][name="code"]')).toHaveValue('PEN', { timeout: 15_000 });
			await expect(page.locator('input[name="title"]')).toHaveValue('Peruvian Sol E2E');
			await expect(page.locator('input[name="exchange_rate"]')).toHaveValue('4.02125000');
			await expect(page.locator('input[name="spread_percent"]')).toHaveValue('1.25');
			await expect(page.locator('input[name="rounding_increment"]')).toHaveValue('5');
			await expect(page.locator('select[name="rate_source"]')).toHaveValue('manual');
			await expect(page.locator('input[name="sort_order"]')).toHaveValue('35');

			// Edit & save again, then reload
			await page.locator('input[name="title"]').fill('Peruvian Sol Reloaded');
			await page.locator('input[name="exchange_rate"]').fill('4.062');
			await page.locator('input[name="spread_percent"]').fill('2');
			await page.locator('select[name="rate_source"]').selectOption('auto');

			await page.locator('button[type="submit"]:not([name="restore_revision_id"]):visible').first().click();
			await expect(page.locator('main')).toContainText('Saved Currencies: PEN', { timeout: 60_000 });
			await page.reload({ waitUntil: 'domcontentloaded' });

			await expect(page.locator('input[name="title"]')).toHaveValue('Peruvian Sol Reloaded', { timeout: 15_000 });
			await expect(page.locator('input[name="exchange_rate"]')).toHaveValue('4.06200000');
			await expect(page.locator('input[name="spread_percent"]')).toHaveValue('2.00');
			await expect(page.locator('select[name="rate_source"]')).toHaveValue('auto');

			tracker.assertNoErrors();
		} finally {
			runWirePhp(`
				$existing = $wire->entries->findOne('type=currency-currencies, code=PEN, include=all, limit=1');
				if ($existing && !(bool) $existing->getUnformatted('is_base')) {
					$wire->entries->delete($existing);
				}
				$orig = json_decode(${JSON.stringify(JSON.stringify(originalSettings))}, true);
				$settings = $wire->entries->findOne('type=currency-settings, include=all, limit=1');
				if ($settings && is_array($orig)) {
					$settings->of(false);
					foreach ($orig as $k => $v) {
						$settings->set($k, $v);
					}
					$wire->entries->save($settings);
				}
				$wire->entries->clearCache();
				\\ProcessWire\\Currency::requireInstance($wire)->resetState();
				echo 'true';
			`);
		}
	});
});
