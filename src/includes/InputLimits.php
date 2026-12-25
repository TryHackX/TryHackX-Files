<?php

final class InputLimits
{
	public const USERNAME_MIN = 3;
	public const USERNAME_MAX = 32;
	public const EMAIL_MAX = 254;
	public const PASSWORD_MAX = 1024;
	public const ACCOUNT_PASSWORD_MIN = 8;
	public const ACCOUNT_PASSWORD_MAX = 72;

	public const HARD_USERNAME_MAX = 50;
	public const HARD_EMAIL_MAX = 254;
	public const HARD_PASSWORD_MAX = 1024;
	public const SHORT_TEXT_MAX = 255;
	public const LONG_TEXT_MAX = 10_000;
	public const HTML_MAX = 100_000;
	public const API_BODY_MAX = 16 * 1024 * 1024;
	public const APP_NAME_MAX = 50;

	private static function configuredInt(string $key, int $default, int $minimum, int $maximum): int
	{
		$value = $default;
		if (class_exists('Database', false)) {
			try {
				$value = (int) Database::getSetting($key, $default);
			} catch (Throwable $e) {
				$value = $default;
			}
		}
		return max($minimum, min($maximum, $value));
	}

	public static function usernameMin(): int
	{
		return self::configuredInt('input_username_min', self::USERNAME_MIN, 1, self::HARD_USERNAME_MAX);
	}

	public static function usernameMax(): int
	{
		return max(
			self::usernameMin(),
			self::configuredInt('input_username_max', self::USERNAME_MAX, 1, self::HARD_USERNAME_MAX)
		);
	}

	public static function emailMax(): int
	{
		return self::configuredInt('input_email_max', self::EMAIL_MAX, 64, self::HARD_EMAIL_MAX);
	}

	public static function accountPasswordMin(): int
	{
		return self::configuredInt('input_password_min', self::ACCOUNT_PASSWORD_MIN, 8, self::ACCOUNT_PASSWORD_MAX);
	}

	public static function accountPasswordMax(): int
	{
		return max(
			self::accountPasswordMin(),
			self::configuredInt(
				'input_password_max',
				self::ACCOUNT_PASSWORD_MAX,
				self::ACCOUNT_PASSWORD_MIN,
				self::ACCOUNT_PASSWORD_MAX
			)
		);
	}

	public static function recoveryInputMax(): int
	{
		return max(self::usernameMax(), self::emailMax());
	}

	public static function validUsername(string $username): bool
	{
		$minimum = self::usernameMin();
		$maximum = self::usernameMax();
		return preg_match('/^[A-Za-z0-9_.-]{' . $minimum . ',' . $maximum . '}$/D', $username) === 1;
	}

	public static function usernameRule(): string
	{
		return __('api.username_format', ['min' => self::usernameMin(), 'max' => self::usernameMax()]);
	}

	public static function validEmail(string $email): bool
	{
		return strlen($email) <= self::emailMax()
			&& strpbrk($email, '<>"') === false
			&& filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
	}

	public static function fits(string $value, int $max): bool
	{
		return mb_strlen($value, 'UTF-8') <= $max;
	}

	public static function cleanLabel(string $value, int $max): string
	{
		$value = mb_scrub($value, 'UTF-8');
		$value = preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $value) ?? '';
		$value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
		$value = str_replace(['"', '<', '>', '\\'], '_', $value);
		$value = trim($value);
		return mb_strlen($value, 'UTF-8') > $max ? rtrim(mb_substr($value, 0, $max, 'UTF-8')) : $value;
	}

	public static function appName(string $value): string
	{
		$value = mb_scrub($value, 'UTF-8');
		$value = preg_replace('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}<>]+/u', ' ', $value) ?? '';
		$value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
		return rtrim(mb_substr($value, 0, self::APP_NAME_MAX, 'UTF-8'));
	}

	public static function discardStructuredRequestInput(): void
	{
		foreach ($_GET as $key => $value) {
			if (!is_string($value)) {
				unset($_GET[$key]);
			}
		}
		foreach ($_POST as $key => $value) {
			if (!is_string($value)) {
				unset($_POST[$key]);
			}
		}
		foreach ($_COOKIE as $key => $value) {
			if (!is_string($value)) {
				unset($_COOKIE[$key]);
			}
		}
	}
}
