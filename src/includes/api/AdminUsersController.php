<?php

final class AdminUsersController
{
	public static function handleAdminUsers()
	{
		$page = requestedPage();

		$sortBy = $_GET['sort_by'] ?? 'created_at';
		$order = $_GET['order'] ?? 'desc';
		$sorts = [];
		$decodedSorts = json_decode((string) ($_GET['sorts'] ?? ''), true);
		if (is_array($decodedSorts)) {
			foreach (array_slice($decodedSorts, 0, 5) as $item) {
				$key = (string) ($item['key'] ?? '');
				if (!in_array($key, ['username', 'email', 'created_at', 'storage_used', 'files_count', 'role', 'is_active'], true)
					|| isset($sorts[$key])) {
					continue;
				}
				$sorts[$key] = strtoupper((string) ($item['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
			}
		}

		$limit = 20;
		$search = is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 100) : '';
		$result = UserRepository::all($page, $limit, $sortBy, $order, $sorts, $search);
		$paidAds = AdRepository::paidCounts(array_map(static fn(array $user): int => (int) $user['id'], $result['users']));
		$result['users'] = array_map(static fn(array $user): array => $user + ['paid_ads' => $paidAds[(int) $user['id']] ?? 0], $result['users']);

		sendCachedJson([
			'success' => true,
			'users' => $result['users'],
			'total' => $result['total'],
			'rootId' => Database::rootAdminId(),
		]);
	}

	public static function handleAdminCreateUser()
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			throw new Exception('Database error');
		}

		$data = json_decode(file_get_contents('php://input'), true);
		$data = is_array($data) ? $data : [];
		$username = trim(is_string($data['username'] ?? null) ? $data['username'] : '');
		$email = trim(is_string($data['email'] ?? null) ? $data['email'] : '');
		$password = is_string($data['password'] ?? null) ? $data['password'] : '';
		$role = $data['role'] ?? 'user';
		$autoActivate = $data['auto_activate'] ?? false;

		if (!$username || !$email || !$password) {
			echo json_encode(['success' => false, 'error' => __('api.all_fields_required')]);
			return;
		}
		if (mb_strlen($username) < InputLimits::usernameMin()) {
			echo json_encode(['success' => false, 'error' => __('api.username_short_configured', ['min' => InputLimits::usernameMin()])]);
			return;
		}
		if (!InputLimits::validUsername($username)) {
			echo json_encode(['success' => false, 'error' => InputLimits::usernameRule()]);
			return;
		}
		if (!InputLimits::validEmail($email)) {
			echo json_encode(['success' => false, 'error' => __('api.email_invalid')]);
			return;
		}
		$passwordError = PasswordPolicy::errorMessage(PasswordPolicy::violation($password));
		if ($passwordError !== null) {
			echo json_encode(['success' => false, 'error' => $passwordError]);
			return;
		}
		if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.invalid_role')]);
			return;
		}

		$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		$table = $prefix . 'users';

		$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE username = ? OR email = ?");
		$stmt->execute([$username, $email]);
		if ($stmt->fetch()) {
			echo json_encode(['success' => false, 'error' => __('api.user_exists')]);
			return;
		}

		$hash = PasswordPolicy::hash($password);
		$isActive = $autoActivate ? 1 : 0;
		$staffGroupId = null;
		if ($role === 'moderator') {
			$moderatorGroup = GroupRepository::getBySlug('moderator');
			if (!$moderatorGroup || (int) ($moderatorGroup['is_system'] ?? 0) !== 1) {
				http_response_code(503);
				echo json_encode(['success' => false, 'error' => __('api.moderator_group_missing')]);
				return;
			}
			$staffGroupId = (int) $moderatorGroup['id'];
		}

		$stmt = $pdo->prepare("INSERT INTO `{$table}`
			(username, email, password_hash, role, staff_group_id, is_active, storage_limit, created_at)
			VALUES (?, ?, ?, ?, ?, ?, 0, ?)");
		$stmt->execute([
			$username, $email, $hash, $role, $staffGroupId, $isActive, time(),
		]);
		$createdId = (int) $pdo->lastInsertId();
		Database::logAudit(
			'user_created',
			"user #{$createdId} {$username}, role {$role}" . ($isActive ? '' : ', not activated')
		);

		echo json_encode(['success' => true]);
	}

	public static function handleAdminUserAction()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$userId = (int) ($input['user_id'] ?? 0);
		$action = $input['action'] ?? '';

		if (!$userId || !$action) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id_or_action')]);
			return;
		}
		if (
			in_array($action, ['deactivate', 'ban_advanced', 'delete', 'clean'], true)
			&& !requireRecentAuthentication()
		) {
			return;
		}

		if (in_array($action, ['deactivate', 'ban_advanced', 'delete'], true)
			&& Database::isRootAdmin($userId)) {
			$errorKey = $action === 'delete'
				? 'api.root_admin_protected'
				: 'api.root_admin_access_protected';
			echo json_encode(['success' => false, 'error' => __($errorKey)]);
			return;
		}
		if ($action === 'clean' && Database::isRootAdmin($userId) && (int) $_SESSION['user_id'] !== $userId) {
			echo json_encode(['success' => false, 'error' => __('api.root_admin_files_protected')]);
			return;
		}
		$user = Database::getUserById($userId);
		if (!$user) {
			echo json_encode(['success' => false, 'error' => __('api.user_not_found')]);
			return;
		}

		$answer = [];
		$note = '';
		switch ($action) {
			case 'activate':
				$result = Database::updateUserStatus($userId, 1);
				if ($result) {
					AccountRegistration::announceEnabled($user);
					$answer['lifted'] = BanRepository::liftForAccount($userId, (string) $user['username'], (string) $user['email']);
					$note = $answer['lifted'] !== [] ? ', lifted: ' . self::describeBans($answer['lifted']) : '';
				}
				break;

			case 'deactivate':
				$result = Database::updateUserStatus($userId, 0);
				break;

			case 'ban_advanced':
				$options = is_array($input['ban_options'] ?? null) ? $input['ban_options'] : [];
				$reason = self::banReason($options['reason'] ?? '');
				$until = self::banDeadline($options['expires_in'] ?? 0);
				$result = Database::updateUserStatus($userId, 0, $until, $reason);
				if ($result) {
					$answer = self::banTraces($user, $options, $until, $reason);
					$answer['until'] = Database::getUserById($userId)['banned_until'] ?? null;
					$note = ($answer['until'] !== null ? ' until ' . date('Y-m-d H:i', (int) $answer['until']) : ' for good')
						. ($answer['applied'] !== [] ? ', with: ' . self::describeBans($answer['applied']) : '')
						. ($reason !== '' ? ', reason: ' . $reason : '');
				}
				break;

			case 'delete':
				$result = Database::deleteUser($userId);
				break;

			case 'clean':
				$note = ', files: ' . (int) (Database::getUserStats($userId)['files_count'] ?? 0);
				FileDeletion::deleteAllUserFiles($userId);
				$result = (int) (Database::getUserStats($userId)['files_count'] ?? 1) === 0;
				break;

			default:
				echo json_encode(['success' => false, 'error' => __('api.unknown_action')]);
				return;
		}

		if ($result) {
			Database::logAudit('user_action', "$action on user #$userId {$user['username']}$note");
			echo json_encode(['success' => true] + $answer);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.action_failed')]);
		}
	}

	private static function banReason(mixed $reason): string
	{
		return mb_substr(trim(is_string($reason) ? $reason : ''), 0, InputLimits::SHORT_TEXT_MAX);
	}

	private static function banDeadline(mixed $seconds): ?int
	{
		$seconds = is_numeric($seconds) ? (int) $seconds : 0;
		return $seconds > 0 ? time() + min($seconds, BanRepository::LONGEST_SECONDS) : null;
	}

	/** @param list<array{type: string, value: string}> $bans */
	private static function describeBans(array $bans): string
	{
		return implode(', ', array_map(static fn(array $ban): string => $ban['type'] . ' ' . $ban['value'], $bans));
	}

	/** @return array{applied: list<array{type: string, value: string}>, skipped: list<array{type: string, why: string}>} */
	private static function banTraces(array $user, array $options, ?int $until, string $reason): array
	{
		$applied = [];
		$skipped = [];
		$wanted = array_filter([
			'email' => !empty($options['ban_email']) ? (string) $user['email'] : null,
			'username' => !empty($options['ban_name']) ? (string) $user['username'] : null,
			'ip' => !empty($options['ban_ip']) ? UserRepository::lastAddress((int) $user['id']) : null,
		], static fn(?string $value): bool => $value !== null);
		foreach ($wanted as $type => $value) {
			if ($type === 'ip') {
				$why = !BanRepository::isAddress($value) ? 'unknown' : (BanRepository::coversVisitor($value) ? 'own' : null);
				if ($why !== null) {
					$skipped[] = ['type' => $type, 'why' => $why];
					continue;
				}
				$value = BanRepository::normaliseIpValue($value);
			}
			if (BanRepository::add($type, $value, $until, $reason, (int) $user['id'])) {
				$applied[] = ['type' => $type, 'value' => $value];
			} else {
				$skipped[] = ['type' => $type, 'why' => 'failed'];
			}
		}
		return ['applied' => $applied, 'skipped' => $skipped];
	}

	public static function handleAdminUpdateUser()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$userId = (int) ($input['user_id'] ?? 0);
		if (!$userId) {
			echo json_encode(['success' => false, 'error' => __('api.missing_user_id')]);
			return;
		}

		$data = [];
		if (isset($input['role'])) {
			$data['role'] = $input['role'];
		}
		if (isset($input['storage_limit_mb']) && $input['storage_limit_mb'] !== '') {
			$data['storage_limit'] = max(0, (int) $input['storage_limit_mb']) * 1024 * 1024;
		}
		if (!empty($input['password'])) {
			if (strlen($input['password']) < InputLimits::accountPasswordMin()) {
				echo json_encode(['success' => false, 'error' => __('api.pw_short_configured', ['min' => InputLimits::accountPasswordMin()])]);
				return;
			}
			$data['password'] = $input['password'];
		}

		$res = Database::adminUpdateUser($userId, $data);
		if ($res['success']) {
			$changed = [];
			if (isset($data['role'])) {
				$changed[] = 'role=' . $data['role'];
			}
			if (isset($data['storage_limit'])) {
				$changed[] = 'storage';
			}
			if (isset($data['password'])) {
				$changed[] = 'password reset';
			}
			$name = (string) (Database::getUserById($userId)['username'] ?? '');
			Database::logAudit('user_updated', "user #$userId $name: " . implode(', ', $changed));
		}
		echo json_encode($res);
	}

	public static function handleAdminUserChangeEmail()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$userId = (int) ($input['user_id'] ?? 0);
		$email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
		$name = (string) (Database::getUserById($userId)['username'] ?? '');
		$result = EmailChange::changeEmailFor($userId, $email, (int) $_SESSION['user_id']);
		if ($result['success']) {
			Database::logAudit('user_email_change_started', "user #$userId $name: to $email, waits for its owner");
		}
		echo json_encode($result);
	}

	public static function handleAdminIPBans()
	{
		$page = requestedPage();
		$search = mb_substr((string) ($_GET['search'] ?? ''), 0, 100);
		$bans = Database::getBlacklists($page, 20, $search);

		echo json_encode(['success' => true] + $bans);
	}

	public static function handleAdminBanIP()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$type = is_string($input['type'] ?? null) ? $input['type'] : 'ip';
		$value = is_string($input['value'] ?? null) ? trim($input['value']) : '';
		$reason = self::banReason($input['reason'] ?? '');

		$error = match (true) {
			!in_array($type, BanRepository::TYPES, true) => __('api.ban_bad_type'),
			$value === '' => __('api.value_required'),
			$type === 'ip' && !BanRepository::isAddress($value) => __('panel.modal.ban_bad_ip'),
			$type === 'ip' && BanRepository::coversVisitor($value) => __('api.ban_own_address'),
			$type === 'email' && !InputLimits::validEmail($value) => __('api.email_invalid'),
			$type === 'username' && !InputLimits::validUsername($value) => InputLimits::usernameRule(),
			default => null,
		};
		if ($error !== null) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => $error]);
			return;
		}

		$until = self::banDeadline($input['expires_in'] ?? 0);
		if (BanRepository::add($type, $value, $until, $reason)) {
			Database::logAudit('ban_added', $type . ' ' . $value
				. ($until !== null ? ' until ' . date('Y-m-d H:i', $until) : ' for good')
				. ($reason !== '' ? ', reason: ' . $reason : ''));
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
		}
	}

	public static function handleAdminUnbanIP()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$id = (int) ($input['id'] ?? 0);

		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.id_required')]);
			return;
		}

		$ban = BanRepository::find($id);
		if (Database::removeFromBlacklist($id)) {
			Database::logAudit('ban_removed', $ban ? $ban['type'] . ' ' . $ban['value'] : 'ban #' . $id);
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
		}
	}
}
