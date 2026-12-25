<?php

require_once __DIR__ . '/../SitePages.php';

final class SitePageController
{
	private static function answer(array $data): void
	{
		header('Content-Type: application/json');
		echo json_encode($data);
	}

	private static function refuse(int $status, string $key): void
	{
		http_response_code($status);
		self::answer(['success' => false, 'error' => __($key)]);
	}

	/** @return array{0: string, 1: string}|null */
	private static function asked(mixed $page, mixed $language): ?array
	{
		return is_string($page) && isset(SitePages::PAGES[$page]) && is_string($language) && Lang::installed($language) ? [$page, $language] : null;
	}

	public static function handleList(): void
	{
		$states = SitePages::states();
		self::answer([
			'success' => true,
			'pages' => array_map(static fn(string $page): array => [
				'page' => $page,
				'name' => __('legal.' . $page),
				'icon' => SitePages::PAGES[$page],
				'url' => in_array('shown', $states[$page], true) ? SitePages::url($page) : '',
				'languages' => (object) $states[$page],
			], array_keys(SitePages::PAGES)),
			'languages' => Lang::enabled(),
			'values' => SitePages::values(),
		]);
	}

	public static function handleRead(): void
	{
		$asked = self::asked($_GET['page'] ?? null, $_GET['language'] ?? null);
		if ($asked === null) {
			self::refuse(404, 'api.not_found');
			return;
		}
		$stored = SitePages::stored(...$asked);
		self::answer([
			'success' => true,
			'body' => $stored['body'] ?? '',
			'updated_at' => $stored['updated_at'] ?? 0,
			'updated_by' => $stored['updated_by'] ?? '',
			'template' => SitePages::template(...$asked),
		]);
	}

	public static function handleSave(): void
	{
		$input = readBoundedJsonBody(SitePages::LONGEST * 6 + 1000);
		$asked = self::asked($input['page'] ?? null, $input['language'] ?? null);
		$body = is_string($input['body'] ?? null) ? trim(str_replace("\r\n", "\n", $input['body'])) : '';
		if ($asked === null) {
			self::refuse(404, 'api.not_found');
			return;
		}
		if (mb_strlen($body) > SitePages::LONGEST) {
			self::refuse(422, 'panel.pages.too_long');
			return;
		}
		$stored = SitePages::stored(...$asked);
		if (($stored['updated_at'] ?? 0) !== (int) ($input['known'] ?? 0)) {
			self::refuse(409, 'panel.ctl.changed_elsewhere');
			return;
		}
		SitePages::save($asked[0], $asked[1], $body, (int) $_SESSION['user_id']);
		Database::logAudit('site_page_saved', implode(', ', $asked) . ($body === '' ? ', removed' : ''));
		self::answer(['success' => true, 'gaps' => SitePages::gaps($body), 'updated_at' => SitePages::stored(...$asked)['updated_at'] ?? 0]);
	}

	public static function handlePreview(): void
	{
		$input = readBoundedJsonBody(SitePages::LONGEST * 6 + 1000);
		self::answer(['success' => true, 'html' => SitePages::html(is_string($input['body'] ?? null) ? $input['body'] : '')]);
	}
}
