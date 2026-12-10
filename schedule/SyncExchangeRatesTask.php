<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Console\Scheduling\Event;
use Totoglu\Console\Scheduling\Task;

/**
 * Scheduled maintenance task (`SyncExchangeRatesTask`) synchronizing exchange rates
 * according to `Currency` settings (`auto_sync_enabled`, `active_provider`, `sync_interval_hours`).
 */
final class SyncExchangeRatesTask extends Task
{
	public function schedule(Event $schedule): void
	{
		$schedule->hourly();
	}

	public function handle(): void
	{
		$pw = $this->wire();
		if ((bool) $pw->config->demo || !$pw->modules->isInstalled('Currency')) {
			return;
		}
		$currency = Currency::instance($pw);
		if (!$currency instanceof Currency) {
			return;
		}

		$settings = $currency->settings();
		if (!$settings->autoSyncEnabled || $settings->activeProvider === 'manual') {
			return;
		}

		if ($settings->lastSyncAt !== '') {
			$lastTs = strtotime($settings->lastSyncAt);
			$intervalSeconds = max(60, ($settings->syncIntervalHours * 3600) - 300);
			if ($lastTs !== false && (time() - $lastTs) < $intervalSeconds) {
				return;
			}
		}

		try {
			$currency->syncRates($settings->activeProvider);
		} catch (\Throwable $e) {
			$this->wire()->log->save('currency', 'Scheduled FX sync failed: ' . $e->getMessage());
		}
	}

	protected function wire(): ProcessWire
	{
		return $this->wire;
	}
}
