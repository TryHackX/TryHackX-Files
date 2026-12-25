<?php
/*
 * Counts rows that point at a parent that is not there. Changes nothing.
 *   php scripts/check-db-integrity.php
 * Exit 0: none, 2: some were found, 1: the check could not be made.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
$pdo = CliBootstrap::start();

$relations = [
	['users', 'group_id', 'groups', 'id'],
	['users', 'staff_group_id', 'groups', 'id'],
	['files', 'user_id', 'users', 'id'],
	['collections', 'user_id', 'users', 'id'],
	['collection_files', 'collection_id', 'collections', 'id'],
	['collection_files', 'file_id', 'files', 'id'],
	['reports', 'file_id', 'files', 'id'],
	['api_keys', 'user_id', 'users', 'id'],
	['webhooks', 'user_id', 'users', 'id'],
	['webhook_deliveries', 'webhook_id', 'webhooks', 'id'],
	['notifications', 'user_id', 'users', 'id'],
	['notification_prefs', 'user_id', 'users', 'id'],
	['recovery_tokens', 'user_id', 'users', 'id'],
	['totp_recovery_codes', 'user_id', 'users', 'id'],
	['upload_tokens', 'user_id', 'users', 'id'],
	['download_tokens', 'user_id', 'users', 'id'],
	['active_uploads', 'user_id', 'users', 'id'],
	['upload_storage_reservations', 'user_id', 'users', 'id'],
	['traffic_logs', 'user_id', 'users', 'id'],
	['traffic_logs', 'file_id', 'files', 'id'],
	['audit_log', 'user_id', 'users', 'id'],
	['plans', 'group_id', 'groups', 'id'],
	['payments', 'user_id', 'users', 'id'],
	['payments', 'actor_id', 'users', 'id'],
	['payments', 'plan_id', 'plans', 'id'],
	['payments', 'ad_id', 'ads', 'id'],
	['payments', 'package_id', 'ad_packages', 'id'],
	['ads', 'owner_id', 'users', 'id'],
	['ads', 'approved_by', 'users', 'id'],
	['ads', 'package_id', 'ad_packages', 'id'],
	['ad_stats_daily', 'ad_id', 'ads', 'id'],
	['download_reservations', 'user_id', 'users', 'id'],
	['download_reservation_effects', 'reservation_id', 'download_reservations', 'id'],
	['email_reservations', 'user_id', 'users', 'id'],
	['promo_reservations', 'promo_id', 'promo_codes', 'id'],
	['promo_reservations', 'ext_order_id', 'payments', 'ext_order_id'],
	['promo_codes', 'plan_id', 'plans', 'id'],
];

$orphans = [];
try {
	$schemaStatement = $pdo->prepare(
		"SELECT `setting_value` FROM `" . Database::table('settings') . "` WHERE `setting_key` = 'schema_version'"
	);
	$schemaStatement->execute();
	$schemaVersion = (int) $schemaStatement->fetchColumn();

	foreach ($relations as [$child, $childColumn, $parent, $parentColumn]) {
		$childTable = Database::table($child);
		$parentTable = Database::table($parent);
		$sql = "SELECT COUNT(*) FROM `{$childTable}` c
			LEFT JOIN `{$parentTable}` p ON p.`{$parentColumn}` = c.`{$childColumn}`
			WHERE c.`{$childColumn}` IS NOT NULL AND p.`{$parentColumn}` IS NULL";
		$count = (int) $pdo->query($sql)->fetchColumn();
		$orphans["{$child}.{$childColumn}->{$parent}.{$parentColumn}"] = $count;
	}
} catch (Throwable $e) {
	fwrite(STDERR, "Integrity report failed: {$e->getMessage()}\n");
	exit(1);
}

$invalid = array_filter($orphans, static fn(int $count): bool => $count > 0);
$result = [
	'success' => $invalid === [],
	'schema_version' => $schemaVersion,
	'checked_relations' => count($orphans),
	'orphan_counts' => $orphans,
];
fwrite(
	STDOUT,
	json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
);
exit($invalid === [] ? 0 : 2);
