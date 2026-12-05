<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Unit;

use ProcessWire\Language;
use ProcessWire\ProcessCurrency;
use ProcessWire\React;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * @return array{header: list<string>, rows: list<list<string>>}
 */
function parseCurrencyCsvString(string $csv): array
{
	$stream = fopen('php://memory', 'r+');
	if ($stream === false) {
		throw new \RuntimeException('Unable to allocate memory stream for CSV parsing.');
	}

	fwrite($stream, $csv);
	rewind($stream);

	$rawHeader = fgetcsv($stream, 0, ',', '"', '\\');
	$header = is_array($rawHeader) ? array_map(static fn(mixed $v): string => (string) $v, array_values($rawHeader)) : [];

	$rows = [];
	while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
		if ($row === [null]) {
			continue;
		}
		$rows[] = array_map(static fn(mixed $v): string => (string) $v, array_values($row));
	}

	fclose($stream);

	return [
		'header' => $header,
		'rows' => $rows,
	];
}

test('ProcessCurrency translations() matches TSX t() keys 1-to-1', function (): void {
	bootCurrencyForTesting();

	$process = new ProcessCurrency();
	wire($process);
	$process->init();

	/** @var React $workspace */
	$workspace = wire('react');
	expect($workspace)->toBeInstanceOf(React::class);

	$flat = $workspace->resolveModuleTranslations($process);
	$tsxFile = dirname(__DIR__, 2) . '/resources/ts/entries/ProcessCurrency.tsx';
	$tsxSource = (string) file_get_contents($tsxFile);

	preg_match_all('/\bt\(\s*[\'"]([^\'"]+)[\'"]/', $tsxSource, $matches);
	$tsxKeys = array_values(array_unique($matches[1]));
	sort($tsxKeys);
	$phpKeys = array_keys($flat);
	sort($phpKeys);

	expect($tsxKeys)->toBe($phpKeys);
});

test('Currency 6-locale CSV packs match LanguagePorter exportCsv row-for-row with intact placeholders', function (): void {
	bootCurrencyForTesting();

	$languages = wire('languages');
	expect($languages)->not->toBeNull();

	/** @var Language $defaultLang */
	$defaultLang = $languages->getDefault();
	expect($defaultLang)->toBeInstanceOf(Language::class);

	$exportedCsv = (string) $defaultLang->porter->exportCsv([
		'source' => 'site/modules/Currency/',
		'scope' => 'all',
		'exportTo' => 'string',
	]);

	$expected = parseCurrencyCsvString($exportedCsv);
	$expectedRows = $expected['rows'];
	expect($expectedRows)->not->toBeEmpty();

	foreach ($expectedRows as $idx => $expectedRow) {
		expect($expectedRow[3])->not->toContain('/tests/', "Row {$idx} leaked test fixture strings.");
	}

	$moduleRoot = dirname(__DIR__, 2);
	$locales = ['en', 'tr', 'de', 'fr', 'es', 'ru'];

	$extractTokens = static function (string $text): array {
		preg_match_all('/%(?:\d+\$)?(?:\.\d+)?[sdf]|{[a-zA-Z0-9_]+}/', $text, $matches);
		$tokens = $matches[0];
		sort($tokens);

		return $tokens;
	};

	foreach ($locales as $locale) {
		$csvPath = $moduleRoot . '/languages/' . $locale . '.csv';
		expect(is_file($csvPath))->toBeTrue("Missing language pack: {$csvPath}");

		$parsed = parseCurrencyCsvString((string) file_get_contents($csvPath));
		$expectedHeader = $locale === 'en'
			? ['default', 'en', 'description', 'file', 'hash']
			: ['en', $locale, 'description', 'file', 'hash'];

		expect($parsed['header'])->toBe($expectedHeader)
			->and(count($parsed['rows']))->toBe(count($expectedRows));

		foreach ($expectedRows as $rowIndex => $expRow) {
			$actualRow = $parsed['rows'][$rowIndex];
			expect($actualRow[0])->toBe($expRow[0])
				->and(trim($actualRow[1]))->not->toBe('')
				->and($actualRow[2])->toBe($expRow[2])
				->and($actualRow[3])->toBe($expRow[3])
				->and($actualRow[4])->toBe($expRow[4]);

			if ($locale === 'en') {
				expect($actualRow[1])->toBe($actualRow[0]);
			}

			expect($extractTokens($actualRow[1]))->toBe($extractTokens($actualRow[0]));

			if (preg_match_all('/%(?:(\d+)\$)?[+-]?(?:\d+)?(?:\.\d+)?([bcdeEfFgGhHosuxX])/', $expRow[0], $specMatches, PREG_SET_ORDER) > 0) {
				$maxIndex = 0;
				$typesByIndex = [];
				$seq = 0;
				foreach ($specMatches as $m) {
					$pos = $m[1] !== '' ? (int) $m[1] : ++$seq;
					$maxIndex = max($maxIndex, $pos);
					$typesByIndex[$pos] = $m[2];
				}
				$dummyArgs = [];
				for ($i = 1; $i <= $maxIndex; $i++) {
					$spec = $typesByIndex[$i] ?? 's';
					$dummyArgs[] = match (strtolower($spec)) {
						'd', 'u', 'b', 'o', 'x', 'c' => 42,
						'f', 'e', 'g', 'h' => 3.14,
						default => 'TEST',
					};
				}
				$formatted = vsprintf($actualRow[1], $dummyArgs);
				expect($formatted)->toBeString()->not->toBe('');
			}
		}
	}
});
