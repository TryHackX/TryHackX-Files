<?php

final class GroupRepository
{
	private const LIMIT_FIELDS = [
		'max_file_size_mb', 'max_files_per_session', 'storage_quota_mb',
		'limit_upload', 'limit_download', 'concurrent_downloads', 'concurrent_connections_per_file',
		'transfer_quota_bytes',
	];

	public const RETENTION_NEVER = -1;

	private const SETTING_MIRROR = [
		'guest' => [
			'max_file_size_mb'                => 'guest_max_file_size_mb',
			'max_files_per_session'           => 'guest_max_files',
			'limit_upload'                    => 'limit_upload_guest',
			'limit_download'                  => 'limit_download_guest',
			'concurrent_downloads'            => 'concurrent_downloads_guest',
			'concurrent_connections_per_file' => 'concurrent_connections_file_guest',
		],
		'user' => [
			'max_file_size_mb'                => 'user_max_file_size_mb',
			'max_files_per_session'           => 'user_max_files',
			'limit_upload'                    => 'limit_upload_user',
			'limit_download'                  => 'limit_download_user',
			'concurrent_downloads'            => 'concurrent_downloads_user',
			'concurrent_connections_per_file' => 'concurrent_connections_file_user',
		],
	];

	public static function all(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$g = Database::table('groups');
		$u = Database::table('users');
		try {
			$sql = "SELECT g.*,
					 (SELECT COUNT(*) FROM `{$u}` uu WHERE uu.group_id = g.id) AS members,
					 (SELECT COUNT(*) FROM `{$u}` su
					  WHERE su.staff_group_id = g.id AND su.role = 'moderator') AS staff_members
					FROM `{$g}` g
					ORDER BY (g.`slug` = 'guest') DESC, (g.`slug` = 'user') DESC,
					         (g.`slug` = 'moderator') DESC, g.`is_default` DESC, g.`name` ASC";
			return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function getById(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('groups') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function getBySlug(string $slug): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('groups') . "` WHERE `slug` = ?");
			$stmt->execute([$slug]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function getDefault(): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$g = Database::table('groups');
		try {
			$row = $pdo->query("SELECT * FROM `{$g}` WHERE `is_default` = 1 AND (`slug` IS NULL OR `slug` NOT IN ('guest', 'moderator')) ORDER BY `id` ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				$row = $pdo->query("SELECT * FROM `{$g}` WHERE (`slug` IS NULL OR `slug` NOT IN ('guest', 'moderator')) ORDER BY `id` ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
			}
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	// A plan that has run out is dropped here, on the next read, so nothing has to run on a schedule.
	public static function forUser(int $userId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$users = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT `group_id`, `group_expires_at` FROM `{$users}` WHERE `id` = ?");
			$stmt->execute([$userId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			$gid = $row['group_id'] ?? null;
			$expires = isset($row['group_expires_at']) ? (int) $row['group_expires_at'] : 0;

			if ($gid && $expires > 0 && $expires <= time()) {
				$clear = $pdo->prepare(
					"UPDATE `{$users}`
					 SET `group_id` = NULL, `group_expires_at` = NULL, `group_changed_at` = ?,
					     `group_payment_ext_order_id` = NULL
					 WHERE `id` = ? AND `group_id` = ? AND `group_expires_at` = ?"
				);
				$clear->execute([time(), $userId, (int) $gid, $expires]);
				if ($clear->rowCount() === 1) {
					Database::logAudit('plan_expired', 'user #' . $userId . ', group #' . (int) $gid, $userId);
					$expiredGroup = self::getById((int) $gid);
					Notifications::send($userId, 'plan.expired', [
						'subject' => (string) ($expiredGroup['name'] ?? ''),
						'group' => 'plan.expired:' . $expires,
						'once' => true,
						'link' => filehostUrl('/premium'),
					]);
					$gid = null;
				} else {
					$stmt->execute([$userId]);
					$fresh = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
					$gid = $fresh['group_id'] ?? null;
				}
			}

			if ($gid) {
				$grp = self::getById((int) $gid);
				if ($grp && !in_array(($grp['slug'] ?? null), ['guest', 'moderator'], true)) {
					return $grp;
				}
			}
			return self::getDefault();
		} catch (PDOException $e) {
			return self::getDefault();
		}
	}

	public static function staffForUser(int $userId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$users = Database::table('users');
		$groups = Database::table('groups');
		try {
			$stmt = $pdo->prepare(
				"SELECT g.* FROM `{$users}` u
				 JOIN `{$groups}` g ON g.`id` = u.`staff_group_id`
				  AND g.`slug` = 'moderator' AND g.`is_system` = 1
				 WHERE u.`id` = ? AND u.`role` = 'moderator'
				 LIMIT 1"
			);
			$stmt->execute([$userId]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	private static function betterUnlimitedLimit(int $primary, int $staff): int
	{
		if ($primary <= 0 || $staff <= 0) {
			return 0;
		}
		return max($primary, $staff);
	}

	private static function periodSeconds(string $period): int
	{
		return [
			'day' => 86400,
			'week' => 7 * 86400,
			'month' => 30 * 86400,
			'year' => 365 * 86400,
		][$period] ?? (7 * 86400);
	}

	public static function mergeLimits(?array $primary, ?array $staff): ?array
	{
		if (!$primary) {
			return $staff;
		}
		if (!$staff) {
			return $primary;
		}

		$effective = $primary;
		foreach (self::LIMIT_FIELDS as $field) {
			if ($field === 'transfer_quota_bytes') {
				continue;
			}
			$inherited = $field === 'max_files_per_session' ? self::filesPerSessionFor(null, true) : 0;
			$effective[$field] = self::betterUnlimitedLimit(
				max(0, (int) ($primary[$field] ?? 0)) ?: $inherited,
				max(0, (int) ($staff[$field] ?? 0)) ?: $inherited
			);
		}

		$primaryTransfer = max(0, (int) ($primary['transfer_quota_bytes'] ?? 0));
		$staffTransfer = max(0, (int) ($staff['transfer_quota_bytes'] ?? 0));
		$primaryPeriod = (string) ($primary['transfer_quota_period'] ?? 'week');
		$staffPeriod = (string) ($staff['transfer_quota_period'] ?? 'week');
		if ($primaryTransfer <= 0 || $staffTransfer <= 0) {
			$effective['transfer_quota_bytes'] = 0;
			$effective['transfer_quota_period'] = $primaryTransfer <= 0 ? $primaryPeriod : $staffPeriod;
		} elseif (($staffTransfer / self::periodSeconds($staffPeriod))
			> ($primaryTransfer / self::periodSeconds($primaryPeriod))) {
			$effective['transfer_quota_bytes'] = $staffTransfer;
			$effective['transfer_quota_period'] = $staffPeriod;
		} else {
			$effective['transfer_quota_bytes'] = $primaryTransfer;
			$effective['transfer_quota_period'] = $primaryPeriod;
		}

		$primaryRetention = self::retentionDays($primary);
		$staffRetention = self::retentionDays($staff);
		$effective['auto_delete_days'] = ($primaryRetention <= 0 || $staffRetention <= 0)
			? self::RETENTION_NEVER
			: max($primaryRetention, $staffRetention);
		$effective['limit_sources'] = array_values(array_filter([
			isset($primary['id']) ? (int) $primary['id'] : null,
			isset($staff['id']) ? (int) $staff['id'] : null,
		]));
		return $effective;
	}

	public static function effectiveForUser(int $userId): ?array
	{
		return self::mergeLimits(self::forUser($userId), self::staffForUser($userId));
	}

	public static function filesPerSessionFor(?array $group, bool $signedIn): int
	{
		$own = max(0, (int) ($group['max_files_per_session'] ?? 0));
		if ($own > 0) {
			return $own;
		}
		return max(0, (int) Database::getSetting(
			$signedIn ? 'recaptcha_max_files_per_session_auth' : 'recaptcha_max_files_per_session_guest',
			0
		));
	}

	public static function maxFileSizeMb(?array $group): int
	{
		$site = max(1, (int) Database::getSetting('system_max_file_size_mb', 5120));
		$own = max(0, (int) ($group['max_file_size_mb'] ?? 0));
		return $own > 0 ? min($own, $site) : $site;
	}

	public static function filesPerSession(?int $userId): int
	{
		if ($userId !== null && $userId > 0) {
			return self::filesPerSessionFor(self::effectiveForUser($userId), true);
		}
		return self::filesPerSessionFor(self::getBySlug('guest'), false);
	}

	public static function save(?int $id, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$g = Database::table('groups');

		$name = trim($data['name'] ?? '');
		if ($name === '' || mb_strlen($name) > 50) {
			return ['success' => false, 'error' => __('api.group_bad_name')];
		}

		$existing = $id ? self::getById($id) : null;
		if ($id && !$existing) {
			return ['success' => false, 'error' => __('api.group_missing')];
		}

		$v = [];
		foreach (self::LIMIT_FIELDS as $f) {
			$v[$f] = max(0, (int) ($data[$f] ?? 0));
		}
		$quotaPeriod = (string) ($data['transfer_quota_period'] ?? 'week');
		if (!in_array($quotaPeriod, ['day', 'week', 'month', 'year'], true)) {
			$quotaPeriod = 'week';
		}

		$retention = (int) ($data['auto_delete_days'] ?? 0);
		$retention = $retention < 0 ? self::RETENTION_NEVER : min($retention, 36500);

		$systemMax = (int) Database::getSetting('system_max_file_size_mb', 5120);
		if ($v['max_file_size_mb'] > $systemMax) {
			return ['success' => false, 'error' => __('api.group_over_system', ['system' => $systemMax])];
		}

		$isDefault = !empty($data['is_default']) ? 1 : 0;
		$formerDefault = $isDefault ? self::getDefault() : null;

		$perms = $data['permissions'] ?? [];
		if (is_string($perms)) {
			$perms = explode(',', $perms);
		}
		$isGuest = ($existing['slug'] ?? null) === 'guest';
		$isModerator = ($existing['slug'] ?? null) === 'moderator';
		if ($isModerator) {
			$isDefault = 0;
		}
		$permissions = $isGuest ? '' : Permissions::serialize((array) $perms);

		try {
			$stmt = $pdo->prepare("SELECT `id` FROM `{$g}` WHERE `name` = ? AND `id` <> ?");
			$stmt->execute([$name, $id ?? 0]);
			if ($stmt->fetch()) {
				return ['success' => false, 'error' => __('api.group_dup_name')];
			}

			if ($id) {
				$sql = "UPDATE `{$g}` SET `name`=?, `max_file_size_mb`=?, `max_files_per_session`=?, `storage_quota_mb`=?,
						`limit_upload`=?, `limit_download`=?, `concurrent_downloads`=?, `concurrent_connections_per_file`=?,
						`transfer_quota_bytes`=?, `transfer_quota_period`=?,
						`auto_delete_days`=?, `retention_since`=?, `permissions`=? WHERE `id`=?";
				$pdo->prepare($sql)->execute([
					$name, $v['max_file_size_mb'], $v['max_files_per_session'], $v['storage_quota_mb'],
					$v['limit_upload'], $v['limit_download'], $v['concurrent_downloads'], $v['concurrent_connections_per_file'],
					$v['transfer_quota_bytes'], $quotaPeriod, $retention,
					self::retentionSince($existing, $retention), $permissions, $id,
				]);
				$gid = $id;
			} else {
				$sql = "INSERT INTO `{$g}`
						(`name`,`max_file_size_mb`,`max_files_per_session`,`storage_quota_mb`,`limit_upload`,`limit_download`,`concurrent_downloads`,`concurrent_connections_per_file`,`transfer_quota_bytes`,`transfer_quota_period`,`auto_delete_days`,`permissions`,`is_default`,`created_at`)
						VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)";
				$pdo->prepare($sql)->execute([
					$name, $v['max_file_size_mb'], $v['max_files_per_session'], $v['storage_quota_mb'],
					$v['limit_upload'], $v['limit_download'], $v['concurrent_downloads'], $v['concurrent_connections_per_file'],
					$v['transfer_quota_bytes'], $quotaPeriod, $retention, $permissions, time(),
				]);
				$gid = (int) $pdo->lastInsertId();
			}

			if ($isDefault && !$isGuest && !$isModerator) {
				$pdo->prepare("UPDATE `{$g}` SET `is_default` = IF(`id` = ?, 1, 0) WHERE `slug` IS NULL OR `slug` NOT IN ('guest', 'moderator')")->execute([$gid]);
				if ((int) ($formerDefault['id'] ?? 0) !== $gid
					&& Retention::tightened(self::retentionDays($formerDefault), self::retentionDays(['auto_delete_days' => $retention]))) {
					$pdo->prepare("UPDATE `{$g}` SET `retention_since` = ? WHERE `id` = ?")->execute([time(), $gid]);
				}
			}

			if (!empty($existing['slug'])) {
				self::syncSystemSettings((string) $existing['slug'], $v);
			}

			return ['success' => true, 'id' => $gid];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.group_save_failed')];
		}
	}

	private static function syncSystemSettings(string $slug, array $limits): void
	{
		$map = self::SETTING_MIRROR[$slug] ?? null;
		if (!$map) {
			return;
		}
		foreach ($map as $column => $settingKey) {
			Database::setSetting($settingKey, (int) ($limits[$column] ?? 0));
		}
		Database::invalidateSettingsCache();
	}

	/** @return list<int> */
	public static function paidMembers(int $id): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$stmt = $pdo->prepare('SELECT `id` FROM `' . Database::table('users') . '` WHERE `group_id` = ? AND `group_expires_at` > ?');
		$stmt->execute([$id, time()]);
		return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	public static function deletionRefusal(?array $group): ?string
	{
		if (!$group) {
			return __('api.group_missing');
		}
		if ((int) ($group['is_system'] ?? 0) === 1) {
			return __('api.group_system_locked');
		}
		if ((int) $group['is_default'] === 1) {
			return __('api.group_default_locked');
		}
		$pdo = Database::getInstance();
		$id = (int) $group['id'];
		$sold = $pdo->prepare('SELECT `name` FROM `' . Database::table('plans') . '` WHERE `group_id` = ? AND `enabled` = 1 ORDER BY `id`');
		$sold->execute([$id]);
		$plans = $sold->fetchAll(PDO::FETCH_COLUMN);
		if ($plans !== []) {
			return __('api.group_sold', ['plans' => implode(', ', $plans)]);
		}
		$inFlight = $pdo->prepare(
			"SELECT 1 FROM `" . Database::table('payments') . "` pay
			 LEFT JOIN `" . Database::table('plans') . "` pl ON pl.`id` = pay.`plan_id`
			 WHERE pay.`granted_at` IS NULL AND pay.`status` IN (?, ?, ?)
			   AND (pl.`group_id` = ?
			        OR JSON_UNQUOTE(JSON_EXTRACT(pay.`product_snapshot`, '$.product.group_id')) = ?)
			 LIMIT 1"
		);
		$inFlight->execute([
			PaymentRepository::NEW,
			PaymentRepository::PENDING,
			PaymentRepository::PROCESSING,
			$id,
			(string) $id,
		]);
		return $inFlight->fetchColumn() ? __('api.group_has_pending_payments') : null;
	}

	/** @return array{success: bool, error?: string, paid_members?: list<int>} */
	public static function delete(int $id): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$g = Database::table('groups');
		$u = Database::table('users');
		try {
			$ownsTransaction = !$pdo->inTransaction();
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$lock = $pdo->prepare("SELECT * FROM `{$g}` WHERE `id` = ? FOR UPDATE");
			$lock->execute([$id]);
			$refusal = self::deletionRefusal($lock->fetch(PDO::FETCH_ASSOC) ?: null);
			if ($refusal !== null) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return ['success' => false, 'error' => $refusal];
			}
			$paid = self::paidMembers($id);
			$pdo->prepare(
				"UPDATE `{$u}`
				 SET `group_id` = NULL, `group_expires_at` = NULL, `group_changed_at` = ?,
				     `group_payment_ext_order_id` = NULL
				 WHERE `group_id` = ?"
			)->execute([time(), $id]);
			$pdo->prepare(
				"UPDATE `{$u}` SET `staff_group_id` = NULL WHERE `staff_group_id` = ?"
			)->execute([$id]);
			$pdo->prepare("DELETE FROM `{$g}` WHERE `id` = ?")->execute([$id]);
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return ['success' => true, 'paid_members' => $paid];
		} catch (Throwable $e) {
			if (isset($ownsTransaction) && $ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => __('api.group_delete_failed')];
		}
	}

	// Only a real change moves group_changed_at, because retention counts from it.
	public static function assignUser(int $userId, ?int $groupId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$ownsTransaction = !$pdo->inTransaction();
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			if ($groupId !== null) {
				$groups = Database::table('groups');
				$groupStmt = $pdo->prepare("SELECT `id`, `slug` FROM `{$groups}` WHERE `id` = ? FOR UPDATE");
				$groupStmt->execute([$groupId]);
				$grp = $groupStmt->fetch(PDO::FETCH_ASSOC);
				if (!$grp || in_array(($grp['slug'] ?? null), ['guest', 'moderator'], true)) {
					if ($ownsTransaction) {
						$pdo->rollBack();
					}
					return false;
				}
			}
			$users = Database::table('users');
			$stmt = $pdo->prepare(
				"SELECT `group_id`, `group_expires_at`, `group_payment_ext_order_id`
				 FROM `{$users}` WHERE `id` = ? FOR UPDATE"
			);
			$stmt->execute([$userId]);
			$current = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$current) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return false;
			}
			$before = $current['group_id'] === null ? null : (int) $current['group_id'];

			if ($before === $groupId
				&& $current['group_expires_at'] === null
				&& $current['group_payment_ext_order_id'] === null) {
				if ($ownsTransaction) {
					$pdo->commit();
				}
				return true;
			}
			if ($before === $groupId) {
				$pdo->prepare(
					"UPDATE `{$users}` SET `group_expires_at` = NULL,
					 `group_payment_ext_order_id` = NULL WHERE `id` = ?"
				)->execute([$userId]);
			} else {
				$pdo->prepare(
					"UPDATE `{$users}`
					 SET `group_id` = ?, `group_expires_at` = NULL, `group_changed_at` = ?,
					     `group_payment_ext_order_id` = NULL
					 WHERE `id` = ?"
				)->execute([$groupId, time(), $userId]);
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return true;
		} catch (Throwable $e) {
			if (isset($ownsTransaction) && $ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	private static function retentionSince(array $group, int $newDays): ?int
	{
		if (Retention::tightened(self::retentionDays($group), self::retentionDays(['auto_delete_days' => $newDays]))) {
			return time();
		}
		return isset($group['retention_since']) ? (int) $group['retention_since'] : null;
	}

	public static function retentionDays(?array $group): int
	{
		$raw = (int) ($group['auto_delete_days'] ?? 0);
		if ($raw === self::RETENTION_NEVER) {
			return 0;
		}
		if ($raw > 0) {
			return $raw;
		}
		return max(0, (int) Database::getSetting('auto_delete_days', 0));
	}
}
