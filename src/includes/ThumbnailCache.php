<?php

final class ThumbnailCache
{
	private const SUFFIXES = ['.jpg', '.brak', '.tmp'];

	public static function directory(): string
	{
		return DATA_DIR . '/thumbs';
	}

	public static function forget(string $id): bool
	{
		if (!FileAccess::isValidFileId($id)) {
			return false;
		}
		$ok = true;
		foreach (self::SUFFIXES as $suffix) {
			$path = self::directory() . '/' . $id . $suffix;
			if (is_link($path) || is_file($path)) {
				$ok = @unlink($path) && $ok;
			} elseif (file_exists($path)) {
				$ok = false;
			}
		}
		return $ok;
	}

	public static function clear(): int
	{
		$removed = 0;
		foreach (self::entries() as $path => $suffix) {
			if ($suffix !== '.tmp' && @unlink($path) && $suffix === '.jpg') {
				$removed++;
			}
		}
		return $removed;
	}

	public static function removeOrphans(PDO $pdo, int $minimumAge = 3600): int
	{
		$candidates = [];
		foreach (self::entries() as $path => $suffix) {
			if (time() - (int) @filectime($path) >= $minimumAge) {
				$candidates[basename($path, $suffix)][] = $path;
			}
		}
		$removed = 0;
		foreach (array_chunk(array_map('strval', array_keys($candidates)), 500) as $ids) {
			$known = $pdo->prepare(
				'SELECT `id` FROM `' . Database::table('files') . '` WHERE `id` IN ('
				. implode(',', array_fill(0, count($ids), '?')) . ')'
			);
			$known->execute($ids);
			foreach (array_diff($ids, $known->fetchAll(PDO::FETCH_COLUMN)) as $orphan) {
				foreach ($candidates[$orphan] as $path) {
					$removed += @unlink($path) ? 1 : 0;
				}
			}
		}
		return $removed;
	}

	/** @return iterable<string, string> */
	private static function entries(): iterable
	{
		if (!is_dir(self::directory())) {
			return;
		}
		foreach (new DirectoryIterator(self::directory()) as $entry) {
			$suffix = '.' . $entry->getExtension();
			if (!$entry->isDot() && !$entry->isDir() && in_array($suffix, self::SUFFIXES, true)) {
				yield $entry->getPathname() => $suffix;
			}
		}
	}
}
