<?php

final class PremiumGrantController
{
	public static function handleAdminPlanGrant()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$userId = (int) ($input['user_id'] ?? 0);
		$user = $userId ? Database::getUserById($userId) : null;
		if (!$user) {
			echo json_encode(['success' => false, 'error' => __('api.user_not_found')]);
			return;
		}
		$actorId = (int) $_SESSION['user_id'];
		$notify = !empty($input['notify']);

		if (!empty($input['revoke'])) {
			$held = PlanRepository::heldBy($userId);
			$group = Database::getUserGroup($userId);
			if (empty($_SESSION['is_admin']) && $group && !PlanRepository::isSold((int) $group['id'])) {
				http_response_code(403);
				echo json_encode(['success' => false, 'error' => __('api.plan_revoke_group')]);
				return;
			}
			$ok = PlanRepository::revoke($userId);
			if ($ok) {
				PaymentRepository::recordAdminAction(
					PaymentRepository::KIND_ADMIN_REVOKE,
					$held['plan_id'] ?? null,
					$userId,
					$actorId,
					'PLN',
					(string) ($held['name'] ?? $group['name'] ?? '')
				);
				if ($notify) {
					self::notifyPlanChange($user, (string) ($held['name'] ?? ''), 0, true);
				}
			}
			echo json_encode(['success' => $ok]);
			return;
		}

		$plan = PlanRepository::get((int) ($input['plan_id'] ?? 0));
		if (!$plan) {
			echo json_encode(['success' => false, 'error' => __('api.plan_not_found')]);
			return;
		}
		if (($plan['kind'] ?? 'paid') === 'guest') {
			echo json_encode(['success' => false, 'error' => __('api.plan_not_grantable')]);
			return;
		}

		$override = null;
		if (array_key_exists('duration_days', $input) && $input['duration_days'] !== '' && $input['duration_days'] !== null) {
			$days = filter_var($input['duration_days'], FILTER_VALIDATE_INT);
			if ($days === false || $days < 0 || $days > 3650) {
				echo json_encode(['success' => false, 'error' => __('api.plan_bad_days')]);
				return;
			}
			$override = $days;
		}

		$result = PlanRepository::grant($userId, $plan, $override);
		if (!empty($result['success'])) {
			PaymentRepository::recordAdminAction(
				PaymentRepository::KIND_ADMIN_GRANT,
				(int) $plan['id'],
				$userId,
				$actorId,
				(string) ($plan['currency'] ?? 'PLN'),
				(string) $plan['name'],
				['days' => $override ?? (int) ($plan['duration_days'] ?? 0)]
			);
			if ($notify) {
				self::notifyPlanChange($user, (string) $plan['name'], (int) ($result['expires_at'] ?? 0), false);
			}
		}
		unset($result['interval']);
		echo json_encode($result);
	}

	public static function notifyPlanChange(array $user, string $planName, int $expiresAt, bool $revoked): void
	{
		Notifications::send((int) $user['id'], $revoked ? 'plan.revoked' : 'plan.granted', [
			'subject' => $planName,
			'data' => $revoked ? [] : Notifications::until($expiresAt),
			'link' => APP_URL . '/panel.php?tab=premium',
		]);

		Database::logAudit('plan_notified', ($revoked ? 'revoked' : 'granted') . ' → #' . $user['id'], (int) $user['id']);
	}

	public static function handleBulkPlanPreview(): void
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$plan = PlanRepository::get((int) ($input['plan_id'] ?? 0));
		$days = max(1, min(3650, (int) ($input['duration_days'] ?? 0)));
		if (!$plan || ($plan['kind'] ?? 'paid') === 'guest' || empty($plan['group_id'])) {
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$source = in_array($input['source'] ?? '', ['active_subscribers', 'group', 'buyers'], true)
			? (string) $input['source'] : 'active_subscribers';
		$criteria = ['source' => $source, 'plan_group_id' => (int) ($plan['group_id'] ?? 0)];
		if ($source === 'group') {
			$criteria['group_id'] = max(1, (int) ($input['group_id'] ?? 0));
		}
		if ($source === 'buyers') {
			$from = self::bulkDate((string) ($input['from'] ?? ''), false);
			$to = self::bulkDate((string) ($input['to'] ?? ''), true);
			if ($from === null || $to === null || $from >= $to) {
				echo json_encode(['success' => false, 'error' => __('panel.prem.bulk_dates_invalid')]);
				return;
			}
			$criteria += ['from' => $from, 'to' => $to, 'purchased_plan_id' => max(0, (int) ($input['purchased_plan_id'] ?? 0))];
		}
		$ids = PaymentStats::bulkGrantCandidates($criteria, 2001);
		if (count($ids) > 2000) {
			echo json_encode(['success' => false, 'error' => __('panel.prem.bulk_too_many')]);
			return;
		}
		$others = PlanRepository::holdersOfOtherPlans($ids, (int) ($plan['group_id'] ?? 0));
		if (empty($input['include_others'])) {
			$ids = array_values(array_diff($ids, $others));
		}
		$nonce = bin2hex(random_bytes(24));
		$_SESSION['premium_bulk_grants'] = $_SESSION['premium_bulk_grants'] ?? [];
		$_SESSION['premium_bulk_grants'][$nonce] = [
			'expires' => time() + 600,
			'ids' => $ids,
			'plan_id' => (int) $plan['id'],
			'days' => $days,
			'notify' => !empty($input['notify']),
		];
		echo json_encode([
			'success' => true, 'nonce' => $nonce, 'count' => count($ids), 'others' => count($others),
			'plan' => $plan['name'], 'days' => $days,
		]);
	}

	public static function handleBulkPlanExecute(): void
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$nonce = (string) ($input['nonce'] ?? '');
		$batch = $_SESSION['premium_bulk_grants'][$nonce] ?? null;
		unset($_SESSION['premium_bulk_grants'][$nonce]);
		if (!$batch || (int) ($batch['expires'] ?? 0) < time()) {
			echo json_encode(['success' => false, 'error' => __('panel.prem.bulk_preview_expired')]);
			return;
		}
		$plan = PlanRepository::get((int) $batch['plan_id']);
		if (!$plan) {
			echo json_encode(['success' => false, 'error' => __('api.plan_not_found')]);
			return;
		}
		$done = 0;
		$failed = 0;
		$actorId = (int) $_SESSION['user_id'];
		foreach ($batch['ids'] as $userId) {
			$user = Database::getUserById((int) $userId);
			if (!$user) {
				$failed++;
				continue;
			}
			$result = PlanRepository::grant((int) $userId, $plan, (int) $batch['days']);
			if (empty($result['success'])) {
				$failed++;
				continue;
			}
			$done++;
			PaymentRepository::recordAdminAction(
				PaymentRepository::KIND_ADMIN_GRANT,
				(int) $plan['id'],
				(int) $userId,
				$actorId,
				(string) ($plan['currency'] ?? 'PLN'),
				(string) $plan['name'],
				['days' => (int) $batch['days']]
			);
			if (!empty($batch['notify'])) {
				self::notifyPlanChange($user, (string) $plan['name'], (int) ($result['expires_at'] ?? 0), false);
			}
		}
		Database::logAudit('premium_bulk_grant', "plan #{$plan['id']}, {$done} granted, {$failed} failed");
		echo json_encode(['success' => true, 'granted' => $done, 'failed' => $failed]);
	}

	private static function bulkDate(string $value, bool $endOfDay): ?int
	{
		$date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		$errors = DateTimeImmutable::getLastErrors();
		if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
			return null;
		}
		return $endOfDay ? $date->modify('+1 day')->getTimestamp() : $date->getTimestamp();
	}
}
