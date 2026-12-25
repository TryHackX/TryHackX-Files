<?php

final class Retention
{
	private const DAY = 86400;
	private const BATCH = 2000;
	private const LISTED_DATES = 10;

	public static function tightened(int $before, int $after): bool
	{
		return $after > 0 && ($before <= 0 || $after < $before);
	}

	/**
	 * @param list<array<string, mixed>>|null $groups
	 * @return array{groups: array<int, array{days: int, since: int}>, guest: array{days: int, since: int}, default: array{days: int, since: int}, moderator: array{days: int, since: int}}
	 */
	public static function rules(?array $groups = null, ?int $defaultDays = null): array
	{
		$defaultDays ??= max(0, (int) Database::getSetting('auto_delete_days', 0));
		$defaultSince = (int) Database::getSetting('auto_delete_since', 0);
		$none = ['days' => 0, 'since' => 0];
		$rules = ['groups' => [], 'guest' => $none, 'default' => $none, 'moderator' => $none];
		foreach ($groups ?? Database::getGroups() as $group) {
			$own = (int) ($group['auto_delete_days'] ?? 0);
			$rule = [
				'days' => $own === 0 ? $defaultDays : max(0, $own),
				'since' => max((int) ($group['retention_since'] ?? 0), $own === 0 ? $defaultSince : 0),
			];
			$slug = $group['slug'] ?? null;
			$rules['groups'][(int) $group['id']] = $rule;
			if ($slug === 'guest' || $slug === 'moderator') {
				$rules[$slug] = $rule;
			} elseif ((int) ($group['is_default'] ?? 0) === 1) {
				$rules['default'] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * @param array<string, mixed> $file
	 * @param array<string, mixed> $rules
	 * @return array{days: int, since: int}
	 */
	public static function ruleFor(array $file, array $rules): array
	{
		if ($file['user_id'] === null) {
			return $rules['guest'];
		}
		$rule = $rules['groups'][(int) $file['group_id']] ?? $rules['default'];
		if (($file['role'] ?? '') !== 'moderator') {
			return $rule;
		}
		$staff = $rules['moderator'];
		return [
			'days' => $rule['days'] <= 0 || $staff['days'] <= 0 ? 0 : max($rule['days'], $staff['days']),
			'since' => max($rule['since'], $staff['since']),
		];
	}

	public static function daysFor(?int $userId): int
	{
		$owner = $userId === null ? null : UserRepository::getById($userId);
		return self::ruleFor(['user_id' => $owner['id'] ?? null, 'group_id' => $owner['group_id'] ?? 0, 'role' => $owner['role'] ?? ''], self::rules())['days'];
	}

	/**
	 * @param array<string, mixed> $file
	 * @param array<string, mixed> $rules
	 */
	public static function dueAt(array $file, array $rules): ?int
	{
		$rule = self::ruleFor($file, $rules);
		if ($rule['days'] <= 0) {
			return null;
		}
		return $rule['days'] * self::DAY + max(
			(int) $file['uploaded_at'],
			(int) ($file['retention_from'] ?? 0),
			(int) ($file['group_changed_at'] ?? 0),
			$rule['since']
		);
	}

	public static function deleteExpired(): int
	{
		$pdo = Database::getInstance();
		$rules = self::rules();
		$shortest = self::shortest($rules);
		if (!$pdo || $shortest === 0) {
			return 0;
		}
		$now = time();
		$cursor = (string) Database::getSetting('retention_delete_cursor', '');
		try {
			$stmt = $pdo->prepare(
				"SELECT f.`id`, f.`original_name`, f.`uploaded_at`, f.`retention_from`, f.`user_id`,
				        u.`group_id`, u.`group_changed_at`, u.`role`
				 FROM `" . Database::table('files') . "` f
				 LEFT JOIN `" . Database::table('users') . "` u ON u.`id` = f.`user_id`
				 WHERE f.`uploaded_at` < ? AND f.`id` > ?
				 ORDER BY f.`id` LIMIT " . self::BATCH
			);
			$horizon = $now - $shortest * self::DAY;
			$stmt->execute([$horizon, $cursor]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			if ($rows === [] && $cursor !== '') {
				$stmt->execute([$horizon, '']);
				$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			}
		} catch (PDOException $e) {
			return 0;
		}
		if ($rows === []) {
			return 0;
		}
		Database::setSetting('retention_delete_cursor', (string) $rows[array_key_last($rows)]['id']);

		$expired = [];
		$byOwner = [];
		foreach ($rows as $row) {
			$dueAt = self::dueAt($row, $rules);
			if ($dueAt === null || $dueAt > $now) {
				continue;
			}
			$expired[] = (string) $row['id'];
			$owner = (int) ($row['user_id'] ?? 0);
			if ($owner > 0) {
				$byOwner[$owner] ??= ['n' => 0, 'name' => (string) $row['original_name']];
				$byOwner[$owner]['n']++;
			}
		}
		$removed = $expired === [] ? 0 : FileDeletion::deleteFileIds($expired, null, 'retention', 'system');
		if ($removed === null) {
			throw new RuntimeException('expired files could not be deleted');
		}
		if ($removed === 0) {
			return 0;
		}
		foreach ($byOwner as $owner => $info) {
			Notifications::send($owner, 'file.deleted', [
				'subject' => $info['name'],
				'by' => $info['n'],
				'group' => 'file.deleted:retention',
				'link' => filehostUrl('/panel.php?tab=myfiles'),
			]);
		}
		return $removed;
	}

	public static function warn(int $daysAhead = 3): int
	{
		$pdo = Database::getInstance();
		$rules = self::rules();
		$shortest = self::shortest($rules);
		if (!$pdo || $daysAhead <= 0 || $shortest === 0) {
			return 0;
		}
		$now = time();
		$urgent = $now + $daysAhead * self::DAY;
		$window = $urgent + max(0, min(90, (int) Database::getSetting('notify_expiry_batch_days', 7))) * self::DAY;
		[$cursorOwner, $cursorFile] = explode(':', Database::getSetting('retention_warn_cursor', '') . ':');
		try {
			$stmt = $pdo->prepare(
				"SELECT f.`id`, f.`original_name`, f.`uploaded_at`, f.`retention_from`, f.`retention_warned`,
				        f.`user_id`, u.`group_id`, u.`group_changed_at`, u.`role`
				 FROM `" . Database::table('files') . "` f
				 JOIN `" . Database::table('users') . "` u ON u.`id` = f.`user_id`
				 WHERE (f.`user_id` > ? OR (f.`user_id` = ? AND f.`id` > ?)) AND f.`uploaded_at` < ?
				 ORDER BY f.`user_id`, f.`id` LIMIT " . self::BATCH
			);
			$stmt->execute([(int) $cursorOwner, (int) $cursorOwner, $cursorFile, $window - $shortest * self::DAY]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return 0;
		}

		$byOwner = [];
		foreach ($rows as $row) {
			$byOwner[(int) $row['user_id']][] = $row;
		}
		$next = '';
		if (count($rows) === self::BATCH) {
			$last = $rows[array_key_last($rows)];
			$next = $last['user_id'] . ':' . $last['id'];
			if (count($byOwner) > 1) {
				unset($byOwner[(int) $last['user_id']]);
				$next = (array_key_last($byOwner) + 1) . ':';
			}
		}

		$told = 0;
		foreach ($byOwner as $owner => $files) {
			$due = [];
			$soon = false;
			foreach ($files as $file) {
				$dueAt = self::dueAt($file, $rules);
				if ($dueAt === null || $dueAt <= $now || $dueAt > $window || (int) $file['retention_warned'] === $dueAt) {
					continue;
				}
				$due[(string) $file['id']] = $dueAt;
				$soon = $soon || $dueAt <= $urgent;
			}
			if (!$soon) {
				continue;
			}
			asort($due);
			$names = array_column($files, 'original_name', 'id');
			$first = (string) array_key_first($due);
			Notifications::send($owner, 'file.expiring', [
				'subject' => (string) $names[$first],
				'by' => count($due),
				'data' => ['date' => self::dates($due)],
				'group' => 'file.expiring:' . date('Y-m-d', $due[$first]),
				'link' => filehostUrl('/panel.php?tab=myfiles'),
			]);
			self::rememberWarned($pdo, $due);
			$told++;
		}
		Database::setSetting('retention_warn_cursor', $next);
		return $told;
	}

	/**
	 * @param array<string, int> $due
	 * @return array{day: int}|array{days: list<array{0: int, 1: int}>, more: bool}
	 */
	private static function dates(array $due): array
	{
		$days = [];
		foreach ($due as $at) {
			$name = date('Y-m-d', $at);
			$days[$name] = [$days[$name][0] ?? $at, ($days[$name][1] ?? 0) + 1];
		}
		return count($due) === 1
			? ['day' => (int) reset($due)]
			: ['days' => array_slice(array_values($days), 0, self::LISTED_DATES), 'more' => count($days) > self::LISTED_DATES];
	}

	/** @param array<string, int> $due */
	private static function rememberWarned(PDO $pdo, array $due): void
	{
		$byDate = [];
		foreach ($due as $id => $at) {
			$byDate[$at][] = (string) $id;
		}
		foreach ($byDate as $at => $ids) {
			foreach (array_chunk($ids, 500) as $chunk) {
				$pdo->prepare(
					'UPDATE `' . Database::table('files') . '` SET `retention_warned` = ?
					 WHERE `id` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
				)->execute([$at, ...$chunk]);
			}
		}
	}

	/** @param array<string, mixed> $rules */
	private static function shortest(array $rules): int
	{
		$days = array_filter([
			$rules['guest']['days'],
			$rules['default']['days'],
			...array_column($rules['groups'], 'days'),
		]);
		return $days === [] ? 0 : min($days);
	}
}
