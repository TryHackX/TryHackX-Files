<?php

final class PaymentReconciler
{
	private const PAID = ['COMPLETED'];

	private const HELD = ['WAITING_FOR_CONFIRMATION'];

	private const DEAD = ['CANCELED', 'REJECTED'];

	private const GIVE_UP_AFTER = 72 * 3600;

	private const UNKNOWN_GIVE_UP_AFTER = 7 * 86400;

	private const SWEEP_LIMIT = 200;
	private const SWEEP_SECONDS = 60;
	private const SILENT_LIMIT = 3;
	private const NOTICE_AFTER = 3600;

	private const RENEWABLE = ['active', 'expired', 'pending', 'paused', 'rejected'];

	public const PERMANENT = 'permanent:';

	public static function isPermanentError(?string $error): bool
	{
		return $error !== null && str_starts_with($error, self::PERMANENT);
	}

	private static function snapshottedProduct(array $payment, string $expectedType): ?array
	{
		$snapshot = json_decode((string) ($payment['product_snapshot'] ?? ''), true);
		if (!is_array($snapshot)
			|| (string) ($snapshot['type'] ?? '') !== $expectedType
			|| !is_array($snapshot['product'] ?? null)) {
			return null;
		}
		return $snapshot['product'];
	}

	/** @return list<int>|null */
	private static function paidAdChildren(array $payment): ?array
	{
		$children = PaymentRepository::meta($payment)['children'] ?? null;
		return is_array($children) ? array_values(array_map('intval', $children)) : null;
	}

	public static function reconcile(array $payment, bool &$silent = false): string
	{
		$silent = false;
		$status = (string) ($payment['status'] ?? PaymentRepository::NEW);
		if (in_array($status, [
			PaymentRepository::COMPLETED,
			PaymentRepository::CANCELED,
			PaymentRepository::REFUNDING,
			PaymentRepository::REFUNDED,
		], true)) {
			return $status;
		}
		if ($status === PaymentRepository::PROCESSING
			&& (int) ($payment['processing_expires_at'] ?? 0) > time()) {
			return $status;
		}

		if ((string) ($payment['provider'] ?? '') === 'przelewy24') {
			return self::reconcileP24($payment, $status, $silent);
		}
		$orderId = (string) ($payment['provider_order_id'] ?? '');
		if ($orderId === '') {
			return self::lapse($payment, self::GIVE_UP_AFTER, $status);
		}

		$order = PayU::orderStatus($orderId);
		if ($order === null) {
			$silent = true;
			return self::lapse($payment, self::UNKNOWN_GIVE_UP_AFTER, $status);
		}

		$providerStatus = strtoupper((string) ($order['status'] ?? ''));

		if (in_array($providerStatus, self::DEAD, true)) {
			PaymentRepository::setStatus((string) $payment['ext_order_id'], PaymentRepository::CANCELED);
			return PaymentRepository::CANCELED;
		}

		if (in_array($providerStatus, self::HELD, true)) {
			if (!PayU::captureOrder($orderId)) {
				if (self::age($payment) > self::UNKNOWN_GIVE_UP_AFTER) {
					self::park($payment, 'capture_failed');
				}
				return $status;
			}
			$providerStatus = 'COMPLETED';
		}

		if (!in_array($providerStatus, self::PAID, true)) {
			PaymentRepository::setStatus((string) $payment['ext_order_id'], PaymentRepository::PENDING);
			return self::lapse($payment, self::GIVE_UP_AFTER, PaymentRepository::PENDING);
		}

		return self::settle($payment, (int) ($order['totalAmount'] ?? 0), (string) ($order['currencyCode'] ?? ''), 'poll', $status);
	}

	private static function reconcileP24(array $payment, string $status, bool &$silent): string
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$order = P24::orderStatus($extOrderId);
		if ($order === null) {
			$silent = true;
			return self::lapse($payment, self::GIVE_UP_AFTER, $status);
		}
		$providerStatus = (int) ($order['status'] ?? 0);
		if ($providerStatus === 3) {
			PaymentRepository::setStatus($extOrderId, PaymentRepository::CANCELED);
			return PaymentRepository::CANCELED;
		}
		if (!in_array($providerStatus, [1, 2], true)) {
			PaymentRepository::setStatus($extOrderId, PaymentRepository::PENDING);
			return self::lapse($payment, self::GIVE_UP_AFTER, PaymentRepository::PENDING);
		}

		$orderId = (int) ($order['orderId'] ?? 0);
		$amount = (int) ($order['amount'] ?? 0);
		$currency = strtoupper((string) ($order['currency'] ?? ''));
		if ($orderId < 1 || $amount !== (int) $payment['amount_minor']
			|| $currency !== strtoupper((string) $payment['currency'])) {
			self::park($payment, 'p24_poll_mismatch');
			return $status;
		}
		$knownOrderId = (int) ($payment['provider_order_id'] ?? 0);
		if ($knownOrderId > 0 && $knownOrderId !== $orderId) {
			self::park($payment, 'p24_order_id_mismatch');
			return $status;
		}
		if ($knownOrderId < 1) {
			PaymentRepository::setProviderOrderId($extOrderId, (string) $orderId);
			$payment['provider_order_id'] = (string) $orderId;
		}
		if ($providerStatus === 1 && !P24::verifyTransaction($extOrderId, $orderId, $amount, $currency)) {
			return $status;
		}
		return self::settle($payment, $amount, $currency, 'p24-poll', $status);
	}

	private static function age(array $payment): int
	{
		return time() - (int) $payment['created_at'];
	}

	private static function lapse(array $payment, int $after, string $status): string
	{
		if (self::age($payment) <= $after) {
			return $status;
		}
		PaymentRepository::setStatus((string) $payment['ext_order_id'], PaymentRepository::CANCELED);
		return PaymentRepository::CANCELED;
	}

	private static function settle(array $payment, int $amount, string $currency, string $via, string $status): string
	{
		if (self::fulfil($payment, $amount, $currency, $via)) {
			return PaymentRepository::COMPLETED;
		}
		$fresh = PaymentRepository::byExtOrderId((string) $payment['ext_order_id']);
		return (string) ($fresh['status'] ?? $status);
	}

	public static function fulfil(array $payment, int $paidMinor, string $currency, string $via): bool
	{
		$extOrderId = (string) $payment['ext_order_id'];

		if ($paidMinor < (int) $payment['amount_minor'] || strtoupper($currency) !== strtoupper((string) $payment['currency'])) {
			self::park(
				$payment,
				'amount_or_currency_mismatch',
				'got ' . $paidMinor . ' ' . $currency . ', expected ' . $payment['amount_minor'] . ' ' . $payment['currency']
			);
			return false;
		}

		$pdo = Database::getInstance();
		if (!$pdo || $pdo->inTransaction()) {
			GrantLedger::noteError($extOrderId, 'transaction_unavailable');
			return false;
		}

		$claim = GrantLedger::claim($extOrderId);
		if (($claim['state'] ?? '') === GrantLedger::CLAIM_COMPLETED) {
			return true;
		}
		if (($claim['state'] ?? '') !== GrantLedger::CLAIM_ACQUIRED) {
			if (($claim['state'] ?? '') === GrantLedger::CLAIM_ERROR) {
				GrantLedger::noteError($extOrderId, 'claim_failed');
			}
			return false;
		}
		$token = (string) ($claim['token'] ?? '');

		try {
			if (!$pdo->beginTransaction() || !GrantLedger::lock($extOrderId, $token)) {
				throw new RuntimeException('Unable to lock the payment fulfilment lease.');
			}
		} catch (Throwable $e) {
			error_log('Payment fulfilment transaction failed for ' . $extOrderId . ': ' . $e->getMessage());
			return self::finishGrant($pdo, $payment, $via, $token, self::failed('transaction_start_failed'));
		}

		try {
			self::lockProductTarget($pdo, $payment);
			$delivery = match ((string) ($payment['kind'] ?? PaymentRepository::KIND_PURCHASE)) {
				PaymentRepository::KIND_AD_ADDON => self::deliverAdAddons($payment, $via),
				PaymentRepository::KIND_AD => self::deliverAd($payment, $via),
				default => self::deliverPlan($payment, $via),
			};
		} catch (Throwable $e) {
			error_log('Payment fulfilment failed for ' . $extOrderId . ': ' . $e->getMessage());
			$delivery = self::failed('internal_error');
		}
		return self::finishGrant($pdo, $payment, $via, $token, $delivery);
	}

	/**
	 * @param array{0: string, 1: string}|array{} $audit
	 * @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable}
	 */
	private static function failed(string $error, array $audit = []): array
	{
		return ['ok' => false, 'error' => $error, 'audit' => $audit, 'after' => null];
	}

	/** @return array{ok: bool, error: string, audit: array{}, after: ?callable} */
	private static function delivered(callable $after): array
	{
		return ['ok' => true, 'error' => '', 'audit' => [], 'after' => $after];
	}

	private static function panelLink(string $tab): string
	{
		return filehostUrl('/panel.php?tab=' . $tab);
	}

	/** @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} */
	private static function deliverPlan(array $payment, string $via): array
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$userId = (int) ($payment['user_id'] ?? 0);
		$plan = self::snapshottedProduct($payment, 'plan');
		if (!$plan) {
			return self::failed(self::PERMANENT . 'plan_missing', ['payment_plan_missing', $extOrderId]);
		}
		$targetGroup = !empty($plan['group_id']) ? GroupRepository::getById((int) $plan['group_id']) : null;
		if (!$targetGroup || ($targetGroup['slug'] ?? null) === 'moderator') {
			return self::failed(self::PERMANENT . 'plan_group_missing');
		}
		if ($userId <= 0 || !Database::getUserById($userId)) {
			return self::failed(self::PERMANENT . 'buyer_gone');
		}

		$promo = (string) (PaymentRepository::meta($payment)['promo'] ?? '');
		$detail = $payment['provider'] . ' (' . $via . '), plan #' . $plan['id'] . ', order ' . $extOrderId
			. ($promo !== '' ? ', code ' . $promo : '');
		$result = PlanRepository::grant($userId, $plan, null, $extOrderId);
		if (!empty($result['success']) && $promo !== '' && !PromoCodeRepository::commitReservation($extOrderId)) {
			return self::failed('promo_reservation_failed', ['payment_grant_failed', $detail]);
		}
		if (empty($result['success']) || !PaymentRepository::mergeMeta($extOrderId, ['_grant' => $result['interval'] ?? null])) {
			return self::failed('plan_grant_failed', ['payment_grant_failed', $detail]);
		}
		Database::logAudit('payment_completed', $detail, $userId);

		$expires = (int) ($result['expires_at'] ?? 0);
		return self::delivered(static function () use ($userId, $plan, $expires): void {
			Notifications::send($userId, 'payment.completed', [
				'subject' => (string) $plan['name'],
				'data' => Notifications::until($expires),
				'link' => self::panelLink('premium'),
			]);
		});
	}

	/** @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} */
	private static function deliverAdAddons(array $payment, string $via): array
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$adId = (int) ($payment['ad_id'] ?? 0);
		$detail = $payment['provider'] . ' (' . $via . '), ad #' . $adId . ', order ' . $extOrderId;
		$children = self::paidAdChildren($payment);
		$paidUntil = PaymentRepository::meta($payment)['paid_until'] ?? null;
		if ($adId < 1 || !AdLifecycle::markAddonsPaid($adId, $children, is_int($paidUntil) ? $paidUntil : null)) {
			return self::failed(
				self::adFailureReason($adId, 'addons', $children, 'ad_addons_failed'),
				['ad_payment_orphan', $detail]
			);
		}
		Database::logAudit('ad_addons_paid', $detail, (int) $payment['user_id']);
		return self::delivered(self::announceForReview($payment, AdRepository::get($adId)));
	}

	/** @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} */
	private static function deliverAd(array $payment, string $via): array
	{
		$adId = (int) ($payment['ad_id'] ?? 0);
		$detail = $payment['provider'] . ' (' . $via . '), ad #' . $adId . ', order ' . $payment['ext_order_id'];
		$package = self::snapshottedProduct($payment, 'ad_package');
		if ($package && ($package['kind'] ?? 'placement') === 'boost') {
			return self::deliverAdBoost($payment, $package, $adId, $detail);
		}
		$ad = AdRepository::get($adId);
		if ($ad && $package && $ad['ends_at'] !== null && in_array($ad['status'], self::RENEWABLE, true)) {
			return self::deliverAdRenewal($payment, $package, $ad, $detail);
		}

		if ($adId < 1 || !AdLifecycle::markPaid($adId, $package ?: [], self::paidAdChildren($payment))) {
			return self::failed(self::adFailureReason($adId, 'draft', null, 'ad_mark_paid_failed'), ['ad_payment_orphan', $detail]);
		}
		Database::logAudit('ad_payment_completed', $detail, (int) $payment['user_id']);
		return self::delivered(self::announceForReview($payment, AdRepository::get($adId)));
	}

	/** @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} */
	private static function deliverAdBoost(array $payment, array $package, int $adId, string $detail): array
	{
		if ($adId < 1 || !AdLifecycle::applyBoost($adId, $package)) {
			return self::failed(self::adFailureReason($adId, 'root', null, 'ad_boost_failed'), ['ad_payment_orphan', $detail]);
		}
		Database::logAudit('ad_boost_applied', $detail, (int) $payment['user_id']);
		$ad = AdRepository::get($adId) ?? [];
		return self::delivered(static function () use ($payment, $ad): void {
			Notifications::send((int) $payment['user_id'], 'ad.boosted', [
				'subject' => (string) ($ad['name'] ?? $payment['ext_order_id']),
				'data' => Notifications::until((int) ($ad['boost_until'] ?? time())),
				'link' => self::panelLink('myads'),
			]);
		});
	}

	/** @return array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} */
	private static function deliverAdRenewal(array $payment, array $package, array $ad, string $detail): array
	{
		$adId = (int) $ad['id'];
		if ($ad['status'] === 'expired') {
			foreach ((array) (PaymentRepository::meta($payment)['drop'] ?? []) as $dropId) {
				$child = AdRepository::get((int) $dropId);
				if ($child && (int) ($child['parent_ad_id'] ?? 0) === $adId) {
					AdRepository::delete((int) $dropId);
				}
			}
		}
		if (!AdLifecycle::renew($adId, $package, self::paidAdChildren($payment))) {
			return self::failed(self::adFailureReason($adId, 'renewable', null, 'ad_renew_failed'), ['ad_payment_orphan', $detail]);
		}
		Database::logAudit('ad_renewed', $detail, (int) $payment['user_id']);
		$until = (int) (AdRepository::get($adId)['ends_at'] ?? time());
		return self::delivered(static function () use ($payment, $ad, $until): void {
			Notifications::send((int) $payment['user_id'], 'ad.renewed', [
				'subject' => (string) $ad['name'],
				'data' => Notifications::until($until),
				'link' => self::panelLink('myads'),
			]);
		});
	}

	private static function announceForReview(array $payment, ?array $ad): callable
	{
		return static function () use ($payment, $ad): void {
			$name = (string) ($ad['name'] ?? $payment['ext_order_id']);
			Notifications::send((int) $payment['user_id'], 'ad.paid', [
				'subject' => $name,
				'link' => self::panelLink('myads'),
			]);
			Notifications::tellStaff('ad.submitted', [
				'subject' => $name,
				'link' => self::panelLink('moderate&mstab=ads&astab=queue'),
			]);
		};
	}

	private static function lockProductTarget(PDO $pdo, array $payment): void
	{
		$kind = (string) ($payment['kind'] ?? PaymentRepository::KIND_PURCHASE);
		if (in_array($kind, [PaymentRepository::KIND_AD, PaymentRepository::KIND_AD_ADDON], true)) {
			$adId = (int) ($payment['ad_id'] ?? 0);
			if ($adId <= 0) {
				return;
			}
			$stmt = $pdo->prepare("SELECT `id` FROM `" . Database::table('ads') . "`
				WHERE `id` = ? OR `parent_ad_id` = ? ORDER BY `id` FOR UPDATE");
			$stmt->execute([$adId, $adId]);
			$stmt->fetchAll(PDO::FETCH_COLUMN);
			return;
		}

		$userId = (int) ($payment['user_id'] ?? 0);
		if ($userId <= 0) {
			return;
		}

		$groupId = (int) (self::snapshottedProduct($payment, 'plan')['group_id'] ?? 0);
		if ($groupId > 0) {
			$groupStmt = $pdo->prepare(
				"SELECT `id` FROM `" . Database::table('groups') . "` WHERE `id` = ? FOR UPDATE"
			);
			$groupStmt->execute([$groupId]);
			$groupStmt->fetchColumn();
		}
		$stmt = $pdo->prepare("SELECT `id` FROM `" . Database::table('users') . "`
			WHERE `id` = ? FOR UPDATE");
		$stmt->execute([$userId]);
		$stmt->fetchColumn();
	}

	/** @param array{ok: bool, error: string, audit: array{0: string, 1: string}|array{}, after: ?callable} $delivery */
	private static function finishGrant(PDO $pdo, array $payment, string $via, string $token, array $delivery): bool
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$error = $delivery['error'];

		if ($delivery['ok']) {
			try {
				if (!GrantLedger::complete($extOrderId, $token)) {
					$error = 'finalize_failed';
				} elseif ($pdo->commit()) {
					if ($delivery['after'] !== null) {
						try {
							$delivery['after']();
						} catch (Throwable $e) {
							error_log('Payment success notification failed for ' . $extOrderId . ': ' . $e->getMessage());
						}
					}
					return true;
				} else {
					$error = 'commit_failed';
				}
			} catch (Throwable $e) {
				$error = 'commit_failed';
				error_log('Payment fulfilment commit failed for ' . $extOrderId . ': ' . $e->getMessage());
			}
		}

		if ($pdo->inTransaction()) {
			try {
				$pdo->rollBack();
			} catch (Throwable $e) {
				error_log('Payment fulfilment rollback failed for ' . $extOrderId . ': ' . $e->getMessage());
			}
		}

		$fresh = PaymentRepository::byExtOrderId($extOrderId);
		if ($fresh && (string) ($fresh['status'] ?? '') === PaymentRepository::COMPLETED
			&& $fresh['granted_at'] !== null) {
			return true;
		}

		if ($pdo->inTransaction()) {
			return false;
		}

		if (!GrantLedger::fail($extOrderId, $token, $error)) {
			return false;
		}

		$userId = (int) ($payment['user_id'] ?? 0) ?: null;
		if (count($delivery['audit']) === 2) {
			Database::logAudit((string) $delivery['audit'][0], (string) $delivery['audit'][1], $userId);
		}
		$permanent = self::isPermanentError($error);
		Database::logAudit(
			$permanent ? 'payment_fulfillment_stuck' : 'payment_fulfillment_failed',
			$payment['provider'] . ' (' . $via . '), order ' . $extOrderId . ', reason ' . $error,
			$userId
		);
		if ($permanent) {
			self::notifyHeldOnce($payment);
			self::notifyStaffOnce($payment);
			return false;
		}
		$paidAt = (int) (PaymentRepository::meta($fresh ?? $payment)['_paid_at'] ?? 0);
		if ($paidAt < 1) {
			PaymentRepository::mergeMeta($extOrderId, ['_paid_at' => time()]);
		} elseif (time() - $paidAt >= self::NOTICE_AFTER) {
			self::notifyHeldOnce($payment);
		}
		return false;
	}

	/** @param list<int>|null $childIds */
	private static function adFailureReason(int $adId, string $deliverableWhen, ?array $childIds, string $transient): string
	{
		if ($adId <= 0) {
			return self::PERMANENT . 'ad_gone';
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $transient;
		}
		try {
			$stmt = $pdo->prepare("SELECT `status`, `parent_ad_id`, `ends_at` FROM `" . Database::table('ads') . "` WHERE `id` = ?");
			$stmt->execute([$adId]);
			$ad = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$ad || !empty($ad['parent_ad_id'])) {
				return self::PERMANENT . 'ad_gone';
			}
			if ($deliverableWhen === 'draft') {
				$deliverable = $ad['status'] === 'draft';
			} elseif ($deliverableWhen === 'renewable') {
				$deliverable = $ad['ends_at'] !== null && in_array($ad['status'], self::RENEWABLE, true);
			} elseif ($deliverableWhen === 'addons') {
				$params = [$adId];
				$only = '';
				if ($childIds !== null) {
					if ($childIds === []) {
						return self::PERMANENT . 'ad_not_deliverable';
					}
					$only = ' AND `id` IN (' . implode(',', array_fill(0, count($childIds), '?')) . ')';
					$params = array_merge($params, $childIds);
				}
				$drafts = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('ads') . "`
					WHERE `parent_ad_id` = ? AND `status` = 'draft'{$only}");
				$drafts->execute($params);
				$deliverable = (int) $drafts->fetchColumn() > 0;
			} else {
				$deliverable = true;
			}
			return $deliverable ? $transient : self::PERMANENT . 'ad_not_deliverable';
		} catch (Throwable $e) {
			return $transient;
		}
	}

	private static function park(array $payment, string $reason, string $detail = ''): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		if (!self::isPermanentError($payment['fulfillment_last_error'] ?? null)) {
			Database::logAudit(
				str_ends_with($reason, '_mismatch') ? 'payment_amount_mismatch' : 'payment_held',
				$extOrderId . ': ' . ($detail !== '' ? $detail : $reason),
				(int) ($payment['user_id'] ?? 0) ?: null
			);
		}
		GrantLedger::noteError($extOrderId, self::PERMANENT . $reason);
		self::notifyHeldOnce($payment);
		self::notifyStaffOnce($payment);
	}

	private static function notifyStaffOnce(array $payment): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		try {
			Notifications::tellStaff('payment.stuck', [
				'subject' => $extOrderId,
				'group' => 'payment.stuck:' . $extOrderId,
				'once' => true,
				'link' => self::panelLink('premium&ptab=payments&order=' . rawurlencode($extOrderId)),
			]);
		} catch (Throwable $e) {
			error_log('Stuck payment notification failed for ' . $extOrderId . ': ' . $e->getMessage());
		}
	}

	private static function notifyHeldOnce(array $payment): void
	{
		$extOrderId = (string) $payment['ext_order_id'];
		$isAd = in_array($payment['kind'] ?? '', [PaymentRepository::KIND_AD, PaymentRepository::KIND_AD_ADDON], true);
		try {
			Notifications::send((int) ($payment['user_id'] ?? 0), 'payment.held', [
				'subject' => PaymentRefunds::subject($payment),
				'data' => ['amount' => PaymentRefunds::amountLabel($payment)],
				'group' => 'payment.held:' . $extOrderId,
				'once' => true,
				'link' => self::panelLink($isAd ? 'myads' : 'premium'),
			]);
		} catch (Throwable $e) {
			error_log('Held payment notification failed for ' . $extOrderId . ': ' . $e->getMessage());
		}
	}

	public static function retry(array $payment): string
	{
		$extOrderId = (string) $payment['ext_order_id'];
		GrantLedger::clearError($extOrderId);
		$fresh = PaymentRepository::byExtOrderId($extOrderId);
		return $fresh ? self::reconcile($fresh) : PaymentRepository::NEW;
	}

	/** @return array{checked: int, completed: int, canceled: int, refunds: int, skipped: int} */
	public static function sweepPending(int $budgetSeconds = self::SWEEP_SECONDS): array
	{
		$out = ['checked' => 0, 'completed' => 0, 'canceled' => 0, 'refunds' => 0, 'skipped' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$silence = [];

		foreach (RefundLedger::toCheck() as $row) {
			$provider = (string) $row['provider'];
			if (microtime(true) >= $deadline || ($silence[$provider] ?? 0) >= self::SILENT_LIMIT) {
				$out['skipped']++;
				continue;
			}
			$answer = PaymentRefunds::check($row);
			$silence[$provider] = $answer === 'unknown' ? ($silence[$provider] ?? 0) + 1 : 0;
			$out['refunds'] += $answer === 'done' ? 1 : 0;
		}

		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('payments') . "`
				WHERE `granted_at` IS NULL AND (
					`status` IN (?, ?)
					OR (`status` = ? AND (`processing_expires_at` IS NULL OR `processing_expires_at` <= ?))
				)
				AND (`fulfillment_last_error` IS NULL OR `fulfillment_last_error` NOT LIKE ?)
				ORDER BY `updated_at` ASC, `id` ASC LIMIT " . self::SWEEP_LIMIT);
			$stmt->execute([
				PaymentRepository::NEW,
				PaymentRepository::PENDING,
				PaymentRepository::PROCESSING,
				time(),
				self::PERMANENT . '%',
			]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return $out;
		}

		foreach ($rows as $row) {
			$provider = (string) $row['provider'];
			if (microtime(true) >= $deadline || ($silence[$provider] ?? 0) >= self::SILENT_LIMIT) {
				$out['skipped']++;
				continue;
			}
			$out['checked']++;
			$silent = false;
			$status = self::reconcile($row, $silent);
			$silence[$provider] = $silent ? ($silence[$provider] ?? 0) + 1 : 0;
			PaymentRepository::touch((string) $row['ext_order_id']);
			if ($status === PaymentRepository::COMPLETED) {
				$out['completed']++;
			} elseif ($status === PaymentRepository::CANCELED) {
				$out['canceled']++;
			}
		}
		return $out;
	}
}
