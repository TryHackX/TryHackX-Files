<?php

require_once __DIR__ . '/SiteOptions.php';

final class Theme
{
	public const CHOICES = ['auto', 'light', 'dark'];

	public static function chosen(): string
	{
		$cookie = $_COOKIE['theme'] ?? null;
		if (in_array($cookie, self::CHOICES, true)) {
			return $cookie;
		}
		return class_exists('Database') ? SiteOptions::choice('default_theme') : 'auto';
	}

	public static function attributes(): string
	{
		$theme = self::chosen();
		return ' data-theme="' . $theme . '"' . ($theme === 'light' ? ' class="light"' : '');
	}

	public static function script(string $appUrl): string
	{
		return '<script src="' . htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') . '/assets/js/theme.js?v=' . (defined('APP_VERSION') ? APP_VERSION : '') . '"></script>';
	}
}
