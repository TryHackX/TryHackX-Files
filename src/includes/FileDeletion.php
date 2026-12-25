<?php

require_once __DIR__ . '/FileAccess.php';
require_once __DIR__ . '/FileQuarantine.php';
require_once __DIR__ . '/ThumbnailCache.php';

final class FileDeletion
{
	private static function canonicalChild(string $base, string $candidate): ?string
	{
		$baseReal = realpath($base);
		$candidateReal = realpath($candidate);
		if ($baseReal === false || $candidateReal === false) {
			return null;
		}

		$normalise = static function (string $path): string {
			$path = rtrim(str_replace('\\', '/', $path), '/');
			return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
		};
		$baseNormal = $normalise($baseReal);
		$candidateNormal = $normalise($candidateReal);

		if ($candidateNormal === $baseNormal || !str_starts_with($candidateNormal, $baseNormal . '/')) {
			return null;
		}
		return $candidateReal;
	}

	public static function purgeFileArtifacts(string $id): bool
	{
		if (!FileAccess::isValidFileId($id)) {
			return false;
		}

		$ok = true;
		$dirCandidate = UPLOADS_DIR . '/' . $id;
		if (is_link($dirCandidate)) {
			$ok = @unlink($dirCandidate) && $ok;
		} elseif (is_dir($dirCandidate)) {
			$dir = self::canonicalChild(UPLOADS_DIR, $dirCandidate);
			if ($dir === null) {
				return false;
			}
			$entries = scandir($dir);
			if (is_array($entries)) {
				foreach ($entries as $entry) {
					if ($entry === '.' || $entry === '..') {
						continue;
					}
					$path = $dir . DIRECTORY_SEPARATOR . $entry;
					// The link itself goes, never what it points at.
					if (is_file($path) || is_link($path)) {
						$ok = @unlink($path) && $ok;
					} elseif (is_dir($path)) {
						$ok = false;
					}
				}
			} else {
				$ok = false;
			}
			$ok = @rmdir($dir) && $ok;
		} elseif (file_exists($dirCandidate)) {
			$ok = false;
		}

		return ThumbnailCache::forget($id) && $ok
			&& !file_exists($dirCandidate) && !is_link($dirCandidate);
	}

	public static function queueLockedFileRemoval(
		PDO $pdo,
		string $id,
		string $reason,
		string $actorType,
		?string $actorId = null
	): void {
		self::enqueuePhysicalDeletion($pdo, $id, $reason, $actorType, $actorId);
	}

	private static function enqueuePhysicalDeletion(
		PDO $pdo,
		string $id,
		string $reason = 'system_cleanup',
		string $actorType = 'system',
		?string $actorId = null
	): void
	{
		FileQuarantine::enqueue($pdo, $id, $reason, $actorType, $actorId);
		$queue = Database::table('file_deletion_queue');
		$stmt = $pdo->prepare(
			"INSERT INTO `{$queue}`
			 (`file_id`, `attempts`, `next_attempt_at`, `last_error`, `created_at`)
			 VALUES (?, 0, 0, NULL, ?)
			 ON DUPLICATE KEY UPDATE `next_attempt_at` = LEAST(`next_attempt_at`, VALUES(`next_attempt_at`))"
		);
		$stmt->execute([$id, time()]);
	}

	// The caller owns the transaction and has selected the file FOR UPDATE.
	private static function deleteLockedFile(
		PDO $pdo,
		string $id,
		string $reason,
		string $actorType,
		?string $actorId = null
	): bool
	{
		self::enqueuePhysicalDeletion($pdo, $id, $reason, $actorType, $actorId);
		$pdo->prepare(
			"DELETE FROM `" . Database::table('collection_files') . "` WHERE `file_id` = ?"
		)->execute([$id]);
		$delete = $pdo->prepare("DELETE FROM `" . Database::table('files') . "` WHERE `id` = ?");
		$delete->execute([$id]);
		return $delete->rowCount() === 1;
	}

	/** @param list<string> $ids */
	private static function queueDeleteWebhooks(PDO $pdo, array $ids, string $reason): void
	{
		$files = Database::table('files');
		$byOwner = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$stmt = $pdo->prepare(
				"SELECT `id`, `user_id`, `original_name`, `mime_type`, `size` FROM `{$files}`
				 WHERE `id` IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND `user_id` IS NOT NULL"
			);
			$stmt->execute($chunk);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$byOwner[(int) $row['user_id']][] = [
					'file' => [
						'id' => (string) $row['id'],
						'name' => $row['original_name'],
						'mime' => $row['mime_type'],
						'size' => (int) $row['size'],
					],
					'reason' => $reason,
				];
			}
		}
		WebhookRepository::enqueueForOwners('delete', $byOwner);
	}

	public static function deleteFileIds(
		array $ids,
		?int $ownerId = null,
		string $reason = 'system_cleanup',
		string $actorType = 'system',
		?string $actorId = null
	): ?int
	{
		$ids = array_values(array_unique(array_filter(
			$ids,
			static fn($id): bool => is_string($id) && FileAccess::isValidFileId($id)
		)));
		if ($ids === []) {
			return 0;
		}

		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$files = Database::table('files');
		try {
			$pdo->beginTransaction();
			$selected = [];
			foreach (array_chunk($ids, 500) as $chunk) {
				$in = implode(',', array_fill(0, count($chunk), '?'));
				$params = $chunk;
				$ownerSql = '';
				if ($ownerId !== null) {
					$ownerSql = ' AND `user_id` = ?';
					$params[] = $ownerId;
				}
				$stmt = $pdo->prepare(
					"SELECT `id` FROM `{$files}` WHERE `id` IN ({$in}){$ownerSql} FOR UPDATE"
				);
				$stmt->execute($params);
				$selected = array_merge($selected, $stmt->fetchAll(PDO::FETCH_COLUMN));
			}
			if ($selected === []) {
				$pdo->rollBack();
				return 0;
			}

			self::queueDeleteWebhooks($pdo, array_map('strval', $selected), $reason);
			foreach ($selected as $id) {
				self::enqueuePhysicalDeletion(
					$pdo,
					(string) $id,
					$reason,
					$actorType,
					$actorId
				);
			}
			$deleted = 0;
			foreach (array_chunk($selected, 500) as $chunk) {
				$in = implode(',', array_fill(0, count($chunk), '?'));
				$pdo->prepare(
					"DELETE FROM `" . Database::table('collection_files') . "` WHERE `file_id` IN ({$in})"
				)->execute($chunk);
				$delete = $pdo->prepare("DELETE FROM `{$files}` WHERE `id` IN ({$in})");
				$delete->execute($chunk);
				$deleted += $delete->rowCount();
			}
			if ($deleted !== count($selected)) {
				throw new RuntimeException('A locked file batch changed during deletion.');
			}
			$pdo->commit();
			self::processDeletionQueue(min(500, $deleted));
			return $deleted;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log('File batch deletion failed: ' . $e->getMessage());
			return null;
		}
	}

	/** @return array{processed:int,deleted:int,quarantined:int,failed:int} */
	public static function processDeletionQueue(int $limit = 100, ?bool $captureQuarantine = null, string $first = ''): array
	{
		$captureQuarantine ??= PHP_SAPI === 'cli' || FileQuarantine::movesFiles();
		$result = ['processed' => 0, 'deleted' => 0, 'quarantined' => 0, 'failed' => 0];
		$limit = max(1, min(500, $limit));
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $result;
		}

		$lockName = 'fh:delete:'
			. sha1((defined('DB_NAME') ? DB_NAME : '') . ':' . Database::table('file_deletion_queue'));
		try {
			$lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
			$lock->execute([$lockName]);
		} catch (Throwable $e) {
			error_log('Could not acquire file deletion worker lock: ' . $e->getMessage());
			$result['failed']++;
			return $result;
		}
		if ((int) $lock->fetchColumn() !== 1) {
			return $result;
		}

		$queue = Database::table('file_deletion_queue');
		$leaveCaptures = $captureQuarantine ? '' : " AND NOT EXISTS (
				SELECT 1 FROM `" . Database::table('file_quarantine') . "` fq
				WHERE fq.`file_id` = q.`file_id` AND fq.`state` = 'pending')";
		try {
			$stmt = $pdo->prepare(
				"SELECT q.`file_id`, q.`attempts` FROM `{$queue}` q
				 WHERE q.`next_attempt_at` <= ?{$leaveCaptures} ORDER BY q.`file_id` = ? DESC, q.`created_at` LIMIT {$limit}"
			);
			$stmt->execute([time(), $first]);
			$remove = $pdo->prepare("DELETE FROM `{$queue}` WHERE `file_id` = ?");
			$retry = $pdo->prepare(
				"UPDATE `{$queue}` SET `attempts` = `attempts` + 1,
				 `next_attempt_at` = ?, `last_error` = ? WHERE `file_id` = ?"
			);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
				$id = (string) $job['file_id'];
				$result['processed']++;
				$live = UPLOADS_DIR . '/' . $id;
				if ((int) $job['attempts'] === 0 && !file_exists($live) && !is_link($live)) {
					error_log("Deleting {$id}: its folder is already missing from the uploads directory.");
				}
				$quarantine = FileQuarantine::find($id);
				if ($quarantine !== null
					&& in_array((string) $quarantine['state'], ['pending', 'quarantined'], true)
					&& !FileQuarantine::captureArtifacts($id)) {
					$attempt = (int) $job['attempts'] + 1;
					$delay = min(86400, 30 * (2 ** min(11, $attempt - 1)));
					$retry->execute([
						time() + $delay,
						'Artifacts could not be copied and verified in quarantine.',
						$id,
					]);
					$result['failed']++;
					continue;
				}
				if (self::purgeFileArtifacts($id)) {
					$remove->execute([$id]);
					if ($quarantine !== null) {
						$result['quarantined']++;
					} else {
						$result['deleted']++;
					}
					continue;
				}

				$attempt = (int) $job['attempts'] + 1;
				$delay = min(86400, 30 * (2 ** min(11, $attempt - 1)));
				$retry->execute([
					time() + $delay,
					'Filesystem artifacts could not be fully removed.',
					$id,
				]);
				$result['failed']++;
			}
		} catch (Throwable $e) {
			error_log('File deletion worker failed: ' . $e->getMessage());
			$result['failed']++;
		} finally {
			try {
				$release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
				$release->execute([$lockName]);
			} catch (Throwable $e) {
			}
		}
		return $result;
	}

	/**
	 * @param (callable(array<string, mixed>): bool)|null $mayDelete
	 * @return array<string, mixed>|null
	 */
	private static function deleteOne(
		string $id,
		string $reason,
		string $actorType,
		?string $actorId = null,
		?callable $mayDelete = null,
		?string $webhookReason = null
	): ?array {
		if (!FileAccess::isValidFileId($id)) {
			return null;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				'SELECT `id`, `original_name`, `mime_type`, `size`, `user_id`
				 FROM `' . Database::table('files') . '` WHERE `id` = ? FOR UPDATE'
			);
			$stmt->execute([$id]);
			$file = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$file || ($mayDelete !== null && !$mayDelete($file))) {
				$pdo->rollBack();
				return null;
			}
			$id = (string) $file['id'];

			if ($webhookReason !== null) {
				self::queueDeleteWebhooks($pdo, [$id], $webhookReason);
			} elseif (!empty($file['user_id'])) {
				Database::enqueueWebhookEvent((int) $file['user_id'], 'delete', ['file' => [
					'id' => $id,
					'name' => $file['original_name'],
					'mime' => $file['mime_type'],
					'size' => (int) $file['size'],
				]]);
			}
			if (!self::deleteLockedFile($pdo, $id, $reason, $actorType, $actorId)) {
				throw new RuntimeException('The locked file row could not be deleted.');
			}
			$pdo->commit();
			self::processDeletionQueue(1, null, $id);
			return $file;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log("File deletion failed ({$reason}): " . $e->getMessage());
			return null;
		}
	}

	public static function deleteAuthorisedFile(
		string $id,
		string $reason,
		string $actorType,
		?string $actorId = null
	): bool
	{
		return self::deleteOne($id, $reason, $actorType, $actorId) !== null;
	}

	public static function deleteOwned(string $id, int $userId): bool
	{
		return $userId > 0 && self::deleteOne(
			$id,
			'owner_delete',
			'user',
			(string) $userId,
			static fn(array $file): bool => (int) $file['user_id'] === $userId
		) !== null;
	}

	public static function deleteFileAdmin(string $id, ?int $staffId = null, string $reason = 'admin_delete'): bool
	{
		$file = self::deleteOne($id, $reason, 'admin', $staffId === null ? null : (string) $staffId, null, 'admin_delete');
		if ($file === null) {
			return false;
		}
		$ownerId = (int) ($file['user_id'] ?? 0);
		if ($ownerId > 0) {
			Notifications::send($ownerId, 'file.removed', [
				'subject' => (string) ($file['original_name'] ?? $file['id']),
				'group' => 'file.removed:' . $file['id'],
				'link' => filehostUrl('/panel.php?tab=files'),
			]);
		}
		return true;
	}

	public static function deleteForStoragePolicy(string $id, int $userId): bool
	{
		if (!FileAccess::isValidFileId($id) || $userId < 1) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		$users = Database::table('users');
		$groups = Database::table('groups');
		$files = Database::table('files');
		$settings = Database::table('settings');
		try {
			$pdo->beginTransaction();
			$userQuery = $pdo->prepare(
				"SELECT `storage_limit`, `group_id`, `group_expires_at`, `role`
				 FROM `{$users}` WHERE `id` = ? FOR UPDATE"
			);
			$userQuery->execute([$userId]);
			$user = $userQuery->fetch(PDO::FETCH_ASSOC);
			if (!$user) {
				$pdo->rollBack();
				return false;
			}

			$groupId = isset($user['group_id']) ? (int) $user['group_id'] : 0;
			$groupExpires = isset($user['group_expires_at'])
				? (int) $user['group_expires_at']
				: 0;
			if ($groupId > 0 && $groupExpires > 0 && $groupExpires <= time()) {
				$groupId = 0;
			}
			if ($groupId > 0) {
				$groupQuery = $pdo->prepare(
					"SELECT `id`, `storage_quota_mb`, `max_file_size_mb`
					 FROM `{$groups}` WHERE `id` = ?
					   AND (`slug` IS NULL OR `slug` NOT IN ('guest', 'moderator'))
					 FOR UPDATE"
				);
				$groupQuery->execute([$groupId]);
			} else {
				$groupQuery = $pdo->query(
					"SELECT `id`, `storage_quota_mb`, `max_file_size_mb`
					 FROM `{$groups}`
					 WHERE `is_default` = 1
					   AND (`slug` IS NULL OR `slug` NOT IN ('guest', 'moderator'))
					 ORDER BY `id` ASC LIMIT 1 FOR UPDATE"
				);
			}
			$group = $groupQuery->fetch(PDO::FETCH_ASSOC);
			if (!$group && $groupId > 0) {
				$groupQuery = $pdo->query(
					"SELECT `id`, `storage_quota_mb`, `max_file_size_mb`
					 FROM `{$groups}`
					 WHERE `is_default` = 1
					   AND (`slug` IS NULL OR `slug` NOT IN ('guest', 'moderator'))
					 ORDER BY `id` ASC LIMIT 1 FOR UPDATE"
				);
				$group = $groupQuery->fetch(PDO::FETCH_ASSOC);
			}
			if (!$group) {
				throw new RuntimeException('Effective storage group is unavailable.');
			}
			if (($user['role'] ?? '') === 'moderator') {
				$staffQuery = $pdo->query(
					"SELECT `id`, `storage_quota_mb`, `max_file_size_mb`
					 FROM `{$groups}` WHERE `slug` = 'moderator' AND `is_system` = 1
					 LIMIT 1 FOR UPDATE"
				);
				$group = GroupRepository::mergeLimits(
					$group,
					$staffQuery->fetch(PDO::FETCH_ASSOC) ?: null
				);
			}

			$fileQuery = $pdo->prepare(
				"SELECT `id`, `size` FROM `{$files}`
				 WHERE `id` = ? AND `user_id` = ? FOR UPDATE"
			);
			$fileQuery->execute([$id, $userId]);
			$file = $fileQuery->fetch(PDO::FETCH_ASSOC);
			if (!$file) {
				$pdo->rollBack();
				return false;
			}
			$id = (string) $file['id'];

			$usageQuery = $pdo->prepare(
				"SELECT `id`, `size` FROM `{$files}` WHERE `user_id` = ? FOR UPDATE"
			);
			$usageQuery->execute([$userId]);
			$used = array_sum(array_map(
				static fn(array $row): int => (int) $row['size'],
				$usageQuery->fetchAll(PDO::FETCH_ASSOC)
			));

			$quota = (int) ($user['storage_limit'] ?? 0);
			if ($quota <= 0) {
				$quota = max(0, (int) ($group['storage_quota_mb'] ?? 0)) * 1024 * 1024;
			}
			$maxFile = max(0, (int) ($group['max_file_size_mb'] ?? 0)) * 1024 * 1024;
			if ($maxFile <= 0) {
				$settingQuery = $pdo->prepare(
					"SELECT `setting_value` FROM `{$settings}`
					 WHERE `setting_key` = 'system_max_file_size_mb' FOR UPDATE"
				);
				$settingQuery->execute();
				$maxFile = max(0, (int) ($settingQuery->fetchColumn() ?: 5120))
					* 1024 * 1024;
			}

			$mustDelete = ($maxFile > 0 && (int) $file['size'] > $maxFile)
				|| ($quota > 0 && $used > $quota);
			if (!$mustDelete) {
				$pdo->rollBack();
				return false;
			}
			self::queueDeleteWebhooks($pdo, [$id], 'storage_policy');
			if (!self::deleteLockedFile(
				$pdo,
				$id,
				'storage_policy',
				'system',
				(string) $userId
			)) {
				throw new RuntimeException('Storage policy candidate changed during deletion.');
			}
			$pdo->commit();
			self::processDeletionQueue(1, null, $id);
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log('Conditional storage deletion failed: ' . $e->getMessage());
			return false;
		}
	}

	public static function deleteAllUserFiles(int $userId): ?int
	{
		$pdo = Database::getInstance();
		if (!$pdo)
			return null;

		$table = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT `id` FROM `{$table}` WHERE `user_id` = ?");
			$stmt->execute([$userId]);
			return self::deleteFileIds(
				$stmt->fetchAll(PDO::FETCH_COLUMN),
				$userId,
				'owner_delete_all',
				'user',
				(string) $userId
			);
		} catch (PDOException $e) {
			error_log("The files of account {$userId} could not be listed for deletion: " . $e->getMessage());
			return null;
		}
	}

	/** @return array{valid: bool, ids: string[], count: int, total_size: int} */
	public static function previewCleanup(array $criteria): array
	{
		$pdo = Database::getInstance();
		if (!$pdo)
			return ['valid' => false, 'ids' => [], 'count' => 0, 'total_size' => 0];

		$table = Database::table('files');
		$conditions = [];
		$params = [];

		if (isset($criteria['older_than_days']) && $criteria['older_than_days'] !== '') {
			$days = (int) $criteria['older_than_days'];
			if ($days <= 0) {
				return ['valid' => false, 'ids' => [], 'count' => 0, 'total_size' => 0];
			}
			$cutoff = time() - ($days * 86400);
			$conditions[] = "`uploaded_at` < ?";
			$params[] = $cutoff;
		}

		if (isset($criteria['larger_than_mb']) && $criteria['larger_than_mb'] !== '') {
			$mb = (float) $criteria['larger_than_mb'];
			if (!is_finite($mb) || $mb <= 0) {
				return ['valid' => false, 'ids' => [], 'count' => 0, 'total_size' => 0];
			}
			$bytes = $mb * 1024 * 1024;
			$conditions[] = "`size` > ?";
			$params[] = $bytes;
		}

		if (empty($conditions)) {
			return ['valid' => false, 'ids' => [], 'count' => 0, 'total_size' => 0];
		}

		$whereSQL = implode(' AND ', $conditions);

		try {
			$sql = "SELECT `id`, `size` FROM `{$table}`
				WHERE {$whereSQL} ORDER BY `uploaded_at` ASC, `id` ASC LIMIT 1000";
			$stmt = $pdo->prepare($sql);
			$stmt->execute($params);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			return [
				'valid' => true,
				'ids' => array_values(array_map('strval', array_column($rows, 'id'))),
				'count' => count($rows),
				'total_size' => array_sum(array_map(
					static fn(array $row): int => (int) $row['size'],
					$rows
				)),
			];
		} catch (PDOException $e) {
			error_log("Cleanup error: " . $e->getMessage());
			return ['valid' => false, 'ids' => [], 'count' => 0, 'total_size' => 0];
		}
	}

	public static function deleteCleanupCandidates(array $ids, ?int $staffId = null): ?int
	{
		return self::deleteFileIds($ids, null, 'admin_cleanup', 'admin', $staffId === null ? null : (string) $staffId);
	}
}
