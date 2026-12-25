<?php

require __DIR__ . '/worker_bootstrap.php';

[, $userId, $groupId, $readyPath, $goPath] = $argv;
workerStart($readyPath, $goPath);

$result = PlanRepository::grant((int) $userId, [
	'id' => 999,
	'group_id' => (int) $groupId,
	'duration_days' => 30,
]);

exit(!empty($result['success']) ? 0 : 1);
