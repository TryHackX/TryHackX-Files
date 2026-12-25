<?php

final class PromoController
{

	public static function handlePromoCheck()
	{
		$busy = false;
		$row = PromoCodeRepository::validate((string) ($_GET['code'] ?? ''), null, (int) $_SESSION['user_id'], $busy);
		$scopePlanId = $row && ($row['scope'] ?? 'all') === 'plan' ? (int) ($row['plan_id'] ?? 0) : 0;
		$prices = [];
		$planName = '';
		foreach ($row ? PlanRepository::enabled() : [] as $plan) {
			if (($plan['kind'] ?? 'paid') !== 'paid' || $plan['checkout_type'] !== 'builtin'
				|| ($scopePlanId > 0 && (int) $plan['id'] !== $scopePlanId)) {
				continue;
			}
			$planName = $scopePlanId > 0 ? (string) $plan['name'] : '';
			$prices[(string) $plan['id']] = PaymentRefunds::amountLabel([
				'amount_minor' => PromoCodeRepository::discountedAmount($row, (int) $plan['amount_minor']),
				'currency' => $plan['currency'],
			]);
		}
		if (!$row || $prices === []) {
			echo json_encode(['success' => true, 'valid' => false, 'busy' => $busy]);
			return;
		}
		echo json_encode([
			'success' => true,
			'valid' => true,
			'code' => (string) $row['code'],
			'percentOff' => (int) $row['percent_off'],
			'scope' => (string) ($row['scope'] ?? 'all'),
			'planId' => $scopePlanId,
			'planName' => $planName,
			'prices' => $prices,
		]);
	}

	public static function handleAdminPromoCodes()
	{
		echo json_encode(['success' => true, 'codes' => array_map(fn($c) => [
			'id' => (int) $c['id'],
			'code' => (string) $c['code'],
			'scope' => (string) ($c['scope'] ?? 'all'),
			'planId' => isset($c['plan_id']) ? (int) $c['plan_id'] : 0,
			'planName' => (string) ($c['plan_name'] ?? ''),
			'percentOff' => (int) $c['percent_off'],
			'maxUses' => (int) $c['max_uses'],
			'usedCount' => (int) $c['used_count'],
			'reservedCount' => (int) $c['reserved_count'],
			'expiresAt' => $c['expires_at'] !== null ? (int) $c['expires_at'] : null,
			'enabled' => !empty($c['enabled']),
			'createdAt' => (int) $c['created_at'],
		], PromoCodeRepository::all())]);
	}

	public static function handleAdminPromoCodeSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		$expires = null;
		if (is_string($input['expires_at'] ?? null) && trim($input['expires_at']) !== '') {
			$ts = strtotime(trim($input['expires_at']) . ' 23:59:59');
			$expires = $ts !== false ? $ts : null;
		}
		$res = PromoCodeRepository::save($id ?: null, [
			'code' => (string) ($input['code'] ?? ''),
			'scope' => (string) ($input['scope'] ?? 'all'),
			'plan_id' => (int) ($input['plan_id'] ?? 0),
			'percent_off' => $input['percent_off'] ?? null,
			'max_uses' => (int) ($input['max_uses'] ?? 0),
			'expires_at' => $expires,
			'enabled' => !empty($input['enabled']),
		]);
		if (empty($res['success'])) {
			echo json_encode(['success' => false, 'error' => __('panel.promo.err_' . ($res['error'] ?? 'db'))]);
			return;
		}
		Database::logAudit($id ? 'promo_code_updated' : 'promo_code_created', (string) ($input['code'] ?? ''));
		echo json_encode($res);
	}

	public static function handleAdminPromoCodeDelete()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if ($id && PromoCodeRepository::wasUsed($id)) {
			echo json_encode(['success' => false, 'error' => __('panel.promo.err_used')]);
			return;
		}
		if (!$id || !PromoCodeRepository::delete($id)) {
			echo json_encode(['success' => false, 'error' => __('common.error')]);
			return;
		}
		Database::logAudit('promo_code_deleted', '#' . $id);
		echo json_encode(['success' => true]);
	}
}
