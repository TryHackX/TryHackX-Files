<?php

final class PasswordPolicy
{
	public static function violation(string $password): ?string
	{
		if (strlen($password) < InputLimits::accountPasswordMin()) {
			return 'length';
		}
		if (strlen($password) > InputLimits::accountPasswordMax()) {
			return 'maximum';
		}
		if (!preg_match('/[A-Z]/', $password)) {
			return 'uppercase';
		}
		if (!preg_match('/[0-9]/', $password)) {
			return 'digit';
		}
		if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
			return 'special';
		}
		return null;
	}

	/** @return array<string, int> */
	private static function hashOptions(): array
	{
		return defined('TEST_PASSWORD_COST') ? ['cost' => (int) constant('TEST_PASSWORD_COST')] : [];
	}

	public static function hash(string $password): string
	{
		return password_hash($password, PASSWORD_DEFAULT, self::hashOptions());
	}

	public static function needsRehash(string $hash): bool
	{
		return password_needs_rehash($hash, PASSWORD_DEFAULT, self::hashOptions());
	}

	public static function isValid(string $password): bool
	{
		return self::violation($password) === null;
	}

	public static function errorMessage(?string $violation): ?string
	{
		return match ($violation) {
			null => null,
			'length' => __('api.pass_min_configured', ['min' => InputLimits::accountPasswordMin()]),
			'maximum' => __('api.account_password_too_long', ['max' => InputLimits::accountPasswordMax()]),
			'uppercase' => __('api.password_uppercase'),
			'digit' => __('api.password_digit'),
			'special' => __('api.password_special'),
			default => __('api.pass_weak'),
		};
	}
}
