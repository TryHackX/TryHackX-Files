<?php

final class StorageEnforcer
{
	private const OVER_QUOTA = 1;
	private const LARGE_FILES = 2;

	public static function graceDays(): int
	{
		return max(0, (int) Database::getSetting('storage_grace_days', 15));
	}

	public static function enabled(): bool
	{
		return Database::getSetting('storage_enforce', '1') === '1';
	}

	public static function removesLargeFiles(): bool
	{
		return Database::getSetting('storage_enforce_file_size', '0') === '1';
	}

	/** @return array{quota: int, maxFile: int} */
	public static function limitsFor(int $userId): array
	{
		$user = Database::getUserById($userId);
		$group = Database::getUserEffectiveGroup($userId);

		$quota = (int) ($user['storage_limit'] ?? 0);
		if ($quota <= 0) {
			$quota = ((int) ($group['storage_quota_mb'] ?? 0)) * 1024 * 1024;
		}

		$maxFile = ((int) ($group['max_file_size_mb'] ?? 0)) * 1024 * 1024;
		if ($maxFile <= 0) {
			$maxFile = ((int) Database::getSetting('system_max_file_size_mb', 5120)) * 1024 * 1024;
		}

		return ['quota' => max(0, $quota), 'maxFile' => max(0, $maxFile)];
	}

	/**
	 * @return array{
	 *   over: bool, used: int, quota: int, maxFile: int, overBy: int,
	 *   oversize: array<int, array{id: string, name: string, size: int}>,
	 *   since: ?int, deadline: ?int
	 * }
	 */
	public static function status(int $userId): array
	{
		$limits = self::limitsFor($userId);
		$used = 0;
		$oversize = [];

		$pdo = Database::getInstance();
		if ($pdo) {
			$files = Database::table('files');
			try {
				$stmt = $pdo->prepare(
					"SELECT COALESCE(SUM(`size`), 0) FROM `{$files}` WHERE `user_id` = ?"
				);
				$stmt->execute([$userId]);
				$used = (int) $stmt->fetchColumn();
				if ($limits['maxFile'] > 0 && self::removesLargeFiles()) {
					$stmt = $pdo->prepare(
						"SELECT `id`, `original_name`, `size` FROM `{$files}`
						 WHERE `user_id` = ? AND `size` > ?
						 ORDER BY `size` DESC, `id` ASC LIMIT 500"
					);
					$stmt->execute([$userId, $limits['maxFile']]);
					foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
						$oversize[] = [
							'id' => $row['id'],
							'name' => $row['original_name'],
							'size' => (int) $row['size'],
						];
					}
				}
			} catch (PDOException $e) {
				// An account that cannot be read counts as compliant: nothing is deleted.
				return self::compliant($limits);
			}
		}

		$overQuota = $limits['quota'] > 0 && $used > $limits['quota'];
		$over = $overQuota || $oversize !== [];

		$user = Database::getUserById($userId);
		$since = isset($user['limits_over_since']) ? (int) $user['limits_over_since'] : 0;

		return [
			'over' => $over,
			'used' => $used,
			'quota' => $limits['quota'],
			'maxFile' => $limits['maxFile'],
			'overBy' => $overQuota ? ($used - $limits['quota']) : 0,
			'oversize' => $oversize,
			'since' => $since ?: null,
			'deadline' => ($over && $since) ? $since + (self::graceDays() * 86400) : null,
		];
	}

	private static function compliant(array $limits): array
	{
		return [
			'over' => false, 'used' => 0, 'quota' => $limits['quota'], 'maxFile' => $limits['maxFile'],
			'overBy' => 0, 'oversize' => [], 'since' => null, 'deadline' => null,
		];
	}

	/** @return array{state: string, deleted: int, freed: int, deadline: ?int} */
	public static function enforce(int $userId, bool $mayDelete = true): array
	{
		$status = self::status($userId);

		if (!$status['over']) {
			self::setOverSince($userId, null);
			return ['state' => 'ok', 'deleted' => 0, 'freed' => 0, 'deadline' => null];
		}
		if (!self::enabled()) {
			self::setOverSince($userId, null);
			return ['state' => 'disabled', 'deleted' => 0, 'freed' => 0, 'deadline' => null];
		}

		$kinds = ($status['overBy'] > 0 ? self::OVER_QUOTA : 0) | ($status['oversize'] !== [] ? self::LARGE_FILES : 0);
		$known = (int) (Database::getUserById($userId)['limits_over_kinds'] ?? $kinds);
		if (!$status['since'] || ($kinds & ~$known) !== 0) {
			return self::startGrace($userId, $status, $kinds, $status['since'] ? $known : 0);
		}
		if (time() < $status['since'] + (self::graceDays() * 86400) || !$mayDelete) {
			return ['state' => 'grace', 'deleted' => 0, 'freed' => 0, 'deadline' => $status['deadline']];
		}
		return self::reclaim($userId, $status);
	}

	private static function startGrace(int $userId, array $status, int $kinds, int $known): array
	{
		$now = time();
		self::setOverSince($userId, $now, $kinds | $known);
		Database::logAudit(
			'storage_over_limit',
			sprintf('user #%d over limits (used %d B, quota %d B, %d oversize)',
				$userId, $status['used'], $status['quota'], count($status['oversize'])),
			$userId
		);
		$deadline = $now + (self::graceDays() * 86400);
		$notice = static fn(string $type, array $more = []): bool => Notifications::send($userId, $type, [
			'group' => $type . ':' . $now,
			'once' => true,
			'link' => filehostUrl('/panel.php?tab=myfiles'),
			...$more,
			'data' => ['date' => ['day' => $deadline], 'days' => self::graceDays()] + ($more['data'] ?? []),
		]);
		if (($kinds & ~$known & self::OVER_QUOTA) !== 0) {
			$notice('storage.quota');
		}
		if (($kinds & ~$known & self::LARGE_FILES) !== 0) {
			$notice('storage.large_files', [
				'subject' => $status['oversize'][0]['name'],
				'by' => count($status['oversize']),
				'data' => ['max' => ['size' => $status['maxFile']]],
			]);
		}
		return ['state' => 'grace', 'deleted' => 0, 'freed' => 0, 'deadline' => $deadline];
	}

	private static function reclaim(int $userId, array $status): array
	{
		$deleted = 0;
		$freed = 0;
		$example = '';

		$oversize = $status['oversize'];
		usort($oversize, fn($a, $b) => $b['size'] <=> $a['size']);
		foreach ($oversize as $file) {
			if (FileDeletion::deleteForStoragePolicy($file['id'], $userId)) {
				$deleted++;
				$freed += $file['size'];
				$example = $example !== '' ? $example : $file['name'];
				Database::logAudit(
					'storage_file_removed',
					sprintf('user #%d: "%s" (%d B) exceeds the per-file limit of %d B',
						$userId, $file['name'], $file['size'], $status['maxFile']),
					$userId
				);
			}
		}

		$used = $status['used'] - $freed;
		if ($status['quota'] > 0 && $used > $status['quota']) {
			$pdo = Database::getInstance();
			$files = Database::table('files');
			$removedIds = array_column($oversize, 'id');
			try {
				$stmt = $pdo->prepare("SELECT `id`, `original_name`, `size` FROM `{$files}`
					WHERE `user_id` = ? ORDER BY `uploaded_at` ASC, `id` ASC LIMIT 500");
				$stmt->execute([$userId]);
				foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
					if ($used <= $status['quota']) {
						break;
					}
					if (in_array($row['id'], $removedIds, true)) {
						continue;
					}
					if (FileDeletion::deleteForStoragePolicy($row['id'], $userId)) {
						$deleted++;
						$freed += (int) $row['size'];
						$used -= (int) $row['size'];
						$example = $example !== '' ? $example : (string) $row['original_name'];
						Database::logAudit(
							'storage_file_removed',
							sprintf('user #%d: "%s" (%d B) removed to meet the %d B quota',
								$userId, $row['original_name'], (int) $row['size'], $status['quota']),
							$userId
						);
					}
				}
			} catch (PDOException $e) {
			}
		}

		$after = self::status($userId);
		if (!$after['over']) {
			self::setOverSince($userId, null);
		}
		if ($deleted > 0) {
			Notifications::send($userId, 'storage.reclaimed', [
				'subject' => $example,
				'by' => $deleted,
				'data' => ['files' => $deleted, 'size' => ['size' => $freed]],
				'group' => 'storage.reclaimed',
				'link' => filehostUrl('/panel.php?tab=myfiles'),
			]);
		}

		return ['state' => 'enforced', 'deleted' => $deleted, 'freed' => $freed, 'deadline' => null];
	}

	private static function setOverSince(int $userId, ?int $ts, ?int $kinds = null): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$stmt = $pdo->prepare(
				"UPDATE `" . Database::table('users') . "` SET `limits_over_since` = ?, `limits_over_kinds` = ? WHERE `id` = ?"
			);
			$stmt->execute([$ts, $kinds, $userId]);
		} catch (PDOException $e) {
		}
	}

	/** @return array{checked: int, grace: int, enforced: int, deleted: int, freed: int} */
	public static function sweep(): array
	{
		$out = ['checked' => 0, 'grace' => 0, 'enforced' => 0, 'deleted' => 0, 'freed' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}

		try {
			$users = Database::table('users');
			$files = Database::table('files');
			$cursor = max(0, (int) Database::getSetting('storage_sweep_cursor', 0));
			$sql = "SELECT DISTINCT u.`id` FROM `{$users}` u
				LEFT JOIN `{$files}` f ON f.`user_id` = u.`id`
				WHERE u.`id` > ? AND (f.`id` IS NOT NULL OR u.`limits_over_since` IS NOT NULL)
				ORDER BY u.`id` ASC LIMIT 500";
			$stmt = $pdo->prepare($sql);
			$stmt->execute([$cursor]);
			$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
			if ($ids === [] && $cursor > 0) {
				$cursor = 0;
				$stmt->execute([$cursor]);
				$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
			}
		} catch (PDOException $e) {
			return $out;
		}

		foreach ($ids as $id) {
			$res = self::enforce((int) $id);
			$out['checked']++;
			if ($res['state'] === 'grace') {
				$out['grace']++;
			} elseif ($res['state'] === 'enforced') {
				$out['enforced']++;
				$out['deleted'] += $res['deleted'];
				$out['freed'] += $res['freed'];
			}
		}
		if ($ids !== []) {
			Database::setSetting('storage_sweep_cursor', (string) max(array_map('intval', $ids)));
		}
		return $out;
	}
}
