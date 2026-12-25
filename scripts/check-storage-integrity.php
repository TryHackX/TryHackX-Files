<?php
/*
 * Compares every file in the database with its folder and manifest, and lists folders that belong to no file.
 *   php scripts/check-storage-integrity.php [--json]                    changes nothing
 *   php scripts/check-storage-integrity.php --repair-missing            writes manifests of old files whose name and size match
 *   php scripts/check-storage-integrity.php --remove-orphans [--force]  deletes the listed folders for good
 * More than half of all folders without a file looks like a wrong UPLOADS_PATH, so then --force is needed.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot(['--repair-missing', '--remove-orphans']);

$argv = $_SERVER['argv'] ?? [];

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
$pdo = CliBootstrap::start();
require_once dirname(__DIR__) . '/src/includes/StorageOrphans.php';

$unknown = array_diff(array_slice($argv, 1), ['--repair-missing', '--remove-orphans', '--force', '--json']);
if ($unknown) {
	fwrite(STDERR, 'Unknown option: ' . implode(', ', $unknown) . PHP_EOL);
	exit(64);
}
$repair = in_array('--repair-missing', $argv, true);
$remove = in_array('--remove-orphans', $argv, true);

$checked = 0;
$repaired = 0;
$invalidCount = 0;
$invalid = [];
$removed = 0;
$refused = false;
try {
	$stmt = $pdo->query(
		'SELECT `id`,`original_name`,`size` FROM `' . Database::table('files') . '` ORDER BY `id`'
	);
	while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
		$checked++;
		$id = (string) $row['id'];
		$manifest = UPLOADS_DIR . '/' . $id . '/' . StorageManifest::FILE_NAME;
		$hadManifest = is_file($manifest) && !is_link($manifest);
		$resolved = StorageManifest::resolve(
			UPLOADS_DIR,
			$id,
			(string) $row['original_name'],
			(int) $row['size'],
			true,
			$repair
		);
		if ($resolved === null) {
			$invalidCount++;
			if (count($invalid) < 100) {
				$invalid[] = $id;
			}
		} elseif (!$hadManifest && is_file($manifest)) {
			$repaired++;
		}
	}
	['orphans' => $orphans, 'folders' => $folders] = StorageOrphans::find($pdo);
	$refused = $remove && count($orphans) * 2 > $folders && !in_array('--force', $argv, true);
	if ($remove && !$refused) {
		foreach (array_keys($orphans) as $id) {
			if (FileDeletion::purgeFileArtifacts((string) $id)) {
				unset($orphans[$id]);
				$removed++;
			}
		}
	}
} catch (Throwable $e) {
	fwrite(STDERR, "Storage integrity report failed: {$e->getMessage()}\n");
	exit(1);
}

$clean = $invalidCount === 0 && $orphans === [];
if (in_array('--json', $argv, true)) {
	fwrite(STDOUT, json_encode([
		'success' => $clean,
		'uploads_dir' => UPLOADS_DIR,
		'checked_files' => $checked,
		'repaired_manifests' => $repaired,
		'invalid_count' => $invalidCount,
		'invalid_file_ids' => $invalid,
		'orphan_count' => count($orphans),
		'orphan_bytes' => array_sum($orphans),
		'orphans' => (object) array_slice($orphans, 0, 100, true),
		'orphans_removed' => $removed,
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} else {
	fwrite(STDOUT, sprintf(
		"Checked %d file(s) in %s: %d invalid, %d manifest(s) written.\n",
		$checked,
		UPLOADS_DIR,
		$invalidCount,
		$repaired
	));
	foreach ($invalid as $id) {
		fwrite(STDOUT, "  invalid: {$id}\n");
	}
	if ($invalidCount > count($invalid)) {
		fwrite(STDOUT, sprintf("  ... and %d more.\n", $invalidCount - count($invalid)));
	}
	fwrite(STDOUT, sprintf(
		"Folders that belong to no file, older than a day: %d (%s MiB), %d removed.\n",
		count($orphans),
		number_format(array_sum($orphans) / 1048576, 1, '.', ''),
		$removed
	));
	foreach (array_slice($orphans, 0, 100, true) as $id => $bytes) {
		fwrite(STDOUT, sprintf("  orphan: %s  %s MiB\n", $id, number_format($bytes / 1048576, 1, '.', '')));
	}
	if ($orphans !== [] && !$remove) {
		fwrite(STDOUT, "Remove them for good with --remove-orphans.\n");
	}
}
if ($refused) {
	fwrite(STDERR, sprintf(
		"Nothing removed: %d of %d folders look orphaned. Check UPLOADS_PATH and the database first,\n"
		. "then add --force if they really belong to nothing.\n",
		count($orphans),
		$folders
	));
}
exit($clean ? 0 : 2);
