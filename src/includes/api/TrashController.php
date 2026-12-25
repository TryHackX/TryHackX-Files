<?php

final class TrashController
{
	private const PER_PAGE = 20;
	private const NAMES_IN_LOG = 10;

	public static function handleOwn(): void
	{
		if (self::open()) {
			self::show((int) $_SESSION['user_id']);
		}
	}

	public static function handleOwnRestore(): void
	{
		if (self::open()) {
			self::restore((int) $_SESSION['user_id']);
		}
	}

	public static function handleOwnPurge(): void
	{
		if (self::open()) {
			self::purge((int) $_SESSION['user_id']);
		}
	}

	public static function handleAll(): void
	{
		self::show(null);
	}

	public static function handleAllRestore(): void
	{
		self::record('trash_restored', self::restore(null), 'restored');
	}

	public static function handleAllPurge(): void
	{
		self::record('trash_purged', self::purge(null), 'deleted');
	}

	private static function open(): bool
	{
		if (FileQuarantine::openToUsers()) {
			return true;
		}
		http_response_code(403);
		echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
		return false;
	}

	private static function show(?int $ownerId): void
	{
		$search = trim((string) ($_GET['search'] ?? ''));
		if (!empty($_GET['ids'])) {
			header('Content-Type: application/json');
			echo json_encode(['success' => true, 'rows' => FileQuarantine::trashNames($ownerId, $search)]);
			return;
		}
		$found = FileQuarantine::trash($ownerId, $search, requestedPage(), self::PER_PAGE);
		sendCachedJson([
			'success' => true,
			'rows' => array_map(static fn(array $row): array => self::row($row, $ownerId === null), $found['rows']),
			'total' => $found['total'],
			'bytes' => $found['bytes'],
			'per_page' => self::PER_PAGE,
		]);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function row(array $row, bool $staff): array
	{
		$shown = [
			'id' => (string) $row['file_id'],
			'name' => (string) $row['file_name'],
			'size' => (int) $row['size'],
			'deletedAt' => (int) $row['created_at'],
			'until' => (int) $row['quarantine_until'],
			'waiting' => $row['restore_requested_at'] !== null,
		];
		if (!$staff) {
			return $shown;
		}
		$why = 'panel.trash.why_' . $row['reason'];
		return $shown + [
			'owner' => $row['owner_name'],
			'ownerState' => $row['owner_id'] === null ? 'guest' : ($row['owner_name'] === null ? 'deleted' : 'ok'),
			'why' => Lang::has($why) ? __($why) : __('panel.trash.why_other'),
			'by' => $row['actor_name'],
			'problem' => $row['last_error'],
		];
	}

	/** @return array<string, mixed>|null */
	private static function restore(?int $ownerId): ?array
	{
		$later = 0;
		$answer = BulkController::each(static function (string $id) use ($ownerId, &$later): ?string {
			$result = FileQuarantine::giveBack($id, $ownerId);
			$later += (int) ($result === 'later');
			return in_array($result, ['', 'later'], true) ? null : __($result);
		}, 'restored');
		if ($answer !== null) {
			$answer['later'] = $later;
			echo json_encode($answer);
		}
		return $answer;
	}

	/** @return array<string, mixed>|null */
	private static function purge(?int $ownerId): ?array
	{
		$answer = BulkController::each(static function (string $id) use ($ownerId): ?string {
			$result = FileQuarantine::forget($id, $ownerId);
			return $result === '' ? null : __($result);
		});
		if ($answer !== null) {
			echo json_encode($answer);
		}
		return $answer;
	}

	/** @param array<string, mixed>|null $answer */
	private static function record(string $event, ?array $answer, string $done): void
	{
		$ids = $answer[$done] ?? [];
		if ($ids !== []) {
			Database::logAudit($event, count($ids) . ': ' . implode(', ', array_slice($ids, 0, self::NAMES_IN_LOG))
				. (count($ids) > self::NAMES_IN_LOG ? ', …' : ''));
		}
	}
}
