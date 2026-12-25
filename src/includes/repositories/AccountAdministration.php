<?php

final class AccountAdministration
{
	private static function isLastActiveAdmin(PDO $pdo, string $table, int $userId): bool
	{
		$stmt = $pdo->query(
			"SELECT `id` FROM `{$table}`
			 WHERE `role` = 'admin' AND `is_active` = 1 ORDER BY `id` FOR UPDATE"
		);
		$ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		return in_array($userId, $ids, true) && count($ids) <= 1;
	}

	public static function delete(int $userId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		if (UserRepository::isRootAdmin($userId)) {
			return false;
		}
		$actorId = (int) ($_SESSION['user_id'] ?? 0);
		$quarantine = $actorId > 0 && $actorId !== $userId;

		$usersTable = Database::table('users');
		$recoveryCodes = Database::table('totp_recovery_codes');
		$filesTable = Database::table('files');
		$deletionQueue = Database::table('file_deletion_queue');
		$collectionFiles = Database::table('collection_files');

		try {
			$pdo->beginTransaction();
			$lock = $pdo->prepare(
				"SELECT `id`, `role`, `is_active`, `email` FROM `{$usersTable}` WHERE `id` = ? FOR UPDATE"
			);
			$lock->execute([$userId]);
			$target = $lock->fetch(PDO::FETCH_ASSOC);
			if (!$target) {
				$pdo->rollBack();
				return false;
			}
			if ((string) $target['role'] === 'admin' && (int) $target['is_active'] === 1
				&& self::isLastActiveAdmin($pdo, $usersTable, $userId)) {
				$pdo->rollBack();
				return false;
			}

			$fileQuery = $pdo->prepare(
				"SELECT `id` FROM `{$filesTable}` WHERE `user_id` = ? FOR UPDATE"
			);
			$fileQuery->execute([$userId]);
			$fileIds = $fileQuery->fetchAll(PDO::FETCH_COLUMN);
			if ($fileIds !== []) {
				$queue = $pdo->prepare(
					"INSERT INTO `{$deletionQueue}`
					 (`file_id`, `attempts`, `next_attempt_at`, `last_error`, `created_at`)
					 VALUES (?, 0, 0, NULL, ?)
					 ON DUPLICATE KEY UPDATE
					  `next_attempt_at` = LEAST(`next_attempt_at`, VALUES(`next_attempt_at`))"
				);
				foreach ($fileIds as $fileId) {
					if ($quarantine) {
						FileDeletion::queueLockedFileRemoval(
							$pdo,
							(string) $fileId,
							'account_delete',
							'admin',
							(string) $actorId
						);
					} else {
						$queue->execute([(string) $fileId, time()]);
					}
				}
				foreach (array_chunk($fileIds, 500) as $chunk) {
					$in = implode(',', array_fill(0, count($chunk), '?'));
					$pdo->prepare(
						"DELETE FROM `{$collectionFiles}` WHERE `file_id` IN ({$in})"
					)->execute($chunk);
				}
				$deleteFiles = $pdo->prepare("DELETE FROM `{$filesTable}` WHERE `user_id` = ?");
				$deleteFiles->execute([$userId]);
				if ($deleteFiles->rowCount() !== count($fileIds)) {
					throw new RuntimeException('The locked account files changed during deletion.');
				}
			}
			AdLifecycle::releaseOwner($pdo, $userId);
			PaymentRepository::forgetBuyer($pdo, $userId);
			if (!$quarantine) {
				FileQuarantine::forgetOwner($pdo, $userId);
			}
			MailService::forgetRecipient($pdo, (string) $target['email']);
			RegistrationGuard::forgetAccount($pdo, $userId);
			BlockedFiles::forgetUser($pdo, $userId);
			AccountCredentials::revokeAuthenticationArtifacts($pdo, $userId);
			$pdo->prepare("DELETE FROM `{$recoveryCodes}` WHERE `user_id` = ?")->execute([$userId]);
			$delete = $pdo->prepare("DELETE FROM `{$usersTable}` WHERE `id` = ?");
			$delete->execute([$userId]);
			if ($delete->rowCount() !== 1) {
				$pdo->rollBack();
				return false;
			}
			$pdo->commit();
			AdBanner::processDeletionQueue(100);
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function setActive(int $id, int $active, ?int $until = null, string $reason = ''): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$active = $active === 1 ? 1 : 0;
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				"SELECT `is_active`, `role`, `banned_at` FROM `{$table}` WHERE `id` = ? FOR UPDATE"
			);
			$stmt->execute([$id]);
			$current = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$current) {
				$pdo->rollBack();
				return false;
			}
			if ($active === 0 && (string) $current['role'] === 'admin' && UserRepository::isRootAdmin($id)) {
				$pdo->rollBack();
				return false;
			}
			if ($active === 0 && (int) $current['is_active'] === 1
				&& (string) $current['role'] === 'admin'
				&& self::isLastActiveAdmin($pdo, $table, $id)) {
				$pdo->rollBack();
				return false;
			}
			$comesBack = (int) $current['is_active'] === 1 || $current['banned_at'] !== null;
			$pdo->prepare(
				"UPDATE `{$table}`
				 SET `is_active` = ?, `banned_at` = ?, `banned_until` = ?, `ban_reason` = ?,
				     `activation_token` = NULL, `activation_expires_at` = NULL
				 WHERE `id` = ?"
			)->execute($active === 1
				? [1, null, null, null, $id]
				: [0, time(), $comesBack ? $until : null, $reason !== '' ? $reason : null, $id]);
			if ((int) $current['is_active'] !== $active && !AccountCredentials::invalidateAccessInTransaction($pdo, $id)) {
				$pdo->rollBack();
				return false;
			}
			$pdo->commit();
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function adminUpdate(int $id, array $data, ?int $actorId = null): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$table = Database::table('users');

		$sets = [];
		$params = [];
		$securityChange = false;

		if (isset($data['role']) && $data['role'] !== '') {
			if (!in_array($data['role'], ['user', 'moderator', 'admin'], true)) {
				return ['success' => false, 'error' => __('api.invalid_role')];
			}
			$sets[] = '`role` = ?';
			$params[] = $data['role'];
		}

		if (isset($data['storage_limit']) && $data['storage_limit'] !== '') {
			$sets[] = '`storage_limit` = ?';
			$params[] = max(0, (int) $data['storage_limit']);
		}

		$passwordReset = !empty($data['password']);
		if ($passwordReset) {
			$passwordError = PasswordPolicy::errorMessage(PasswordPolicy::violation((string) $data['password']));
			if ($passwordError !== null) {
				return ['success' => false, 'error' => $passwordError];
			}
			$sets[] = '`password_hash` = ?';
			$params[] = PasswordPolicy::hash((string) $data['password']);
			$securityChange = true;
		}

		if ($actorId === null && PHP_SAPI !== 'cli') {
			$actorId = (int) ($_SESSION['user_id'] ?? 0);
		}

		try {
			$pdo->beginTransaction();
			$target = $pdo->prepare(
				"SELECT `role`, `is_active`, `staff_group_id`
				 FROM `{$table}` WHERE `id` = ? FOR UPDATE"
			);
			$target->execute([$id]);
			$current = $target->fetch(PDO::FETCH_ASSOC);
			if (!$current) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.user_not_found')];
			}
			if ($passwordReset && $actorId !== null && $actorId !== $id
				&& (string) $current['role'] === 'admin'
				&& (UserRepository::isRootAdmin($id) || !UserRepository::isRootAdmin($actorId))) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.admin_password_owner_only')];
			}
			if (isset($data['role']) && $data['role'] !== 'admin'
				&& (string) $current['role'] === 'admin' && UserRepository::isRootAdmin($id)) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.root_admin_access_protected')];
			}
			if (isset($data['role']) && $data['role'] !== '' && $data['role'] !== 'admin'
				&& (string) $current['role'] === 'admin'
				&& $actorId !== null && $actorId !== $id && !UserRepository::isRootAdmin($actorId)) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.admin_role_owner_only')];
			}
			if (isset($data['role']) && $data['role'] !== 'admin'
				&& (string) $current['role'] === 'admin' && (int) $current['is_active'] === 1
				&& self::isLastActiveAdmin($pdo, $table, $id)) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.last_admin_protected')];
			}
			if (isset($data['role']) && $data['role'] !== ''
				&& (string) $data['role'] !== (string) $current['role']) {
				$securityChange = true;
			}

			$targetRole = isset($data['role']) && $data['role'] !== ''
				? (string) $data['role']
				: (string) $current['role'];
			if ((string) $current['role'] === 'moderator' && $targetRole !== 'moderator') {
				$sets[] = '`group_changed_at` = ?';
				$params[] = time();
			}
			if ($targetRole === 'moderator') {
				$group = $pdo->query(
					"SELECT `id` FROM `" . Database::table('groups') . "`
					 WHERE `slug` = 'moderator' AND `is_system` = 1 LIMIT 1 FOR UPDATE"
				);
				$staffGroupId = (int) $group->fetchColumn();
				if ($staffGroupId <= 0) {
					$pdo->rollBack();
					return ['success' => false, 'error' => __('api.moderator_group_missing')];
				}
				$sets[] = '`staff_group_id` = ?';
				$params[] = $staffGroupId;
				if ((int) ($current['staff_group_id'] ?? 0) !== $staffGroupId) {
					$securityChange = true;
				}
			} elseif ($current['staff_group_id'] !== null) {
				$sets[] = '`staff_group_id` = NULL';
				$securityChange = true;
			}

			if (!$sets) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.no_changes')];
			}
			$params[] = $id;
			$stmt = $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE `id` = ?");
			$stmt->execute($params);
			if ($stmt->rowCount() !== 1) {
				$exists = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE `id` = ?");
				$exists->execute([$id]);
				if (!$exists->fetchColumn()) {
					$pdo->rollBack();
					return ['success' => false, 'error' => __('api.user_not_found')];
				}
			}
			if ($securityChange && !AccountCredentials::invalidateAccessInTransaction($pdo, $id)) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.revoke_access_failed')];
			}
			if ($passwordReset) {
				WebhookRepository::removeAllForUserInTransaction($pdo, $id);
			}
			$pdo->commit();
			if ($passwordReset && $actorId !== $id) {
				Notifications::send($id, 'security.password_admin', [
					'link' => defined('APP_URL') ? APP_URL . '/panel.php?tab=user' : '',
				]);
			}
			return ['success' => true];
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => __('api.user_save_failed')];
		}
	}
}
