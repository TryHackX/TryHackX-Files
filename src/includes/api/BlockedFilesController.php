<?php

final class BlockedFilesController
{
	private const PER_PAGE = 20;
	private const SECONDS = 15;

	public static function handleList(): void
	{
		$found = BlockedFiles::page(trim((string) ($_GET['search'] ?? '')), requestedPage(), self::PER_PAGE);
		$seesAddresses = Permissions::has('files.see_ip');
		sendCachedJson([
			'success' => true,
			'total' => $found['total'],
			'rows' => array_map(static fn(array $row): array => [
				'sum' => (string) $row['sha256'],
				'name' => (string) $row['file_name'],
				'size' => (int) $row['size'],
				'blockedAt' => (int) $row['created_at'],
				'blockedBy' => $row['blocked_name'],
				'attempts' => (int) $row['attempts'],
				'lastAt' => (int) $row['last_attempt_at'],
				'lastBy' => $row['last_name'],
				'lastIp' => $seesAddresses ? $row['last_ip'] : null,
				'copies' => (int) $row['copies'],
			], $found['rows']),
		]);
	}

	public static function handleRemove(): void
	{
		$entry = BlockedFiles::unblock(self::sum());
		if ($entry === null) {
			self::refuse(404, 'panel.blocked.gone');
			return;
		}
		Database::logAudit('file_unblocked', $entry['file_name'] . ', sha256: ' . $entry['sha256']);
		self::answer(['success' => true]);
	}

	public static function handleDeleteCopies(): void
	{
		$entry = BlockedFiles::find(self::sum());
		if ($entry === null) {
			self::refuse(404, 'panel.blocked.gone');
			return;
		}
		self::answer(['success' => true] + self::deleteCopies((string) $entry['sha256']));
	}

	public static function handleBlockDeleted(): void
	{
		$answer = BulkController::each(static function (string $id): ?string {
			$file = FileQuarantine::contentOf($id, true);
			if ($file === null) {
				return __('panel.trash.gone');
			}
			if (!BlockedFiles::block($file['sum'], $file['name'], $file['size'], (int) $_SESSION['user_id'])) {
				return __('panel.blocked.unknown');
			}
			Database::logAudit('file_blocked', $file['name'] . ', sha256: ' . $file['sum']);
			return null;
		}, 'blocked');
		if ($answer !== null) {
			self::answer($answer);
		}
	}

	/** @return array{deleted: int, left: int} */
	public static function deleteCopies(string $sum): array
	{
		$staffId = (int) $_SESSION['user_id'];
		$copies = BlockedFiles::copiesOf($sum);
		$until = microtime(true) + self::SECONDS;
		$deleted = [];
		foreach ($copies as $id) {
			if (microtime(true) > $until) {
				break;
			}
			$reports = ReportRepository::openFor($id);
			if (FileDeletion::deleteFileAdmin($id, $staffId, 'report_delete')) {
				$deleted[] = $id;
				ReportController::settleAll($reports);
			}
		}
		if ($deleted !== []) {
			Database::logAudit('file_copies_deleted', count($deleted) . ' of ' . count($copies) . ', sha256: ' . $sum);
		}
		return ['deleted' => count($deleted), 'left' => count($copies) - count($deleted)];
	}

	private static function sum(): string
	{
		$input = json_decode((string) file_get_contents('php://input'), true);
		$sum = is_array($input) ? ($input['sum'] ?? '') : '';
		return is_string($sum) ? $sum : '';
	}

	private static function refuse(int $status, string $reason): void
	{
		http_response_code($status);
		self::answer(['success' => false, 'error' => __($reason)]);
	}

	/** @param array<string, mixed> $answer */
	private static function answer(array $answer): void
	{
		header('Content-Type: application/json');
		echo json_encode($answer);
	}
}
