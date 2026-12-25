<?php

require_once dirname(__DIR__) . '/CollectionBuilder.php';
require_once dirname(__DIR__) . '/CollectionUnlock.php';

final class CollectionController
{
	private const ZIP_TOKEN_SECONDS = 900;
	private const COLLECTION_JSON_MAX_BYTES = 1048576;

	private static function buildCollection(bool $ownFiles): void
	{
		try {
			$input = readBoundedJsonBody(self::COLLECTION_JSON_MAX_BYTES);
		} catch (LengthException) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.too_many_files')]);
			return;
		} catch (UnexpectedValueException) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$answer = CollectionBuilder::create((int) $_SESSION['user_id'], $input, $ownFiles);
		if (!$ownFiles && isset($answer['body']['id'])) {
			Database::logAudit('collection_created_all', "collection #{$answer['body']['id']} from {$answer['body']['added']} file(s)");
		}
		FilePasswords::send($answer);
	}

	public static function handleUserCreateCollection()
	{
		self::buildCollection(true);
	}

	public static function handleCheckFilesProtected()
	{
		try {
			$input = readBoundedJsonBody(self::COLLECTION_JSON_MAX_BYTES);
			$ids = sanitizeFileIdList(
				$input['file_ids'] ?? [],
				CollectionBuilder::MAX_FILES
			);
		} catch (LengthException $e) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.too_many_files')]);
			return;
		} catch (UnexpectedValueException $e) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		if (!$ids) {
			echo json_encode(['success' => false, 'error' => __('api.no_files_selected')]);
			return;
		}

		$pdo = Database::getInstance();
		if (!$pdo) {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
			return;
		}

		$table = Database::table('files');
		$in = implode(',', array_fill(0, count($ids), '?'));
		$stmt = $pdo->prepare("SELECT `id`, `original_name`, `password_hash` FROM `{$table}` WHERE `id` IN ({$in})");
		$stmt->execute($ids);

		$protected = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			if (!empty($row['password_hash'])) {
				$protected[] = ['id' => $row['id'], 'name' => $row['original_name']];
			}
		}

		echo json_encode(['success' => true, 'protected' => $protected]);
	}

	public static function handleCreateCollectionFromAll()
	{
		self::buildCollection(false);
	}

	// The same signature is checked in sidecar/collection_zip.py.
	public static function handleVerifyCollectionPassword()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (string) ($input['id'] ?? '');
		$passwordRaw = $input['password'] ?? '';
		if (!is_string($passwordRaw)) {
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$password = $passwordRaw;
		if ($id === '' || !preg_match('/^[a-zA-Z0-9]+$/', $id)) {
			echo json_encode(['success' => false, 'error' => __('collection.err_bad_id')]);
			return;
		}
		$col = Database::getCollection($id);
		if (!$col) {
			echo json_encode(['success' => false, 'error' => __('collection.err_gone')]);
			return;
		}
		if (!empty($col['expires_at']) && (int) $col['expires_at'] < time()) {
			echo json_encode(['success' => false, 'error' => __('collection.err_expired')]);
			return;
		}
		if (!empty($col['one_time']) && !empty($col['consumed_at'])) {
			echo json_encode(['success' => false, 'error' => __('collection.err_used')]);
			return;
		}
		if (!empty($col['max_downloads']) && (int) ($col['downloads'] ?? 0) >= (int) $col['max_downloads']) {
			echo json_encode(['success' => false, 'error' => __('collection.err_limit')]);
			return;
		}
		if (empty($col['password_hash'])) {
			echo json_encode(['success' => true]);
			return;
		}
		if ($password === '') {
			echo json_encode(['success' => false, 'require_password' => true, 'error' => __('api.bad_password')]);
			return;
		}
		$gate = FilePasswords::gate(
			FilePasswords::COLLECTION,
			$id,
			is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '',
			true
		);
		if ($gate['refusal'] !== null) {
			FilePasswords::send($gate['refusal']);
			return;
		}
		if (strlen($password) > InputLimits::PASSWORD_MAX
			|| !password_verify($password, $col['password_hash'])) {
			echo json_encode(FilePasswords::wrong(FilePasswords::COLLECTION, $id));
			return;
		}
		FilePasswords::right(FilePasswords::COLLECTION, $id);
		CollectionUnlock::grant($col);
		echo json_encode(['success' => true]);
	}

	private static function collectionToken(string $id, string $deleteTokenHash, ?int $until = null): string
	{
		$expiry = $until ?? time() + self::ZIP_TOKEN_SECONDS;
		return $expiry . '.' . hash_hmac('sha256', $id . '|' . $expiry, $deleteTokenHash);
	}

	private static function collectionMemberToken(string $id, string $deleteTokenHash, array $fileIds, ?int $until = null): string
	{
		$payload = json_encode([
			'e' => $until ?? time() + self::ZIP_TOKEN_SECONDS,
			'i' => array_values(array_unique(array_map('strval', $fileIds))),
		], JSON_UNESCAPED_SLASHES);
		if ($payload === false) {
			return '';
		}
		$encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
		$mac = hash_hmac('sha256', $id . '|' . $encoded, $deleteTokenHash);
		return $encoded . '.' . $mac;
	}

	public static function collectionViewerTag(string $id, string $deleteTokenHash, ?int $until = null): string
	{
		$userId = (int) ($_SESSION['user_id'] ?? 0);
		if (!$userId || $deleteTokenHash === '') {
			return '';
		}
		$expiry = $until ?? (intdiv(time(), self::ZIP_TOKEN_SECONDS) + 2) * self::ZIP_TOKEN_SECONDS;
		$mac = hash_hmac('sha256', $userId . '|' . $id . '|' . $expiry, $deleteTokenHash);
		return $userId . '.' . $expiry . '.' . $mac;
	}

	public static function collectionZipUrl(array $collection): string
	{
		$url = APP_URL . '/api/collection?id=' . urlencode((string) $collection['id']);
		$tag = self::collectionViewerTag((string) $collection['id'], (string) ($collection['delete_token'] ?? ''));
		return $tag === '' ? $url : $url . '&v=' . urlencode($tag);
	}

	public static function handleUserCollections()
	{
		if (!Permissions::has('myfiles.collections')) {
			echo json_encode(['success' => true, 'collections' => []]);
			return;
		}

		$cols = array_map(function ($c) {
			$names = is_array($c['file_names'] ?? null) ? $c['file_names'] : [];
			return [
				'id' => $c['id'],
				'name' => $c['name'],
				'fileCount' => (int) $c['file_count'],
				'totalSize' => (int) $c['total_size'],
				'downloads' => (int) $c['downloads'],
				'createdAt' => (int) $c['created_at'],
				'url' => ShareLinks::collection((string) $c['id']),
				'zipUrl' => self::collectionZipUrl($c),
				'fileNames' => $names,
				'hasPassword' => !empty($c['password_hash']),
				'expiresAt' => isset($c['expires_at']) ? (int) $c['expires_at'] : 0,
				'maxDownloads' => isset($c['max_downloads']) ? (int) $c['max_downloads'] : 0,
				'oneTime' => !empty($c['one_time']),
				'consumed' => !empty($c['one_time']) && !empty($c['consumed_at']),
				'onLimitAction' => $c['on_limit_action'] ?? 'keep',
			];
		}, Database::getUserCollections((int) $_SESSION['user_id']));

		sendCachedJson(['success' => true, 'collections' => $cols]);
	}

	public static function handleAddFileToCollection()
	{
		$userId = (int) $_SESSION['user_id'];

		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$collectionId = trim((string) ($input['collection_id'] ?? ''));
		$fileId = trim((string) ($input['file_id'] ?? ''));
		if ($collectionId === '' || $fileId === '') {
			echo json_encode(['success' => false, 'error' => __('api.missing_file_id')]);
			return;
		}

		$collection = Database::getCollection($collectionId);
		if (!$collection || (int) ($collection['user_id'] ?? 0) !== $userId) {
			echo json_encode(['success' => false, 'error' => __('api.collection_not_found')]);
			return;
		}

		$answer = CollectionBuilder::add($userId, $collection, $fileId, is_string($input['password'] ?? null) ? $input['password'] : '');
		if (!empty($answer['body']['added'])) {
			Database::logAudit('collection_file_added', 'file ' . $fileId . ' → collection ' . $collectionId, $userId);
		}
		FilePasswords::send($answer);
	}

	public static function handleCollectionZipToken()
	{
		$input = FileController::jsonInput();
		$id = is_string($input['id'] ?? null) ? $input['id'] : '';
		$collection = $id !== '' ? Database::getCollection($id) : null;
		if (!$collection) {
			echo json_encode(['success' => false, 'error' => __('api.collection_not_found')]);
			return;
		}
		$gone = FileAccess::closedMembers($collection['files'], isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
		$files = array_values(array_filter(
			$collection['files'],
			static fn(array $file): bool => !isset($gone[(string) $file['id']])
		));
		$refusal = FileController::downloadRefusal(
			'collection',
			$collection,
			'collection:' . $id,
			(int) array_sum(array_column($files, 'size')) + max(65536, count($files) * 1024)
		);
		if ($refusal !== null) {
			echo json_encode(['success' => false, 'error' => $refusal]);
			return;
		}
		$hasPassword = !empty($collection['password_hash']);
		if ($hasPassword && !CollectionUnlock::granted($collection)) {
			echo json_encode(['success' => false, 'require_password' => true, 'error' => __('collection.unlock_expired')]);
			return;
		}
		if ($files === [] && $gone !== []) {
			echo json_encode(['success' => false, 'error' => __('collection.none_available')]);
			return;
		}
		$missing = array_values(array_map(
			static fn(array $file): string => (string) $file['original_name'],
			array_filter($collection['files'], static fn(array $file): bool => isset($gone[(string) $file['id']]))
		));
		$policy = CollectionBuilder::policy();
		$protected = array_values(array_filter(
			$files,
			static fn(array $file): bool => !empty($file['is_protected'])
		));
		$memberToken = '';
		$skipped = [];
		if ($protected && $policy === 'require_collection_password' && !$hasPassword) {
			echo json_encode(['success' => false, 'error' => __('api.collection_password_required_for_protected')]);
			return;
		}
		$locked = array_values(array_filter(
			$protected,
			static fn(array $file): bool => empty($file['password_known']) || (!$hasPassword && $policy !== 'remember_access')
		));
		if ($locked) {
			if (empty($input['confirm_member_passwords'])) {
				echo json_encode([
					'success' => false,
					'require_member_passwords' => true,
					'protected' => array_map(static fn(array $file): array => [
						'id' => (string) $file['id'],
						'name' => (string) $file['original_name'],
					], $locked),
				]);
				return;
			}
			$sorted = FilePasswords::sort(
				array_map(static fn(array $file): string => (string) $file['id'], $locked),
				is_array($input['passwords'] ?? null) ? $input['passwords'] : []
			);
			if ($sorted['answer'] !== null) {
				FilePasswords::send($sorted['answer']);
				return;
			}
			$skipped = $sorted['skipped'];
			if (count($skipped) === count($files)) {
				echo json_encode(['success' => false, 'error' => __('collection.no_unlocked_files')]);
				return;
			}
			$memberToken = self::collectionMemberToken(
				$id,
				(string) ($collection['delete_token'] ?? ''),
				$sorted['allowed']
			);
		}
		if (!FileController::captchaGate(is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '')) {
			echo json_encode(['success' => false, 'require_captcha' => true]);
			return;
		}
		$token = Database::createDownloadToken($id, getClientIP(), $_SESSION['user_id'] ?? null);
		if ($token) {
			echo json_encode([
				'success' => true,
				'token' => $token,
				'unlock' => $hasPassword ? self::collectionToken($id, (string) ($collection['delete_token'] ?? '')) : '',
				'member_token' => $memberToken,
				'skipped' => array_merge($skipped, $missing),
			]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.token_gen_failed')]);
		}
	}

	public static function handleUserCollectionFiles()
	{
		$id = (string) ($_GET['id'] ?? '');
		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;
		$col = $id !== '' ? Database::getCollection($id) : null;
		if (!$col || ($ownerId !== null && (int) ($col['user_id'] ?? 0) !== $ownerId)) {
			echo json_encode(['success' => false, 'error' => __('api.collection_not_found')]);
			return;
		}
		echo json_encode([
			'success' => true,
			'files' => array_map(fn($f) => [
				'id' => (string) $f['id'],
				'name' => (string) $f['original_name'],
				'size' => (int) $f['size'],
				'mime' => (string) ($f['mime_type'] ?? ''),
			], $col['files'] ?? []),
		]);
	}

	public static function handleUserCollectionRemoveFile()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;
		$ok = CollectionRepository::removeFile(
			(string) ($input['collection_id'] ?? ''),
			(string) ($input['file_id'] ?? ''),
			$ownerId
		);
		echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => __('api.collection_not_found')]);
	}

	public static function handleUserCollectionReorder()
	{
		try {
			$input = readBoundedJsonBody(self::COLLECTION_JSON_MAX_BYTES);
			$order = sanitizeFileIdList(
				$input['order'] ?? [],
				CollectionBuilder::MAX_FILES
			);
		} catch (LengthException $e) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.too_many_files')]);
			return;
		} catch (UnexpectedValueException $e) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;
		$ok = $order && CollectionRepository::reorder((string) ($input['collection_id'] ?? ''), $order, $ownerId);
		echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => __('api.collection_not_found')]);
	}

	public static function handleUserUpdateCollection()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (string) ($input['id'] ?? '');
		if ($id === '') {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}

		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;

		$col = Database::getCollection($id);
		if (!$col || ($ownerId !== null && (int) ($col['user_id'] ?? 0) !== $ownerId)) {
			echo json_encode(['success' => false, 'error' => __('api.collection_not_found')]);
			return;
		}

		$name = InputLimits::cleanLabel((string) ($input['name'] ?? ''), 255);

		[$opts, $error] = FileSharing::changes($input, $col);
		if ($error === '' && !empty($input['clear_password'])
			&& CollectionBuilder::policy() === 'require_collection_password'
			&& CollectionBuilder::holdProtected(array_column($col['files'] ?? [], 'id'))) {
			$error = __('api.collection_password_required_for_protected');
		}
		if ($error !== '') {
			echo json_encode(['success' => false, 'error' => $error]);
			return;
		}

		$ok = Database::setCollectionOptions($id, $ownerId, $opts);
		if ($ok && $name !== '') {
			Database::renameCollection($id, $name, $ownerId);
		}
		echo json_encode(['success' => (bool) $ok]);
	}

	public static function handleUserDeleteCollection()
	{
		if (!Permissions::has('myfiles.coll_delete')) {
			http_response_code(403);
			echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
			return;
		}
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (string) ($input['id'] ?? '');
		if ($id === '') {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}
		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;
		echo json_encode(['success' => Database::deleteCollection($id, $ownerId)]);
	}
}
