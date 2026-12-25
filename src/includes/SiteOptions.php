<?php

final class SiteOptions
{
	private const NUMBERS = [
		'upload_parallel' => [3, 1, 6],
		'upload_batch' => [500, 1, 5000],
		'recent_uploads_days' => [30, 0, 365],
		'drop_box_count' => [20, 0, 500],
		'drop_box_days' => [90, 1, 3650],
		'drop_box_mb' => [2048, 1, 1048576],
		'text_preview_kb' => [200, 0, 1024],
	];
	private const SWITCHES = [
		'upload_keep_results' => true,
		'upload_options' => true,
		'upload_folders' => true,
		'background_motion' => true,
		'search_engines' => false,
		'short_links' => true,
		'link_cards' => true,
	];
	private const CHOICES = [
		'default_theme' => ['auto' => 'theme.auto', 'light' => 'theme.light', 'dark' => 'theme.dark'],
	];
	private const TEXTS = [
		'contact_email' => 254,
	];

	public static function number(string $key): int
	{
		[$default, $min, $max] = self::NUMBERS[$key];
		return max($min, min($max, (int) Database::getSetting($key, $default)));
	}

	public static function on(string $key): bool
	{
		return Database::getSetting($key, self::SWITCHES[$key] ? '1' : '0') === '1';
	}

	public static function choice(string $key): string
	{
		$choices = array_keys(self::CHOICES[$key]);
		$stored = (string) Database::getSetting($key, $choices[0]);
		return in_array($stored, $choices, true) ? $stored : $choices[0];
	}

	/** @return array<string, string> */
	public static function choices(string $key): array
	{
		return self::CHOICES[$key];
	}

	public static function text(string $key): string
	{
		return mb_substr(trim((string) Database::getSetting($key, '')), 0, self::TEXTS[$key]);
	}

	/** @return array<string, array<int, mixed>> */
	public static function fields(): array
	{
		$fields = [];
		foreach (self::NUMBERS as $key => [$default, $min, $max]) {
			$fields[$key] = ['number', $default, $min, $max, 'site.' . $key];
		}
		foreach (self::SWITCHES as $key => $on) {
			$fields[$key] = ['switch', $on ? '1' : '0', 'site.' . $key];
		}
		foreach (self::CHOICES as $key => $choices) {
			$fields[$key] = ['choice', array_key_first($choices), $choices, 'site.' . $key];
		}
		foreach (self::TEXTS as $key => $longest) {
			$fields[$key] = ['text', '', $longest, 'site.' . $key];
		}
		return $fields;
	}
}
