<?php

abstract class SalesTestCase extends RepoTestCase
{
	protected const DAY = 86400;

	protected int $userId = 0;
	protected int $adminId = 0;
	/** @var array<string, mixed> */
	protected array $plan = [];

	protected function setUp(): void
	{
		$this->truncate('notifications', 'notification_prefs', 'audit_log', 'promo_reservations', 'promo_codes', 'payments', 'ads', 'ad_packages', 'plans', 'users');
		applyTestNotificationDefaults();
		$this->adminId = self::makeUser(['role' => 'admin']);
		$this->userId = self::makeUser();
		$this->plan = $this->makePlan();
		FakeProvider::configure('przelewy24');
		FakeProvider::configure('payu');
	}

	protected function tearDown(): void
	{
		FakeProvider::forget();
		$this->truncate('notifications', 'promo_reservations', 'promo_codes', 'payments', 'plans', 'users');
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	protected function makePlan(array $fields = []): array
	{
		$group = GroupRepository::save(null, ['name' => 'Sold ' . bin2hex(random_bytes(4))]);
		$saved = PlanRepository::save(null, $fields + [
			'name' => 'Pro',
			'group_id' => (int) $group['id'],
			'amount_minor' => 1900,
			'currency' => 'PLN',
			'duration_days' => 30,
			'checkout_type' => 'builtin',
			'enabled' => 1,
		]);
		$this->assertTrue($saved['success'], $saved['error'] ?? '');
		return PlanRepository::get((int) $saved['id']) ?? [];
	}

	/** @param array<string, mixed>|null $plan */
	protected function order(string $provider = 'payu', ?array $plan = null, string $providerOrderId = ''): string
	{
		$plan ??= $this->plan;
		$ext = PaymentRepository::start($provider, (int) $plan['id'], $this->userId, (int) $plan['amount_minor'], (string) $plan['currency']);
		$this->assertNotNull($ext);
		PaymentRepository::setProviderOrderId((string) $ext, $providerOrderId !== '' ? $providerOrderId : (string) random_int(100000, 999999));
		return (string) $ext;
	}

	/** @param array<string, mixed>|null $plan */
	protected function bought(string $provider = 'payu', ?array $plan = null): string
	{
		$ext = $this->order($provider, $plan);
		$row = $this->row($ext);
		$this->assertTrue(PaymentReconciler::fulfil($row, (int) $row['amount_minor'], (string) $row['currency'], 'notify'));
		return $ext;
	}

	/** @return array<string, mixed> */
	protected function row(string $ext): array
	{
		return PaymentRepository::byExtOrderId($ext) ?? $this->fail('no payment ' . $ext);
	}

	/** @param array<string, int|string|null> $columns */
	protected function change(string $ext, array $columns): void
	{
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('payments') . '` SET ' . implode(', ', array_map(static fn(string $column): string => "`{$column}` = ?", array_keys($columns)))
				. ' WHERE `ext_order_id` = ?'
		)->execute([...array_values($columns), $ext]);
	}

	/** @return array{0: ?int, 1: ?int} */
	protected function holds(): array
	{
		$user = Database::getUserById($this->userId);
		return [
			$user['group_id'] !== null ? (int) $user['group_id'] : null,
			$user['group_expires_at'] !== null ? (int) $user['group_expires_at'] : null,
		];
	}

	/** @param array<string, int|string|null> $columns */
	protected function changeBuyer(array $columns): void
	{
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('users') . '` SET ' . implode(', ', array_map(static fn(string $column): string => "`{$column}` = ?", array_keys($columns)))
				. ' WHERE `id` = ?'
		)->execute([...array_values($columns), $this->userId]);
	}

	/** @return list<string> */
	protected function notices(int $userId): array
	{
		$stmt = Database::getInstance()->prepare('SELECT `type` FROM `' . Database::table('notifications') . '` WHERE `user_id` = ? ORDER BY `id`');
		$stmt->execute([$userId]);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	/** @return list<string> */
	protected function audited(string $prefix): array
	{
		$stmt = Database::getInstance()->prepare('SELECT `action` FROM `' . Database::table('audit_log') . '` WHERE `action` LIKE ? ORDER BY `id`');
		$stmt->execute([$prefix . '%']);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}
}
