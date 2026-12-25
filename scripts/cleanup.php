<?php
/*
 * Housekeeping: expired files and links, storage limits, queues of deletions, warnings, payments, statistics.
 * The upload server runs it by itself when that is switched on in the panel; otherwise from cron, every 15 minutes:
 *   php /path/to/app/scripts/cleanup.php
 * Exit 0: every step worked, 1: a step failed (the others still ran) or the script could not start.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot();

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
$pdo = CliBootstrap::start();
require_once dirname(__DIR__) . '/src/includes/Housekeeping.php';

$cleanupLock = 'fh:cleanup:' . substr(hash('sha256', DB_NAME . '|' . (defined('DB_PREFIX') ? DB_PREFIX : '')), 0, 32);
$lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$lockStmt->execute([$cleanupLock]);
if ((int) $lockStmt->fetchColumn() !== 1) {
	fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] cleanup: skipped (another worker owns the lease)\n");
	exit(0);
}
register_shutdown_function(static function () use ($pdo, $cleanupLock): void {
	try {
		$stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
		$stmt->execute([$cleanupLock]);
	} catch (Throwable $e) {
	}
});

$started = microtime(true);
Database::setSetting('cron_last_attempt', (string) time());
$result = Housekeeping::run($pdo);

$stamp = date('Y-m-d H:i:s');
foreach ($result['lines'] as $step => $line) {
	fwrite(STDOUT, "[{$stamp}] {$step}: {$line}\n");
}
$problems = implode('; ', array_map(
	static fn(string $step, string $problem): string => "{$step}: {$problem}",
	array_keys($result['failed']),
	$result['failed']
));
Database::setSetting('cron_last_error', mb_substr($problems, 0, 1000));
if ($result['ok']) {
	Database::setSetting('cron_last_run', (string) time());
}
fwrite(STDOUT, sprintf(
	"[%s] cleanup: %s in %d ms\n",
	$stamp,
	$result['ok'] ? 'done' : 'FAILED (' . implode(', ', array_keys($result['failed'])) . ')',
	(int) round((microtime(true) - $started) * 1000)
));
exit($result['ok'] ? 0 : 1);
