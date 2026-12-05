<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Currency',
	'version' => 10,
	'summary' => 'Multi-currency money arithmetic, ECB/TCMB exchange rate synchronization, historical FX lookup, and locale-aware formatting.',
	'href' => 'https://github.com/trk/Currency',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'singular' => true,
	'autoload' => false,
	'icon' => 'rwv--coins',
	'installs' => ['ProcessCurrency'],
	'permissions' => [
		'currency-admin' => 'Administer Currency settings, base currency selection, and currency deletion',
		'currency-manage' => 'Create/edit currencies, edit spreads, and run exchange rate synchronizations',
		'currency-view' => 'View Currency overview, currency definitions, and exchange rate history',
	],
	'reactCapabilities' => ['workspace', 'icons', 'commandSearch', 'providers'],
	'entriesBlueprints' => ['currency-'],
	'entriesHooks' => [
		'Entries::saveReady',
		'Entries::saved',
		'Entries::cloneItem',
		'Entries::delete',
		'Entries::deleteMany',
		'Entries::trash',
		'Entries::restore',
		'Entries::emptyTrash',
		'Entries::restoreRevision',
		'Entries::restoreRevisionFields',
		'Entries::collectEditorExtensions',
		'Entries::resolveReferenceEditUrl',
	],
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
		'React',
		'Entries',
	],
];
