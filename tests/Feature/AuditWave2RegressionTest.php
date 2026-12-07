<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Currency\Provider\CurrenciesDataProvider;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\React\Contract\ReactDataProviderInterface;

require_once dirname(__DIR__) . '/bootstrap.php';

test('P1-1: CurrenciesDataProvider::mutate refuses non-trash mutations on trashed currencies while allowing restore', function (): void {
	bootCurrencyForTesting();
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	$currency = Currency::requireInstance($wire);
	CurrencyBlueprints::register($entries);

	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$item = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
		'code' => 'XTS',
		'title' => 'Test Trashed Currency',
		'symbol' => 'T',
		'minor_units' => 2,
		'exchange_rate' => '1.25000000',
		'rate_source' => 'manual',
	]);
	$item->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($item);
	$entries->trash($item);

	try {
		$provider = new CurrenciesDataProvider();
		$wire->wire($provider);

		$affected = $provider->mutate(ReactDataProviderInterface::OP_UPDATE_FIELD, [$item->id], [
			'field' => 'symbol',
			'value' => 'Z',
		]);
		expect($affected)->toBe(0);

		$reloaded = $entries->get($item->id);
		expect($reloaded)->not->toBeNull()
			->and($reloaded?->isTrash())->toBeTrue()
			->and((string) $reloaded?->getUnformatted('symbol'))->toBe('T');

		$restored = $provider->mutate(ReactDataProviderInterface::OP_RESTORE, [$item->id], []);
		expect($restored)->toBe(1);
	} finally {
		$fresh = $entries->get($item->id);
		if ($fresh !== null && !$fresh->isNull()) {
			$entries->delete($fresh);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});
