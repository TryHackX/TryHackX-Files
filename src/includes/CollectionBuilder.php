<?php

require_once __DIR__ . '/FilePasswords.php';

final class CollectionBuilder
{
	public const MIN_FILES = 2;
	public const MAX_FILES = CollectionRepository::MAX_MEMBERS;

	public static function policy(): string
	{
		$policy = (string) Database::getSetting('collection_protected_file_policy', 'prompt_skip');
		return in_array($policy, ['prompt_skip', 'remember_access', 'require_collection_password'], true) ? $policy : 'prompt_skip';
	}

	/** @param list<string> $fileIds */
	public static function holdProtected(array $fileIds): bool
	{
		if ($fileIds === []) {
			return false;
		}
		$found = Database::getInstance()->prepare(
			'SELECT 1 FROM `' . Database::table('files') . '`
			 WHERE `id` IN (' . implode(',', array_fill(0, count($fileIds), '?')) . ") AND `password_hash` IS NOT NULL AND `password_hash` <> '' LIMIT 1"
		);
		$found->execute($fileIds);
		return (bool) $found->fetchColumn();
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function refuse(string $error, array $extra = [], int $status = 200): array
	{
		return ['status' => $status, 'body' => ['success' => false, 'error' => $error] + $extra];
	}

	/**
	 * @param array<string, mixed> $collection
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public static function add(int $userId, array $collection, string $fileId, string $password = ''): array
	{
		$pdo = Database::getInstance() ?? throw new RuntimeException('No database connection.');
		$found = $pdo->prepare('SELECT `user_id`, `password_hash` FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$found->execute([$fileId]);
		$file = $found->fetch(PDO::FETCH_ASSOC);
		if (!$file) {
			return self::refuse(__('api.file_not_found'));
		}
		$isOwn = (int) ($file['user_id'] ?? 0) === $userId;
		if (!Permissions::has($isOwn ? 'myfiles.coll_add' : 'files.coll_add')) {
			return self::refuse(__('api.unauthorized'), [], 403);
		}
		$sorted = FilePasswords::sort([$fileId], $password === '' ? [] : [$fileId => $password]);
		if ($sorted['answer'] !== null && empty($sorted['answer']['body']['wrong'])) {
			return $sorted['answer'];
		}
		if ($sorted['allowed'] === []) {
			return self::refuse(__($sorted['answer'] !== null ? 'api.bad_password' : 'api.file_locked'), ['require_password' => true]);
		}
		if (self::policy() === 'require_collection_password' && !empty($file['password_hash']) && empty($collection['password_hash'])) {
			return self::refuse(__('api.collection_password_required_for_protected'));
		}
		$added = Database::addFilesToCollection((string) $collection['id'], $sorted['allowed'], $isOwn ? $userId : null);
		if ($added === CollectionRepository::FAILED) {
			return self::refuse(__('api.unavailable'), [], 503);
		}
		if ($added === CollectionRepository::FULL) {
			return self::refuse(__('api.collection_full', ['n' => CollectionRepository::MAX_MEMBERS]));
		}
		return ['status' => 200, 'body' => ['success' => true, 'added' => $added, 'already' => $added === 0, 'name' => $collection['name']]];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public static function create(int $userId, array $input, bool $ownFiles): array
	{
		try {
			$fileIds = sanitizeFileIdList($input['file_ids'] ?? [], self::MAX_FILES);
		} catch (LengthException) {
			return self::refuse(__('api.too_many_files'), [], 413);
		}
		if (count($fileIds) < self::MIN_FILES) {
			return self::refuse(__('api.collection_min_files', ['n' => self::MIN_FILES]));
		}
		$sorted = FilePasswords::sort(
			$fileIds,
			is_array($input['passwords'] ?? null) ? $input['passwords'] : [],
			$ownFiles && is_array($input['tokens'] ?? null) ? $input['tokens'] : [],
			$ownFiles ? $userId : null
		);
		if ($sorted['answer'] !== null) {
			return $sorted['answer'];
		}
		$rejected = ['rejected' => $sorted['skipped']];
		if (!empty($input['check_only'])) {
			return ['status' => 200, 'body' => ['success' => true] + $rejected];
		}
		if ($sorted['allowed'] === []) {
			return self::refuse(__('api.collection_all_locked'), $rejected);
		}
		[$options, $error] = FileSharing::changes($input, ['downloads' => 0, 'max_downloads' => 0, 'one_time' => 0]);
		if ($error !== '') {
			return self::refuse($error);
		}
		if (self::policy() === 'require_collection_password' && !isset($options['password_hash']) && self::holdProtected($sorted['allowed'])) {
			return self::refuse(__('api.collection_password_required_for_protected'));
		}

		$id = generateFileId();
		$result = Database::createCollectionWithFiles(
			$id,
			InputLimits::cleanLabel((string) ($input['name'] ?? ''), 255) ?: __('panel.cc.default_name'),
			$userId,
			FilePasswords::tokenHash(generateToken(32)),
			$sorted['allowed'],
			$ownFiles ? $userId : null,
			$options,
			self::MIN_FILES
		);
		if (!$result['success']) {
			return self::refuse(__('api.collection_failed'), $rejected);
		}
		return ['status' => 200, 'body' => [
			'success' => true,
			'id' => $id,
			'added' => (int) $result['added'],
			'url' => ShareLinks::collection((string) $id),
		] + $rejected];
	}
}
