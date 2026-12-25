<?php

final class PaymentRefunds
{
	private const PROVIDERS = ['payu', 'przelewy24'];
	private const FIRST_CHECK = 900;
	private const NEXT_CHECK = 3600;

	/** @param array<string, mixed> $payment */
	public static function isRefundable(array $payment): bool
	{
		$status = (string) ($payment['status'] ?? '');
		$delivered = $status === PaymentRepository::COMPLETED && !empty($payment['granted_at']);
		$held = empty($payment['granted_at'])
			&& in_array($status, [PaymentRepository::NEW, PaymentRepository::PENDING, PaymentRepository::CANCELED], true)
			&& PaymentReconciler::isPermanentError($payment['fulfillment_last_error'] ?? null);
		return ($delivered || $held)
			&& in_array((string) ($payment['provider'] ?? ''), self::PROVIDERS, true)
			&& !empty($payment['provider_order_id'])
			&& !in_array((string) ($payment['kind'] ?? ''), PaymentRepository::LEDGER_ONLY, true);
	}

	/**
	 * @param array<string, mixed> $payment
	 * @return array{state: string, error: string, action: string, expires_at: ?int}
	 */
	public static function request(array $payment, int $actorId): array
	{
		if (!self::isRefundable($payment)) {
			$busy = (string) ($payment['status'] ?? '') === PaymentRepository::REFUNDING;
			return self::result('failed', $busy ? 'refund_in_progress' : 'no_refundable_payment');
		}
		$extOrderId = (string) $payment['ext_order_id'];
		$token = RefundLedger::claim($extOrderId, self::FIRST_CHECK);
		if ($token === null) {
			return self::result('failed', 'refund_in_progress');
		}
		$context = [
			'requestId' => bin2hex(random_bytes(16)),
			'refundsUuid' => bin2hex(random_bytes(16)),
			'actorId' => $actorId,
			'requestedAt' => time(),
		];
		if (!RefundLedger::setContext($extOrderId, $token, $context)) {
			RefundLedger::release($extOrderId, $token);
			return self::result('failed', 'refund_context_failed');
		}

		$name = self::subject($payment);
		$description = __(self::isPlan($payment) ? 'panel.prem.refund_desc' : 'panel.ads.refund_desc', ['name' => $name]);
		$isP24 = (string) $payment['provider'] === 'przelewy24';
		$res = $isP24
			? P24::refund(
				(int) $payment['provider_order_id'],
				$extOrderId,
				(int) $payment['amount_minor'],
				$description,
				APP_URL . '/api.php?action=p24_refund_notify',
				$context['requestId'],
				$context['refundsUuid']
			)
			: PayU::refund((string) $payment['provider_order_id'], $description, $context['requestId']);

		$error = (string) ($res['error'] ?? '');
		if (empty($res['success'])) {
			if (!empty($res['unknown'])) {
				Database::logAudit('payment_refund_unanswered', $extOrderId . ' — ' . $error);
				return self::result('pending', 'refund_unanswered');
			}
			RefundLedger::release($extOrderId, $token);
			Database::logAudit('payment_refund_failed', $extOrderId . ' — ' . $error);
			return self::result('failed', $error !== '' ? $error : 'provider_error');
		}

		$refundId = trim((string) ($res['refundId'] ?? ''));
		PaymentRepository::recordProviderEvent(
			$isP24 ? 'p24-refund-request' : 'payu-refund',
			hash('sha256', $isP24 ? $context['refundsUuid'] : ($refundId ?: $context['requestId'])),
			$extOrderId,
			(string) ($res['status'] ?? 'accepted')
		);
		if ($refundId !== '') {
			RefundLedger::setContext($extOrderId, $token, $context + ['refundId' => $refundId]);
		}
		Database::logAudit('payment_refund_requested', $extOrderId);
		if (!$isP24 && strtoupper((string) ($res['status'] ?? '')) === 'FINALIZED') {
			return self::complete($payment, $token, $actorId);
		}
		return self::result('pending');
	}

	/**
	 * @param array<string, mixed> $payment
	 * @return array{state: string, error: string, action: string, expires_at: ?int}
	 */
	public static function complete(array $payment, string $token, int $actorId): array
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$done = RefundLedger::finalize($extOrderId, $token);
		if (!$done['success']) {
			Database::logAudit('payment_refund_finalize_failed', $extOrderId);
			return self::result('failed', 'refund_finalize_failed');
		}
		$userId = $done['user_id'];
		$name = self::subject($payment);
		$isPlan = self::isPlan($payment);
		$link = APP_URL . '/panel.php?tab=' . ($isPlan ? 'premium' : 'myads');
		if ($done['revoked']) {
			PaymentRepository::recordAdminAction(
				PaymentRepository::KIND_ADMIN_REVOKE,
				(int) ($payment['plan_id'] ?? 0),
				$userId,
				$actorId,
				(string) $payment['currency'],
				$name
			);
			Notifications::send($userId, 'plan.revoked', ['subject' => $name, 'link' => $link]);
		}
		$until = $done['action'] === 'shortened' && $done['expires_at'] !== null
			? ['variant' => 'until'] + Notifications::until($done['expires_at'])
			: [];
		Notifications::send($userId, 'payment.refunded', [
			'subject' => $name,
			'data' => ['amount' => self::amountLabel($payment)] + $until,
			'link' => $link,
		]);
		Database::logAudit(
			'payment_refunded',
			$extOrderId . ' ' . $payment['amount_minor'] . ' ' . $payment['currency'] . ', plan: ' . $done['action'],
			$userId ?: null
		);
		return self::result('ok', '', $done['action'], $done['expires_at']);
	}

	/** @param array<string, mixed> $payment */
	public static function refused(array $payment, string $token, string $reason): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		if (!RefundLedger::release($extOrderId, $token)) {
			return;
		}
		Database::logAudit('payment_refund_refused', $extOrderId . ' — ' . $reason);
		self::tellAdmins($payment, 'refused:' . (string) (RefundLedger::context($payment)['requestId'] ?? ''));
	}

	/** @param array<string, mixed> $payment */
	public static function tellAdmins(array $payment, string $event, string $variant = '', string $amount = ''): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		Notifications::tellStaff('payment.refund_failed', [
			'subject' => $extOrderId,
			'data' => array_filter(['variant' => $variant, 'amount' => $amount]),
			'group' => 'payment.refund_failed:' . $extOrderId . ':' . $event,
			'once' => true,
			'link' => filehostUrl('/panel.php?tab=premium&ptab=payments&order=' . rawurlencode($extOrderId)),
		]);
	}

	/** @param array<string, mixed> $payment */
	public static function check(array $payment): string
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$token = (string) ($payment['processing_token'] ?? '');
		$context = RefundLedger::context($payment);
		$requestId = (string) ($context['requestId'] ?? '');
		$amount = (int) $payment['amount_minor'];
		$answer = (string) $payment['provider'] === 'przelewy24'
			? P24::refundStatus((int) ($payment['provider_order_id'] ?? 0), $requestId, $amount)
			: PayU::refundStatus((string) ($payment['provider_order_id'] ?? ''), $requestId, (string) ($context['refundId'] ?? ''), $amount);

		if ($answer['state'] === 'done') {
			$done = self::complete($payment, $token, (int) ($context['actorId'] ?? 0));
			return $done['state'] === 'ok' ? 'done' : 'pending';
		}
		$requestedAt = (int) ($context['requestedAt'] ?? $payment['processing_started_at'] ?? 0);
		if ($answer['state'] === 'refused'
			|| ($answer['state'] === 'none' && time() - $requestedAt >= self::FIRST_CHECK)) {
			self::refused($payment, $token, $answer['state'] === 'none' ? 'not found at the provider' : 'refused by the provider');
			return 'refused';
		}
		RefundLedger::defer($extOrderId, $token, self::NEXT_CHECK);
		return $answer['state'] === 'unknown' ? 'unknown' : 'pending';
	}

	public static function amountLabel(array $payment): string
	{
		return number_format(((int) $payment['amount_minor']) / 100, 2, ',', ' ') . ' ' . $payment['currency'];
	}

	/** @param array<string, mixed> $payment */
	public static function subject(array $payment): string
	{
		$ad = !self::isPlan($payment) && !empty($payment['ad_id']) ? AdRepository::get((int) $payment['ad_id']) : null;
		return (string) ($ad['name'] ?? '') ?: PaymentRepository::productName($payment) ?: (string) $payment['ext_order_id'];
	}

	/** @param array<string, mixed> $payment */
	private static function isPlan(array $payment): bool
	{
		return ($payment['kind'] ?? PaymentRepository::KIND_PURCHASE) === PaymentRepository::KIND_PURCHASE;
	}

	/** @return array{state: string, error: string, action: string, expires_at: ?int} */
	private static function result(string $state, string $error = '', string $action = 'none', ?int $expiresAt = null): array
	{
		return ['state' => $state, 'error' => $error, 'action' => $action, 'expires_at' => $expiresAt];
	}
}
