<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Currencies',
	'version' => 11,
	'summary' => 'Admin workspace for managing currencies, exchange rates, ECB/TCMB sync, historical FX snapshots, and settings.',
	'href' => 'https://github.com/trk/Currency',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'icon' => 'rwv--coins',
	'singular' => true,
	'autoload' => false,
	'permissionMethod' => 'checkAccess',
	'page' => [
		'name' => 'currency',
		'parent' => 'setup',
		'title' => 'Currencies',
	],
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
		'React',
		'Entries',
		'Currency',
	],
	'useNavJSON' => true,
];
