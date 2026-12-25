<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/LocalConfig.php';
require_once __DIR__ . '/StorageManifest.php';
require_once __DIR__ . '/StorageLocation.php';

final class FileQuarantine
{
	public const FOLDER = '.quarantine';
	public const OWN_REASONS = ['owner_delete', 'owner_delete_all'];
	private const COPIED_AT_ONCE_BYTES = 209715200;
	private const WAIT_SECONDS = 10;
	private const LONGEST_ID_LIST = 5000;
	private const MANIFEST_VERSION = 1;
	private const RESTORED_AUDIT_DAYS = 30;

	/** @var (Closure(string): ?bool)|null */
	public static ?Closure $onStage = null;

	private static function table(): string
	{
		return Database::table('file_quarantine');
	}

	public static function retentionDays(): int
	{
		return max(0, min(3650, (int) Database::getSetting('file_quarantine_days', 0)));
	}

	public static function enabled(): bool
	{
		return self::retentionDays() > 0;
	}

	public static function openToUsers(): bool
	{
		return self::enabled() && Database::getSetting('trash_for_users', '1') === '1';
	}

	public static function maximumBytes(): int
	{
		return max(0, (int) Database::getSetting('file_quarantine_max_mb', FILEHOST_QUARANTINE_MAX_MB)) * 1048576;
	}

	private static function configuredRoot(): string
	{
		$root = defined('FILE_QUARANTINE_PATH') ? trim((string) FILE_QUARANTINE_PATH) : '';
		return filehostResolveStoragePath($root, UPLOADS_DIR . '/' . self::FOLDER, PROJECT_ROOT);
	}

	public static function movesFiles(): bool
	{
		return !defined('FILE_QUARANTINE_PATH') || trim((string) FILE_QUARANTINE_PATH) === '';
	}

	private static function root(): string
	{
		$root = self::configuredRoot();
		if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
			throw new RuntimeException('Could not create the file quarantine directory.');
		}
		$rootReal = realpath($root);
		if ($rootReal === false || realpath(UPLOADS_DIR) === false) {
			throw new RuntimeException('Could not resolve the quarantine storage boundary.');
		}
		if ((!self::movesFiles() && filehostPathsOverlap($rootReal, UPLOADS_DIR))
			|| filehostPathsOverlap($rootReal, PROJECT_ROOT . '/public')) {
			throw new RuntimeException(
				'File quarantine must be outside live uploads and the public document root.'
			);
		}
		@chmod($root, 0700);
		return rtrim($rootReal, '/\\');
	}

	private static function path(string $id): string
	{
		if (!FileAccess::isValidFileId($id)) {
			throw new InvalidArgumentException('Invalid quarantine file id.');
		}
		$path = self::root() . DIRECTORY_SEPARATOR . $id;
		$former = DATA_DIR . DIRECTORY_SEPARATOR . 'file-quarantine' . DIRECTORY_SEPARATOR . $id;
		return !file_exists($path) && !file_exists($path . '.partial') && is_dir($former) ? $former : $path;
	}

	public static function enqueue(
		PDO $pdo,
		string $id,
		string $reason,
		string $actorType,
		?string $actorId = null
	): bool {
		$days = self::retentionDays();
		if ($days < 1) {
			return false;
		}

		$files = Database::table('files');
		$memberships = Database::table('collection_files');
		$fileQuery = $pdo->prepare("SELECT * FROM `{$files}` WHERE `id` = ? FOR UPDATE");
		$fileQuery->execute([$id]);
		$file = $fileQuery->fetch(PDO::FETCH_ASSOC);
		if (!$file) {
			throw new RuntimeException('Cannot quarantine a missing file row.');
		}
		$collectionQuery = $pdo->prepare(
			"SELECT `collection_id`, `position` FROM `{$memberships}`
			 WHERE `file_id` = ? ORDER BY `collection_id`, `position`"
		);
		$collectionQuery->execute([$id]);

		$reason = preg_replace('/[^a-z0-9_.-]/i', '_', trim($reason)) ?: 'unspecified';
		$actorType = preg_replace('/[^a-z0-9_.-]/i', '_', trim($actorType)) ?: 'system';
		$actorId = $actorId === null ? null : substr(trim($actorId), 0, 64);
		$now = time();
		$manifest = json_encode([
			'version' => self::MANIFEST_VERSION,
			'file' => $file,
			'collections' => $collectionQuery->fetchAll(PDO::FETCH_ASSOC),
			'deleted_at' => $now,
			'reason' => $reason,
			'actor' => ['type' => $actorType, 'id' => $actorId],
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

		$stmt = $pdo->prepare(
			"INSERT INTO `" . self::table() . "`
			 (`file_id`, `manifest_json`, `reason`, `actor_type`, `actor_id`, `size`,
			  `checksum`, `state`, `quarantine_until`, `attempts`, `next_attempt_at`,
			  `last_error`, `created_at`, `updated_at`, `owner_id`, `file_name`)
			 VALUES (?, ?, ?, ?, ?, ?, NULL, 'pending', ?, 0, 0, NULL, ?, ?, ?, ?)
			 ON DUPLICATE KEY UPDATE
			  `manifest_json` = VALUES(`manifest_json`), `reason` = VALUES(`reason`),
			  `actor_type` = VALUES(`actor_type`), `actor_id` = VALUES(`actor_id`),
			  `size` = VALUES(`size`), `checksum` = NULL, `state` = 'pending',
			  `quarantine_until` = VALUES(`quarantine_until`), `attempts` = 0,
			  `next_attempt_at` = 0, `last_error` = NULL,
			  `created_at` = VALUES(`created_at`), `updated_at` = VALUES(`updated_at`),
			  `owner_id` = VALUES(`owner_id`), `file_name` = VALUES(`file_name`), `restore_requested_at` = NULL"
		);
		$stmt->execute([
			$id,
			$manifest,
			$reason,
			$actorType,
			$actorId,
			(int) ($file['size'] ?? 0),
			$now + ($days * 86400),
			$now,
			$now,
			empty($file['user_id']) ? null : (int) $file['user_id'],
			(string) $file['original_name'],
		]);
		return true;
	}

	public static function forgetOwner(PDO $pdo, int $userId): void
	{
		$pdo->prepare(
			"UPDATE `" . self::table() . "` SET `quarantine_until` = ?, `restore_requested_at` = NULL
			 WHERE `state` IN ('pending', 'quarantined') AND `actor_type` <> 'admin' AND `owner_id` = ?"
		)->execute([time(), $userId]);
		$pdo->prepare(
			"UPDATE `" . self::table() . "` SET `updated_at` = 0 WHERE `state` = 'restored' AND `owner_id` = ?"
		)->execute([$userId]);
	}

	/** @return array{0: string, 1: list<int|string>} */
	private static function kept(?int $ownerId, string $search = ''): array
	{
		$where = "q.`state` IN ('pending', 'quarantined') AND q.`quarantine_until` > ? AND (q.`checksum` IS NULL OR q.`checksum` <> ?)";
		$params = [time(), hash('sha256', '')];
		if ($ownerId !== null) {
			$where .= ' AND q.`owner_id` = ? AND q.`reason` IN (' . implode(', ', array_fill(0, count(self::OWN_REASONS), '?')) . ')';
			array_push($params, $ownerId, ...self::OWN_REASONS);
		}
		if ($search !== '') {
			$columns = array_merge(['q.`file_name`', 'q.`file_id`'], $ownerId === null ? ['u.`username`'] : []);
			$where .= ' AND (' . implode(' OR ', array_map(static fn(string $column): string => "{$column} LIKE ? ESCAPE '!'", $columns)) . ')';
			array_push($params, ...array_fill(0, count($columns), Database::likeContains($search)));
		}
		return [$where, $params];
	}

	/** @return array{rows: list<array<string, mixed>>, total: int, bytes: int} */
	public static function trash(?int $ownerId, string $search = '', int $page = 1, int $perPage = 20): array
	{
		[$where, $params] = self::kept($ownerId, $search);
		$users = Database::table('users');
		$from = 'FROM `' . self::table() . "` q LEFT JOIN `{$users}` u ON u.`id` = q.`owner_id`
			LEFT JOIN `{$users}` a ON q.`actor_type` = 'admin' AND a.`id` = q.`actor_id` WHERE {$where}";
		try {
			$pdo = Database::getInstance() ?? throw new RuntimeException('no connection');
			$sum = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(q.`size`), 0) {$from}");
			$sum->execute($params);
			[$total, $bytes] = array_map('intval', $sum->fetch(PDO::FETCH_NUM));
			$offset = (max(1, $page) - 1) * $perPage;
			$rows = $pdo->prepare(
				"SELECT q.`file_id`, q.`file_name`, q.`size`, q.`reason`, q.`created_at`, q.`quarantine_until`,
				        q.`restore_requested_at`, q.`last_error`, q.`owner_id`, u.`username` AS `owner_name`, a.`username` AS `actor_name`
				 {$from} ORDER BY q.`created_at` DESC, q.`file_id` LIMIT {$perPage} OFFSET {$offset}"
			);
			$rows->execute($params);
			return ['rows' => $rows->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'bytes' => $bytes];
		} catch (Throwable $e) {
			throw Database::unavailable('The list of deleted files', $e);
		}
	}

	/** @return list<array{id: string, name: string}> */
	public static function trashNames(?int $ownerId, string $search): array
	{
		return array_map(
			static fn(array $row): array => ['id' => (string) $row['file_id'], 'name' => (string) $row['file_name']],
			self::trash($ownerId, $search, 1, self::LONGEST_ID_LIST)['rows']
		);
	}

	/** @return array<string, mixed>|null */
	private static function findKept(string $id, ?int $ownerId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !FileAccess::isValidFileId($id)) {
			return null;
		}
		[$where, $params] = self::kept($ownerId);
		$stmt = $pdo->prepare('SELECT q.* FROM `' . self::table() . "` q WHERE {$where} AND q.`file_id` = ?");
		$stmt->execute([...$params, $id]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	public static function giveBack(string $id, ?int $ownerId): string
	{
		$row = self::findKept($id, $ownerId);
		$pdo = Database::getInstance();
		if ($row === null || !$pdo) {
			return 'panel.trash.gone';
		}
		$id = (string) $row['file_id'];
		if ($row['restore_requested_at'] !== null) {
			return 'later';
		}
		if (!StorageLocation::present()) {
			return 'panel.trash.disk_away';
		}
		if (BlockedFiles::has(self::contentOf($id)['sum'] ?? '')) {
			return 'panel.trash.blocked';
		}
		if ($ownerId !== null && !self::fitsAccount($pdo, $ownerId, (int) $row['size'])) {
			return 'panel.trash.no_space';
		}
		if (self::takesCopying($id, (string) $row['state'])) {
			$free = @disk_free_space(UPLOADS_DIR);
			$reserve = max(0, (int) Database::getSetting('min_free_disk_mb', FILEHOST_FREE_DISK_MB)) * 1048576;
			if ($free !== false && $free - (int) $row['size'] < $reserve) {
				return 'panel.trash.disk_full';
			}
			if ((int) $row['size'] > self::COPIED_AT_ONCE_BYTES) {
				$pdo->prepare('UPDATE `' . self::table() . '` SET `restore_requested_at` = ? WHERE `file_id` = ?')->execute([time(), $id]);
				return 'later';
			}
		}
		return self::bringBack($id, self::WAIT_SECONDS);
	}

	/** @return array{sum: string, name: string, size: int}|null */
	public static function contentOf(string $id, bool $read = false): ?array
	{
		$row = self::findKept($id, null);
		if ($row === null) {
			return null;
		}
		$name = (string) $row['file_name'];
		$manifest = json_decode((string) $row['manifest_json'], true);
		$sum = (string) ($manifest['file']['sha256'] ?? '');
		if (!BlockedFiles::isChecksum($sum)) {
			$payload = self::path((string) $row['file_id']) . DIRECTORY_SEPARATOR . 'payload';
			$sum = self::uploadedHash($payload, $row)[$name] ?? '';
			if ($sum === '' && $read && is_array($manifest)) {
				$sum = (string) @hash_file('sha256', $payload . DIRECTORY_SEPARATOR . $name);
				$manifest['file']['sha256'] = $sum;
				Database::getInstance()?->prepare('UPDATE `' . self::table() . '` SET `manifest_json` = ? WHERE `file_id` = ?')
					->execute([json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $row['file_id']]);
			}
		}
		return ['sum' => $sum, 'name' => $name, 'size' => (int) $row['size']];
	}

	private static function fitsAccount(PDO $pdo, int $userId, int $size): bool
	{
		$quota = StorageEnforcer::limitsFor($userId)['quota'];
		if ($quota <= 0) {
			return true;
		}
		$used = $pdo->prepare(
			'SELECT (SELECT COALESCE(SUM(`size`), 0) FROM `' . Database::table('files') . '` WHERE `user_id` = ?)
			 + (SELECT COALESCE(SUM(`size`), 0) FROM `' . Database::table('upload_storage_reservations') . '` WHERE `user_id` = ? AND `expires_at` >= ?)
			 + (SELECT COALESCE(SUM(`size`), 0) FROM `' . self::table() . '` WHERE `owner_id` = ? AND `restore_requested_at` IS NOT NULL)'
		);
		$used->execute([$userId, $userId, time(), $userId]);
		return (int) $used->fetchColumn() + $size <= $quota;
	}

	private static function takesCopying(string $id, string $state): bool
	{
		if ($state === 'pending' && is_dir(UPLOADS_DIR . DIRECTORY_SEPARATOR . $id)) {
			return false;
		}
		return !self::movesFiles() || dirname(self::path($id)) !== self::root();
	}

	/** @return array{processed: int, restored: int, failed: int} */
	public static function restoreRequested(int $limit = 50): array
	{
		$result = ['processed' => 0, 'restored' => 0, 'failed' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $result;
		}
		$ids = $pdo->query(
			'SELECT `file_id` FROM `' . self::table() . "`
			 WHERE `restore_requested_at` IS NOT NULL AND `state` IN ('pending', 'quarantined')
			 ORDER BY `restore_requested_at` LIMIT {$limit}"
		)->fetchAll(PDO::FETCH_COLUMN);
		foreach ($ids as $id) {
			$result['processed']++;
			if (self::bringBack((string) $id, 6 * self::WAIT_SECONDS) === '') {
				$result['restored']++;
				continue;
			}
			$result['failed']++;
			$pdo->prepare('UPDATE `' . self::table() . '` SET `restore_requested_at` = NULL WHERE `file_id` = ?')->execute([$id]);
		}
		return $result;
	}

	public static function forget(string $id, ?int $ownerId): string
	{
		$row = self::findKept($id, $ownerId);
		if ($row === null) {
			return 'panel.trash.gone';
		}
		return self::purge((string) $row['file_id'], self::WAIT_SECONDS) ? '' : 'panel.trash.busy';
	}

	/** @return array<string, mixed>|null */
	public static function find(string $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !FileAccess::isValidFileId($id)) {
			return null;
		}
		$stmt = $pdo->prepare("SELECT * FROM `" . self::table() . "` WHERE `file_id` = ?");
		$stmt->execute([$id]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	}

	private static function removeTree(string $path): bool
	{
		if (is_link($path) || is_file($path)) {
			return @unlink($path);
		}
		if (!is_dir($path)) {
			return true;
		}
		$entries = scandir($path);
		if (!is_array($entries)) {
			return false;
		}
		$ok = true;
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$ok = self::removeTree($path . DIRECTORY_SEPARATOR . $entry) && $ok;
		}
		return @rmdir($path) && $ok;
	}

	/** @return list<string> */
	private static function plainFiles(string $directory): array
	{
		if (!is_dir($directory) || is_link($directory)) {
			throw new RuntimeException('The live upload directory is missing or unsafe.');
		}
		$entries = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
		foreach ($entries as $entry) {
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			if (!is_file($path) || is_link($path)) {
				throw new RuntimeException('Upload storage contains an unsupported entry.');
			}
		}
		sort($entries, SORT_STRING);
		return $entries;
	}

	private static function copyDirectory(string $source, string $target): void
	{
		$entries = self::plainFiles($source);
		if (!mkdir($target, 0700, true) && !is_dir($target)) {
			throw new RuntimeException('Could not create a quarantine staging directory.');
		}
		foreach ($entries as $entry) {
			$from = $source . DIRECTORY_SEPARATOR . $entry;
			$to = $target . DIRECTORY_SEPARATOR . $entry;
			if (!copy($from, $to)) {
				throw new RuntimeException('Could not copy an upload artifact to quarantine.');
			}
			@chmod($to, 0600);
		}
	}

	/** @return array<string, string> */
	private static function comparedHashes(string $source, string $copy): array
	{
		$hashes = [];
		foreach (self::plainFiles($source) as $entry) {
			$original = hash_file('sha256', $source . DIRECTORY_SEPARATOR . $entry);
			$copied = @hash_file('sha256', $copy . DIRECTORY_SEPARATOR . $entry);
			if ($original === false || $copied === false || !hash_equals($original, $copied)) {
				throw new RuntimeException('The quarantine copy differs from the original.');
			}
			$hashes[$entry] = $original;
		}
		return $hashes;
	}

	// Windows may hold a handle for a moment after the checksum, hence the retries.
	private static function publishDirectory(string $source, string $target): bool
	{
		for ($attempt = 0; $attempt < 6; $attempt++) {
			clearstatcache(true, $source);
			clearstatcache(true, $target);
			if (!is_dir($source) || file_exists($target) || is_link($target)) {
				return false;
			}
			if (@rename($source, $target)) {
				return true;
			}
			if ($attempt < 5) {
				usleep(25000 * ($attempt + 1));
			}
		}
		return false;
	}

	/** @param array<string, string> $known */
	private static function directoryChecksum(string $directory, array $known = []): string
	{
		$hash = hash_init('sha256');
		foreach (self::plainFiles($directory) as $entry) {
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			$content = $known[$entry] ?? hash_file('sha256', $path);
			hash_update($hash, $entry . "\0" . filesize($path) . "\0" . $content . "\0");
		}
		return hash_final($hash);
	}

	private static function reach(string $stage): bool
	{
		return self::$onStage === null || (self::$onStage)($stage) !== false;
	}

	private static function deletionLockName(): string
	{
		return 'fh:delete:'
			. sha1((defined('DB_NAME') ? DB_NAME : '') . ':'
				. Database::table('file_deletion_queue'));
	}

	private static function acquireDeletionLock(PDO $pdo, int $wait = 0): bool
	{
		$stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
		$stmt->execute([self::deletionLockName(), $wait]);
		return (int) $stmt->fetchColumn() === 1;
	}

	private static function releaseDeletionLock(PDO $pdo): void
	{
		try {
			$stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
			$stmt->execute([self::deletionLockName()]);
		} catch (Throwable $e) {
			// The lock also goes when this connection closes.
		}
	}

	public static function captureArtifacts(string $id): bool
	{
		$row = self::find($id);
		if (!$row) {
			return false;
		}
		if ((string) $row['state'] === 'quarantined') {
			return true;
		}
		if ((string) $row['state'] !== 'pending') {
			return false;
		}

		try {
			$final = self::path($id);
			$note = null;
			if (is_dir($final . DIRECTORY_SEPARATOR . 'payload')) {
				$checksum = self::bundleChecksum($final);
			} else {
				self::removeTree($final);
				[$checksum, $note] = self::buildBundle($id, $row, $final);
			}

			$pdo = Database::getInstance();
			if (!$pdo) {
				throw new RuntimeException('Database unavailable while publishing quarantine.');
			}
			$update = $pdo->prepare(
				"UPDATE `" . self::table() . "`
				 SET `state` = 'quarantined', `checksum` = ?, `attempts` = 0,
				  `next_attempt_at` = `quarantine_until`, `last_error` = ?,
				  `updated_at` = ?
				 WHERE `file_id` = ? AND `state` = 'pending'"
			);
			$update->execute([$checksum, $note, time(), $id]);
			if ($update->rowCount() !== 1
				&& (self::find($id)['state'] ?? '') !== 'quarantined') {
				throw new RuntimeException('Quarantine state changed while publishing.');
			}
			self::reach('publish');
			return true;
		} catch (Throwable $e) {
			self::recordFailure($id, $e->getMessage());
			error_log('File quarantine capture failed: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{0: string, 1: ?string}
	 */
	private static function buildBundle(string $id, array $row, string $final): array
	{
		$partial = $final . '.partial';
		$payload = $partial . DIRECTORY_SEPARATOR . 'payload';
		$live = UPLOADS_DIR . DIRECTORY_SEPARATOR . $id;
		$liveExists = file_exists($live) || is_link($live);
		$note = null;
		$hashes = null;
		if ($liveExists || !is_dir($payload)) {
			self::removeTree($partial);
			if (!mkdir($partial, 0700, true) && !is_dir($partial)) {
				throw new RuntimeException('Could not create quarantine staging.');
			}
			if (!$liveExists) {
				if (!mkdir($payload, 0700, true)) {
					throw new RuntimeException('Could not create the quarantine payload directory.');
				}
			} else {
				self::plainFiles($live);
				if (!self::reach('move') || !self::publishDirectory($live, $payload)) {
					self::copyDirectory($live, $payload);
					self::reach('copy');
					$hashes = self::comparedHashes($live, $payload);
					$uploaded = self::uploadedHash($payload, $row);
					if ($uploaded !== [] && $uploaded !== array_intersect_key($hashes, $uploaded)) {
						$note = 'The original did not match the checksum taken when it was uploaded.';
					}
				}
			}
		}
		self::reach('copy');

		$thumb = DATA_DIR . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $id . '.jpg';
		if (is_file($thumb) && !is_link($thumb)
			&& !copy($thumb, $partial . DIRECTORY_SEPARATOR . 'thumbnail.jpg')) {
			throw new RuntimeException('Could not copy the cached thumbnail.');
		}
		$checksum = self::directoryChecksum($payload, $hashes ?? self::uploadedHash($payload, $row));
		$diskManifest = json_encode([
			'version' => self::MANIFEST_VERSION,
			'file_id' => $id,
			'size' => (int) $row['size'],
			'checksum' => $checksum,
			'missing_payload' => !$liveExists && self::plainFiles($payload) === [],
			'reason' => (string) $row['reason'],
			'actor' => [
				'type' => (string) $row['actor_type'],
				'id' => $row['actor_id'],
			],
			'created_at' => (int) $row['created_at'],
			'quarantine_until' => (int) $row['quarantine_until'],
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		if (file_put_contents($partial . DIRECTORY_SEPARATOR . 'manifest.json', $diskManifest, LOCK_EX) === false) {
			throw new RuntimeException('Could not write the quarantine manifest.');
		}
		self::reach('manifest');
		if (!self::publishDirectory($partial, $final)) {
			throw new RuntimeException('Could not publish the quarantine artifact.');
		}
		return [$checksum, $note];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, string>
	 */
	private static function uploadedHash(string $payload, array $row): array
	{
		$file = json_decode((string) $row['manifest_json'], true)['file'] ?? null;
		if (!is_array($file)) {
			return [];
		}
		$name = (string) ($file['original_name'] ?? '');
		$stored = StorageManifest::resolve(
			dirname($payload),
			basename($payload),
			$name,
			(int) ($file['size'] ?? 0),
			false,
			false
		);
		return $stored === null ? [] : [$name => $stored['sha256']];
	}

	private static function bundleChecksum(string $bundle): string
	{
		$manifest = json_decode((string) @file_get_contents($bundle . DIRECTORY_SEPARATOR . 'manifest.json'), true);
		$checksum = is_array($manifest) ? (string) ($manifest['checksum'] ?? '') : '';
		return preg_match('/\A[a-f0-9]{64}\z/D', $checksum) === 1
			? $checksum
			: self::directoryChecksum($bundle . DIRECTORY_SEPARATOR . 'payload');
	}

	private static function recordFailure(string $id, string $message): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$stmt = $pdo->prepare(
			"UPDATE `" . self::table() . "`
			 SET `attempts` = `attempts` + 1, `next_attempt_at` = ?,
			  `last_error` = ?, `updated_at` = ? WHERE `file_id` = ?"
		);
		$stmt->execute([
			time() + 30,
			substr($message, 0, 1000),
			time(),
			$id,
		]);
	}

	private static function restorePayload(string $id, string $source, string $checksum): bool
	{
		$target = UPLOADS_DIR . DIRECTORY_SEPARATOR . $id;
		if (is_dir($target) && !is_link($target)) {
			return hash_equals($checksum, self::directoryChecksum($target));
		}
		if (file_exists($target) || is_link($target)) {
			return false;
		}
		if (self::reach('move') && self::publishDirectory($source, $target)) {
			return true;
		}
		$partial = $target . '.restore-partial';
		self::removeTree($partial);
		self::copyDirectory($source, $partial);
		if (!hash_equals($checksum, self::directoryChecksum($partial))) {
			self::removeTree($partial);
			return false;
		}
		if (!self::publishDirectory($partial, $target)) {
			self::removeTree($partial);
			return false;
		}
		return true;
	}

	private static function takeBack(string $id, string $payload): void
	{
		$live = UPLOADS_DIR . DIRECTORY_SEPARATOR . $id;
		if (is_dir($payload)) {
			self::removeTree($live);
		} elseif (is_dir($live)) {
			self::publishDirectory($live, $payload);
		}
	}

	public static function restore(string $id): bool
	{
		return self::bringBack($id, 0) === '';
	}

	private static function bringBack(string $id, int $wait): string
	{
		if (!FileAccess::isValidFileId($id)) {
			return 'panel.trash.failed';
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 'panel.trash.failed';
		}
		$table = self::table();
		$files = Database::table('files');
		$createdLiveArtifact = false;
		$payload = '';
		if (!self::acquireDeletionLock($pdo, $wait)) {
			return 'panel.trash.busy';
		}
		try {
			$inPlace = false;
			if ((self::find($id)['state'] ?? '') === 'pending') {
				$inPlace = is_dir(UPLOADS_DIR . DIRECTORY_SEPARATOR . $id);
				if (!$inPlace && !self::captureArtifacts($id)) {
					return 'panel.trash.failed';
				}
			}
			$pdo->beginTransaction();
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `file_id` = ? FOR UPDATE");
			$stmt->execute([$id]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row || !in_array((string) $row['state'], $inPlace ? ['pending'] : ['quarantined', 'restored'], true)) {
				$pdo->rollBack();
				return 'panel.trash.failed';
			}

			$manifest = json_decode(
				(string) $row['manifest_json'],
				true,
				512,
				JSON_THROW_ON_ERROR
			);
			$file = $manifest['file'] ?? null;
			if (!is_array($file) || ($file['id'] ?? null) !== $id
				|| (!$inPlace && strlen((string) $row['checksum']) !== 64)) {
				throw new RuntimeException('Quarantine restore manifest is invalid.');
			}
			if (hash_equals(hash('sha256', ''), (string) $row['checksum'])) {
				throw new RuntimeException('Quarantine bundle holds no file content to restore.');
			}

			$existing = $pdo->prepare("SELECT `id` FROM `{$files}` WHERE `id` = ? FOR UPDATE");
			$existing->execute([$id]);
			$alreadyExists = (bool) $existing->fetchColumn();
			if ($alreadyExists && (string) $row['state'] !== 'restored') {
				$pdo->rollBack();
				return 'panel.trash.failed';
			}
			if ($alreadyExists) {
				$live = UPLOADS_DIR . DIRECTORY_SEPARATOR . $id;
				if (!is_dir($live) || is_link($live)) {
					$pdo->rollBack();
					return 'panel.trash.failed';
				}
				$pdo->commit();
				return '';
			}

			$payload = self::path($id) . DIRECTORY_SEPARATOR . 'payload';
			$targetExisted = is_dir(UPLOADS_DIR . DIRECTORY_SEPARATOR . $id);
			if (!$inPlace && !self::restorePayload($id, $payload, (string) $row['checksum'])) {
				throw new RuntimeException('Restore target is occupied or failed checksum validation.');
			}
			$createdLiveArtifact = !$targetExisted;
			self::reach('restore_copy');
			if (!empty($file['user_id'])) {
				$user = $pdo->prepare(
					"SELECT `id` FROM `" . Database::table('users') . "` WHERE `id` = ?"
				);
				$user->execute([(int) $file['user_id']]);
				if (!$user->fetchColumn()) {
					$file['user_id'] = null;
				}
			}
			$file['retention_from'] = time();
			unset($file['retention_warned']);
			$columnsQuery = $pdo->query("SHOW COLUMNS FROM `{$files}`");
			$actualColumns = $columnsQuery->fetchAll(PDO::FETCH_COLUMN);
			$columns = array_values(array_filter(
				$actualColumns,
				static fn(string $column): bool => array_key_exists($column, $file)
			));
			if (!in_array('id', $columns, true)) {
				throw new RuntimeException('Restore manifest has no file identifier.');
			}
			$quoted = implode(', ', array_map(
				static fn(string $column): string => "`{$column}`",
				$columns
			));
			$insert = $pdo->prepare(
				"INSERT INTO `{$files}` ({$quoted}) VALUES ("
				. implode(', ', array_fill(0, count($columns), '?')) . ')'
			);
			$insert->execute(array_map(
				static fn(string $column) => $file[$column],
				$columns
			));

			$memberships = Database::table('collection_files');
			$collections = Database::table('collections');
			$restoreMembership = $pdo->prepare(
				"INSERT IGNORE INTO `{$memberships}` (`collection_id`, `file_id`, `position`)
				 SELECT `id`, ?, ? FROM `{$collections}` WHERE `id` = ?"
			);
			foreach (($manifest['collections'] ?? []) as $membership) {
				if (!is_array($membership) || empty($membership['collection_id'])) {
					continue;
				}
				$restoreMembership->execute([
					$id,
					(int) ($membership['position'] ?? 0),
					(string) $membership['collection_id'],
				]);
			}
			self::reach('restore_metadata');

			$pdo->prepare(
				"DELETE FROM `" . Database::table('file_deletion_queue') . "` WHERE `file_id` = ?"
			)->execute([$id]);
			$pdo->prepare(
				"UPDATE `{$table}` SET `state` = 'restored', `last_error` = NULL,
				 `restore_requested_at` = NULL, `updated_at` = ? WHERE `file_id` = ?"
			)->execute([time(), $id]);
			$pdo->commit();
			if ((string) $row['actor_type'] === 'admin' && $row['owner_id'] !== null) {
				NotificationRepository::withdraw((int) $row['owner_id'], 'file.removed:' . $id);
			}

			$thumbSource = self::path($id) . DIRECTORY_SEPARATOR . 'thumbnail.jpg';
			if (is_file($thumbSource)) {
				$thumbDir = DATA_DIR . DIRECTORY_SEPARATOR . 'thumbs';
				if (!is_dir($thumbDir)) {
					@mkdir($thumbDir, 0700, true);
				}
				$thumbTarget = $thumbDir . DIRECTORY_SEPARATOR . $id . '.jpg';
				if (!file_exists($thumbTarget)) {
					@copy($thumbSource, $thumbTarget);
				}
			}
			return '';
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			if ($createdLiveArtifact) {
				self::takeBack($id, $payload);
			}
			self::recordFailure($id, $e->getMessage());
			error_log('File quarantine restore failed: ' . $e->getMessage());
			return 'panel.trash.failed';
		} finally {
			self::releaseDeletionLock($pdo);
		}
	}

	/** @return array{processed: int, purged: int, failed: int} */
	public static function purgeExpired(int $limit = 100): array
	{
		$result = ['processed' => 0, 'purged' => 0, 'failed' => 0];
		$pdo = Database::getInstance();
		if (!$pdo || !self::acquireDeletionLock($pdo)) {
			return $result;
		}
		$limit = max(1, min(500, $limit));
		try {
			$now = time();
			$stmt = $pdo->prepare(
				"SELECT `file_id`, `state` FROM `" . self::table() . "`
				 WHERE (`state` = 'quarantined' AND `quarantine_until` <= ? AND `restore_requested_at` IS NULL)
				    OR (`state` = 'restored' AND `updated_at` <= ?)
				 ORDER BY `updated_at` ASC LIMIT {$limit}"
			);
			$stmt->execute([$now, $now - (self::RESTORED_AUDIT_DAYS * 86400)]);
			$due = $stmt->fetchAll(PDO::FETCH_ASSOC);
			foreach (array_merge($due, self::overTheLimit($pdo, array_column($due, 'file_id'), $limit)) as $row) {
				$result['processed']++;
				$id = (string) $row['file_id'];
				try {
					$result[self::erase($pdo, $id, (string) $row['state']) ? 'purged' : 'failed']++;
				} catch (Throwable $e) {
					self::recordFailure($id, $e->getMessage());
					$result['failed']++;
				}
			}
			return $result;
		} finally {
			self::releaseDeletionLock($pdo);
		}
	}

	/**
	 * @param list<string> $leaving
	 * @return list<array{file_id: string, state: string}>
	 */
	private static function overTheLimit(PDO $pdo, array $leaving, int $limit): array
	{
		$maximum = self::maximumBytes();
		if ($maximum < 1) {
			return [];
		}
		$rows = $pdo->query(
			"SELECT `file_id`, `size` FROM `" . self::table() . "`
			 WHERE `state` = 'quarantined' AND `restore_requested_at` IS NULL ORDER BY `created_at` DESC, `file_id`"
		)->fetchAll(PDO::FETCH_ASSOC);
		$kept = 0;
		$oldest = [];
		foreach ($rows as $row) {
			if (in_array($row['file_id'], $leaving, true)) {
				continue;
			}
			$kept += (int) $row['size'];
			if ($kept > $maximum) {
				array_unshift($oldest, ['file_id' => (string) $row['file_id'], 'state' => 'quarantined']);
			}
		}
		return array_slice($oldest, 0, $limit);
	}

	private static function erase(PDO $pdo, string $id, string $state): bool
	{
		if (!self::removeTree(self::path($id))) {
			self::recordFailure($id, 'Could not permanently remove quarantine artifacts.');
			return false;
		}
		$stmt = $pdo->prepare(
			"DELETE FROM `" . self::table() . "` WHERE `file_id` = ? AND `state` = ?"
		);
		$stmt->execute([$id, $state]);
		return $stmt->rowCount() === 1;
	}

	public static function purge(string $id, int $wait = 0): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !FileAccess::isValidFileId($id) || !self::acquireDeletionLock($pdo, $wait)) {
			return false;
		}
		try {
			$state = (string) (self::find($id)['state'] ?? '');
			if (!in_array($state, ['pending', 'quarantined', 'restored'], true)) {
				return false;
			}
			if ($state !== 'pending') {
				return self::erase($pdo, $id, $state);
			}
			self::removeTree(self::path($id) . '.partial');
			$pdo->prepare('UPDATE `' . Database::table('file_deletion_queue') . '` SET `next_attempt_at` = 0 WHERE `file_id` = ?')->execute([$id]);
			$pdo->prepare('DELETE FROM `' . self::table() . "` WHERE `file_id` = ? AND `state` = 'pending'")->execute([$id]);
		} finally {
			self::releaseDeletionLock($pdo);
		}
		FileDeletion::processDeletionQueue();
		return true;
	}
}
