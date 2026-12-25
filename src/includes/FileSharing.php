<?php

final class FileSharing
{
	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @return array{0: array<string, mixed>, 1: string}
	 */
	public static function changes(array $input, array $current): array
	{
		$changes = [];
		if (isset($input['expiry_days'])) {
			$days = min(36500, max(0, (int) $input['expiry_days']));
			$changes['expires_at'] = $days > 0 ? time() + $days * 86400 : null;
		}
		if (isset($input['max_downloads'])) {
			$limit = max(0, (int) $input['max_downloads']);
			$count = (int) $current['downloads'];
			if ($limit > 0 && $limit <= $count && $limit !== (int) $current['max_downloads']) {
				return [[], __('api.limit_below_count', ['n' => $count])];
			}
			$changes['max_downloads'] = $limit > 0 ? $limit : null;
		}
		if (isset($input['on_limit_action'])) {
			$changes['on_limit_action'] = $input['on_limit_action'] === 'delete' ? 'delete' : 'keep';
		}
		if (isset($input['one_time'])) {
			$changes['one_time'] = !empty($input['one_time']) ? 1 : 0;
		}
		if (!empty($input['rearm']) || (!empty($changes['one_time']) && empty($current['one_time']))) {
			$changes['consumed_at'] = null;
		}
		if (!empty($input['clear_password'])) {
			$changes['password_hash'] = null;
			return [$changes, ''];
		}
		$password = $input['password'] ?? '';
		if (!is_string($password)) {
			return [[], __('api.invalid_request')];
		}
		if ($password !== '') {
			if (strlen($password) > InputLimits::PASSWORD_MAX) {
				return [[], __('api.password_too_long')];
			}
			if (strlen($password) < 8) {
				return [[], __('api.pw_short')];
			}
			$changes['password_hash'] = PasswordPolicy::hash($password);
		}
		return [$changes, ''];
	}

	/**
	 * @param array<mixed> $states
	 * @return array{0: string, 1: list<int>}
	 */
	public static function stateFilter(string $table, array $states): array
	{
		$now = time();
		$clauses = [];
		$values = [];
		foreach ($states as $state) {
			$clause = match ($state) {
				'password' => "{$table}.`password_hash` IS NOT NULL",
				'onetime' => "{$table}.`one_time` = 1",
				'burned' => "({$table}.`one_time` = 1 AND {$table}.`consumed_at` IS NOT NULL)",
				'expiring' => "({$table}.`expires_at` IS NOT NULL AND {$table}.`expires_at` > ?)",
				'expired' => "({$table}.`expires_at` IS NOT NULL AND {$table}.`expires_at` <= ?)",
				'capped' => "{$table}.`max_downloads` IS NOT NULL",
				'public' => "({$table}.`password_hash` IS NULL AND {$table}.`one_time` = 0"
					. " AND {$table}.`expires_at` IS NULL AND {$table}.`max_downloads` IS NULL)",
				default => '',
			};
			if ($clause !== '') {
				$clauses[] = $clause;
				$values = [...$values, ...array_fill(0, substr_count($clause, '?'), $now)];
			}
		}
		return [$clauses === [] ? '' : '(' . implode(' OR ', $clauses) . ')', $values];
	}
}
