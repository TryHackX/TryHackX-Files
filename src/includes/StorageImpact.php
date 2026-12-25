<?php

final class StorageImpact
{
	private const RULE_KEYS = ['auto_delete_days', 'system_max_file_size_mb', 'storage_enforce', 'storage_enforce_file_size', 'storage_grace_days'];

	/**
	 * @param list<string> $sentences
	 * @return array{title: string, text: string, button: string}|null
	 */
	public static function question(array $sentences): ?array
	{
		return $sentences === [] ? null : [
			'title' => __('panel.impact.title'),
			'text' => implode(' ', $sentences),
			'button' => __('panel.impact.save'),
		];
	}

	/**
	 * @param array<string, mixed> $values
	 * @return list<string>
	 */
	public static function ofSettings(array $values): array
	{
		$before = self::current();
		$after = $before;
		$after['settings'] = array_intersect_key($values, $before['settings']) + $before['settings'];
		return self::compare($before, $after);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return list<string>
	 */
	public static function ofGroup(?int $id, array $input): array
	{
		$before = self::current();
		$after = $before;
		$row = ['id' => $id ?? -1, 'slug' => null, ...($id !== null ? $before['groups'][$id] ?? [] : [])];
		foreach (['max_file_size_mb', 'storage_quota_mb'] as $field) {
			$row[$field] = max(0, (int) ($input[$field] ?? 0));
		}
		$row['auto_delete_days'] = max(GroupRepository::RETENTION_NEVER, (int) ($input['auto_delete_days'] ?? 0));
		if (!empty($input['is_default']) && !in_array($row['slug'], ['guest', 'moderator'], true)) {
			foreach ($after['groups'] as &$group) {
				$group['is_default'] = 0;
			}
			unset($group);
			$row['is_default'] = 1;
		}
		$after['groups'][(int) $row['id']] = $row;
		return self::compare($before, $after);
	}

	/** @return list<string> */
	public static function ofMove(int $userId, ?int $groupId): array
	{
		$state = self::current();
		return self::compare($state, $state, static fn(array $account): array => ['group_id' => $groupId] + $account, $userId);
	}

	/** @return list<string> */
	public static function ofGroupRemoval(int $id): array
	{
		$before = self::current();
		$after = $before;
		unset($after['groups'][$id]);
		return self::compare($before, $after);
	}

	/** @return array{groups: array<int, array<string, mixed>>, settings: array<string, mixed>} */
	private static function current(): array
	{
		$defaults = ['auto_delete_days' => 0, 'system_max_file_size_mb' => 5120, 'storage_enforce' => 1, 'storage_grace_days' => 15];
		$settings = [];
		foreach (self::RULE_KEYS as $key) {
			$settings[$key] = Database::getSetting($key, $defaults[$key] ?? 0);
		}
		return ['groups' => array_column(Database::getGroups(), null, 'id'), 'settings' => $settings];
	}

	/**
	 * @param array{groups: array<int, array<string, mixed>>, settings: array<string, mixed>} $before
	 * @param array{groups: array<int, array<string, mixed>>, settings: array<string, mixed>} $after
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $moved
	 * @return list<string>
	 */
	private static function compare(array $before, array $after, ?callable $moved = null, ?int $userId = null): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$files = Database::table('files');
		$stmt = $pdo->prepare(
			"SELECT t.*, u.`group_id`, u.`role`, u.`storage_limit`
			 FROM (SELECT `user_id`, COUNT(*) AS `files`, SUM(`size`) AS `bytes` FROM `{$files}`"
				. ($userId !== null ? ' WHERE `user_id` = ?' : '') . " GROUP BY `user_id`) t
			 LEFT JOIN `" . Database::table('users') . "` u ON u.`id` = t.`user_id`"
		);
		$stmt->execute($userId !== null ? [$userId] : []);
		$accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$rulesBefore = Retention::rules(array_values($before['groups']), (int) $before['settings']['auto_delete_days']);
		$rulesAfter = Retention::rules(array_values($after['groups']), (int) $after['settings']['auto_delete_days']);
		$ageing = [];
		$overQuota = 0;
		$largest = [];
		foreach ($accounts as $account) {
			$later = $moved === null ? $account : $moved($account);
			$days = Retention::ruleFor($later, $rulesAfter)['days'];
			if (Retention::tightened(Retention::ruleFor($account, $rulesBefore)['days'], $days)) {
				$ageing[$days] ??= ['files' => 0, 'bytes' => 0, 'accounts' => 0];
				$ageing[$days]['files'] += (int) $account['files'];
				$ageing[$days]['bytes'] += (int) $account['bytes'];
				$ageing[$days]['accounts'] += $account['user_id'] === null ? 0 : 1;
			}
			if ($account['user_id'] === null || (int) $after['settings']['storage_enforce'] !== 1) {
				continue;
			}
			$old = self::limits($account, $before);
			$new = self::limits($later, $after);
			$used = (int) $account['bytes'];
			if ($new['quota'] > 0 && $used > $new['quota'] && ($old['quota'] === 0 || $used <= $old['quota'])) {
				$overQuota++;
			}
			if ($new['file'] > 0 && ($old['file'] === 0 || $new['file'] < $old['file'])) {
				$largest[(int) $account['user_id']] = [$new['file'], $old['file']];
			}
		}

		ksort($ageing);
		$grace = ['time' => Lang::days((int) $after['settings']['storage_grace_days'])];
		$sentences = [];
		foreach ($ageing as $days => $sum) {
			$sentences[] = __('panel.impact.retention', [
				'time' => Lang::days((int) $days), 'files' => $sum['files'], 'size' => formatSize($sum['bytes']), 'accounts' => $sum['accounts'],
			]);
		}
		if ($overQuota > 0) {
			$sentences[] = __('panel.impact.quota', ['accounts' => $overQuota] + $grace);
		}
		$large = self::tooLarge($pdo, $largest);
		if ($large['files'] > 0) {
			$sentences[] = __('panel.impact.large_files', [
				'files' => $large['files'], 'size' => formatSize($large['bytes']), 'accounts' => $large['accounts'],
			] + $grace);
		}
		return $sentences;
	}

	/**
	 * @param array<string, mixed> $account
	 * @param array{groups: array<int, array<string, mixed>>, settings: array<string, mixed>} $state
	 * @return array{quota: int, file: int}
	 */
	private static function limits(array $account, array $state): array
	{
		$default = $moderator = null;
		foreach ($state['groups'] as $group) {
			if ((int) ($group['is_default'] ?? 0) === 1) {
				$default = $group;
			}
			if (($group['slug'] ?? null) === 'moderator') {
				$moderator = $group;
			}
		}
		$group = GroupRepository::mergeLimits(
			$state['groups'][(int) $account['group_id']] ?? $default,
			$account['role'] === 'moderator' ? $moderator : null
		) ?? [];
		$quota = (int) $account['storage_limit'];
		$file = (int) ($group['max_file_size_mb'] ?? 0) ?: (int) $state['settings']['system_max_file_size_mb'];
		return [
			'quota' => $quota > 0 ? $quota : (int) ($group['storage_quota_mb'] ?? 0) * 1048576,
			'file' => (int) $state['settings']['storage_enforce_file_size'] === 1 ? $file * 1048576 : 0,
		];
	}

	/**
	 * @param array<int, array{0: int, 1: int}> $largest
	 * @return array{files: int, bytes: int, accounts: int}
	 */
	private static function tooLarge(PDO $pdo, array $largest): array
	{
		$sum = ['files' => 0, 'bytes' => 0, 'accounts' => 0];
		if ($largest === []) {
			return $sum;
		}
		$stmt = $pdo->prepare(
			'SELECT `user_id`, `size` FROM `' . Database::table('files') . '` WHERE `size` > ? AND `user_id` IS NOT NULL'
		);
		$stmt->execute([min(array_column($largest, 0))]);
		$accounts = [];
		while ($file = $stmt->fetch(PDO::FETCH_ASSOC)) {
			[$new, $old] = $largest[(int) $file['user_id']] ?? [0, 0];
			if ($new > 0 && (int) $file['size'] > $new && ($old === 0 || (int) $file['size'] <= $old)) {
				$sum['files']++;
				$sum['bytes'] += (int) $file['size'];
				$accounts[(int) $file['user_id']] = true;
			}
		}
		$sum['accounts'] = count($accounts);
		return $sum;
	}
}
