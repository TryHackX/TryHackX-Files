<?php

require_once __DIR__ . '/LocalConfig.php';

final class StorageLocation
{
	public const MARKER = '.filehost-storage';
	private const NEWEST = 5;

	public static function problemWith(string $path, string $projectRoot, string $dataDir): string
	{
		if (preg_match('/["\'\x00-\x1F\x7F]/', $path) === 1) {
			return 'characters';
		}
		$folder = filehostResolveStoragePath($path, $projectRoot . '/uploads', $projectRoot);
		$forbidden = [$projectRoot . '/public', $dataDir];
		if (defined('FILE_QUARANTINE_PATH') && trim((string) FILE_QUARANTINE_PATH) !== '') {
			$forbidden[] = filehostResolveStoragePath((string) FILE_QUARANTINE_PATH, '', $projectRoot);
		}
		foreach ($forbidden as $other) {
			if (filehostPathsOverlap($folder, $other)) {
				return 'overlap';
			}
		}
		if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
			return 'mkdir';
		}
		return is_writable($folder) ? '' : 'write';
	}

	public static function present(): bool
	{
		if (is_file(UPLOADS_DIR . '/' . self::MARKER)) {
			return true;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return true;
		}
		try {
			$newest = $pdo->query(
				'SELECT `id` FROM `' . Database::table('files') . '` ORDER BY `uploaded_at` DESC LIMIT ' . self::NEWEST
			)->fetchAll(PDO::FETCH_COLUMN);
		} catch (PDOException $e) {
			return true;
		}
		$there = array_filter($newest, static fn(string $id): bool => is_dir(UPLOADS_DIR . '/' . $id));
		if ($newest !== [] && $there === []) {
			return false;
		}
		@file_put_contents(
			UPLOADS_DIR . '/' . self::MARKER,
			"This file shows that the disk with the stored files is mounted. Do not delete it.\n"
		);
		return true;
	}
}
