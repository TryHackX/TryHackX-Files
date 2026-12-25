<?php

final class PremiumActivateController
{

	public static function handlePremiumActivate()
	{
		$expected = trim((string) Database::getSecretSetting('premium_api_token', ''));
		if ($expected === '') {
			http_response_code(503);
			echo json_encode(['success' => false, 'error' => __('api.premium_no_token')]);
			return;
		}

		$supplied = '';
		$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if (stripos($auth, 'Bearer ') === 0) {
			$supplied = trim(substr($auth, 7));
		} elseif (!empty($_SERVER['HTTP_X_PREMIUM_TOKEN'])) {
			$supplied = trim((string) $_SERVER['HTTP_X_PREMIUM_TOKEN']);
		}

		if ($supplied === '' || !hash_equals($expected, $supplied)) {
			http_response_code(401);
			AuditService::logOncePerWindow('premium_activate_denied', 'bad or missing token');
			echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
			return;
		}

		try {
			$input = readBoundedJsonBody(65536);
		} catch (Throwable $e) {
			http_response_code($e instanceof LengthException ? 413 : 400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$reference = trim((string) ($input['reference'] ?? ''));
		if (!preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $reference)) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.premium_reference_required')]);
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

		$user = self::resolveUser($input);
		if (!$user) {
			echo json_encode(['success' => false, 'error' => __('api.user_not_found')]);
			return;
		}

		$result = self::activateIdempotently($user, $plan, $reference);
		if (!empty($result['success']) && empty($result['duplicate'])) {
			Database::logAudit(
				'premium_activated',
				'plan #' . $plan['id'] . ' → ' . $user['username'] . ' (ref: ' . substr((string) ($input['reference'] ?? '-'), 0, 64) . ')',
				(int) $user['id']
			);
			PremiumGrantController::notifyPlanChange($user, (string) $plan['name'], (int) ($result['expires_at'] ?? 0), false);
		}
		unset($result['interval']);
		echo json_encode($result + ['user_id' => (int) $user['id']]);
	}

	private static function activateIdempotently(array $user, array $plan, string $reference): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$eventId = hash('sha256', 'premium-api:' . $reference);
		$eventStatus = 'p' . (int) $plan['id'] . ':u' . (int) $user['id'];
		try {
			$pdo->beginTransaction();
			if (!PaymentRepository::recordProviderEvent(
				'premium-api',
				$eventId,
				$reference,
				$eventStatus
			)) {
				$existing = $pdo->prepare(
					"SELECT `provider_status` FROM `" . Database::table('payment_events') . "`
					 WHERE `provider` = 'premium-api' AND `event_id` = ? FOR UPDATE"
				);
				$existing->execute([$eventId]);
				$previous = (string) ($existing->fetchColumn() ?: '');
				$pdo->rollBack();
				if ($previous !== $eventStatus) {
					http_response_code(409);
					return ['success' => false, 'error' => __('api.premium_reference_conflict')];
				}
				return ['success' => true, 'duplicate' => true];
			}

			$extOrderId = PaymentRepository::recordExternalGrant($plan, (int) $user['id'], $reference);
			if ($extOrderId === null) {
				throw new RuntimeException('ledger entry failed');
			}
			$result = PlanRepository::grant((int) $user['id'], $plan, null, $extOrderId);
			if (empty($result['success'])) {
				throw new RuntimeException((string) ($result['error'] ?? 'grant failed'));
			}
			$pdo->commit();
			return $result;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	private static function resolveUser(array $input): ?array
	{
		if (!empty($input['user_id'])) {
			return Database::getUserById((int) $input['user_id']) ?: null;
		}
		foreach (['email', 'username'] as $key) {
			if (!empty($input[$key])) {
				return Database::getUserByEmailOrUsername(trim((string) $input[$key])) ?: null;
			}
		}
		return null;
	}
}
