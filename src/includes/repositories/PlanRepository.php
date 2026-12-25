<?php

require_once __DIR__ . '/../CheckoutHtml.php';

final class PlanRepository
{
	public const KINDS = ['paid', 'free', 'guest'];

	private const FIELDS = [
		'name' => '',
		'kind' => 'paid',
		'show_limits' => 0,
		'limit_fields' => 'quota,file,files,concurrent,retention,transfer',
		'auto_content' => 0,
		'group_id' => null,
		'price' => '',
		'period' => '',
		'amount_minor' => 0,
		'currency' => 'PLN',
		'duration_days' => 0,
		'description' => '',
		'description_format' => 'markdown',
		'features' => '',
		'badge' => '',
		'checkout_type' => 'link',
		'checkout_url' => '',
		'checkout_html' => '',
		'button_label' => '',
		'highlighted' => 0,
		'enabled' => 0,
		'sort_order' => 0,
	];

	public static function all(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('plans');
		$groups = Database::table('groups');
		try {
			$stmt = $pdo->query("SELECT p.*, g.`name` AS group_name
				FROM `{$table}` p
				LEFT JOIN `{$groups}` g ON g.`id` = p.`group_id`
				ORDER BY p.`sort_order` ASC, p.`id` ASC");
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	/** @return list<array{id: int, name: string, duration_days: int}> */
	public static function grantable(): array
	{
		$plans = array_filter(self::all(), static fn(array $plan): bool => ($plan['kind'] ?? 'paid') !== 'guest' && !empty($plan['group_id']));
		usort($plans, static fn(array $a, array $b): int => (($a['kind'] ?? '') === 'free') <=> (($b['kind'] ?? '') === 'free'));
		return array_map(static fn(array $plan): array => [
			'id' => (int) $plan['id'],
			'name' => (string) $plan['name'],
			'duration_days' => (int) ($plan['duration_days'] ?? 0),
		], $plans);
	}

	public static function enabled(): array
	{
		return array_values(array_filter(self::all(), fn($p) => !empty($p['enabled'])));
	}

	public static function get(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('plans') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function save(?int $id, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$name = trim((string) ($data['name'] ?? ''));
		if ($name === '' || mb_strlen($name) > 100) {
			return ['success' => false, 'error' => __('api.plan_bad_name')];
		}

		$row = [];
		foreach (self::FIELDS as $col => $default) {
			$row[$col] = array_key_exists($col, $data) ? $data[$col] : $default;
		}
		$row['name'] = $name;
		$row['kind'] = in_array($row['kind'], self::KINDS, true) ? $row['kind'] : 'paid';
		$row['show_limits'] = !empty($row['show_limits']) ? 1 : 0;
		$allowedLimitFields = ['quota', 'file', 'files', 'concurrent', 'retention', 'transfer'];
		$rawLimitFields = is_array($row['limit_fields'])
			? $row['limit_fields']
			: explode(',', (string) $row['limit_fields']);
		$row['limit_fields'] = implode(',', array_values(array_filter(
			$allowedLimitFields,
			static fn(string $field): bool => in_array($field, $rawLimitFields, true)
		)));
		$row['auto_content'] = ($row['kind'] !== 'paid' && !empty($row['auto_content'])) ? 1 : 0;
		if ($row['auto_content']) {
			$row['show_limits'] = 1;
		}
		$row['group_id'] = ((int) $row['group_id']) ?: null;
		$row['duration_days'] = max(0, (int) $row['duration_days']);
		$row['amount_minor'] = max(0, (int) $row['amount_minor']);
		$row['currency'] = self::currencyCode($row['currency']) ?? 'PLN';
		$row['sort_order'] = (int) $row['sort_order'];
		$row['highlighted'] = !empty($row['highlighted']) ? 1 : 0;
		$row['enabled'] = !empty($row['enabled']) ? 1 : 0;
		$row['description_format'] = in_array($row['description_format'], ['markdown', 'html'], true)
			? $row['description_format'] : 'markdown';
		foreach ([
			'price' => 50,
			'period' => 50,
			'badge' => 50,
			'button_label' => 80,
			'checkout_url' => 500,
			'description' => InputLimits::LONG_TEXT_MAX,
			'features' => InputLimits::LONG_TEXT_MAX,
			'checkout_html' => InputLimits::HTML_MAX,
		] as $field => $maxLength) {
			$row[$field] = (string) $row[$field];
			if (!InputLimits::fits($row[$field], $maxLength)) {
				return ['success' => false, 'error' => __('api.input_too_long')];
			}
		}
		$row['checkout_type'] = in_array($row['checkout_type'], ['link', 'html', 'none', 'builtin'], true)
			? $row['checkout_type'] : 'link';
		if ($row['checkout_type'] === 'builtin') {
			$row['checkout_url'] = '';
			$row['checkout_html'] = '';
		}
		if ($row['checkout_type'] === 'html') {
			$blocked = CheckoutHtml::problem($row['checkout_html']);
			if ($blocked !== null) {
				return ['success' => false, 'error' => __('api.plan_html_blocked', ['what' => $blocked])];
			}
		}

		if ($row['kind'] !== 'paid') {
			$row['checkout_type'] = 'none';
			$row['checkout_url'] = '';
			$row['checkout_html'] = '';
			$row['amount_minor'] = 0;
			$row['duration_days'] = 0;
			if (!$row['group_id']) {
				$slug = $row['kind'] === 'guest' ? 'guest' : 'user';
				$sys = GroupRepository::getBySlug($slug) ?: ($slug === 'user' ? GroupRepository::getDefault() : null);
				$row['group_id'] = $sys ? (int) $sys['id'] : null;
			}
		}
		if ($row['group_id']) {
			$targetGroup = GroupRepository::getById((int) $row['group_id']);
			if (!$targetGroup || ($targetGroup['slug'] ?? null) === 'moderator') {
				return ['success' => false, 'error' => __('api.plan_invalid_group')];
			}
			if ($row['kind'] === 'paid' && !self::isSellable($targetGroup)) {
				return ['success' => false, 'error' => __('api.plan_group_free')];
			}
		}

		if ($row['enabled'] && !$row['group_id']) {
			return ['success' => false, 'error' => __('api.plan_needs_group')];
		}
		if ($row['enabled'] && $row['checkout_type'] === 'builtin' && $row['amount_minor'] < 1) {
			return ['success' => false, 'error' => __('api.plan_needs_amount')];
		}

		$table = Database::table('plans');
		try {
			if ($id) {
				$sets = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($row)));
				$stmt = $pdo->prepare("UPDATE `{$table}` SET {$sets} WHERE `id` = ?");
				$stmt->execute(array_merge(array_values($row), [$id]));
				return ['success' => true, 'id' => $id];
			}
			$row['created_at'] = time();
			$cols = implode(', ', array_map(fn($c) => "`{$c}`", array_keys($row)));
			$ph = implode(', ', array_fill(0, count($row), '?'));
			$stmt = $pdo->prepare("INSERT INTO `{$table}` ({$cols}) VALUES ({$ph})");
			$stmt->execute(array_values($row));
			return ['success' => true, 'id' => (int) $pdo->lastInsertId()];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	public static function currencyCode(mixed $value): ?string
	{
		$currency = strtoupper(trim((string) $value));
		return preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $currency : null;
	}

	/** @param array<string, mixed> $group */
	public static function isSellable(array $group): bool
	{
		return empty($group['is_default']) && !in_array($group['slug'] ?? null, ['guest', 'user', 'moderator'], true);
	}

	public static function isSold(int $groupId): bool
	{
		foreach (self::all() as $plan) {
			if (($plan['kind'] ?? 'paid') === 'paid' && (int) $plan['group_id'] === $groupId) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	public static function holdersOfOtherPlans(array $userIds, int $groupId): array
	{
		$pdo = Database::getInstance();
		$out = [];
		if (!$pdo) {
			return $out;
		}
		foreach (array_chunk($userIds, 500) as $chunk) {
			$in = implode(',', array_fill(0, count($chunk), '?'));
			$stmt = $pdo->prepare("SELECT DISTINCT u.`id` FROM `" . Database::table('users') . "` u
				JOIN `" . Database::table('plans') . "` p ON p.`group_id` = u.`group_id` AND p.`kind` = 'paid'
				WHERE u.`id` IN ({$in}) AND u.`group_id` <> ?
				  AND (u.`group_expires_at` IS NULL OR u.`group_expires_at` > ?)");
			$stmt->execute([...$chunk, $groupId, time()]);
			array_push($out, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
		}
		return $out;
	}

	public static function delete(int $id): string
	{
		$pdo = Database::getInstance();
		$plan = $pdo ? self::get($id) : null;
		if (!$pdo || !$plan) {
			return 'missing';
		}
		if (!empty($plan['is_system'])) {
			return 'blocked';
		}
		$plans = Database::table('plans');
		try {
			$pending = $pdo->prepare(
				"SELECT COUNT(*) FROM `" . Database::table('payments') . "`
				 WHERE `plan_id` = ? AND `granted_at` IS NULL
				   AND `status` IN (?, ?, ?)"
			);
			$pending->execute([
				$id,
				PaymentRepository::NEW,
				PaymentRepository::PENDING,
				PaymentRepository::PROCESSING,
			]);
			if ((int) $pending->fetchColumn() > 0) {
				$pdo->prepare("UPDATE `{$plans}` SET `enabled` = 0 WHERE `id` = ?")->execute([$id]);
				return 'disabled';
			}
			$stmt = $pdo->prepare("DELETE FROM `{$plans}` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->rowCount() > 0 ? 'deleted' : 'missing';
		} catch (PDOException $e) {
			return 'blocked';
		}
	}

	/** @return array{plan_id: int, name: string, price: string, period: string}|null */
	public static function heldBy(int $userId): ?array
	{
		$pdo = Database::getInstance();
		$user = $pdo ? Database::getUserById($userId) : null;
		$group = $user ? Database::getUserGroup($userId) : null;
		if (!$pdo || !$user || !$group || !self::isSellable($group)) {
			return null;
		}
		$groupId = (int) $group['id'];
		$view = static fn(array $plan): array => [
			'plan_id' => (int) ($plan['id'] ?? 0),
			'name' => (string) ($plan['name'] ?? ''),
			'price' => (string) ($plan['price'] ?? ''),
			'period' => (string) ($plan['period'] ?? ''),
		];

		$holder = (string) ($user['group_payment_ext_order_id'] ?? '');
		$payment = $holder !== '' ? PaymentRepository::byExtOrderId($holder) : null;
		$bought = $payment ? PaymentRepository::product($payment) : null;
		if ($bought !== null && (int) ($bought['group_id'] ?? 0) === $groupId) {
			return $view($bought);
		}

		$sold = array_values(array_filter(
			self::all(),
			static fn(array $plan): bool => ($plan['kind'] ?? 'paid') === 'paid' && (int) $plan['group_id'] === $groupId
		));
		$last = PaymentRepository::latestGrantedPlanId($userId);
		foreach ($sold as $plan) {
			if ((int) $plan['id'] === $last) {
				return $view($plan);
			}
		}
		$offered = array_values(array_filter($sold, static fn(array $plan): bool => !empty($plan['enabled'])));
		return $view(count($offered) === 1 ? $offered[0] : ['name' => (string) $group['name']]);
	}

	/** @return array{forever: bool, loses: ?string, until: ?int} */
	public static function changeFor(int $userId, int $groupId): array
	{
		$user = Database::getUserById($userId) ?: [];
		$group = Database::getUserGroup($userId);
		$until = isset($user['group_expires_at']) ? (int) $user['group_expires_at'] : null;
		$out = ['forever' => false, 'loses' => null, 'until' => $until];
		if (!$group || !self::isSellable($group)) {
			return $out;
		}
		if ((int) $group['id'] === $groupId) {
			$out['forever'] = $until === null;
			return $out;
		}
		$out['loses'] = (string) (self::heldBy($userId)['name'] ?? $group['name']);
		return $out;
	}

	/** @return array{name: string, price: string, period: string, description: string, features: list<string>} */
	public static function autoContent(array $plan): array
	{
		$kind = (string) ($plan['kind'] ?? 'paid');
		$group = !empty($plan['group_id']) ? GroupRepository::getById((int) $plan['group_id']) : null;
		$isGuest = $kind === 'guest';

		$features = [];
		$add = static function (string $key) use (&$features): void {
			$features[] = __($key);
		};

		$granted = $group !== null ? Permissions::forGroup($group) : [];
		$can = static fn(string $perm): bool => in_array($perm, $granted, true);

		if ($isGuest) {
			$add('premium.auto_feat_upload_guest');
		} else {
			$add('premium.auto_feat_account');
			$add('premium.auto_feat_keys');
		}
		if ($can('myfiles.coll_create')) {
			$add('premium.auto_feat_collections');
		}
		if (!$isGuest && $can('myfiles.filters')) {
			$add('premium.auto_feat_filters');
		}
		if ($can('files.view_all')) {
			$add('premium.auto_feat_browse_all');
		}
		if ($group !== null && GroupRepository::retentionDays($group) === 0) {
			$add('premium.auto_feat_forever');
		}

		return [
			'name' => __($isGuest ? 'premium.auto_name_guest' : 'premium.auto_name_free'),
			'price' => __('premium.price_free'),
			'period' => __($isGuest ? 'premium.period_no_account' : 'premium.period_registered'),
			'description' => __($isGuest ? 'premium.auto_desc_guest' : 'premium.auto_desc_free'),
			'features' => $features,
		];
	}

	/** @return array{success: bool, expires_at?: ?int, interval?: array<string, int|string|null>, error?: string} */
	public static function grant(
		int $userId,
		array $plan,
		?int $overrideDays = null,
		?string $paymentReference = null
	): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$groupId = (int) ($plan['group_id'] ?? 0);
		if (!$groupId) {
			return ['success' => false, 'error' => __('api.plan_needs_group')];
		}
		$targetGroup = GroupRepository::getById($groupId);
		if (!$targetGroup || ($targetGroup['slug'] ?? null) === 'moderator') {
			return ['success' => false, 'error' => __('api.plan_invalid_group')];
		}

		$users = Database::table('users');
		$days = $overrideDays !== null
			? max(0, min(3650, $overrideDays))
			: max(0, (int) ($plan['duration_days'] ?? 0));
		$paymentReference = $paymentReference !== null
			? mb_substr(trim($paymentReference), 0, 64)
			: null;
		if ($paymentReference === '') {
			$paymentReference = null;
		}

		try {
			$ownsTransaction = !$pdo->inTransaction();
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}

			$groups = Database::table('groups');
			$groupLock = $pdo->prepare("SELECT `id` FROM `{$groups}` WHERE `id` = ? FOR UPDATE");
			$groupLock->execute([$groupId]);
			if (!$groupLock->fetchColumn()) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return ['success' => false, 'error' => __('api.plan_needs_group')];
			}

			$stmt = $pdo->prepare(
				"SELECT `group_id`, `group_expires_at`, `group_payment_ext_order_id` FROM `{$users}` WHERE `id` = ? FOR UPDATE"
			);
			$stmt->execute([$userId]);
			$current = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$current) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return ['success' => false, 'error' => __('api.user_not_found')];
			}

			$now = time();
			$sameGroupNow = (int) ($current['group_id'] ?? 0) === $groupId;
			$interval = [
				'from' => $now,
				'to' => $now,
				'prev_group' => (int) ($current['group_id'] ?? 0) ?: null,
				'prev_expires' => $current['group_expires_at'] !== null ? (int) $current['group_expires_at'] : null,
				'prev_payment' => $current['group_payment_ext_order_id'],
			];
			if ($sameGroupNow && $current['group_expires_at'] === null) {
				Database::logAudit(
					'plan_granted',
					'plan #' . ($plan['id'] ?? '?') . ' → user #' . $userId
						. ', group #' . $groupId . ', no expiry (already held without one)',
					$userId
				);
				if ($ownsTransaction) {
					$pdo->commit();
				}
				return ['success' => true, 'expires_at' => null, 'interval' => $interval];
			}

			$expires = null;
			if ($days > 0) {
				$remaining = (int) ($current['group_expires_at'] ?? 0);
				$interval['from'] = ($sameGroupNow && $remaining > $now) ? $remaining : $now;
				$expires = $interval['from'] + ($days * 86400);
			}
			$interval['to'] = $expires;

			if ($sameGroupNow) {
				$upd = $pdo->prepare(
					"UPDATE `{$users}` SET `group_id` = ?, `group_expires_at` = ?,
					 `group_payment_ext_order_id` = ? WHERE `id` = ?"
				);
				$upd->execute([$groupId, $expires, $paymentReference, $userId]);
			} else {
				$upd = $pdo->prepare(
					"UPDATE `{$users}` SET `group_id` = ?, `group_expires_at` = ?,
					 `group_changed_at` = ?, `group_payment_ext_order_id` = ? WHERE `id` = ?"
				);
				$upd->execute([$groupId, $expires, $now, $paymentReference, $userId]);
			}

			Database::logAudit(
				'plan_granted',
				'plan #' . ($plan['id'] ?? '?') . ' → user #' . $userId
					. ', group #' . $groupId . ', ' . ($expires ? date('Y-m-d', $expires) : 'no expiry'),
				$userId
			);
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return ['success' => true, 'expires_at' => $expires, 'interval' => $interval];
		} catch (Throwable $e) {
			if (isset($ownsTransaction) && $ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	public static function warnExpiring(int $daysAhead = 7): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $daysAhead <= 0) {
			return 0;
		}
		$now = time();
		$until = $now + ($daysAhead * 86400);

		try {
			$users = Database::table('users');
			$groups = Database::table('groups');
			$stmt = $pdo->prepare("SELECT u.`id`, u.`group_expires_at`, g.`name` AS group_name
				FROM `{$users}` u
				LEFT JOIN `{$groups}` g ON g.`id` = u.`group_id`
				WHERE u.`group_expires_at` IS NOT NULL AND u.`group_expires_at` > ? AND u.`group_expires_at` <= ?");
			$stmt->execute([$now, $until]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return 0;
		}

		$warned = 0;
		foreach ($rows as $row) {
			$expires = (int) $row['group_expires_at'];
			$bought = PaymentRepository::latestGrantDays((int) $row['id']);
			if ($bought > 0 && $expires - $now > $bought * 86400 / 3) {
				continue;
			}
			$warned++;
			Notifications::send((int) $row['id'], 'plan.expiring', [
				'subject' => (string) ($row['group_name'] ?? ''),
				'data' => [
					'date' => ['day' => $expires],
					'days' => max(1, (int) ceil(($expires - $now) / 86400)),
				],
				'group' => 'plan.expiring:' . $expires,
				'once' => true,
				'link' => filehostUrl('/premium'),
			]);
		}
		return $warned;
	}

	public static function revoke(int $userId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('users')
				. "` SET `group_id` = NULL, `group_expires_at` = NULL, `group_changed_at` = ?,
				 `group_payment_ext_order_id` = NULL WHERE `id` = ?");
			$stmt->execute([time(), $userId]);
			Database::logAudit('plan_revoked', 'user #' . $userId, $userId);
			return true;
		} catch (PDOException $e) {
			return false;
		}
	}
}
