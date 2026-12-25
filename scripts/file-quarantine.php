<?php
/*
 * The trash of deleted files.
 *   php scripts/file-quarantine.php list
 *   php scripts/file-quarantine.php restore FILE_ID
 *   php scripts/file-quarantine.php purge FILE_ID --force
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot();

$argv = $_SERVER['argv'] ?? [];

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
$pdo = CliBootstrap::start();
Database::migrate();

$command = strtolower((string) ($argv[1] ?? 'list'));
if ($command === 'list') {
	$stmt = $pdo->query(
		"SELECT `file_id`, `file_name`, `reason`, `actor_type`, `actor_id`, `size`,
		        `state`, `quarantine_until`, `attempts`, `last_error`
		 FROM `" . Database::table('file_quarantine') . "`
		 ORDER BY `created_at` DESC LIMIT 500"
	);
	$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
	if ($rows === []) {
		fwrite(STDOUT, "Quarantine is empty.\n");
		exit(0);
	}
	foreach ($rows as $row) {
		fwrite(STDOUT, sprintf(
			"%s  %s  %-11s  until=%s  size=%d  reason=%s  actor=%s:%s  attempts=%d%s\n",
			$row['file_id'],
			$row['file_name'],
			$row['state'],
			date('Y-m-d H:i:s', (int) $row['quarantine_until']),
			(int) $row['size'],
			$row['reason'],
			$row['actor_type'],
			$row['actor_id'] ?? '-',
			(int) $row['attempts'],
			$row['last_error'] ? '  error=' . $row['last_error'] : ''
		));
	}
	exit(0);
}

$id = (string) ($argv[2] ?? '');
if (!FileAccess::isValidFileId($id)) {
	fwrite(STDERR, "Supply one exact, valid file ID.\n");
	exit(2);
}
if ($command === 'restore') {
	if (!FileQuarantine::restore($id)) {
		fwrite(STDERR, "Restore refused or failed for {$id}; inspect the quarantine row and logs.\n");
		exit(1);
	}
	fwrite(STDOUT, "Restored {$id}.\n");
	exit(0);
}
if ($command === 'purge') {
	if (!in_array('--force', $argv, true)) {
		fwrite(STDERR, "Permanent purge requires --force and cannot be undone.\n");
		exit(2);
	}
	if (!FileQuarantine::purge($id)) {
		fwrite(STDERR, "Purge refused or failed for {$id}.\n");
		exit(1);
	}
	fwrite(STDOUT, "Permanently purged {$id}.\n");
	exit(0);
}

fwrite(STDERR, "Usage: php scripts/file-quarantine.php list|restore ID|purge ID --force\n");
exit(2);
