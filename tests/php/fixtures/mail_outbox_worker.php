<?php

require __DIR__ . '/worker_bootstrap.php';

[, $readyPath, $goPath, $outputPath, $workerId] = $argv;
workerStart($readyPath, $goPath);

$result = MailService::processBatch(
	$workerId,
	1,
	120,
	static function (): bool {
		usleep(200000);
		return true;
	}
);
exit(file_put_contents($outputPath, json_encode($result), LOCK_EX) === false ? 68 : 0);
