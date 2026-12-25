<?php

require_once __DIR__ . '/LocalConfig.php';

final class CliBootstrap
{
	public static function start(): PDO
	{
		$root = dirname(__DIR__, 2);
		if (!filehostLoadConfiguration($root)) {
			self::stop('config.local.php not found — is the app installed?');
		}
		$paths = [
			'UPLOADS_DIR' => ['UPLOADS_PATH', $root . '/uploads'],
			'DATA_DIR' => ['DATA_PATH', $root . '/data'],
		];
		defined('PROJECT_ROOT') || define('PROJECT_ROOT', $root);
		foreach ($paths as $constant => [$configured, $default]) {
			defined($constant) || define($constant, filehostResolveStoragePath(
				defined($configured) ? (string) constant($configured) : null,
				$default,
				$root
			));
		}
		if (!defined('APP_URL') && filehostUrl() !== '') {
			define('APP_URL', filehostUrl());
		}
		require_once __DIR__ . '/Database.php';
		require_once __DIR__ . '/AdRenderer.php';
		$pdo = Database::getInstance();
		if (!$pdo) {
			self::stop('Cannot connect to the database.');
		}
		require_once __DIR__ . '/Clock.php';
		Clock::useSiteZone();
		return $pdo;
	}

	private static function stop(string $reason): never
	{
		fwrite(STDERR, $reason . "\n");
		exit(1);
	}
}
