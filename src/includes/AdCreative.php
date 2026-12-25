<?php

final class AdCreative
{

	public static function validate(array $input, bool $adminForm): array
	{
		$name = InputLimits::cleanLabel((string) ($input['name'] ?? ''), 1000);
		if ($name === '' || mb_strlen($name) > 120) {
			return ['error' => __('ads.err_name')];
		}
		$data = ['name' => $name];

		foreach (['image_url', 'target_url'] as $field) {
			$url = trim((string) ($input[$field] ?? ''));
			if ($url !== '') {
				if (mb_strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL)
					|| !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
					return ['error' => __('ads.err_url')];
				}
			}
			$data[$field] = $url;
		}
		$data['alt_text'] = InputLimits::cleanLabel((string) ($input['alt_text'] ?? ''), 200);

		if (!$adminForm) {
			return $data;
		}

		$type = (string) ($input['type'] ?? 'image');
		if (!in_array($type, AdRepository::TYPES, true)) {
			return ['error' => __('ads.err_type')];
		}
		$data['type'] = $type;
		if (!isset(AdRenderer::ZONES[(string) ($input['zone'] ?? '')])) {
			return ['error' => __('ads.err_zone')];
		}
		$data['zone'] = (string) $input['zone'];
		$data['status'] = in_array($input['status'] ?? '', ['active', 'paused'], true) ? $input['status'] : 'paused';
		$data['weight'] = max(1, min(100, (int) ($input['weight'] ?? 1)));
		$data['html'] = $type === 'html' ? (string) ($input['html'] ?? '') : '';
		$slot = trim((string) ($input['adsense_slot'] ?? ''));
		if ($type === 'adsense' && !preg_match('/^\d{4,20}$/', $slot)) {
			return ['error' => __('ads.err_adsense_slot')];
		}
		$data['adsense_slot'] = $type === 'adsense' ? $slot : '';
		foreach (['starts_at', 'ends_at'] as $field) {
			$raw = $input[$field] ?? null;
			$data[$field] = null;
			if (is_numeric($raw) && (int) $raw > 0) {
				$data[$field] = (int) $raw;
			} elseif (is_string($raw) && trim($raw) !== '') {
				$wholeDay = $field === 'ends_at' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', trim($raw)) === 1;
				$ts = strtotime(trim($raw) . ($wholeDay ? ' 23:59:59' : ''));
				$data[$field] = $ts !== false ? $ts : null;
			}
		}
		if ($data['starts_at'] !== null && $data['ends_at'] !== null && $data['starts_at'] >= $data['ends_at']) {
			return ['error' => __('ads.err_dates')];
		}
		return $data;
	}

	public static function mayAuthorMarkup(string $type): bool
	{
		return !in_array($type, ['html', 'adsense'], true) || !empty($_SESSION['is_admin']);
	}
}
