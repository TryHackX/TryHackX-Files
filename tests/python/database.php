<?php

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$root = dirname(__DIR__, 2);
require_once $root . '/tests/php/TestDatabaseGuard.php';

$environment = [];
foreach ([
	'ALLOW_DESTRUCTIVE_TEST_DB', 'TEST_DB_NONCE', 'TEST_DB_HOST', 'TEST_DB_PORT', 'TEST_DB_ALLOWED_HOSTS',
	'TEST_DB_USER', 'TEST_DB_PASS', 'TEST_DB_NAME',
] as $name) {
	$environment[$name] = (string) getenv($name);
}
$target = TestDatabaseGuard::validate($environment, $root . '/config/config.local.php');
$server = new PDO(
	'mysql:host=' . $target['host'] . ';charset=utf8mb4',
	$target['user'],
	$target['pass'],
	[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
if (($argv[1] ?? '') === 'drop') {
	$server->exec('DROP DATABASE IF EXISTS `' . $target['name'] . '`');
	exit(0);
}

$server->exec('CREATE DATABASE `' . $target['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
define('DB_HOST', $target['host']);
define('DB_USER', $target['user']);
define('DB_PASS', $target['pass']);
define('DB_NAME', $target['name']);
define('DB_PREFIX', 'fh_');
define('APP_SECRET_KEY', 'test-secret-key-0123456789abcdef');
define('PROJECT_ROOT', $root);
define('DATA_DIR', (string) $argv[2]);
define('UPLOADS_DIR', (string) $argv[3]);

require_once $root . '/src/includes/InstallerSecurity.php';
require_once $root . '/src/includes/Database.php';
$created = Database::createTables('fh_');
if (empty($created['success'])) {
	fwrite(STDERR, (string) ($created['error'] ?? 'unknown') . "\n");
	exit(1);
}
Database::invalidateSettingsCache();
Database::migrate();
Database::insertDefaultSettings([
	'blocked_extensions' => implode(',', filehostInstallerDefaultBlockedExtensions()),
	'system_max_file_size_mb' => '32',
	'recaptcha_enabled' => '0',
	'recaptcha_token_lifetime' => '120',
	'recaptcha_max_files_per_session_guest' => '0',
	'recaptcha_max_files_per_session_auth' => '0',
	'download_token_ttl' => '900',
	'min_free_disk_mb' => '0',
	'guest_daily_upload_mb' => '0',
], 'fh_');
exit(Database::schemaContractProblems() === [] ? 0 : 1);
