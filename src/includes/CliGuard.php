<?php

final class CliGuard
{
	public const ALLOW_ROOT = '--allow-root';

	public const EXIT_REFUSED = 77;

	/** @param list<string>|string|null $onlyWith */
	public static function refuseRoot(array|string|null $onlyWith = null): void
	{
		$euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
		$arguments = array_values(array_map('strval', (array) ($_SERVER['argv'] ?? [])));
		[$arguments, $refusal] = self::evaluate(
			$arguments,
			$euid,
			$euid === 0 ? self::serviceAccount() : null,
			$onlyWith
		);
		$_SERVER['argv'] = $arguments;
		$_SERVER['argc'] = count($arguments);
		if ($refusal !== null) {
			fwrite(STDERR, $refusal);
			exit(self::EXIT_REFUSED);
		}
	}

	/**
	 * @param list<string> $arguments
	 * @param list<string>|string|null $onlyWith
	 * @return array{0: list<string>, 1: ?string}
	 */
	public static function evaluate(
		array $arguments,
		?int $euid,
		?string $account,
		array|string|null $onlyWith = null
	): array
	{
		$allowRoot = in_array(self::ALLOW_ROOT, $arguments, true);
		$arguments = array_values(array_filter(
			$arguments,
			static fn(string $argument): bool => $argument !== self::ALLOW_ROOT
		));
		if ($euid !== 0 || $allowRoot || ($onlyWith !== null && array_intersect((array) $onlyWith, $arguments) === [])) {
			return [$arguments, null];
		}
		$script = $arguments[0] ?? 'the script';
		$user = $account !== null && $account !== '' && $account !== 'root' ? $account : '<service account>';
		$command = 'sudo -u ' . self::shellWord($user) . ' php '
			. implode(' ', array_map(static fn(string $argument): string => self::shellWord($argument), $arguments));
		return [$arguments, basename($script) . " refuses to run as root: the files it writes would belong to root,\n"
			. "and the upload service and PHP could no longer read or delete them. Run it as the\n"
			. "account that owns the storage instead:\n"
			. "  {$command}\n"
			. 'or add ' . self::ALLOW_ROOT . " and give what it creates back to that account with chown.\n"];
	}

	public static function serviceAccount(): ?string
	{
		$root = dirname(__DIR__, 2);
		foreach ([defined('UPLOADS_DIR') ? (string) UPLOADS_DIR : '', $root . '/uploads', $root . '/config'] as $path) {
			$uid = $path === '' ? false : @fileowner($path);
			if ($uid === false || $uid === 0) {
				continue;
			}
			$entry = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
			return is_array($entry) && ($entry['name'] ?? '') !== '' ? (string) $entry['name'] : '#' . $uid;
		}
		return null;
	}

	private static function shellWord(string $word): string
	{
		return preg_match('~^[A-Za-z0-9_./=:,+@%-]+$~', $word) === 1
			? $word
			: "'" . str_replace("'", "'\\''", $word) . "'";
	}
}
