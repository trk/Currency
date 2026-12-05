<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Unit;

use ProcessWire\Currency;
use ProcessWire\ProcessCurrency;
use ProcessWire\React;
use ProcessWire\SyncExchangeRatesTask;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Entries\Entity\EntryItem;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

/**
 * Self-contained module boundary & dependency scanner for `Currency`.
 */
final class LayeringScanner
{
	public const string MODULE = 'Currency';

	public const string MAIN_MODULE = 'Currency';

	/** @var list<string> */
	public const array ALLOWED_MODULES = ['Currency', 'Entries', 'React', 'Inertia'];

	/** @var list<string> */
	private const array IGNORED_SIBLING_MODULES = ['TracyDebugger'];

	/** @var list<string> */
	public const array REQUIRED_DIRECT = ['Inertia', 'React', 'Entries'];

	/** @var list<string> */
	public const array ALLOWED_PREFIXES = ['currency-', 'entries-', 'rw-'];

	public const bool ALLOW_SIBLING_INTEGRATIONS = false;

	/** @var list<string> */
	public const array VENDORED_PATHS = ['dist/'];

	/** @var list<string> */
	public const array KNOWN_VIOLATIONS = [];

	private const array EXCLUDED_DIRECTORIES = ['tests', 'vendor', 'node_modules', '.git', '.turbo', '.phpstan.cache'];

	private const array SCANNED_EXTENSIONS = ['php', 'js', 'css', 'ts', 'tsx'];

	private const array CORE_WIRE_CLASSES = [
		'Wire',
		'WireData',
		'WireArray',
		'WireAction',
		'WireCache',
		'WireClassLoader',
		'WireDatabaseBackup',
		'WireDatabasePDO',
		'WireDatabasePDOStatement',
		'WireDateTime',
		'WireException',
		'WireCSRFException',
		'Wire404Exception',
		'WirePermissionException',
		'WireFileTools',
		'WireHooks',
		'WireHttp',
		'WireInput',
		'WireInputData',
		'WireInputDataCookie',
		'WireLog',
		'WireMail',
		'WireMailInterface',
		'WireMailTools',
		'WireNumberTools',
		'WirePaginatable',
		'WireQueue',
		'WireRandom',
		'WireSaveableItems',
		'WireSaveableItemsLookup',
		'WireSessionHandler',
		'WireShutdown',
		'WireSortable',
		'WireTab',
		'WireTabs',
		'WireTempDir',
		'WireTextTools',
		'WireTrackable',
		'WireTranslatable',
		'WireUpload',
	];

	private const array DISALLOWED_BRANDS = [
		'YOOtheme',
		'SEOmatic',
		'Retour',
		'Verbb',
		'Formie',
		'Sulu',
		'Craft CMS',
		'Directus',
		'Statamic',
		'Filament',
		'Payload CMS',
		'PayloadCMS',
		'Sanity',
		'Strapi',
		'WordPress',
		'Tabler',
		'Lucide',
		'shadcn',
		'Iconify',
	];

	public static function moduleRoot(): string
	{
		return dirname(__DIR__, 2);
	}

	/**
	 * @return array<string, string>
	 */
	public static function files(): array
	{
		$root = self::moduleRoot();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
				static fn(\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::EXCLUDED_DIRECTORIES, true)
			)
		);

		$files = [];
		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			if (!in_array(strtolower($file->getExtension()), self::SCANNED_EXTENSIONS, true)) {
				continue;
			}
			$relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			foreach (self::VENDORED_PATHS as $vendored) {
				if (str_starts_with($relative, $vendored)) {
					continue 2;
				}
			}
			$files[$relative] = (string) file_get_contents($file->getPathname());
		}
		ksort($files);

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function ownedNames(string $module): array
	{
		$names = [$module];
		if ($module === self::MODULE) {
			$names[] = self::MAIN_MODULE;
		}
		$directory = dirname(self::moduleRoot()) . '/' . $module;
		foreach (glob($directory . '/*.module.php') ?: [] as $moduleFile) {
			$names[] = basename($moduleFile, '.module.php');
		}
		foreach (['components', 'ui'] as $classDirectory) {
			if (!is_dir($directory . '/' . $classDirectory)) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($directory . '/' . $classDirectory, \FilesystemIterator::SKIP_DOTS)
			);
			foreach ($iterator as $file) {
				/** @var \SplFileInfo $file */
				if ($file->getExtension() === 'php') {
					$names[] = $file->getBasename('.php');
				}
			}
		}

		return array_values(array_unique($names));
	}

	/**
	 * @return array<string, string>
	 */
	public static function violations(): array
	{
		$violations = [];
		$files = self::files();
		$allowedTotogluRoots = array_merge(self::ALLOWED_MODULES, ['Console']);
		$allowedModuleClasses = self::CORE_WIRE_CLASSES;
		foreach (self::ALLOWED_MODULES as $allowedMod) {
			$allowedModuleClasses = array_merge($allowedModuleClasses, self::ownedNames($allowedMod));
		}
		$allowedModuleClasses = array_values(array_unique($allowedModuleClasses));

		$disallowedModules = [];
		foreach (glob(dirname(self::moduleRoot()) . '/*', GLOB_ONLYDIR) ?: [] as $siblingDir) {
			$otherMod = basename($siblingDir);
			if (
				in_array($otherMod, self::ALLOWED_MODULES, true)
				|| in_array($otherMod, self::IGNORED_SIBLING_MODULES, true)
			) {
				continue;
			}
			$disallowedModules[] = $otherMod;
		}

		foreach ($files as $path => $contents) {
			$integrationTarget = null;
			if (self::ALLOW_SIBLING_INTEGRATIONS && preg_match('#^src/Integration/([A-Za-z0-9_]+)/#', $path, $intMatch) === 1) {
				$integrationTarget = $intMatch[1];
			}

			if (preg_match_all('/\bTotoglu\\\\{1,2}([A-Za-z0-9_]+)\b/', $contents, $nsMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($nsMatches[1] as $idx => $nsMatch) {
					$pkg = $nsMatch[0];
					if (in_array($pkg, $allowedTotogluRoots, true) || $pkg === $integrationTarget) {
						continue;
					}
					self::recordOffset($violations, $path, 'ref:' . $pkg, $nsMatches[0][$idx][0], $nsMatches[0][$idx][1], $contents);
				}
			}

			foreach ($disallowedModules as $otherMod) {
				if ($otherMod === $integrationTarget) {
					continue;
				}
				if (preg_match('#/' . preg_quote($otherMod, '#') . '/#', $contents, $pMatch, PREG_OFFSET_CAPTURE) === 1) {
					self::recordOffset($violations, $path, 'path:' . $otherMod, $pMatch[0][0], $pMatch[0][1], $contents);
				}
			}

			if (preg_match_all('/(?:(?<!\/)[.#](?:pw-)?(w[a-z]{1,4}-)|\b(?<=[.#\'"\s])pw-(w[a-z]{1,4}-)|\bdata-(?:pw-)?(w[a-z]{1,4}-))[a-z][a-z0-9-]*/', $contents, $prefMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($prefMatches[0] as $idx => $fullMatch) {
					$shortPrefix = $prefMatches[1][$idx][0] !== ''
						? $prefMatches[1][$idx][0]
						: ($prefMatches[2][$idx][0] !== '' ? $prefMatches[2][$idx][0] : $prefMatches[3][$idx][0]);
					if (in_array($shortPrefix, self::ALLOWED_PREFIXES, true)) {
						continue;
					}
					self::recordOffset($violations, $path, 'prefix:' . $shortPrefix, $fullMatch[0], $fullMatch[1], $contents);
				}
			}

			if (preg_match_all('/(?<![A-Za-z0-9])_(w[a-z]{1,4})(?:_[a-z0-9_]+|[A-Z][A-Za-z0-9_]*)/', $contents, $underMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($underMatches[0] as $idx => $fullMatch) {
					$shortUnderscore = '_' . $underMatches[1][$idx][0];
					self::recordOffset($violations, $path, 'underscore-prefix:' . $shortUnderscore, $fullMatch[0], $fullMatch[1], $contents);
				}
			}

			$isPhpFile = str_ends_with($path, '.php');
			foreach ($disallowedModules as $otherMod) {
				if ($otherMod === $integrationTarget) {
					continue;
				}
				foreach (self::ownedNames($otherMod) as $otherClass) {
					if (in_array($otherClass, $allowedModuleClasses, true)) {
						continue;
					}
					$quoted = preg_quote($otherClass, '/');
					if (self::isPrefixedOrMultiWordClass($otherClass)) {
						if (preg_match('/\b' . $quoted . '\b/', $contents, $m, PREG_OFFSET_CAPTURE) === 1) {
							self::recordOffset($violations, $path, 'class:' . $otherClass, $m[0][0], $m[0][1], $contents);
						}
					} elseif ($isPhpFile) {
						$structuralPattern = '/(?:'
							. 'ProcessWire\\\\' . $quoted . '\b'
							. '|\b(?:new|extends|implements|instanceof)\s+' . $quoted . '\b'
							. '|\b' . $quoted . '::'
							. '|->(?:get|getModule|isInstalled|getModuleInfo|getModuleInfoVerbose|getConfig|getModuleID)\(\s*[\'"]' . $quoted . '[\'"]'
							. '|\b' . $quoted . '\.module\.php'
							. ')/';
						if (preg_match($structuralPattern, $contents, $m, PREG_OFFSET_CAPTURE) === 1) {
							self::recordOffset($violations, $path, 'class:' . $otherClass, $m[0][0], $m[0][1], $contents);
						}
					}
				}
			}

			foreach (self::DISALLOWED_BRANDS as $brand) {
				if (preg_match('/\b' . preg_quote($brand, '/') . '\b/i', $contents, $bMatch, PREG_OFFSET_CAPTURE) === 1) {
					self::recordOffset($violations, $path, 'brand:' . $brand, $bMatch[0][0], $bMatch[0][1], $contents);
				}
			}

			if (preg_match_all('/\buk-[a-z0-9-]+\b/', $contents, $ukMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($ukMatches[0] as $ukMatch) {
					self::recordOffset($violations, $path, 'uikit:' . $ukMatch[0], $ukMatch[0], $ukMatch[1], $contents);
				}
			}

			if ($isPhpFile) {
				if (preg_match('/\b(?:require_once|class_alias)\b|@deprecated|\$this->wire\(\)\?->/', $contents, $sMatch, PREG_OFFSET_CAPTURE) === 1) {
					self::recordOffset($violations, $path, 'shim', $sMatch[0][0], $sMatch[0][1], $contents);
				}
				if (!str_contains($contents, 'declare(strict_types=1);')) {
					$violations[$path . '|strict_types'] = $path . ': missing declare(strict_types=1);';
				}
				if (str_starts_with($path, 'src/')) {
					if (preg_match('/\buse\s+function\s+ProcessWire\\\\wire\b|\\\\ProcessWire\\\\wire\s*\(|(?<!->|\?->|function\s)\bwire\s*\(/', $contents, $wMatch, PREG_OFFSET_CAPTURE) === 1) {
						self::recordOffset($violations, $path, 'global-wire', $wMatch[0][0], $wMatch[0][1], $contents);
					}
				}
			}
		}

		foreach (self::requiresViolations($files) as $key => $location) {
			$violations[$key] = $location;
		}
		ksort($violations);

		return $violations;
	}

	/**
	 * @param array<string, string> $files
	 * @return array<string, string>
	 */
	public static function requiresViolations(array $files): array
	{
		$allowedForMain = array_merge(['PHP', 'ProcessWire'], self::REQUIRED_DIRECT);
		$allowedForCompanions = array_merge($allowedForMain, self::ownedNames(self::MODULE));
		foreach (self::REQUIRED_DIRECT as $directMod) {
			$allowedForCompanions = array_merge($allowedForCompanions, self::ownedNames($directMod));
		}

		$violations = [];
		foreach ($files as $path => $contents) {
			if ((!str_ends_with($path, '.module.php') && !str_ends_with($path, '.info.php')) || str_contains($path, '/')) {
				continue;
			}
			$requires = self::parseRequires($contents);
			$isMainModule = $path === self::MAIN_MODULE . '.info.php';
			$allowed = $isMainModule ? $allowedForMain : $allowedForCompanions;
			foreach ($requires as $requirement) {
				if (!in_array($requirement, $allowed, true)) {
					$violations[$path . '|requires:' . $requirement] = $path . ": 'requires' lists " . $requirement;
				}
			}
			if ($isMainModule) {
				foreach (self::REQUIRED_DIRECT as $direct) {
					if (!in_array($direct, $requires, true)) {
						$violations[$path . '|requires-missing:' . $direct] = $path . ": 'requires' does not list " . $direct;
					}
				}
			}
		}

		return $violations;
	}

	/**
	 * @return list<string>
	 */
	public static function parseRequires(string $contents): array
	{
		if (preg_match('/[\'"]requires[\'"]\s*=>\s*(\[[^\]]*\]|[\'"][^\'"]*[\'"])/', $contents, $match) !== 1) {
			return [];
		}
		preg_match_all('/[\'"]([^\'"]+)[\'"]/', $match[1], $entries);
		$names = [];
		foreach ($entries[1] as $entry) {
			foreach (explode(',', $entry) as $part) {
				$name = trim((string) preg_replace('/[<>=!].*$/', '', $part));
				if ($name !== '') {
					$names[] = $name;
				}
			}
		}

		return $names;
	}

	private static function isPrefixedOrMultiWordClass(string $className): bool
	{
		return preg_match('/^(?:Process|Fieldtype|Inputfield|Markup|Textformatter|Wire|FileValidator)/', $className) === 1
			|| preg_match('/[A-Z][a-z0-9]+[A-Z]/', $className) === 1;
	}

	/**
	 * @param array<string, string> $violations
	 */
	private static function recordOffset(array &$violations, string $path, string $reference, string $matchedText, int $offset, string $contents): void
	{
		$key = $path . '|' . $reference;
		if (!array_key_exists($key, $violations)) {
			$line = substr_count($contents, "\n", 0, $offset) + 1;
			$violations[$key] = $path . ':' . $line . " matches '" . $matchedText . "'";
		}
	}
}

test('scans Currency source files for strict layering, zero SYSTEM_KEYS collisions, and brand neutrality', function (): void {
	require_once dirname(__DIR__) . '/bootstrap.php';
	expect(LayeringScanner::files())->not->toBeEmpty();

	$unexpected = array_diff_key(LayeringScanner::violations(), array_flip(LayeringScanner::KNOWN_VIOLATIONS));
	$lines = array_map(
		static fn(string $key, string $location): string => "'" . $key . "' (" . $location . ')',
		array_keys($unexpected),
		$unexpected
	);
	expect($unexpected)->toBe([], 'Forbidden references in ' . LayeringScanner::MODULE . ":\n" . implode("\n", $lines));

	$definitions = CurrencyBlueprints::definitions();
	expect(count($definitions))->toBe(3);
	$systemKeys = EntryItem::SYSTEM_KEYS;
	expect($systemKeys)->toContain('id', 'name', 'status', 'field_name');
	foreach ($definitions as $bpType => $schema) {
		$fields = $schema['fields'] ?? [];
		expect($fields)->toBeArray("Blueprint {$bpType} must define fields");
		foreach (array_keys($fields) as $fieldName) {
			expect(in_array((string) $fieldName, $systemKeys, true))
				->toBeFalse("Blueprint {$bpType} field '{$fieldName}' collides with EntryItem::SYSTEM_KEYS");
		}
	}
});

test('keeps composer.json, getModuleInfo(), ADMIN_ICONS, schedule task, and CLI commands synchronized', function (): void {
	require_once dirname(__DIR__) . '/bootstrap.php';
	bootCurrencyForTesting();

	$root = dirname(__DIR__, 2);
	$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 8, JSON_THROW_ON_ERROR);
	$mainInfo = (require dirname(__DIR__, 2) . '/Currency.info.php');
	$procInfo = (require dirname(__DIR__, 2) . '/ProcessCurrency.info.php');

	expect($composer['name'])->toBe('trk/processwire-currency')
		->and(array_key_exists('version', $composer))->toBeFalse()
		->and($mainInfo['version'])->toBe(103)
		->and($mainInfo['autoload'])->toBeFalse()
		->and($mainInfo['singular'])->toBeTrue()
		->and($mainInfo['reactCapabilities'])->toBe(['workspace', 'icons', 'commandSearch', 'providers'])
		->and($mainInfo['entriesBlueprints'])->toBe(['currency-'])
		->and($mainInfo['entriesHooks'])->toContain('Entries::resolveReferenceEditUrl')
		->and($procInfo['version'])->toBe(103)
		->and($procInfo['autoload'])->toBeFalse()
		->and($procInfo['singular'])->toBeTrue()
		->and($mainInfo['installs'])->toContain('ProcessCurrency')
		->and(array_key_exists('permission', $procInfo))->toBeFalse()
		->and($procInfo['permissionMethod'])->toBe('checkAccess')
		->and($procInfo['useNavJSON'])->toBeTrue()
		->and($mainInfo['requires'])->not->toContain('ProcessReactWorkspace');

	$commands = $composer['extra']['processwire-console']['commands'] ?? [];
	expect(count($commands))->toBe(3);
	foreach ($commands as $cmdClass) {
		expect(class_exists((string) $cmdClass))->toBeTrue("Missing CLI command class: {$cmdClass}");
	}

	require_once $root . '/schedule/SyncExchangeRatesTask.php';
	expect(class_exists(SyncExchangeRatesTask::class))->toBeTrue();

	/** @var React $react */
	$react = wire('react');
	$icons = $react->icons();
	foreach (Currency::ADMIN_ICONS as $iconName) {
		expect($icons->hasIcon($iconName))->toBeTrue("Missing React icon '{$iconName}' in Currency::ADMIN_ICONS");
	}
});
