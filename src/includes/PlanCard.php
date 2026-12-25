<?php

require_once __DIR__ . '/Markdown.php';

final class PlanCard
{
	public static function view(array $p): array
	{
		$format = $p['description_format'] ?? 'markdown';
		$desc = (string) ($p['description'] ?? '');

		if (!empty($p['auto_content'])) {
			$auto = PlanRepository::autoContent($p);
			$p = array_merge($p, [
				'name' => $auto['name'],
				'price' => $auto['price'],
				'period' => $auto['period'],
				'features' => implode("\n", $auto['features']),
			]);
			$desc = $auto['description'];
			$format = 'markdown';
		}

		return [
			'id' => (int) $p['id'],
			'name' => (string) $p['name'],
			'kind' => in_array($p['kind'] ?? 'paid', PlanRepository::KINDS, true) ? (string) $p['kind'] : 'paid',
			'groupId' => isset($p['group_id']) ? (int) $p['group_id'] : 0,
			'auto' => !empty($p['auto_content']),
			'limits' => !empty($p['show_limits'])
				? self::limits(
					(int) ($p['group_id'] ?? 0),
					array_key_exists('limit_fields', $p) ? (string) $p['limit_fields'] : null
				)
				: [],
			'price' => (string) $p['price'],
			'period' => (string) $p['period'],
			'badge' => (string) $p['badge'],
			'descriptionHtml' => $format === 'html' ? $desc : Markdown::render($desc),
			'features' => array_values(array_filter(array_map('trim', explode("\n", (string) ($p['features'] ?? ''))))),
			'checkoutType' => (string) $p['checkout_type'],
			'checkoutUrl' => (string) $p['checkout_url'],
			'checkoutHtml' => (string) ($p['checkout_html'] ?? ''),
			'buttonLabel' => (string) $p['button_label'],
			'highlighted' => !empty($p['highlighted']),
		];
	}

	/** @return list<array{label: string, value: string, icon: string}> */
	public static function limits(int $groupId, ?string $selected = null): array
	{
		$group = $groupId ? GroupRepository::getById($groupId) : null;
		if (!$group) {
			return [];
		}

		$count = static fn(int $v): string => $v <= 0 ? __('premium.limit_unlimited') : (string) $v;

		$bytes = static function (int $value): string {
			if ($value <= 0) {
				return __('premium.limit_unlimited');
			}
			foreach ([1099511627776 => 'TiB', 1073741824 => 'GiB', 1048576 => 'MiB'] as $unit => $label) {
				if ($value >= $unit) {
					return round($value / $unit, $value % $unit ? 1 : 0) . ' ' . $label;
				}
			}
			return $value . ' B';
		};
		$items = [
			'quota' => ['icon' => 'fa-database', 'label' => __('premium.limit_quota'), 'value' => $bytes((int) $group['storage_quota_mb'] * 1048576)],
			'file' => ['icon' => 'fa-file-arrow-up', 'label' => __('premium.limit_file'), 'value' => $bytes(GroupRepository::maxFileSizeMb($group) * 1048576)],
			'files' => ['icon' => 'fa-layer-group', 'label' => __('premium.limit_files'), 'value' => $count(
				GroupRepository::filesPerSessionFor($group, ($group['slug'] ?? '') !== 'guest')
			)],
			'concurrent' => ['icon' => 'fa-download', 'label' => __('premium.limit_concurrent'), 'value' => $count((int) $group['concurrent_downloads'])],
		];

		$days = GroupRepository::retentionDays($group);
		$items['retention'] = [
			'icon' => 'fa-clock',
			'label' => __('premium.limit_retention'),
			'value' => $days > 0 ? Lang::days($days) : __('premium.limit_forever'),
		];
		$period = (string) ($group['transfer_quota_period'] ?? 'week');
		$items['transfer'] = [
			'icon' => 'fa-gauge-high',
			'label' => __('premium.limit_transfer'),
			'value' => $bytes((int) ($group['transfer_quota_bytes'] ?? 0))
				. ((int) ($group['transfer_quota_bytes'] ?? 0) > 0
					? ' / ' . __('premium.transfer_period_' . $period)
					: ''),
		];
		$fields = $selected === null
			? array_keys($items)
			: array_filter(array_map('trim', explode(',', $selected)));
		return array_values(array_intersect_key($items, array_flip($fields)));
	}
}
