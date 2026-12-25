<?php

final class StorageOrphans
{
	public const MINIMUM_AGE = 86400;

	/** @return array{orphans: array<string, int>, folders: int} */
	public static function find(PDO $pdo, int $minimumAge = self::MINIMUM_AGE): array
	{
		$known = [];
		foreach ([
			'SELECT `id` FROM `' . Database::table('files') . '`',
			'SELECT `file_id` FROM `' . Database::table('file_deletion_queue') . '`',
			'SELECT `file_id` FROM `' . Database::table('file_quarantine') . "` WHERE `state` <> 'restored'",
		] as $query) {
			foreach ($pdo->query($query)->fetchAll(PDO::FETCH_COLUMN) as $id) {
				$known[(string) $id] = true;
			}
		}
		$orphans = [];
		$folders = 0;
		foreach (new DirectoryIterator(UPLOADS_DIR) as $entry) {
			$name = $entry->getFilename();
			if ($entry->isDot() || $entry->isLink() || !$entry->isDir() || !FileAccess::isValidFileId($name)) {
				continue;
			}
			$folders++;
			if (!isset($known[$name]) && time() - $entry->getMTime() >= $minimumAge) {
				$orphans[$name] = self::size($entry->getPathname());
			}
		}
		ksort($orphans, SORT_STRING);
		return ['orphans' => $orphans, 'folders' => $folders];
	}

	private static function size(string $folder): int
	{
		$bytes = 0;
		foreach (new DirectoryIterator($folder) as $entry) {
			$bytes += $entry->isFile() && !$entry->isLink() ? $entry->getSize() : 0;
		}
		return $bytes;
	}
}
