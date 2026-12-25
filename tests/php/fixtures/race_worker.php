<?php

require __DIR__ . '/worker_bootstrap.php';

[, $operation, $argument, $readyPath, $goPath] = $argv;
define('UPLOADS_DIR', (string) getenv('RACE_UPLOADS'));
require_once getenv('PROJECT_ROOT') . '/src/includes/Database.php';
if (getenv('RACE_STRICT') === '1') {
	Database::getInstance()->exec('SET SESSION innodb_snapshot_isolation = ON');
}
workerStart($readyPath, $goPath);

$failed = 0;
foreach (range(1, 10) as $round) {
	$failed += match ($operation) {
		'grant' => empty(PlanRepository::grant((int) explode(':', $argument)[0], [
			'id' => 999, 'group_id' => (int) explode(':', $argument)[1], 'duration_days' => 30,
		])['success']),
		'quota' => (static function (): int {
			$reservation = TransferQuotaRepository::reserve(null, '203.0.113.9', [
				'transfer_quota_bytes' => 1000000, 'transfer_quota_period' => 'year',
			], 100);
			if ($reservation === null) {
				return 1;
			}
			TransferQuotaRepository::commit($reservation, 70);
			return 0;
		})(),
		'delete' => (int) !FileDeletion::deleteFileAdmin("race{$argument}x{$round}"),
	};
}
exit($failed === 0 ? 0 : 1);
