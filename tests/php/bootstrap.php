<?php

error_reporting(E_ALL);
ini_set('display_errors', '1');
$phpErrorLog = __DIR__ . '/.phpunit.cache/php-error.' . getmypid() . '.log';
if (!is_dir(dirname($phpErrorLog))) {
	@mkdir(dirname($phpErrorLog), 0700, true);
}
foreach (glob(dirname($phpErrorLog) . '/php-error.*.log') ?: [] as $oldLog) {
	if ((int) @filemtime($oldLog) < time() - 3600) {
		@unlink($oldLog);
	}
}
file_put_contents($phpErrorLog, '');
ini_set('log_errors', '1');
ini_set('error_log', $phpErrorLog);
define('TEST_ERROR_LOG', $phpErrorLog);
unset($phpErrorLog, $oldLog);

$root = dirname(__DIR__, 2);
require_once __DIR__ . '/TestDatabaseGuard.php';

$readEnvironment = static function (string $name): string {
	$value = getenv($name);
	return $value === false ? '' : (string) $value;
};
$testDatabase = TestDatabaseGuard::validate([
	'ALLOW_DESTRUCTIVE_TEST_DB' => $readEnvironment('ALLOW_DESTRUCTIVE_TEST_DB'),
	'TEST_DB_NONCE' => $readEnvironment('TEST_DB_NONCE'),
	'TEST_DB_HOST' => $readEnvironment('TEST_DB_HOST'),
	'TEST_DB_PORT' => $readEnvironment('TEST_DB_PORT'),
	'TEST_DB_ALLOWED_HOSTS' => $readEnvironment('TEST_DB_ALLOWED_HOSTS'),
	'TEST_DB_USER' => $readEnvironment('TEST_DB_USER'),
	'TEST_DB_PASS' => $readEnvironment('TEST_DB_PASS'),
	'TEST_DB_NAME' => $readEnvironment('TEST_DB_NAME'),
], $root . '/config/config.local.php');
unset($readEnvironment);

define('DB_HOST', $testDatabase['host']);
define('DB_USER', $testDatabase['user']);
define('DB_PASS', $testDatabase['pass']);
define('DB_NAME', $testDatabase['name']);
define('DB_PREFIX', 'fh_');

define('APP_SECRET_KEY', 'test-secret-key-0123456789abcdef');
define('APP_URL', 'http://localhost');
define('APP_NAME', 'FileHostTest');
define('FILEHOST_TESTING', true);
define('TEST_PASSWORD_COST', 4);

define('PROJECT_ROOT', $root);
define('APP_ROOT', $root . '/src');
define('APP_VERSION', 'test');
$tmpData = __DIR__ . '/.tmp-data-' . $testDatabase['nonce'];
if (!is_dir($tmpData)) {
	mkdir($tmpData, 0700, true);
}
define('DATA_DIR', $tmpData);
$tmpUploads = __DIR__ . '/.tmp-uploads-' . $testDatabase['nonce'];
if (!is_dir($tmpUploads)) {
	mkdir($tmpUploads, 0700, true);
}
define('UPLOADS_DIR', $tmpUploads);
define('TEST_HTTP_NONCE', $testDatabase['nonce']);
define('TEST_HTTP_DATA', __DIR__ . '/.tmp-data-http-' . TEST_HTTP_NONCE);
define('TEST_HTTP_UPLOADS', __DIR__ . '/.tmp-uploads-http-' . TEST_HTTP_NONCE);

if (!function_exists('__')) {
	function __(string $key, array $params = []): string { return $key; }
}
if (!function_exists('getClientIP')) {
	function getClientIP(): string { return '203.0.113.1'; }
}

require_once $root . '/src/includes/Crypto.php';
require_once $root . '/src/includes/Database.php';
require_once $root . '/src/includes/SessionAuth.php';
if (!function_exists('getCurrentUser')) {
	function getCurrentUser(): ?array { return SessionAuth::current(); }
}
require_once $root . '/src/includes/Database.php';
require_once $root . '/src/includes/FileStreamer.php';
require_once $root . '/src/includes/DownloadRefusal.php';
require_once $root . '/src/includes/CollectionUnlock.php';

function removeEphemeralTestTree(string $path, string $nonce): void
{
	$parent = realpath(dirname($path));
	if ($parent === false || $parent !== realpath(__DIR__)
		|| !str_ends_with(basename($path), '-' . $nonce)
		|| (!str_starts_with(basename($path), '.tmp-data-')
			&& !str_starts_with(basename($path), '.tmp-uploads-'))) {
		error_log('Refusing to clean an unexpected PHPUnit temp path: ' . $path);
		return;
	}
	if (!is_dir($path)) {
		return;
	}

	try {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $item) {
			$itemPath = $item->getPathname();
			if ($item->isLink() || $item->isFile()) {
				if (!unlink($itemPath)) {
					throw new RuntimeException('Cannot remove test artifact: ' . $itemPath);
				}
			} elseif ($item->isDir() && !rmdir($itemPath)) {
				throw new RuntimeException('Cannot remove test directory: ' . $itemPath);
			}
		}
		if (!rmdir($path)) {
			throw new RuntimeException('Cannot remove test root: ' . $path);
		}
	} catch (Throwable $e) {
		error_log('Ephemeral PHPUnit cleanup failed: ' . $e->getMessage());
	}
}

try {
	$dsn = 'mysql:host=' . DB_HOST . ';charset=utf8mb4';
	$admin = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$admin->exec('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
} catch (PDOException $e) {
	fwrite(STDERR, "Cannot reach test MySQL ({$e->getMessage()}). Set TEST_DB_* env vars.\n");
	exit(1);
}

$cleanupDsn = $dsn;
$cleanupUser = DB_USER;
$cleanupPass = DB_PASS;
$cleanupDatabase = DB_NAME;
$cleanupNonce = $testDatabase['nonce'];
$cleanupData = DATA_DIR;
$cleanupUploads = UPLOADS_DIR;
register_shutdown_function(static function () use (
	$cleanupDsn,
	$cleanupUser,
	$cleanupPass,
	$cleanupDatabase,
	$cleanupNonce,
	$cleanupData,
	$cleanupUploads
): void {
	try {
		$dropper = new PDO(
			$cleanupDsn,
			$cleanupUser,
			$cleanupPass,
			[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
		);
		$dropper->exec('DROP DATABASE `' . $cleanupDatabase . '`');
	} catch (Throwable $e) {
		error_log('Ephemeral PHPUnit database cleanup failed: ' . $e->getMessage());
	}
	removeEphemeralTestTree($cleanupData, $cleanupNonce);
	removeEphemeralTestTree($cleanupUploads, $cleanupNonce);
	fwrite(STDERR, "\nExpected errors of this run: " . TEST_ERROR_LOG . "\n");
});

$res = Database::createTables('fh_');
if (empty($res['success'])) {
	fwrite(STDERR, 'createTables failed: ' . ($res['error'] ?? 'unknown') . "\n");
	exit(1);
}

Database::invalidateSettingsCache();

Database::migrate();
Database::invalidateSettingsCache();

function applyTestNotificationDefaults(): void
{
	$map = [];
	foreach (Notifications::TYPES as $type => $meta) {
		$map[$type] = ['enabled' => true, 'app' => true, 'mail' => false];
	}
	Notifications::saveDefaults($map);
}
applyTestNotificationDefaults();

require_once __DIR__ . '/RepoTestCase.php';
require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/HttpSalesTestCase.php';
require_once __DIR__ . '/AdTestCase.php';
require_once __DIR__ . '/SalesTestCase.php';
require_once __DIR__ . '/FakeProvider.php';
RepoTestCase::rememberFreshInstall();
