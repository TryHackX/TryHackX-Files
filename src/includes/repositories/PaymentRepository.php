<?php

final class PaymentRepository
{
	public const NEW = 'NEW';
	public const PENDING = 'PENDING';
	public const PROCESSING = 'PROCESSING';
	public const COMPLETED = 'COMPLETED';
	public const CANCELED = 'CANCELED';
	public const REFUNDING = 'REFUNDING';
	public const REFUNDED = 'REFUNDED';

	public const DAY = 86400;

	/** @return array<string, mixed> */
	public static function meta(array $payment): array
	{
		$meta = json_decode((string) ($payment['meta'] ?? ''), true);
		return is_array($meta) ? $meta : [];
	}

	/** @return array<string, mixed>|null */
	public static function product(array $payment): ?array
	{
		$snapshot = json_decode((string) ($payment['product_snapshot'] ?? ''), true);
		return is_array($snapshot['product'] ?? null) ? $snapshot['product'] : null;
	}

	public static function productName(array $payment): string
	{
		return (string) (self::product($payment)['name'] ?? '');
	}

	/** @param array<string, mixed> $values */
	public static function mergeMeta(string $extOrderId, array $values): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$stmt = $pdo->prepare(
				"SELECT `meta` FROM `" . Database::table('payments') . "` WHERE `ext_order_id` = ? FOR UPDATE"
			);
			$stmt->execute([$extOrderId]);
			$raw = $stmt->fetchColumn();
			if ($raw !== false) {
				$meta = $values + self::meta(['meta' => $raw]);
				$pdo->prepare(
					"UPDATE `" . Database::table('payments') . "` SET `meta` = ? WHERE `ext_order_id` = ?"
				)->execute([json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $extOrderId]);
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return $raw !== false;
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function returnNotice(array $payment, bool $providerError = false): string
	{
		$status = (string) ($payment['status'] ?? '');
		if ($status === self::COMPLETED) {
			return 'done';
		}
		if (in_array($status, [self::REFUNDING, self::REFUNDED], true)) {
			return 'refunded';
		}
		if (PaymentReconciler::isPermanentError($payment['fulfillment_last_error'] ?? null)) {
			return 'held';
		}
		return $status === self::CANCELED || $providerError ? 'canceled' : 'pending';
	}

	public const KIND_PURCHASE = 'purchase';
	public const KIND_ADMIN_GRANT = 'admin_grant';
	public const KIND_ADMIN_REVOKE = 'admin_revoke';
	public const KIND_AD = 'ad_purchase';
	public const KIND_AD_ADDON = 'ad_addon';
	public const KIND_EXTERNAL_GRANT = 'external_grant';

	public const LEDGER_ONLY = [self::KIND_ADMIN_GRANT, self::KIND_ADMIN_REVOKE, self::KIND_EXTERNAL_GRANT];

	public const KINDS = [
		self::KIND_PURCHASE, self::KIND_AD, self::KIND_AD_ADDON,
		self::KIND_ADMIN_GRANT, self::KIND_ADMIN_REVOKE, self::KIND_EXTERNAL_GRANT,
	];

	private const OPEN_ORDER_AGE = 72 * 3600;
	private const OPEN_ORDERS_MAX = 5;

	public static function newOrderId(): string
	{
		return 'fh-' . dechex(time()) . '-' . bin2hex(random_bytes(8));
	}

	private static function checkoutInvoiceSnapshot(PDO $pdo, int $userId): array
	{
		$settings = [
			'invoice_seller' => '',
			'invoice_prefix' => 'FH',
			'invoice_footer' => '',
		];
		$stmt = $pdo->prepare(
			"SELECT `setting_key`, `setting_value` FROM `" . Database::table('settings') . "`
			 WHERE `setting_key` IN ('invoice_seller', 'invoice_prefix', 'invoice_footer')"
		);
		$stmt->execute();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$settings[(string) $row['setting_key']] = (string) $row['setting_value'];
		}

		$buyer = ['username' => '#' . $userId, 'email' => ''];
		$stmt = $pdo->prepare(
			"SELECT `username`, `email` FROM `" . Database::table('users') . "` WHERE `id` = ?"
		);
		$stmt->execute([$userId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($row) {
			$buyer = [
				'username' => (string) $row['username'],
				'email' => (string) $row['email'],
			];
		}

		return [
			'seller' => $settings['invoice_seller'],
			'prefix' => trim($settings['invoice_prefix']) ?: 'FH',
			'footer' => $settings['invoice_footer'],
			'buyer' => $buyer,
		];
	}

	private const BUYER = "CASE WHEN JSON_VALID(`product_snapshot`) THEN JSON_EXTRACT(`product_snapshot`, '$.invoice.buyer') END";
	private const SALES = "('COMPLETED', 'REFUNDING', 'REFUNDED')";

	public static function forgetBuyer(PDO $pdo, int $userId): void
	{
		$pdo->prepare(
			"UPDATE `" . Database::table('payments') . "`
			 SET `product_snapshot` = JSON_REMOVE(`product_snapshot`, '$.invoice.buyer')
			 WHERE `user_id` = ? AND `status` NOT IN " . self::SALES . " AND " . self::BUYER . " IS NOT NULL"
		)->execute([$userId]);
	}

	public static function forgetOldBuyers(int $years): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$old = $years > 0 ? "`status` IN " . self::SALES . " AND COALESCE(`granted_at`, `created_at`) < ?" : '1 = 0';
		$stmt = $pdo->prepare(
			"UPDATE `" . Database::table('payments') . "`
			 SET `product_snapshot` = JSON_REMOVE(`product_snapshot`, '$.invoice.buyer')
			 WHERE (({$old}) OR (`status` NOT IN " . self::SALES . " AND `user_id` IS NULL))
			   AND " . self::BUYER . " IS NOT NULL
			 LIMIT 5000"
		);
		$stmt->execute($years > 0 ? [strtotime("-{$years} years")] : []);
		return $stmt->rowCount();
	}

	public static function start(
		string $provider,
		int $planId,
		int $userId,
		int $amountMinor,
		string $currency,
		?array $promo = null,
		string &$problem = ''
	): ?string
	{
		$problem = 'internal';
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$extOrderId = self::newOrderId();
		try {
			$pdo->beginTransaction();
			$planStmt = $pdo->prepare(
				"SELECT * FROM `" . Database::table('plans') . "` WHERE `id` = ? FOR UPDATE"
			);
			$planStmt->execute([$planId]);
			$plan = $planStmt->fetch(PDO::FETCH_ASSOC);
			if (!$plan) {
				$pdo->rollBack();
				return null;
			}
			$snapshot = json_encode([
				'version' => 2,
				'type' => 'plan',
				'product' => $plan,
				'charged_amount_minor' => $amountMinor,
				'charged_currency' => strtoupper($currency),
				'invoice' => self::checkoutInvoiceSnapshot($pdo, $userId),
			], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if ($snapshot === false) {
				throw new RuntimeException('Could not encode the payment product snapshot.');
			}
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('payments') . "`
				(`ext_order_id`, `provider`, `plan_id`, `user_id`, `amount_minor`, `currency`,
				 `status`, `kind`, `is_test`, `meta`, `product_snapshot`, `created_at`, `updated_at`)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
			$now = time();
			$stmt->execute([
				$extOrderId, $provider, $planId, $userId, $amountMinor, strtoupper($currency),
				self::NEW, self::KIND_PURCHASE, PaymentPlugins::isTestMode($provider) ? 1 : 0, null, $snapshot, $now, $now,
			]);

			if ($promo !== null) {
				$promoFacts = PromoCodeRepository::reserveForPayment(
					$pdo,
					$extOrderId,
					(string) ($promo['code'] ?? ''),
					$planId
				);
				if ($promoFacts === null) {
					$pdo->rollBack();
					$problem = 'code_busy';
					return null;
				}
				$meta = json_encode([
					'promo' => $promoFacts['code'],
					'percent_off' => $promoFacts['percent_off'],
					'promo_scope' => $promoFacts['scope'],
					'promo_plan_id' => $promoFacts['plan_id'],
				]);
				if ($meta === false) {
					throw new RuntimeException('Could not encode the payment promotion snapshot.');
				}
				$update = $pdo->prepare(
					"UPDATE `" . Database::table('payments') . "`
					 SET `meta` = ? WHERE `ext_order_id` = ?"
				);
				$update->execute([$meta, $extOrderId]);
				if ($update->rowCount() !== 1) {
					throw new RuntimeException('Could not attach the promotion to the payment.');
				}
			}
			$pdo->commit();
			$problem = '';
			return $extOrderId;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return null;
		}
	}

	public static function startAd(string $provider, int $adId, int $packageId, int $userId, int $amountMinor, string $currency, string $kind = self::KIND_AD, array $meta = []): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$extOrderId = self::newOrderId();
		try {
			$pdo->beginTransaction();
			$packageStmt = $pdo->prepare(
				"SELECT * FROM `" . Database::table('ad_packages') . "`
				 WHERE `id` = ? FOR UPDATE"
			);
			$packageStmt->execute([$packageId]);
			$package = $packageStmt->fetch(PDO::FETCH_ASSOC);
			if (!$package) {
				$pdo->rollBack();
				return null;
			}
			$snapshot = json_encode([
				'version' => 2,
				'type' => 'ad_package',
				'product' => $package,
				'ad_id' => $adId,
				'charged_amount_minor' => $amountMinor,
				'charged_currency' => strtoupper($currency),
				'invoice' => self::checkoutInvoiceSnapshot($pdo, $userId),
			], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if ($snapshot === false) {
				throw new RuntimeException('Could not encode the ad product snapshot.');
			}
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('payments') . "`
				(`ext_order_id`, `provider`, `plan_id`, `ad_id`, `package_id`, `user_id`,
				 `amount_minor`, `currency`, `status`, `kind`, `is_test`, `meta`, `product_snapshot`,
				 `created_at`, `updated_at`)
				VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
			$now = time();
			$stmt->execute([
				$extOrderId, $provider, $adId, $packageId, $userId, $amountMinor, $currency,
				self::NEW, $kind, PaymentPlugins::isTestMode($provider) ? 1 : 0,
				$meta ? json_encode($meta) : null, $snapshot, $now, $now,
			]);
			$pdo->commit();
			return $extOrderId;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return null;
		}
	}

	/** @param array<string, mixed> $meta */
	public static function recordAdminAction(
		string $kind,
		?int $planId,
		int $userId,
		int $actorId,
		string $currency = 'PLN',
		string $planName = '',
		array $meta = []
	): void {
		self::recordLedgerRow($kind, 'admin', self::newOrderId(), $planId, $userId, $actorId, $currency, $planName, $meta);
	}

	/** @param array<string, mixed> $plan */
	public static function recordExternalGrant(array $plan, int $userId, string $reference): ?string
	{
		$extOrderId = 'ext-' . substr(hash('sha256', $reference), 0, 48);
		return self::recordLedgerRow(
			self::KIND_EXTERNAL_GRANT,
			'external',
			$extOrderId,
			(int) ($plan['id'] ?? 0),
			$userId,
			null,
			(string) ($plan['currency'] ?? 'PLN'),
			(string) ($plan['name'] ?? ''),
			['reference' => $reference, 'days' => (int) ($plan['duration_days'] ?? 0)]
		) ? $extOrderId : null;
	}

	/** @param list<int> $children */
	public static function recordFreeAddons(int $adId, int $packageId, int $userId, array $children, string $currency): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$now = time();
			$pdo->prepare("INSERT INTO `" . Database::table('payments') . "`
				(`ext_order_id`, `provider`, `ad_id`, `package_id`, `user_id`, `amount_minor`, `currency`, `status`, `kind`, `meta`,
				 `granted_at`, `created_at`, `updated_at`) VALUES (?, 'free', ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)")
				->execute([
					self::newOrderId(), $adId, $packageId, $userId, $currency, self::COMPLETED, self::KIND_AD_ADDON,
					json_encode(['children' => $children]), $now, $now, $now,
				]);
			return true;
		} catch (PDOException $e) {
			error_log('Free placements could not be recorded: ' . $e->getMessage());
			return false;
		}
	}

	/** @param array<string, mixed> $meta */
	private static function recordLedgerRow(
		string $kind,
		string $provider,
		string $extOrderId,
		?int $planId,
		int $userId,
		?int $actorId,
		string $currency,
		string $planName,
		array $meta
	): bool {
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('payments') . "`
				(`ext_order_id`, `provider`, `plan_id`, `user_id`, `actor_id`, `amount_minor`, `currency`,
				 `status`, `kind`, `meta`, `product_snapshot`, `granted_at`, `created_at`, `updated_at`)
				VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)");
			$now = time();
			$stmt->execute([
				$extOrderId, $provider, $planId ?: null, $userId, $actorId, $currency, self::COMPLETED, $kind,
				$meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
				$planName !== '' ? json_encode(['version' => 2, 'type' => 'plan', 'product' => ['name' => $planName]], JSON_UNESCAPED_UNICODE) : null,
				$now, $now, $now,
			]);
			return true;
		} catch (PDOException $e) {
			error_log('Payment ledger entry failed: ' . $e->getMessage());
			return false;
		}
	}

	public static function clearOpenPlanOrders(int $userId, int $planId, string $promoCode): void
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return;
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT `ext_order_id`, `plan_id`, `meta` FROM `" . Database::table('payments') . "`
				 WHERE `user_id` = ? AND `kind` = ? AND `status` IN (?, ?) AND `granted_at` IS NULL
				   AND `fulfillment_last_error` IS NULL AND `created_at` > ?
				 ORDER BY `created_at` DESC, `id` DESC"
			);
			$stmt->execute([$userId, self::KIND_PURCHASE, self::NEW, self::PENDING, time() - self::OPEN_ORDER_AGE]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return;
		}
		foreach ($rows as $i => $row) {
			$extOrderId = (string) $row['ext_order_id'];
			if ($i >= self::OPEN_ORDERS_MAX - 1) {
				self::setStatus($extOrderId, self::CANCELED);
			} elseif ($promoCode !== '' && (int) $row['plan_id'] === $planId
				&& (string) (self::meta($row)['promo'] ?? '') === $promoCode) {
				PromoCodeRepository::releaseReservation($extOrderId);
			}
		}
	}

	public static function latestCompletedForAd(int $adId, string $kind = self::KIND_AD): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $adId <= 0) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('payments') . "`
				WHERE `ad_id` = ? AND `status` = ? AND `kind` = ?
				ORDER BY `created_at` DESC, `id` DESC LIMIT 1");
			$stmt->execute([$adId, self::COMPLETED, $kind]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function openOrderForAd(int $adId, int $withinSeconds): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $adId <= 0) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('payments') . "`
				WHERE `ad_id` = ? AND `granted_at` IS NULL AND `status` IN (?, ?, ?) AND `created_at` > ?
				ORDER BY `created_at` DESC, `id` DESC LIMIT 1");
			$stmt->execute([$adId, self::NEW, self::PENDING, self::PROCESSING, time() - max(0, $withinSeconds)]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	/** @return array<string, mixed>|null */
	public static function byExtOrderId(string $extOrderId): ?array
	{
		try {
			return self::findOrFail($extOrderId);
		} catch (Throwable $e) {
			return null;
		}
	}

	/** @return array<string, mixed>|null */
	public static function findOrFail(string $extOrderId, string $column = 'ext_order_id'): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			throw new RuntimeException('The payment ledger is unavailable.');
		}
		$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('payments') . "`
			WHERE `" . ($column === 'provider_order_id' ? 'provider_order_id' : 'ext_order_id') . "` = ? LIMIT 1");
		$stmt->execute([$extOrderId]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	public static function setProviderOrderId(string $extOrderId, string $providerOrderId): void
	{
		self::update($extOrderId, ['provider_order_id' => $providerOrderId]);
	}

	public static function setStatus(string $extOrderId, string $status): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}

		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$payments = Database::table('payments');
			$now = time();

			if (!in_array($status, [self::NEW, self::PENDING, self::CANCELED], true)) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return;
			}

			$allowed = match ($status) {
				self::NEW => [self::NEW],
				self::PENDING => [self::NEW, self::PENDING, self::PROCESSING],
				self::CANCELED => [self::NEW, self::PENDING, self::PROCESSING, self::CANCELED],
			};
			$marks = implode(',', array_fill(0, count($allowed), '?'));
			$stmt = $pdo->prepare("UPDATE `{$payments}`
				SET `status` = ?, `processing_token` = NULL, `processing_started_at` = NULL,
					`processing_expires_at` = NULL, `updated_at` = ?
				WHERE `ext_order_id` = ? AND `granted_at` IS NULL
				AND `status` IN ({$marks})
				AND (`status` <> ? OR `processing_expires_at` IS NULL OR `processing_expires_at` <= ?)");
			$stmt->execute([
				$status,
				$now,
				$extOrderId,
				...$allowed,
				self::PROCESSING,
				$now,
			]);
			if ($status === self::CANCELED) {
				$read = $pdo->prepare(
					"SELECT `status` FROM `{$payments}` WHERE `ext_order_id` = ? FOR UPDATE"
				);
				$read->execute([$extOrderId]);
				if ($read->fetchColumn() === self::CANCELED
					&& !PromoCodeRepository::releaseReservation($extOrderId)) {
					$reservation = $pdo->prepare(
						"SELECT `status` FROM `" . Database::table('promo_reservations') . "`
						 WHERE `ext_order_id` = ?"
					);
					$reservation->execute([$extOrderId]);
					if ($reservation->fetchColumn() === 'reserved') {
						throw new RuntimeException('Could not release the payment promo reservation.');
					}
				}
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	public static function recordProviderEvent(
		string $provider,
		string $eventId,
		string $extOrderId,
		string $providerStatus
	): bool {
		if (!preg_match('/\A[0-9a-f]{64}\z/D', $eventId)) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare(
				"INSERT IGNORE INTO `" . Database::table('payment_events') . "`
				 (`provider`, `event_id`, `ext_order_id`, `provider_status`, `received_at`)
				 VALUES (?, ?, ?, ?, ?)"
			);
			$stmt->execute([
				substr($provider, 0, 20),
				$eventId,
				substr($extOrderId, 0, 64),
				substr($providerStatus, 0, 32),
				time(),
			]);
			return $stmt->rowCount() === 1;
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @return array<string, mixed>|null */
	private static function latestGrant(int $userId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT `plan_id`, `meta`, `product_snapshot` FROM `" . Database::table('payments') . "`
				WHERE `user_id` = ? AND `granted_at` IS NOT NULL AND `status` = ? AND `kind` IN (?, ?, ?)
				ORDER BY `granted_at` DESC, `id` DESC LIMIT 1");
			$stmt->execute([$userId, self::COMPLETED, self::KIND_PURCHASE, self::KIND_ADMIN_GRANT, self::KIND_EXTERNAL_GRANT]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function latestGrantedPlanId(int $userId): int
	{
		return (int) (self::latestGrant($userId)['plan_id'] ?? 0);
	}

	public static function latestGrantDays(int $userId): int
	{
		$grant = self::latestGrant($userId);
		return $grant ? (int) (self::meta($grant)['days'] ?? self::product($grant)['duration_days'] ?? 0) : 0;
	}

	public static function touch(string $extOrderId): void
	{
		self::update($extOrderId, []);
	}

	public static function forUser(int $userId, int $limit = 50): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT p.*, pl.`name` AS plan_name, pk.`name` AS package_name,
					ad.`name` AS ad_name, a.`username` AS actor_name
				FROM `" . Database::table('payments') . "` p
				LEFT JOIN `" . Database::table('plans') . "` pl ON pl.`id` = p.`plan_id`
				LEFT JOIN `" . Database::table('ad_packages') . "` pk ON pk.`id` = p.`package_id`
				LEFT JOIN `" . Database::table('ads') . "` ad ON ad.`id` = p.`ad_id`
				LEFT JOIN `" . Database::table('users') . "` a ON a.`id` = p.`actor_id`
				WHERE p.`user_id` = ?
				ORDER BY p.`created_at` DESC, p.`id` DESC LIMIT " . max(1, min(200, $limit)));
			$stmt->execute([$userId]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			foreach ($rows as &$row) {
				$row['plan_name'] = self::itemName($row);
			}
			unset($row);
			return $rows;
		} catch (PDOException $e) {
			return [];
		}
	}

	/** @param array<string, mixed> $row */
	public static function itemName(array $row): string
	{
		return self::productName($row) ?: (string) ($row['plan_name'] ?? '') ?: (string) ($row['package_name'] ?? '');
	}

	private static function update(string $extOrderId, array $fields): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$fields['updated_at'] = time();
		$sets = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($fields)));
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('payments') . "` SET {$sets} WHERE `ext_order_id` = ?");
			$stmt->execute(array_merge(array_values($fields), [$extOrderId]));
		} catch (PDOException $e) {
		}
	}
}
