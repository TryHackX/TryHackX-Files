<?php

final class PaymentController
{
	public static function handleCheckout()
	{
		$back = APP_URL . '/premium.php';

		if (!PremiumSettings::isEnabled()) {
			self::bounce($back, 'disabled');
		}
		$plan = PlanRepository::get((int) ($_GET['plan'] ?? 0));
		if (!$plan || empty($plan['enabled']) || ($plan['kind'] ?? 'paid') !== 'paid'
			|| ($plan['checkout_type'] ?? '') !== 'builtin' || empty($plan['group_id'])) {
			self::bounce($back, 'plan');
		}

		$amount = (int) ($plan['amount_minor'] ?? 0);
		if ($amount <= 0) {
			self::bounce($back, 'amount');
		}
		$provider = PaymentCheckout::provider();
		$problem = PaymentCheckout::problem($provider, $plan);
		if ($provider === null || $problem !== null) {
			self::bounce($back, $problem ?? 'unconfigured');
		}

		$user = Database::getUserById((int) $_SESSION['user_id']);
		if (!$user) {
			self::bounce($back, 'login');
		}
		$userId = (int) $user['id'];
		$change = PlanRepository::changeFor($userId, (int) $plan['group_id']);
		if ($change['forever']) {
			self::bounce($back, 'owned_forever');
		}
		if ($change['loses'] !== null && empty($_POST['switch'])) {
			self::bounce($back, 'switch');
		}

		$promo = null;
		$promoCode = PromoCodeRepository::normalize((string) ($_GET['code'] ?? ''));
		PaymentRepository::clearOpenPlanOrders($userId, (int) $plan['id'], $promoCode);
		if ($promoCode !== '') {
			$busy = false;
			$promo = PromoCodeRepository::validate($promoCode, (int) $plan['id'], $userId, $busy);
			if (!$promo) {
				self::bounce($back, $busy ? 'code_busy' : 'code');
			}
			$amount = PromoCodeRepository::discountedAmount($promo, $amount);
		}

		$currency = strtoupper((string) ($plan['currency'] ?? 'PLN'));
		$startProblem = '';
		$extOrderId = PaymentRepository::start($provider, (int) $plan['id'], $userId, $amount, $currency, $promo, $startProblem);
		if ($extOrderId === null) {
			self::bounce($back, $startProblem);
		}

		$res = PaymentCheckout::begin($provider, $extOrderId, [
			'amount_minor' => $amount,
			'currency' => $currency,
			'description' => (string) $plan['name'],
			'customer_ip' => getClientIP(),
			'continue_url' => APP_URL . '/premium.php?order=' . urlencode($extOrderId),
		], $user, 'plan #' . $plan['id']);
		if (empty($res['success'])) {
			self::bounce($back, ($res['error'] ?? '') === 'email_long' ? 'email_long' : 'provider');
		}

		CheckoutHtml::sendHandOff((string) $res['redirectUri']);
		exit;
	}

	public static function handleOrderStatus(): void
	{
		$notice = PaymentCheckout::notice((string) ($_GET['order'] ?? ''), (int) ($_SESSION['user_id'] ?? 0));
		echo json_encode($notice !== null
			? ['success' => true, 'icon' => PaymentCheckout::NOTICE_ICONS[$notice['kind']]] + $notice
			: ['success' => false, 'error' => __('api.payment_not_found')]);
	}

	private const NOTIFY_MAX_BYTES = 65536;

	public static function notificationBody(bool $configured, string $event): ?string
	{
		if (!$configured) {
			self::answer(404, false);
			return null;
		}
		$raw = (string) file_get_contents('php://input', false, null, 0, self::NOTIFY_MAX_BYTES + 1);
		if ($raw === '' || strlen($raw) > self::NOTIFY_MAX_BYTES) {
			self::refuse($event, strlen($raw) . ' bytes');
			return null;
		}
		return $raw;
	}

	public static function refuse(string $event, string $detail): void
	{
		AuditService::logOncePerWindow($event, $detail);
		self::answer(400, false);
	}

	public static function answer(int $status, bool $success): void
	{
		http_response_code($status);
		echo json_encode(['success' => $success]);
	}

	public static function shouldRetry(string $extOrderId): bool
	{
		$fresh = PaymentRepository::byExtOrderId($extOrderId);
		return ($fresh['status'] ?? '') !== PaymentRepository::COMPLETED
			&& !PaymentReconciler::isPermanentError($fresh['fulfillment_last_error'] ?? null);
	}

	public static function handlePayuNotify()
	{
		$raw = self::notificationBody(PayU::isConfigured(), 'payu_notify_rejected');
		if ($raw === null) {
			return;
		}
		$signature = (string) ($_SERVER['HTTP_OPENPAYU_SIGNATURE'] ?? $_SERVER['HTTP_X_OPENPAYU_SIGNATURE'] ?? '');
		if (!PayU::verifyNotification($raw, $signature)) {
			self::refuse('payu_notify_rejected', 'bad signature, ' . strlen($raw) . ' bytes');
			return;
		}

		$body = json_decode($raw, true) ?: [];
		$isRefund = is_array($body['refund'] ?? null);
		$order = is_array($body['order'] ?? null) ? $body['order'] : [];
		$extOrderId = (string) (($isRefund ? $body : $order)['extOrderId'] ?? '');
		$status = strtoupper((string) (($isRefund ? $body['refund'] : $order)['status'] ?? ''));
		PaymentRepository::recordProviderEvent('payu', hash('sha256', $raw), $extOrderId, $status);

		try {
			$payment = $extOrderId !== '' ? PaymentRepository::findOrFail($extOrderId) : null;
			if (!$payment && $isRefund && !empty($body['orderId'])) {
				$payment = PaymentRepository::findOrFail((string) $body['orderId'], 'provider_order_id');
			}
		} catch (Throwable $e) {
			error_log('PayU notification could not be stored: ' . $e->getMessage());
			self::answer(503, false);
			return;
		}
		if (!$payment || (string) ($payment['provider'] ?? '') !== 'payu') {
			AuditService::logOncePerWindow('payu_notify_unknown_order', $extOrderId);
			self::answer(200, true);
			return;
		}
		if ($isRefund) {
			self::payuRefund($payment, $body['refund'], $status);
			return;
		}

		if ($status !== 'COMPLETED') {
			PaymentRepository::setStatus(
				$extOrderId,
				in_array($status, ['CANCELED', 'REJECTED'], true) ? PaymentRepository::CANCELED : PaymentRepository::PENDING
			);
			self::answer(200, true);
			return;
		}

		$granted = PaymentReconciler::fulfil(
			$payment,
			(int) ($order['totalAmount'] ?? 0),
			(string) ($order['currencyCode'] ?? ''),
			'notify'
		);
		if (!$granted && self::shouldRetry($extOrderId)) {
			self::answer(503, false);
			return;
		}
		self::answer(200, true);
	}

	/**
	 * @param array<string, mixed> $payment
	 * @param array<string, mixed> $refund
	 */
	private static function payuRefund(array $payment, array $refund, string $status): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		if ((string) $payment['status'] === PaymentRepository::REFUNDED) {
			self::answer(200, true);
			return;
		}
		$token = (string) $payment['status'] === PaymentRepository::REFUNDING ? (string) ($payment['processing_token'] ?? '') : '';
		if ((int) ($refund['amount'] ?? 0) !== (int) $payment['amount_minor']) {
			Database::logAudit('payu_refund_partial', $extOrderId . ' ' . (int) ($refund['amount'] ?? 0) . ' ' . $status);
			if ($status === 'FINALIZED') {
				PaymentRefunds::tellAdmins(
					$payment,
					'partial:' . (string) ($refund['refundId'] ?? ''),
					'partial',
					PaymentRefunds::amountLabel(['amount_minor' => (int) ($refund['amount'] ?? 0)] + $payment)
				);
			}
			self::answer(200, true);
			return;
		}
		if ($status === 'CANCELED') {
			if ($token !== '') {
				PaymentRefunds::refused($payment, $token, 'refused by the provider');
			}
			self::answer(200, true);
			return;
		}
		if ($status !== 'FINALIZED') {
			self::answer(200, true);
			return;
		}
		if ($token === '') {
			$token = (string) RefundLedger::claim($extOrderId);
		}
		$done = $token !== ''
			? PaymentRefunds::complete($payment, $token, (int) (RefundLedger::context($payment)['actorId'] ?? 0))
			: ['state' => 'failed'];
		self::answer($done['state'] === 'ok' ? 200 : 503, $done['state'] === 'ok');
	}

	private static function bounce(string $url, string $code): never
	{
		header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . 'err=' . urlencode($code));
		exit;
	}
}
