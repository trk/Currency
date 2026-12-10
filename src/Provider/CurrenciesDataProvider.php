<?php

declare(strict_types=1);

namespace Totoglu\Currency\Provider;

use ProcessWire\Entries;
use ProcessWire\Wire;
use ProcessWire\WirePermissionException;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Provider\EntriesDataProvider;
use Totoglu\React\Contract\ReactBulkFieldsProvider;
use Totoglu\React\Contract\ReactDataProviderInterface;
use Totoglu\React\Contract\ReactExportProvider;
use Totoglu\React\Contract\ReactFieldSchemaProvider;
use Totoglu\React\Contract\ReactQuickEditProvider;
use Totoglu\React\Contract\ReactRecordActionsProvider;
use Totoglu\React\Contract\ReactReorderProvider;
use Totoglu\React\Contract\ReactSummaryProvider;
use Totoglu\React\Contract\ReactViewsProvider;
use Totoglu\React\Data\ReactPageResult;
use Totoglu\React\Data\ReactRecord;

/**
 * Currency collection data provider delegating storage/queries to `EntriesDataProvider`
 * while decorating the active base currency's `code` cell with a star badge indicator.
 */
final class CurrenciesDataProvider extends Wire implements
	ReactDataProviderInterface,
	ReactFieldSchemaProvider,
	ReactViewsProvider,
	ReactBulkFieldsProvider,
	ReactExportProvider,
	ReactSummaryProvider,
	ReactQuickEditProvider,
	ReactRecordActionsProvider,
	ReactReorderProvider
{
	/**
	 * @var array<string, mixed>
	 */
	private array $options;

	private ?EntriesDataProvider $innerProvider = null;

	/**
	 * @param array<string, mixed> $options
	 */
	public function __construct(array $options = [])
	{
		parent::__construct();
		$this->options = self::pinCurrencyOptions($options);
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function applyOptions(array $options): self
	{
		$pinned = self::pinCurrencyOptions(array_merge($this->options, $options));
		$this->options = $pinned;
		if ($this->innerProvider !== null) {
			$this->innerProvider->applyOptions($pinned);
		}

		return $this;
	}

	public function id(): string
	{
		return 'currency:currencies';
	}

	public function title(): string
	{
		return $this->inner()->title();
	}

	public function defaultLayout(): string
	{
		return 'table';
	}

	public function columns(): array
	{
		return $this->inner()->columns();
	}

	public function availableColumns(): array
	{
		return $this->inner()->availableColumns();
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function columnSchemas(): array
	{
		return $this->inner()->columnSchemas();
	}

	public function sortableColumns(): array
	{
		return $this->inner()->sortableColumns();
	}

	public function statusOptions(): array
	{
		$options = $this->inner()->statusOptions();
		if (!CurrencyAccess::canAdmin()) {
			unset($options['trash']);
		}

		return $options;
	}

	public function isLocked(): bool
	{
		return (bool) $this->wire()->config->demo || !CurrencyAccess::canManage() || $this->inner()->isLocked();
	}

	public function filterableFields(): array
	{
		return $this->inner()->filterableFields();
	}

	public function groupableFields(): array
	{
		return $this->inner()->groupableFields();
	}

	public function emptyActionLabel(): string
	{
		return $this->inner()->emptyActionLabel();
	}

	public function inlineEditableFields(): array
	{
		if ((bool) $this->wire()->config->demo || !CurrencyAccess::canManage()) {
			return [];
		}

		$fields = $this->inner()->inlineEditableFields();
		unset($fields['code']);

		return $fields;
	}

	public function savedViews(): array
	{
		return [];
	}

	public function bulkEditableFields(): array
	{
		if ((bool) $this->wire()->config->demo || !CurrencyAccess::canManage()) {
			return [];
		}

		$fields = $this->inner()->bulkEditableFields();
		unset($fields['code']);

		return $fields;
	}

	public function exportFormats(): array
	{
		return (!(bool) $this->wire()->config->demo && CurrencyAccess::canManage()) ? $this->inner()->exportFormats() : [];
	}

	public function export(string $format, array $criteria = []): array
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Export operations are disabled in demo mode.');
		}
		CurrencyAccess::assertManage();
		if (!CurrencyAccess::canAdmin() && self::isTrashCriteria($criteria)) {
			throw new WirePermissionException('Trash export requires currency-admin permission.');
		}

		return $this->inner()->export($format, $criteria);
	}

	public function summaryConfig(): array
	{
		return $this->inner()->summaryConfig();
	}

	public function computeSummaries(array $criteria = []): array
	{
		if (!CurrencyAccess::canAdmin() && self::isTrashCriteria($criteria)) {
			return [];
		}

		return $this->inner()->computeSummaries($criteria);
	}

	public function supportsQuickEdit(): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}

		return CurrencyAccess::canManage() && $this->inner()->supportsQuickEdit();
	}

	/**
	 * @param array{editUrl?: string, errors?: array<string, string>} $context
	 * @return array{
	 *   title: string,
	 *   formSchema: array<string, mixed>,
	 *   scriptAssets: list<string>,
	 *   styleAssets: list<string>,
	 *   editUrl: string
	 * }|null
	 */
	public function resolveQuickEditForm(string $recordId, array $context = []): ?array
	{
		if ((bool) $this->wire()->config->demo || !CurrencyAccess::canManage()) {
			return null;
		}
		if ($recordId === '__new__') {
			return $this->inner()->resolveQuickEditForm($recordId, $context);
		}
		$record = $this->inner()->findById($recordId);
		if (!$record instanceof ReactRecord || self::isTrashedRecord($record)) {
			return null;
		}

		return $this->inner()->resolveQuickEditForm($recordId, $context);
	}

	public function createQuickRecord(string $title, array $context = []): ?string
	{
		if ((bool) $this->wire()->config->demo || !CurrencyAccess::canManage()) {
			return null;
		}

		return $this->inner()->createQuickRecord($title, $context);
	}

	public function saveQuickEdit(string $id, array $payload): array
	{
		if ((bool) $this->wire()->config->demo) {
			return ['ok' => false, 'message' => 'Changes are disabled in demo mode.'];
		}
		if (!CurrencyAccess::canManage()) {
			return ['ok' => false, 'message' => 'You do not have permission to edit currencies.'];
		}
		if ($id === '__new__') {
			return $this->inner()->saveQuickEdit($id, $payload);
		}
		$record = $this->inner()->findById($id);
		if (!$record instanceof ReactRecord) {
			return ['ok' => false, 'message' => 'Currency record was not found.'];
		}
		if (self::isTrashedRecord($record)) {
			return ['ok' => false, 'message' => 'Trashed currencies cannot be edited.'];
		}

		return $this->inner()->saveQuickEdit($id, $payload);
	}

	public function recordActions(ReactRecord $record): array
	{
		$isBase = $record->raw instanceof EntryItem && (bool) $record->raw->getUnformatted('is_base');
		$blocked = [ReactDataProviderInterface::OP_DUPLICATE => true];
		if ($isBase) {
			$blocked[ReactDataProviderInterface::OP_TOGGLE_STATUS] = true;
			$blocked[ReactDataProviderInterface::OP_TRASH] = true;
			$blocked[ReactDataProviderInterface::OP_DELETE] = true;
		}

		$filtered = [];
		foreach ($this->inner()->recordActions($record) as $action) {
			$actionKey = $action['key'];
			if ($actionKey !== '' && isset($blocked[$actionKey])) {
				continue;
			}
			$filtered[] = $action;
		}

		return $filtered;
	}

	public function createAction(): ?array
	{
		return $this->inner()->createAction();
	}

	public function isSortable(): bool
	{
		return $this->inner()->isSortable();
	}

	public function findById(string $id): ?ReactRecord
	{
		$record = $this->inner()->findById($id);
		if (!$record instanceof ReactRecord) {
			return null;
		}
		if (self::isTrashedRecord($record) && !CurrencyAccess::canAdmin()) {
			return null;
		}

		return $this->decorateRecord($record);
	}

	public function query(array $criteria = []): ReactPageResult
	{
		$canAdmin = CurrencyAccess::canAdmin();
		if (!$canAdmin && self::isTrashCriteria($criteria)) {
			return new ReactPageResult(
				items: [],
				total: 0,
				pageNum: max(1, (int) ($criteria['page'] ?? 1)),
				limit: max(1, (int) ($criteria['limit'] ?? 50)),
				trashCount: 0,
			);
		}

		$result = $this->inner()->query($criteria);
		$decorated = [];
		foreach ($result->items as $item) {
			$decorated[] = $this->decorateRecord($item);
		}

		return new ReactPageResult(
			items: $decorated,
			total: $result->total,
			pageNum: $result->pageNum,
			limit: $result->limit,
			trashCount: $canAdmin ? $result->trashCount : 0,
		);
	}

	public function mutate(string $operation, array $ids, array $payload = []): int
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Changes are disabled in demo mode.');
		}

		$op = strtolower(trim($operation));
		$adminOps = [
			ReactDataProviderInterface::OP_TRASH,
			ReactDataProviderInterface::OP_DELETE,
			ReactDataProviderInterface::OP_RESTORE,
			ReactDataProviderInterface::OP_EMPTY_TRASH,
		];
		if (in_array($op, $adminOps, true)) {
			CurrencyAccess::assertAdmin();
		} else {
			CurrencyAccess::assertManage();
		}

		$fieldKey = is_scalar($payload['field'] ?? null) ? strtolower(trim((string) $payload['field'])) : '';
		if (
			in_array($op, [ReactDataProviderInterface::OP_UPDATE_FIELD, ReactDataProviderInterface::OP_TOGGLE_FIELD], true)
			&& $fieldKey === 'code'
		) {
			throw new WirePermissionException('Currency code cannot be modified inline.');
		}

		if (isset($payload['fields']) && is_array($payload['fields'])) {
			unset($payload['fields']['code']);
		}
		if (isset($payload['values']) && is_array($payload['values'])) {
			unset($payload['values']['code']);
		}

		$trashOps = [
			ReactDataProviderInterface::OP_DELETE,
			ReactDataProviderInterface::OP_RESTORE,
			ReactDataProviderInterface::OP_EMPTY_TRASH,
		];
		if (!in_array($op, $trashOps, true) && $ids !== []) {
			$scalarIds = [];
			foreach ($ids as $rawId) {
				if (!is_scalar($rawId)) {
					continue;
				}
				$cleanId = trim((string) $rawId);
				if ($cleanId !== '') {
					$scalarIds[] = $cleanId;
				}
			}
			if ($scalarIds === []) {
				return 0;
			}
			$entries = Entries::requireInstance($this);
			$items = $entries->getMany($scalarIds, CurrencyBlueprints::TYPE_CURRENCIES);
			$liveIds = [];
			foreach ($scalarIds as $cleanId) {
				$item = $items->get($cleanId);
				if ($item instanceof EntryItem && !$item->isNull() && !$item->isTrash()) {
					$liveIds[] = $cleanId;
				}
			}
			if ($liveIds === []) {
				return 0;
			}
			$ids = $liveIds;
		}

		return $this->inner()->mutate($operation, $ids, $payload);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	private static function pinCurrencyOptions(array $options): array
	{
		unset($options['blueprintType']);
		$options['type'] = CurrencyBlueprints::TYPE_CURRENCIES;

		return $options;
	}

	/**
	 * @param array<string, mixed> $criteria
	 */
	private static function isTrashCriteria(array $criteria): bool
	{
		return is_scalar($criteria['statusFilter'] ?? null)
			&& strtolower(trim((string) $criteria['statusFilter'])) === 'trash';
	}

	private static function isTrashedRecord(ReactRecord $record): bool
	{
		return $record->isTrash() || ($record->raw instanceof EntryItem && $record->raw->isTrash());
	}

	private function decorateRecord(ReactRecord $record): ReactRecord
	{
		$entry = $record->raw;
		$isTrash = self::isTrashedRecord($record);
		$isBase = $entry instanceof EntryItem && (bool) $entry->getUnformatted('is_base');
		if (!$entry instanceof EntryItem && !$isTrash) {
			return $record;
		}

		$cells = $record->cells;
		if ($entry instanceof EntryItem) {
			$codeVal = strtoupper(trim((string) $entry->getUnformatted('code')));
			$existingCell = is_array($cells['code'] ?? null) ? $cells['code'] : [];
			$codeCell = array_merge($existingCell, [
				'label' => $codeVal !== '' ? $codeVal : $record->title,
				'mono' => true,
			]);
			if ($isBase) {
				$codeCell['badges'] = [
					[
						'label' => '★ ' . $this->_('Base'),
						'variant' => 'primary',
					],
				];
			}
			$cells['code'] = $codeCell;
		}

		return new ReactRecord(
			id: $record->id,
			title: $record->title,
			name: $record->name,
			status: $record->status,
			statusVariant: $record->statusVariant,
			statusLabel: $record->statusLabel,
			values: $record->values,
			formatted: $record->formatted,
			editUrl: $isTrash ? '' : $record->editUrl,
			viewUrl: $record->viewUrl,
			depth: $record->depth,
			sort: $record->sort,
			created: $record->created,
			modified: $record->modified,
			hasDraft: $record->hasDraft,
			raw: $record->raw,
			subtitle: $record->subtitle,
			thumbHtml: $record->thumbHtml,
			formattedIsHtml: $record->formattedIsHtml,
			htmlColumns: $record->htmlColumns,
			parentId: $record->parentId,
			isEditableField: $record->isEditableField,
			icon: $record->icon,
			thumb: $record->thumb,
			badges: $record->badges,
			cells: $cells,
			meta: $record->meta,
		);
	}

	private function inner(): EntriesDataProvider
	{
		if ($this->innerProvider === null) {
			$provider = new EntriesDataProvider(CurrencyBlueprints::TYPE_CURRENCIES, $this->options);
			$this->wire($provider);
			$this->innerProvider = $provider;
		}

		return $this->innerProvider;
	}
}
