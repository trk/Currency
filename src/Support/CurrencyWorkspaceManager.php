<?php

declare(strict_types=1);

namespace Totoglu\Currency\Support;

use ProcessWire\React;
use ProcessWire\User;
use ProcessWire\Wire;
use ProcessWire\Currency;
use ProcessWire\Entries;
use ProcessWire\WireException;
use Totoglu\React\Contract\ReactDataProviderInterface;
use Totoglu\React\Viewport\MarkupReactViewport;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Entries\Entity\EntryItem;

/**
 * Coordinates admin workspace navigation, telemetry KPIs, and `DataViewport` configurations for `ProcessCurrency`.
 */
final class CurrencyWorkspaceManager extends Wire
{
	public function __construct(
		private readonly Entries $entries,
	) {
		parent::__construct();
	}

	/**
	 * Lightweight counts for navigation badges, dashboard stats, and overview widgets.
	 *
	 * @return array{baseCode: string, activeCount: int, historyCount: int}
	 */
	public function navCounts(): array
	{
		CurrencyBlueprints::register($this->entries);
		$baseItem = $this->entries->findOne(
			'type=' . CurrencyBlueprints::TYPE_CURRENCIES . ', is_base=1, include=all, limit=1'
		);
		$baseCode = ($baseItem instanceof EntryItem && !$baseItem->isNull() && !$baseItem->isTrash())
			? strtoupper(trim((string) $baseItem->getUnformatted('code')))
			: '';

		return [
			'baseCode' => $baseCode,
			'activeCount' => $this->entries->count('type=' . CurrencyBlueprints::TYPE_CURRENCIES),
			'historyCount' => $this->entries->count('type=' . CurrencyBlueprints::TYPE_RATE_HISTORY),
		];
	}

	/**
	 * Compute Overview KPIs and active currency rows for `ProcessCurrency`.
	 *
	 * @return array<string, mixed>
	 */
	public function telemetry(): array
	{
		CurrencyBlueprints::register($this->entries);
		$currency = Currency::requireInstance($this);
		$converter = $currency->converter();
		$settings = $converter->settings();
		$all = $converter->allCurrencies();
		$active = $converter->activeCurrencies();
		$base = null;
		try {
			$base = $converter->baseCurrency();
		} catch (WireException) {
		}
		$historyCount = $currency->rateHistory()->countRows();
		$latestFetchedAt = $currency->rateHistory()->latestFetchedAt();

		$rows = [];
		foreach ($active as $def) {
			$rows[] = $def->toArray();
		}

		return [
			'baseCode' => $base !== null ? $base->code : '',
			'baseSymbol' => $base !== null ? $base->symbol : '',
			'baseTitle' => $base !== null ? $base->title : '',
			'activeCount' => count($active),
			'totalCount' => count($all),
			'activeProvider' => $settings->activeProvider,
			'autoSyncEnabled' => $settings->autoSyncEnabled,
			'lastSyncAt' => $settings->lastSyncAt !== '' ? $settings->lastSyncAt : $latestFetchedAt,
			'lastSyncProvider' => $settings->lastSyncProvider,
			'lastSyncStatus' => $settings->lastSyncStatus,
			'historyCount' => $historyCount,
			'currencies' => $rows,
		];
	}

	/**
	 * Build grouped `AppShellNavSection[]` items for `ProcessCurrency.tsx`.
	 *
	 * @param array<string, mixed> $telemetry
	 * @return list<array<string, mixed>>
	 */
	public function buildNavSections(
		string $activeTab,
		string $baseUrl,
		array $telemetry,
		?User $user = null,
	): array {
		$canAdmin = CurrencyAccess::canAdmin($user);
		$base = rtrim($baseUrl, '/') . '/';
		$activeCount = (int) ($telemetry['activeCount'] ?? 0);
		$historyCount = (int) ($telemetry['historyCount'] ?? 0);

		$sections = [
			[
				'id' => 'currency',
				'label' => $this->_('Multi-Currency'),
				'items' => [
					[
						'key' => 'overview',
						'slug' => '',
						'label' => $this->_('Overview'),
						'icon' => 'layout-dashboard',
						'href' => $base,
						'active' => $activeTab === 'overview',
					],
					[
						'key' => 'currencies',
						'slug' => 'currencies/',
						'label' => $this->_('Currencies'),
						'icon' => 'coins',
						'href' => $base . 'currencies/',
						'badge' => $activeCount,
						'active' => $activeTab === 'currencies',
					],
					[
						'key' => 'history',
						'slug' => 'history/',
						'label' => $this->_('Rate History'),
						'icon' => 'history',
						'href' => $base . 'history/',
						'badge' => $historyCount > 0 ? $historyCount : null,
						'active' => $activeTab === 'history',
					],
				],
			],
		];

		if ($canAdmin) {
			$sections[] = [
				'id' => 'configuration',
				'label' => $this->_('Configuration'),
				'items' => [
					[
						'key' => 'settings',
						'slug' => 'settings/',
						'label' => $this->_('Settings'),
						'icon' => 'adjustments-horizontal',
						'href' => $base . 'settings/',
						'active' => $activeTab === 'settings',
					],
				],
			];
		}

		return $sections;
	}

	/**
	 * Build ProcessWire admin dropdown `NavJSON` items derived from the canonical workspace navigation tree.
	 *
	 * @param array<string, mixed> $telemetry
	 * @return list<array{url: string, label: string, icon: string, badge?: string, separator?: bool}>
	 */
	public function buildNavJsonItems(array $telemetry, ?User $user = null): array
	{
		$items = [];
		foreach ($this->buildNavSections('', '', $telemetry, $user) as $secIdx => $section) {
			if (!isset($section['items']) || !is_array($section['items'])) {
				continue;
			}
			foreach ($section['items'] as $itemIdx => $navItem) {
				if (!is_array($navItem)) {
					continue;
				}
				$entry = [
					'url' => (string) ($navItem['slug'] ?? ''),
					'label' => (string) ($navItem['label'] ?? ''),
					'icon' => (string) ($navItem['icon'] ?? ''),
				];
				if (array_key_exists('badge', $navItem) && $navItem['badge'] !== null && (is_int($navItem['badge']) || is_string($navItem['badge']))) {
					$entry['badge'] = (string) $navItem['badge'];
				}
				if (($secIdx === 0 && ($navItem['key'] ?? '') === 'currencies') || ($secIdx > 0 && $itemIdx === 0)) {
					$entry['separator'] = true;
				}
				$items[] = $entry;
			}
		}

		return $items;
	}

	/**
	 * Configure `DataViewport` for `currency-currencies`.
	 *
	 * @return array<string, mixed>
	 */
	public function configureCurrenciesViewport(string $baseUrl, React $react): array
	{
		CurrencyBlueprints::register($this->entries);
		$editBase = rtrim($baseUrl, '/') . '/edit/';
		$sectionUrl = rtrim($baseUrl, '/') . '/currencies/';
		$canManage = CurrencyAccess::canManage();
		$canAdmin = CurrencyAccess::canAdmin();

		$bulkActions = [];
		if ($canManage) {
			$bulkActions[ReactDataProviderInterface::OP_PUBLISH] = [
				'label' => $this->_('Publish'),
				'icon' => 'check-circle',
			];
			$bulkActions[ReactDataProviderInterface::OP_DRAFT] = [
				'label' => $this->_('Set Draft'),
				'icon' => 'file-minus',
			];
			if ($canAdmin) {
				$bulkActions[ReactDataProviderInterface::OP_TRASH] = [
					'label' => $this->_('Move to Trash'),
					'icon' => 'trash-2',
					'variant' => 'danger',
					'confirm' => $this->_('Move selected records to trash?'),
				];
			}
		}

		/** @var MarkupReactViewport $viewport */
		$viewport = $react->configureTable('currency:currencies', [
			'baseUrl' => $sectionUrl,
			'editUrl' => $editBase,
			'providerOptions' => [
				'type' => CurrencyBlueprints::TYPE_CURRENCIES,
				'editUrl' => $editBase,
				'sortable' => false,
			],
			'locked' => !$canManage,
			'selectable' => $canManage,
			'bulkActions' => $bulkActions,
			'allowedViewModes' => ['table'],
			'restoreSessionPrefs' => true,
			'rowValign' => 'middle',
			'title' => $this->_('Currencies'),
			'searchPlaceholder' => $this->_('Search currencies by code or name...'),
			'showCreateButton' => false,
			'saveViewEnabled' => false,
			'exportEnabled' => false,
			'limit' => 50,
		]);

		return $viewport->toInertiaProp();
	}

	/**
	 * Configure `RateHistoryDataProvider`-backed read-only `DataViewport` for `currency-rate-history`.
	 *
	 * @return array<string, mixed>
	 */
	public function configureHistoryViewport(string $baseUrl, React $react): array
	{
		CurrencyBlueprints::register($this->entries);
		$sectionUrl = rtrim($baseUrl, '/') . '/history/';

		/** @var MarkupReactViewport $viewport */
		$viewport = $react->configureTable('currency:history', [
			'baseUrl' => $sectionUrl,
			'providerOptions' => [
				'type' => CurrencyBlueprints::TYPE_RATE_HISTORY,
				'sortable' => false,
			],
			'allowedViewModes' => ['table'],
			'restoreSessionPrefs' => true,
			'rowValign' => 'middle',
			'title' => $this->_('Rate History'),
			'searchPlaceholder' => $this->_('Filter by pair (e.g. EUR/USD) or provider...'),
			'showCreateButton' => false,
			'saveViewEnabled' => false,
			'exportEnabled' => true,
		]);

		return $viewport->toInertiaProp();
	}
}
