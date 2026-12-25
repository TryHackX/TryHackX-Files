<?php

final class CollectionUnlock
{
	private const SECONDS = 3600;
	private const LIMIT = 50;

	/** @param array<string, mixed> $collection */
	public static function grant(array $collection): void
	{
		$grants = array_filter(
			is_array($_SESSION['collection_grants'] ?? null) ? $_SESSION['collection_grants'] : [],
			static fn($grant): bool => is_array($grant) && (int) ($grant['until'] ?? 0) > time()
		);
		$grants = array_slice($grants, -(self::LIMIT - 1), null, true);
		$grants['c' . $collection['id']] = ['until' => time() + self::SECONDS, 'key' => self::key($collection)];
		$_SESSION['collection_grants'] = $grants;
	}

	/** @param array<string, mixed> $collection */
	public static function granted(array $collection): bool
	{
		$grant = $_SESSION['collection_grants']['c' . $collection['id']] ?? null;
		return is_array($grant)
			&& (int) ($grant['until'] ?? 0) > time()
			&& hash_equals(self::key($collection), (string) ($grant['key'] ?? ''));
	}

	/** @param array<string, mixed> $collection */
	private static function key(array $collection): string
	{
		return hash('sha256', 'unlock|' . $collection['id'] . '|' . ($collection['password_hash'] ?? ''));
	}
}
