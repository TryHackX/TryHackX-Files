<?php

final class BulkController
{
	public const MAX_IDS = 200;

	private const SECONDS = 15;

	public static function handleAdminDeleteFiles(): void
	{
		$staffId = (int) $_SESSION['user_id'];
		self::answer(self::each(static function (string $id) use ($staffId): ?string {
			if (FileDeletion::deleteFileAdmin($id, $staffId)) {
				Database::logAudit('file_deleted', 'id: ' . $id);
				return null;
			}
			return __(FileAccess::getFile($id) === null ? 'api.file_not_found' : 'panel.ctl.file_delete_failed');
		}));
	}

	public static function handleAdminDeleteCollections(): void
	{
		$answer = self::each(static fn(string $id): ?string
			=> Database::deleteCollection($id, null) ? null : __('api.collection_not_found'));
		self::answer($answer);
		if ($answer !== null) {
			$deleted = $answer['deleted'];
			Database::logAudit('collections_deleted', count($deleted) . ' of ' . (count($deleted) + count($answer['refused'])) . ': '
				. implode(', ', array_slice($deleted, 0, 10)) . (count($deleted) > 10 ? ', …' : ''));
		}
	}

	public static function handleUserDeleteFiles(): void
	{
		$userId = (int) ($_SESSION['user_id'] ?? 0);
		self::answer(self::each(static fn(string $id): ?string
			=> FileDeletion::deleteOwned($id, $userId) ? null : __('api.file_not_found')));
	}

	public static function handleUserDeleteCollections(): void
	{
		$userId = (int) ($_SESSION['user_id'] ?? 0);
		self::answer(self::each(static fn(string $id): ?string
			=> Database::deleteCollection($id, $userId) ? null : __('api.collection_not_found')));
	}

	public static function handleSetFilesOptions(): void
	{
		$body = self::body();
		if ($body === null) {
			return;
		}
		$userId = (int) $_SESSION['user_id'];
		$ownerId = empty($_SESSION['is_admin']) ? $userId : null;
		$options = is_array($body['options'] ?? null) ? $body['options'] : [];
		$each = array_intersect_key($options, array_flip(['expiry_days', 'max_downloads', 'on_limit_action', 'one_time']));
		$collectionId = is_string($options['collection_id'] ?? null) ? $options['collection_id'] : '';
		$collection = $collectionId === '' ? null : Database::getCollection($collectionId);
		[$password, $error] = FileSharing::changes(
			array_intersect_key($options, ['password' => 1, 'clear_password' => 1]),
			['downloads' => 0, 'max_downloads' => 0, 'one_time' => 0]
		);
		if ($collectionId !== '' && (int) ($collection['user_id'] ?? 0) !== $userId) {
			$error = __('api.collection_not_found');
		}
		if ($error === '' && $each === [] && $password === [] && $collection === null) {
			$error = __('panel.bo.nothing');
		}
		if ($error !== '') {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => $error]);
			return;
		}

		$others = 0;
		$answer = self::each(static function (string $id) use ($userId, $ownerId, $each, $password, $collection, &$others): ?string {
			$current = Database::getFileSharingState($id);
			if (empty($current['found']) || ($ownerId !== null && (int) $current['user_id'] !== $ownerId)) {
				return __('api.file_not_found');
			}
			[$changes, $error] = FileSharing::changes($each, $current);
			if ($error !== '') {
				return $error;
			}
			if ($collection !== null) {
				$added = CollectionBuilder::add($userId, $collection, $id)['body'];
				if (!$added['success']) {
					return $added['error'];
				}
			}
			$changes += $password;
			if ($changes !== [] && !Database::setFileOptions($id, $ownerId, $changes)) {
				return __('api.save_failed');
			}
			$others += (int) ((int) $current['user_id'] !== $userId);
			return null;
		}, 'changed', $body);
		self::answer($answer);
		if ($answer !== null && $others > 0) {
			Database::logAudit('file_options_changed', self::listed($answer['changed']));
		}
	}

	/** @param list<string> $ids */
	private static function listed(array $ids): string
	{
		return count($ids) . ': ' . implode(', ', array_slice($ids, 0, 10)) . (count($ids) > 10 ? ', …' : '');
	}

	/** @return array<string, mixed>|null */
	private static function body(): ?array
	{
		try {
			return readBoundedJsonBody();
		} catch (LengthException $e) {
			http_response_code(413);
			$error = __('api.too_many_files');
		} catch (UnexpectedValueException $e) {
			http_response_code(400);
			$error = __('api.invalid_request');
		}
		echo json_encode(['success' => false, 'error' => $error]);
		return null;
	}

	/** @param array<string, mixed>|null $answer */
	private static function answer(?array $answer): void
	{
		if ($answer !== null) {
			echo json_encode($answer);
		}
	}

	/**
	 * @param callable(string): ?string $act
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|null
	 */
	public static function each(callable $act, string $done = 'deleted', ?array $body = null): ?array
	{
		$body ??= self::body();
		if ($body === null) {
			return null;
		}
		$ids = [];
		$error = __('api.no_files_selected');
		try {
			$ids = sanitizeFileIdList($body['ids'] ?? [], self::MAX_IDS);
		} catch (LengthException $e) {
			http_response_code(413);
			$error = __('api.too_many_files');
		}
		if ($ids === []) {
			echo json_encode(['success' => false, 'error' => $error]);
			return null;
		}

		$answer = ['success' => true, $done => [], 'refused' => []];
		$until = microtime(true) + self::SECONDS;
		foreach ($ids as $index => $id) {
			if ($index > 0 && microtime(true) > $until) {
				break;
			}
			$reason = $act($id);
			if ($reason === null) {
				$answer[$done][] = $id;
			} else {
				$answer['refused'][] = ['id' => $id, 'error' => $reason];
			}
		}
		return $answer;
	}
}
