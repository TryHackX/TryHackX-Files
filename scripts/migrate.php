<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot();

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
CliBootstrap::start();

try {
	Database::invalidateSettingsCache();
	Database::migrate(true);
} catch (Throwable $e) {
	fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
	exit(2);
}

Database::invalidateSettingsCache();
$version = (int) Database::getSetting('schema_version', 0);
$ready = (string) Database::getSetting('schema_ready', '0') === '1';
$current = $ready && $version === Database::CURRENT_SCHEMA_VERSION;
fwrite(STDOUT, json_encode([
	'success' => $current,
	'schema_version' => $version,
	'schema_ready' => $ready,
], JSON_UNESCAPED_SLASHES) . PHP_EOL);
exit($current ? 0 : 2);
