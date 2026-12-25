<?php

final class P24Controller
{
	public static function handleNotify(): void
	{
		$body = self::body('p24_notify_rejected');
		if ($body === null) {
			return;
		}
		if (!P24::verifyNotification($body)) {
			PaymentController::refuse('p24_notify_rejected', 'invalid JSON or signature');
			return;
		}

		$sessionId = trim((string) ($body['sessionId'] ?? ''));
		$orderId = (int) ($body['orderId'] ?? 0);
		$amount = (int) ($body['amount'] ?? 0);
		$currency = strtoupper((string) ($body['currency'] ?? ''));
		PaymentRepository::recordProviderEvent('przelewy24', P24::notificationEventId($body), $sessionId, 'paid');

		$payment = self::find($sessionId, 'p24_notify_unknown_order');
		if ($payment === null) {
			return;
		}
		if (in_array((string) ($payment['status'] ?? ''), [
			PaymentRepository::COMPLETED,
			PaymentRepository::REFUNDING,
			PaymentRepository::REFUNDED,
		], true)) {
			PaymentController::answer(200, true);
			return;
		}
		$knownOrderId = (int) ($payment['provider_order_id'] ?? 0);
		if ($orderId < 1 || ($knownOrderId > 0 && $knownOrderId !== $orderId)
			|| $amount !== (int) $payment['amount_minor']
			|| $currency !== strtoupper((string) $payment['currency'])) {
			GrantLedger::noteError($sessionId, 'p24_notification_mismatch');
			PaymentController::answer(400, false);
			return;
		}
		if ($knownOrderId < 1) {
			PaymentRepository::setProviderOrderId($sessionId, (string) $orderId);
			$payment['provider_order_id'] = (string) $orderId;
		}

		if (!P24::verifyTransaction($sessionId, $orderId, $amount, $currency)) {
			PaymentController::answer(503, false);
			return;
		}
		if (!PaymentReconciler::fulfil($payment, $amount, $currency, 'p24-notify') && PaymentController::shouldRetry($sessionId)) {
			PaymentController::answer(503, false);
			return;
		}
		PaymentController::answer(200, true);
	}

	public static function handleRefundNotify(): void
	{
		$body = self::body('p24_refund_notify_rejected');
		if ($body === null) {
			return;
		}
		if (!P24::verifyRefundNotification($body)) {
			PaymentController::refuse('p24_refund_notify_rejected', 'invalid JSON or signature');
			return;
		}

		$sessionId = trim((string) ($body['sessionId'] ?? ''));
		$done = (int) ($body['status'] ?? -1) === 0;
		PaymentRepository::recordProviderEvent('p24-refund', P24::refundEventId($body), $sessionId, $done ? 'completed' : 'rejected');
		$payment = self::find($sessionId, 'p24_refund_unknown_order');
		if ($payment === null) {
			return;
		}
		$status = (string) ($payment['status'] ?? '');
		if ($status === PaymentRepository::REFUNDED) {
			PaymentController::answer(200, true);
			return;
		}

		$context = RefundLedger::context($payment);
		$matches = (string) ($context['refundsUuid'] ?? '') !== ''
			&& hash_equals((string) $context['refundsUuid'], (string) ($body['refundsUuid'] ?? ''))
			&& (int) ($payment['provider_order_id'] ?? 0) === (int) ($body['orderId'] ?? 0)
			&& (int) $payment['amount_minor'] === (int) ($body['amount'] ?? 0)
			&& strtoupper((string) $payment['currency']) === strtoupper((string) ($body['currency'] ?? ''))
			&& (empty($body['requestId']) || hash_equals((string) ($context['requestId'] ?? ''), (string) $body['requestId']));
		if (!$matches) {
			AuditService::logOncePerWindow('p24_refund_mismatch', $sessionId);
			PaymentController::answer(409, false);
			return;
		}

		$token = $status === PaymentRepository::REFUNDING ? (string) ($payment['processing_token'] ?? '') : '';
		if (!$done) {
			if ($token !== '') {
				PaymentRefunds::refused($payment, $token, 'refused by the provider');
			}
			PaymentController::answer(200, true);
			return;
		}
		if ($token === '') {
			$token = (string) RefundLedger::claim($sessionId);
		}
		$result = $token !== ''
			? PaymentRefunds::complete($payment, $token, (int) ($context['actorId'] ?? 0))
			: ['state' => 'failed'];
		PaymentController::answer($result['state'] === 'ok' ? 200 : 503, $result['state'] === 'ok');
	}

	/** @return array<string, mixed>|null */
	private static function body(string $event): ?array
	{
		$raw = PaymentController::notificationBody(P24::isConfigured(), $event);
		if ($raw === null) {
			return null;
		}
		$body = json_decode($raw, true);
		return is_array($body) ? $body : [];
	}

	/** @return array<string, mixed>|null */
	private static function find(string $sessionId, string $event): ?array
	{
		try {
			$payment = $sessionId !== '' ? PaymentRepository::findOrFail($sessionId) : null;
		} catch (Throwable $e) {
			error_log('Przelewy24 notification could not be stored: ' . $e->getMessage());
			PaymentController::answer(503, false);
			return null;
		}
		if (!$payment || (string) ($payment['provider'] ?? '') !== 'przelewy24') {
			AuditService::logOncePerWindow($event, $sessionId);
			PaymentController::answer(200, true);
			return null;
		}
		return $payment;
	}
}
