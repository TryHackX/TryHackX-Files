<?php
/*
 * Packages of Font Awesome icons, as in the panel: Settings, Site, Icons.
 *   php scripts/icon-pack.php                                  what is installed and what is in use
 *   php scripts/icon-pack.php add FILE.zip                     adds a package
 *   php scripts/icon-pack.php use ID [STYLE]                   draws the site with it (STYLE: solid, regular, light, duotone…)
 *   php scripts/icon-pack.php use built-in                     back to the free icons that come with the site
 *   php scripts/icon-pack.php remove ID
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot();

$argv = $_SERVER['argv'] ?? [];

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
CliBootstrap::start();
require_once dirname(__DIR__) . '/src/includes/IconPacks.php';

$stop = static function (string $reason): never {
	fwrite(STDERR, $reason . "\n");
	exit(64);
};
$line = static fn(array $pack): string => sprintf('%-28s %s, %d icons, styles: %s', $pack['id'], IconPacks::title($pack), $pack['icons'], implode(' ', $pack['styles']));
[, $action, $what, $style] = array_pad(array_slice($argv, 0, 4), 4, '');

if ($action === '') {
	$now = (string) Database::getSetting('icon_pack', '');
	echo implode("\n", array_map($line, IconPacks::all())) ?: 'No package is installed.', "\n";
	echo 'In use: ', $now === '' ? 'the built-in icons' : $now . ', ' . Database::getSetting('icon_style', 'solid'), "\n";
	exit(0);
}
if ($action === 'add' && $what !== '') {
	try {
		echo $line(IconPacks::import($what)), "\n";
	} catch (IconPackRefused $refused) {
		$stop('Not added: ' . str_replace('_', ' ', $refused->getMessage()) . ($refused->params === [] ? '' : ' ' . json_encode($refused->params, JSON_UNESCAPED_SLASHES)));
	}
	exit(0);
}
if ($action === 'use' && $what === 'built-in') {
	Database::setSetting('icon_pack', '');
	echo "The site draws the built-in icons.\n";
	exit(0);
}
$pack = IconPacks::get($what) ?? $stop('Usage: php scripts/icon-pack.php [add FILE.zip | use ID [STYLE] | use built-in | remove ID]');
if ($action === 'use') {
	$style = $style === '' ? 'solid' : $style;
	if (!in_array($style, $pack['styles'], true)) {
		$stop('This package has: ' . implode(' ', $pack['styles']));
	}
	Database::setSetting('icon_style', $style);
	Database::setSetting('icon_pack', $pack['id']);
	echo 'The site draws ', IconPacks::title($pack), ", {$style}.\n";
} elseif ($action === 'remove') {
	if ($what === (string) Database::getSetting('icon_pack', '')) {
		$stop('This package is in use. First: php scripts/icon-pack.php use built-in');
	}
	echo IconPacks::remove($what) ? "Removed.\n" : "It could not be removed: check who owns the folder.\n";
}
