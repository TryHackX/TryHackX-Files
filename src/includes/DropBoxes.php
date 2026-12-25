<?php

require_once __DIR__ . '/FilePasswords.php';
require_once __DIR__ . '/FileSharing.php';
require_once __DIR__ . '/CollectionUnlock.php';
require_once __DIR__ . '/ShareLinks.php';

final class DropBoxes
{
	public const PERMISSION = 'myfiles.drop_boxes';
	public const MAX_FILES = CollectionRepository::MAX_MEMBERS;
	private const DAY = 86400;
	private const MIB = 1048576;

	public static function offered(): bool
	{
		return SiteOptions::number('drop_box_count') > 0 && Permissions::has(self::PERMISSION);
	}

	/** @return array<string, mixed>|null */
	public static function find(string $id): ?array
	{
		return FileAccess::isValidFileId($id) ? self::rows('b.`id` = ?', $id)[0] ?? null : null;
	}

	/** @return list<array<string, mixed>> */
	public static function ofUser(int $userId): array
	{
		return self::rows('b.`user_id` = ?', $userId);
	}

	/** @return list<array<string, mixed>> */
	private static function rows(string $where, int|string $value): array
	{
		$members = '`' . Database::table('collection_files') . '` m';
		$found = self::pdo()->prepare(
			'SELECT b.*, u.`role`, u.`is_active`, c.`id` AS `collection`,
			        (SELECT COUNT(*) FROM ' . $members . ' WHERE m.`collection_id` = b.`collection_id`) AS `files`,
			        (SELECT COALESCE(SUM(f.`size`), 0) FROM ' . $members . ' JOIN `' . Database::table('files') . '` f ON f.`id` = m.`file_id`
			         WHERE m.`collection_id` = b.`collection_id`) AS `bytes`
			 FROM `' . Database::table('drop_boxes') . '` b
			 JOIN `' . Database::table('users') . '` u ON u.`id` = b.`user_id`
			 LEFT JOIN `' . Database::table('collections') . "` c ON c.`id` = b.`collection_id`
			 WHERE {$where} ORDER BY b.`created_at` DESC, b.`id`"
		);
		$found->execute([$value]);
		return array_values($found->fetchAll(PDO::FETCH_ASSOC));
	}

	private static function pdo(): PDO
	{
		return Database::getInstance() ?? throw new RuntimeException('No database connection.');
	}

	/** @param array<string, mixed> $box */
	public static function isOpen(array $box): bool
	{
		return (int) $box['expires_at'] > time()
			&& !empty($box['is_active'])
			&& SiteOptions::number('drop_box_count') > 0
			&& in_array(self::PERMISSION, Permissions::ofUser(['id' => (int) $box['user_id'], 'role' => (string) $box['role']]), true);
	}

	/**
	 * @param array<string, mixed> $box
	 * @return array{bytes: int, files: int}
	 */
	public static function room(array $box): array
	{
		return [
			'bytes' => max(0, (int) $box['max_bytes'] - (int) $box['bytes']),
			'files' => max(0, (int) $box['max_files'] - (int) $box['files']),
		];
	}

	/**
	 * @param array<string, mixed> $box
	 * @return array{status: int, detail: string, code: string}|null
	 */
	public static function refusal(array $box, int $size): ?array
	{
		$room = self::room($box);
		$detail = match (true) {
			!self::isOpen($box) => 'This drop box is closed',
			$room['files'] === 0 => 'This drop box takes no more files',
			$size > $room['bytes'] => 'This drop box has no room for this file',
			default => '',
		};
		return $detail === '' ? null : ['status' => self::isOpen($box) ? 507 : 403, 'detail' => $detail, 'code' => 'drop_box'];
	}

	/** @param array<string, mixed> $box */
	public static function unlocked(array $box): bool
	{
		return empty($box['password_hash']) || CollectionUnlock::granted(self::lock($box));
	}

	/** @param array<string, mixed> $box */
	public static function unlock(array $box): void
	{
		CollectionUnlock::grant(self::lock($box));
	}

	/**
	 * @param array<string, mixed> $box
	 * @return array{id: string, password_hash: string}
	 */
	private static function lock(array $box): array
	{
		return ['id' => 'drop-' . $box['id'], 'password_hash' => (string) $box['password_hash']];
	}

	/** @param array<string, mixed> $box */
	public static function openSession(array $box, string $ip): ?string
	{
		if ($box['collection'] === null) {
			$collection = self::makeCollection((string) $box['title'], (int) $box['user_id']);
			self::pdo()->prepare('UPDATE `' . Database::table('drop_boxes') . '` SET `collection_id` = ? WHERE `id` = ?')
				->execute([$collection, $box['id']]);
		}
		return TokenRepository::createUpload($ip, (int) $box['user_id'], (string) $box['id']);
	}

	private static function makeCollection(string $name, int $userId): string
	{
		$id = generateFileId();
		self::pdo()->prepare(
			'INSERT INTO `' . Database::table('collections') . '` (`id`, `name`, `user_id`, `delete_token`, `downloads`, `created_at`) VALUES (?, ?, ?, ?, 0, ?)'
		)->execute([$id, $name, $userId, FilePasswords::tokenHash(generateToken(32)), time()]);
		return $id;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{id: string, error: string}
	 */
	public static function save(int $userId, array $input): array
	{
		$refuse = static fn(string $key, array $params = []): array => ['id' => '', 'error' => __($key, $params)];
		$id = is_string($input['id'] ?? null) ? $input['id'] : '';
		$old = $id === '' ? null : self::find($id);
		if ($id !== '' && (int) ($old['user_id'] ?? 0) !== $userId) {
			return $refuse('api.box_not_found');
		}
		$most = SiteOptions::number('drop_box_count');
		if ($old === null && count(self::ofUser($userId)) >= $most) {
			return $refuse('api.box_too_many', ['n' => $most]);
		}

		$title = InputLimits::cleanLabel(is_string($input['title'] ?? null) ? $input['title'] : '', 120);
		if ($title === '') {
			return $refuse('api.box_title');
		}
		$row = ['title' => $title, 'note' => mb_substr(trim(mb_scrub(is_string($input['note'] ?? null) ? $input['note'] : '')), 0, 1000)];
		$numbers = [
			'days' => [$old === null ? 1 : 0, SiteOptions::number('drop_box_days'), 'api.box_days', 'expires_at', static fn(int $n): int => time() + $n * self::DAY],
			'megabytes' => [1, SiteOptions::number('drop_box_mb'), 'api.box_size', 'max_bytes', static fn(int $n): int => $n * self::MIB],
			'files' => [1, self::MAX_FILES, 'api.box_files', 'max_files', static fn(int $n): int => $n],
		];
		foreach ($numbers as $field => [$least, $largest, $problem, $column, $stored]) {
			if ($old !== null && !isset($input[$field])) {
				continue;
			}
			$number = filter_var($input[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $least, 'max_range' => $largest]]);
			if ($number === false) {
				return $refuse($problem, ['n' => $largest]);
			}
			$row[$column] = $stored($number);
		}
		[$password, $error] = FileSharing::changes(
			array_intersect_key($input, ['password' => 1, 'clear_password' => 1]),
			['downloads' => 0, 'max_downloads' => 0, 'one_time' => 0]
		);
		if ($error !== '') {
			return ['id' => '', 'error' => $error];
		}
		$row += $password;

		$table = Database::table('drop_boxes');
		if ($old === null) {
			$id = bin2hex(random_bytes(10));
			$row += ['id' => $id, 'user_id' => $userId, 'collection_id' => self::makeCollection($title, $userId), 'created_at' => time()];
			self::pdo()->prepare("INSERT INTO `{$table}` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
				->execute(array_values($row));
		} else {
			self::pdo()->prepare("UPDATE `{$table}` SET `" . implode('` = ?, `', array_keys($row)) . '` = ? WHERE `id` = ?')
				->execute([...array_values($row), $id]);
		}
		return ['id' => $id, 'error' => ''];
	}

	public static function delete(string $id, int $userId): bool
	{
		$gone = self::pdo()->prepare('DELETE FROM `' . Database::table('drop_boxes') . '` WHERE `id` = ? AND `user_id` = ?');
		$gone->execute([$id, $userId]);
		if ($gone->rowCount() === 0) {
			return false;
		}
		self::pdo()->prepare('DELETE FROM `' . Database::table('upload_tokens') . '` WHERE `drop_box_id` = ?')->execute([$id]);
		return true;
	}

	/**
	 * @param array<string, mixed> $box
	 * @return array<string, mixed>
	 */
	public static function shown(array $box): array
	{
		return [
			'id' => $box['id'],
			'name' => $box['title'],
			'note' => $box['note'],
			'url' => ShareLinks::dropBox((string) $box['id']),
			'open' => self::isOpen($box),
			'until' => (int) $box['expires_at'],
			'files' => (int) $box['files'],
			'maxFiles' => (int) $box['max_files'],
			'bytes' => (int) $box['bytes'],
			'maxBytes' => (int) $box['max_bytes'],
			'hasPassword' => !empty($box['password_hash']),
			'collection' => $box['collection'] === null ? '' : ShareLinks::collection((string) $box['collection']),
		];
	}
}
