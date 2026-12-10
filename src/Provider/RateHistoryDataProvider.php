<?php

declare(strict_types=1);

namespace Totoglu\Currency\Provider;

use ProcessWire\Wire;
use ProcessWire\WirePermissionException;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Provider\EntriesDataProvider;
use Totoglu\React\Contract\ReactDataProviderInterface;
use Totoglu\React\Contract\ReactExportProvider;
use Totoglu\React\Contract\ReactFieldSchemaProvider;
use Totoglu\React\Contract\ReactRecordActionsProvider;
use Totoglu\React\Contract\ReactSummaryProvider;
use Totoglu\React\Contract\ReactViewsProvider;
use Totoglu\React\Data\ReactPageResult;
use Totoglu\React\Data\ReactRecord;

/**
 * Read-only rate history data provider delegating storage/queries to `EntriesDataProvider`
 * while stripping `editUrl` and row actions so hidden `currency-rate-history` rows never link
 * to `ProcessEntries` (which would return 403 for hidden module-managed blueprints).
 */
final class RateHistoryDataProvider extends Wire implements
	ReactDataProviderInterface,
	ReactFieldSchemaProvider,
	ReactViewsProvider,
	ReactExportProvider,
	ReactSummaryProvider,
	ReactRecordActionsProvider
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
		$this->options = self::pinHistoryOptions($options);
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function applyOptions(array $options): self
	{
		$pinned = self::pinHistoryOptions(array_merge($this->options, $options));
		$this->options = $pinned;
		if ($this->innerProvider !== null) {
			$this->innerProvider->applyOptions($pinned);
		}

		return $this;
	}

	public function id(): string
	{
		return 'currency:history';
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
		unset($options['trash']);

		return $options;
	}

	public function isLocked(): bool
	{
		return true;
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
		return '';
	}

	public function inlineEditableFields(): array
	{
		return [];
	}

	public function savedViews(): array
	{
		return [];
	}

	public function exportFormats(): array
	{
		return (!(bool) $this->wire()->config->demo && CurrencyAccess::canView()) ? $this->inner()->exportFormats() : [];
	}

	public function export(string $format, array $criteria = []): array
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Export operations are disabled in demo mode.');
		}
		CurrencyAccess::assertView();
		if (self::isTrashCriteria($criteria)) {
			throw new WirePermissionException('Trashed rate history records cannot be exported.');
		}

		return $this->inner()->export($format, $criteria);
	}

	public function summaryConfig(): array
	{
		return $this->inner()->summaryConfig();
	}

	public function computeSummaries(array $criteria = []): array
	{
		if (self::isTrashCriteria($criteria)) {
			return [];
		}

		return $this->inner()->computeSummaries($criteria);
	}

	public function recordActions(ReactRecord $record): array
	{
		unset($record);

		return [];
	}

	public function createAction(): ?array
	{
		return null;
	}

	public function findById(string $id): ?ReactRecord
	{
		$record = $this->inner()->findById($id);
		if (!$record instanceof ReactRecord || self::isTrashedRecord($record)) {
			return null;
		}

		return self::stripEditUrl($record);
	}

	public function query(array $criteria = []): ReactPageResult
	{
		if (self::isTrashCriteria($criteria)) {
			return new ReactPageResult(
				items: [],
				total: 0,
				pageNum: max(1, (int) ($criteria['page'] ?? 1)),
				limit: max(1, (int) ($criteria['limit'] ?? 50)),
				trashCount: 0,
			);
		}

		$result = $this->inner()->query($criteria);
		$stripped = [];
		foreach ($result->items as $item) {
			$stripped[] = self::stripEditUrl($item);
		}

		return new ReactPageResult(
			items: $stripped,
			total: $result->total,
			pageNum: $result->pageNum,
			limit: $result->limit,
			trashCount: 0,
		);
	}

	public function mutate(string $operation, array $ids, array $payload = []): int
	{
		unset($operation, $ids, $payload);

		throw new WirePermissionException('Rate history records are read-only.');
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	private static function pinHistoryOptions(array $options): array
	{
		unset($options['blueprintType'], $options['editUrl']);
		$options['type'] = CurrencyBlueprints::TYPE_RATE_HISTORY;
		$options['sortable'] = false;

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

	private static function stripEditUrl(ReactRecord $record): ReactRecord
	{
		if ($record->editUrl === '') {
			return $record;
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
			editUrl: '',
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
			cells: $record->cells,
			meta: $record->meta,
		);
	}

	private function inner(): EntriesDataProvider
	{
		if ($this->innerProvider === null) {
			$provider = new EntriesDataProvider(CurrencyBlueprints::TYPE_RATE_HISTORY, $this->options);
			$this->wire($provider);
			$this->innerProvider = $provider;
		}

		return $this->innerProvider;
	}
}
