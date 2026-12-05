<?php // __(file-not-translatable)

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 4);
$moduleRoot = dirname(__DIR__);

if (is_file($projectRoot . '/vendor/autoload.php')) {
	require_once $projectRoot . '/vendor/autoload.php';
}

// Preload ProcessWire core + Inertia + React + Entries + Currency via WireClassLoader without booting index.php/live DB.
if (!class_exists(\ProcessWire\ProcessWire::class, false) && is_file($projectRoot . '/wire/core/ProcessWire.php')) {
	require_once $projectRoot . '/wire/core/ProcessWire.php';
}

$corePath = $projectRoot . '/wire/core/';
$classLoader = new \ProcessWire\WireClassLoader(null);
$classLoader->addPrefix('ProcessWire', $corePath);

$coreClassFiles = [];
$coreIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($corePath, FilesystemIterator::SKIP_DOTS));
foreach ($coreIterator as $fileInfo) {
	/** @var SplFileInfo $fileInfo */
	if ($fileInfo->getExtension() !== 'php') {
		continue;
	}
	$baseName = $fileInfo->getBasename('.php');
	if ($baseName !== '' && ctype_upper($baseName[0])) {
		$coreClassFiles[$baseName] = $fileInfo->getPathname();
	}
}
$wireModulesPath = $projectRoot . '/wire/modules/';
if (is_dir($wireModulesPath)) {
	$wireModIter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wireModulesPath, FilesystemIterator::SKIP_DOTS));
	foreach ($wireModIter as $fileInfo) {
		/** @var SplFileInfo $fileInfo */
		$fn = $fileInfo->getFilename();
		if (str_ends_with($fn, '.module') || str_ends_with($fn, '.module.php')) {
			$modName = preg_replace('/\.module(?:\.php)?$/', '', $fn);
			if (is_string($modName) && $modName !== '') {
				$coreClassFiles[$modName] = $fileInfo->getPathname();
			}
		} elseif ($fileInfo->getExtension() === 'php') {
			$baseName = $fileInfo->getBasename('.php');
			if ($baseName !== '' && ctype_upper($baseName[0]) && !isset($coreClassFiles[$baseName])) {
				$coreClassFiles[$baseName] = $fileInfo->getPathname();
			}
		}
	}
}

$classLoader->addNamespace('Totoglu\\Inertia', $projectRoot . '/site/modules/Inertia/src/');
$classLoader->addNamespace('Totoglu\\React', $projectRoot . '/site/modules/React/src/');
$classLoader->addNamespace('Totoglu\\Entries', $projectRoot . '/site/modules/Entries/src/');
$classLoader->addNamespace('Totoglu\\Currency', $moduleRoot . '/src/');
$classLoader->addNamespace('Totoglu\\Currency\\Commands', $moduleRoot . '/commands/');

$moduleClassFiles = [];
foreach (['Inertia', 'React', 'Entries', 'Currency'] as $depMod) {
	$depDir = $projectRoot . '/site/modules/' . $depMod;
	if (!is_dir($depDir)) {
		continue;
	}
	foreach (glob($depDir . '/*.php') ?: [] as $phpFile) {
		$base = basename($phpFile);
		$cls = str_ends_with($base, '.module.php')
			? substr($base, 0, -strlen('.module.php'))
			: substr($base, 0, -4);
		if ($cls !== '' && ctype_upper($cls[0])) {
			$moduleClassFiles[$cls] = $phpFile;
		}
	}
}

spl_autoload_register(static function (string $class) use ($coreClassFiles, $moduleClassFiles): void {
	if (!str_starts_with($class, 'ProcessWire\\')) {
		return;
	}
	$short = substr($class, strlen('ProcessWire\\'));
	if (isset($moduleClassFiles[$short]) && is_file($moduleClassFiles[$short])) {
		require_once $moduleClassFiles[$short];
		return;
	}
	if (isset($coreClassFiles[$short]) && is_file($coreClassFiles[$short])) {
		require_once $coreClassFiles[$short];
	}
});
