<?php

final class AdPackageRepository
{

	public static function get(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $id <= 0) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('ad_packages') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function all(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$stmt = $pdo->query("SELECT * FROM `" . Database::table('ad_packages') . "` ORDER BY `sort` ASC, `id` ASC");
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function enabled(?string $kind = null): array
	{
		return array_values(array_filter(
			self::all(),
			fn($p) => !empty($p['enabled']) && ($kind === null || ($p['kind'] ?? 'placement') === $kind)
		));
	}

	/** @return array{success: bool, id?: int, error?: string} */
	public static function save(?int $id, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'db'];
		}
		$table = Database::table('ad_packages');
		$kind = ($data['kind'] ?? 'placement') === 'boost' ? 'boost' : 'placement';
		$name = InputLimits::cleanLabel((string) ($data['name'] ?? ''), 1000);
		if ($name === '' || mb_strlen($name) > 120) {
			return ['success' => false, 'error' => 'name'];
		}
		$enabled = !empty($data['enabled']);
		$amount = max(0, (int) ($data['amount_minor'] ?? 0));
		if ($enabled && $amount < 1) {
			return ['success' => false, 'error' => 'price'];
		}
		$currency = PlanRepository::currencyCode($data['currency'] ?? 'PLN');
		if ($currency === null) {
			return ['success' => false, 'error' => 'currency'];
		}
		$days = filter_var($data['duration_days'] ?? 30, FILTER_VALIDATE_INT);
		if ($days === false || $days < 1 || $days > 3650) {
			return ['success' => false, 'error' => 'days'];
		}
		$addons = [];
		if ($kind === 'placement') {
			$raw = is_array($data['addon_zones'] ?? null) ? $data['addon_zones']
				: (json_decode((string) ($data['addon_zones'] ?? ''), true) ?: []);
			foreach ($raw as $zone => $price) {
				if (isset(AdRenderer::ZONES[$zone]) && $zone !== (string) ($data['zone'] ?? '')) {
					if (filter_var($price, FILTER_VALIDATE_INT) === false || (int) $price < 0) {
						return ['success' => false, 'error' => 'surcharge'];
					}
					$addons[$zone] = (int) $price;
				}
			}
		}
		$fields = [
			'name' => $name,
			'description' => (string) ($data['description'] ?? ''),
			'kind' => $kind,
			'zone' => $kind === 'boost' ? '' : (string) ($data['zone'] ?? ''),
			'addon_zones' => $addons ? json_encode($addons) : '',
			'duration_days' => $days,
			'amount_minor' => $amount,
			'currency' => $currency,
			'priority' => max(1, min(100, (int) ($data['priority'] ?? 10))),
			'weight_bonus' => max(0, min(500, (int) ($data['weight_bonus'] ?? 0))),
			'enabled' => $enabled ? 1 : 0,
			'sort' => (int) ($data['sort'] ?? 0),
		];
		try {
			if ($id) {
				$sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($fields)));
				$stmt = $pdo->prepare("UPDATE `{$table}` SET {$sets} WHERE `id` = ?");
				$stmt->execute([...array_values($fields), $id]);
			} else {
				$fields['created_at'] = time();
				$cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($fields)));
				$marks = implode(', ', array_fill(0, count($fields), '?'));
				$stmt = $pdo->prepare("INSERT INTO `{$table}` ({$cols}) VALUES ({$marks})");
				$stmt->execute(array_values($fields));
				$id = (int) $pdo->lastInsertId();
			}
			return ['success' => true, 'id' => $id];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => 'db'];
		}
	}

	public static function delete(int $id): string
	{
		$pdo = Database::getInstance();
		if (!$pdo || self::get($id) === null) {
			return 'missing';
		}
		try {
			$pending = $pdo->prepare(
				"SELECT COUNT(*) FROM `" . Database::table('payments') . "`
				 WHERE `package_id` = ? AND `granted_at` IS NULL
				   AND `status` IN (?, ?, ?)"
			);
			$pending->execute([
				$id,
				PaymentRepository::NEW,
				PaymentRepository::PENDING,
				PaymentRepository::PROCESSING,
			]);
			if ((int) $pending->fetchColumn() > 0) {
				$disable = $pdo->prepare(
					"UPDATE `" . Database::table('ad_packages') . "` SET `enabled` = 0 WHERE `id` = ?"
				);
				$disable->execute([$id]);
				return 'disabled';
			}
			$delete = $pdo->prepare(
				"DELETE FROM `" . Database::table('ad_packages') . "` WHERE `id` = ?"
			);
			$delete->execute([$id]);
			return $delete->rowCount() > 0 ? 'deleted' : 'missing';
		} catch (PDOException $e) {
			return 'blocked';
		}
	}
}
