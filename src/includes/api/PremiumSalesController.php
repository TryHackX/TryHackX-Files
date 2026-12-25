<?php

final class PremiumSalesController
{

	public static function handlePremiumOverview()
	{
		$days = max(1, min(365, (int) ($_GET['days'] ?? 30)));
		echo json_encode([
			'success' => true,
			'days' => $days,
			'stats' => PaymentStats::totals($days),
			'series' => PaymentStats::series($days),
			'plans' => array_map(fn($p) => [
				'id' => (int) $p['id'],
				'name' => (string) $p['name'],
				'enabled' => !empty($p['enabled']),
				'amountMinor' => (int) ($p['amount_minor'] ?? 0),
				'currency' => (string) ($p['currency'] ?? 'PLN'),
				'durationDays' => (int) $p['duration_days'],
			], PlanRepository::all()),
		]);
	}

	public static function handlePremiumPayments()
	{
		$res = PaymentStats::browse([
			'page' => requestedPage(),
			'per_page' => (int) ($_GET['per_page'] ?? 20),
			'status' => (string) ($_GET['status'] ?? ''),
			'kind' => (string) ($_GET['kind'] ?? ''),
			'search' => (string) ($_GET['search'] ?? ''),
		]);
		$res['payments'] = array_map(static function (array $row): array {
			$reason = (string) $row['stuck_reason'];
			$key = 'panel.prem.stuck_' . $reason;
			$row['stuck_text'] = $row['stuck'] ? (Lang::has($key) ? __($key) : __('panel.prem.stuck_other', ['reason' => $reason])) : '';
			$row['refundable'] = PaymentRefunds::isRefundable([
				'fulfillment_last_error' => $row['stuck'] ? PaymentReconciler::PERMANENT . $reason : null,
			] + $row) && ($row['stuck'] || $row['kind'] === PaymentRepository::KIND_PURCHASE);
			return $row;
		}, $res['payments']);
		echo json_encode([
			'success' => true,
			'invoicesEnabled' => Database::getSetting('invoice_enabled', '0') === '1',
		] + $res);
	}

	/** @return array<string, mixed>|null */
	private static function requestedPayment(string $extOrderId): ?array
	{
		$payment = $extOrderId !== '' ? PaymentRepository::byExtOrderId($extOrderId) : null;
		if ($payment && PaymentRefunds::isRefundable($payment)
			&& (empty($payment['granted_at']) || $payment['kind'] === PaymentRepository::KIND_PURCHASE)) {
			return $payment;
		}
		$busy = $payment && (string) $payment['status'] === PaymentRepository::REFUNDING;
		http_response_code($busy ? 409 : 200);
		echo json_encode(['success' => false, 'error' => __($busy ? 'panel.prem.refund_in_progress' : 'panel.prem.refund_not_refundable')]);
		return null;
	}

	public static function handlePremiumRefundPreview(): void
	{
		$payment = self::requestedPayment(trim((string) ($_GET['ext_order_id'] ?? '')));
		if ($payment === null) {
			return;
		}
		$preview = RefundLedger::preview($payment);
		$until = $preview['expires_at'] !== null ? Clock::date($preview['expires_at']) : '';
		$key = empty($payment['granted_at'])
			? 'undelivered'
			: $preview['action'] . ($preview['action'] === 'restored' && $until === '' ? '_forever' : '');
		echo json_encode([
			'success' => true,
			'provider' => $payment['provider'] === 'payu' ? 'PayU' : 'Przelewy24',
			'amount' => PaymentRefunds::amountLabel($payment),
			'effect' => __('panel.prem.refund_effect_' . $key, ['until' => $until, 'group' => $preview['group_name']]),
		]);
	}

	public static function handleAdminPremiumRefund()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$payment = self::requestedPayment(trim((string) ($input['ext_order_id'] ?? '')));
		if ($payment === null) {
			return;
		}
		$res = PaymentRefunds::request($payment, (int) $_SESSION['user_id']);
		if ($res['state'] === 'failed') {
			echo json_encode(['success' => false, 'error' => self::refundError($res['error'])]);
			return;
		}
		echo json_encode([
			'success' => true,
			'pending' => $res['state'] === 'pending',
			'unanswered' => $res['error'] === 'refund_unanswered',
			'revoked' => $res['action'] === 'revoked',
		]);
	}

	public static function refundError(string $code): string
	{
		return match ($code) {
			'no_refundable_payment' => __('panel.prem.refund_not_refundable'),
			'refund_in_progress' => __('panel.prem.refund_in_progress'),
			'refund_context_failed', 'refund_finalize_failed' => __('api.db_error'),
			default => __('panel.ads.refund_failed', ['err' => $code]),
		};
	}

	public static function handleAdminPremiumRetry(): void
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$extOrderId = trim((string) ($input['ext_order_id'] ?? ''));
		$payment = $extOrderId !== '' ? PaymentRepository::byExtOrderId($extOrderId) : null;
		if (!$payment || !empty($payment['granted_at'])
			|| !PaymentReconciler::isPermanentError($payment['fulfillment_last_error'] ?? null)) {
			echo json_encode(['success' => false, 'error' => __('panel.prem.retry_not_stuck')]);
			return;
		}
		$status = PaymentReconciler::retry($payment);
		Database::logAudit('payment_retried', $extOrderId . ', ' . $status, (int) ($payment['user_id'] ?? 0) ?: null);
		$done = $status === PaymentRepository::COMPLETED;
		echo json_encode(['success' => $done] + ($done
			? ['message' => __('panel.prem.retry_done')]
			: ['error' => __('panel.prem.retry_failed')]));
	}

	public static function handlePremiumSubscribers()
	{
		$search = is_string($_GET['search'] ?? null) ? $_GET['search'] : '';
		$response = ['success' => true] + PaymentStats::subscribers(requestedPage(), 20, $search);
		if (Permissions::has('premium.grants')) {
			$response['plans'] = PlanRepository::grantable();
		}
		if (Permissions::has('premium.bulk_grants')) {
			$response['groups'] = array_values(array_map(static fn(array $group): array => [
				'id' => (int) $group['id'],
				'name' => (string) $group['name'],
			], array_filter(GroupRepository::all(), static fn(array $group): bool => ($group['slug'] ?? '') !== 'guest')));
		}
		echo json_encode($response);
	}
}
