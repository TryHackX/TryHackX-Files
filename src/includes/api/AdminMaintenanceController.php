<?php

require_once dirname(__DIR__) . '/StorageSettings.php';
require_once dirname(__DIR__) . '/StorageImpact.php';

final class AdminMaintenanceController
{
	private const CLEANUP_CONFIRM_TTL = 300;

	public static function handleAdminCollections()
	{
		$page = requestedPage();
		$perPage = min(100, max(5, (int) ($_GET['per_page'] ?? 20)));
		$idsOnly = !empty($_GET['ids']) && Permissions::has('collections.delete_all');
		$result = Database::browseCollections([
			'page' => $page,
			'per_page' => $perPage,
			'ids_only' => $idsOnly,
			'search' => trim((string) ($_GET['search'] ?? '')),
			'search_owner' => Permissions::has('files.see_owner'),
			'search_ip' => Permissions::has('files.see_ip'),
			'sort' => (string) ($_GET['sort'] ?? 'created_at'),
			'order' => (string) ($_GET['order'] ?? 'DESC'),
			'filters' => self::authorisedCollectionFilters(),
		]);

		if ($idsOnly) {
			echo json_encode(['success' => true, 'rows' => array_map(
				static fn(array $c): array => ['id' => $c['id'], 'name' => $c['name']],
				$result['collections']
			)]);
			return;
		}

		$showOwner = Permissions::has('files.see_owner');
		$cols = array_map(function ($c) use ($showOwner) {
			$userId = $c['user_id'] !== null ? (int) $c['user_id'] : null;
			return [
				'id' => $c['id'],
				'name' => $c['name'],
				'owner' => $showOwner ? ($c['owner_name'] ?? null) : null,
				'userId' => $showOwner ? $userId : null,
				'ownerState' => !$showOwner ? 'hidden'
					: ($userId === null ? 'guest' : (($c['owner_name'] ?? null) === null ? 'deleted' : 'ok')),
				'fileCount' => (int) $c['file_count'],
				'totalSize' => (int) $c['total_size'],
				'downloads' => (int) $c['downloads'],
				'createdAt' => (int) $c['created_at'],
				'url' => ShareLinks::collection((string) $c['id']),
				'zipUrl' => CollectionController::collectionZipUrl($c),
				'hasPassword' => !empty($c['password_hash']),
				'expiresAt' => isset($c['expires_at']) ? (int) $c['expires_at'] : 0,
				'maxDownloads' => isset($c['max_downloads']) ? (int) $c['max_downloads'] : 0,
				'oneTime' => !empty($c['one_time']),
				'consumed' => !empty($c['one_time']) && !empty($c['consumed_at']),
				'onLimitAction' => $c['on_limit_action'] ?? 'keep',
				'fileHits' => array_values($c['file_hits'] ?? []),
			];
		}, $result['collections']);

		sendCachedJson([
			'success' => true,
			'collections' => $cols,
			'total' => $result['total'],
			'page' => $page,
			'per_page' => $perPage,
		]);
	}

	private static function authorisedCollectionFilters(): array
	{
		if (!Permissions::has('collections.filters')) {
			return [];
		}
		$raw = $_GET['filters'] ?? '';
		$in = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
		if (!is_array($in)) {
			return [];
		}

		$groups = [
			'cfilter.date'      => ['date_from', 'date_to'],
			'cfilter.size'      => ['size_min', 'size_max'],
			'cfilter.files'     => ['files_min', 'files_max'],
			'cfilter.downloads' => ['dl_min', 'dl_max'],
			'cfilter.user'      => ['users'],
			'cfilter.sharing'   => ['sharing'],
			'cfilter.empty'     => ['empty'],
		];

		$out = [];
		foreach ($groups as $perm => $keys) {
			if (!Permissions::has($perm)) {
				continue;
			}
			foreach ($keys as $k) {
				if (!isset($in[$k]) || $in[$k] === '' || $in[$k] === null || $in[$k] === []) {
					continue;
				}
				$out[$k] = $in[$k];
			}
		}

		foreach (['date_from' => ' 00:00:00', 'date_to' => ' 23:59:59'] as $k => $suffix) {
			if (isset($out[$k]) && !is_numeric($out[$k])) {
				$ts = strtotime($out[$k] . $suffix);
				if ($ts) {
					$out[$k] = $ts;
				} else {
					unset($out[$k]);
				}
			}
		}
		foreach (['size_min', 'size_max'] as $k) {
			if (isset($out[$k])) {
				$out[$k] = (int) round(((float) $out[$k]) * 1024 * 1024);
			}
		}

		return $out;
	}

	public static function handleCollectionFacets()
	{
		echo json_encode([
			'success' => true,
			'owners' => Permissions::has('cfilter.user') && Permissions::has('files.see_owner')
				? Database::collectionOwnerFacets()
				: [],
			'allowed' => array_values(array_filter(
				array_keys(Permissions::CFILTER_PERMS),
				fn($p) => Permissions::has($p)
			)),
			'canDelete' => Permissions::has('collections.delete_all'),
		]);
	}

	public static function handleAdminStorageImpact()
	{
		$form = json_decode(file_get_contents('php://input'), true);
		$storage = new StorageSettings(is_array($form) ? array_filter($form, 'is_scalar') : []);
		echo json_encode([
			'success' => true,
			'confirm' => $storage->error === '' ? StorageImpact::question(StorageImpact::ofSettings($storage->values)) : null,
		]);
	}

	public static function handleAdminCleanupPreview()
	{
		try {
			$input = readBoundedJsonBody();
		} catch (LengthException $e) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		} catch (UnexpectedValueException $e) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}

		$criteria = [
			'older_than_days' => $input['older_than_days'] ?? '',
			'larger_than_mb' => $input['larger_than_mb'] ?? '',
		];
		$preview = FileDeletion::previewCleanup($criteria);
		if (!$preview['valid']) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.cleanup_criteria_invalid')]);
			return;
		}
		if ($preview['count'] === 0) {
			echo json_encode([
				'success' => true, 'count' => 0, 'total_size' => 0, 'nonce' => '',
			]);
			return;
		}

		$now = time();
		$confirmations = is_array($_SESSION['cleanup_confirmations'] ?? null)
			? $_SESSION['cleanup_confirmations']
			: [];
		foreach ($confirmations as $key => $entry) {
			if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) < $now) {
				unset($confirmations[$key]);
			}
		}
		while (count($confirmations) >= 5) {
			array_shift($confirmations);
		}
		$nonce = bin2hex(random_bytes(32));
		$fingerprint = hash('sha256', json_encode([
			$criteria, $preview['ids'], $preview['total_size'],
		], JSON_UNESCAPED_SLASHES));
		$confirmations[$nonce] = [
			'criteria' => $criteria,
			'ids' => $preview['ids'],
			'total_size' => $preview['total_size'],
			'fingerprint' => $fingerprint,
			'expires_at' => $now + self::CLEANUP_CONFIRM_TTL,
		];
		$_SESSION['cleanup_confirmations'] = $confirmations;

		echo json_encode([
			'success' => true,
			'count' => $preview['count'],
			'total_size' => $preview['total_size'],
			'nonce' => $nonce,
		]);
	}

	public static function handleAdminCleanupExecute()
	{
		try {
			$input = readBoundedJsonBody();
		} catch (Throwable $e) {
			http_response_code($e instanceof LengthException ? 413 : 400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$nonce = (string) ($input['nonce'] ?? '');
		$confirmations = is_array($_SESSION['cleanup_confirmations'] ?? null)
			? $_SESSION['cleanup_confirmations']
			: [];
		$confirmation = $confirmations[$nonce] ?? null;
		unset($confirmations[$nonce]);
		$_SESSION['cleanup_confirmations'] = $confirmations;
		if (
			!is_array($confirmation)
			|| (int) ($confirmation['expires_at'] ?? 0) < time()
		) {
			http_response_code(409);
			echo json_encode(['success' => false, 'error' => __('api.cleanup_preview_expired')]);
			return;
		}

		$fresh = FileDeletion::previewCleanup((array) $confirmation['criteria']);
		$fingerprint = hash('sha256', json_encode([
			$confirmation['criteria'], $fresh['ids'], $fresh['total_size'],
		], JSON_UNESCAPED_SLASHES));
		if (
			!$fresh['valid']
			|| !hash_equals((string) $confirmation['fingerprint'], $fingerprint)
		) {
			http_response_code(409);
			echo json_encode(['success' => false, 'error' => __('api.cleanup_preview_changed')]);
			return;
		}

		$deleted = FileDeletion::deleteCleanupCandidates((array) $confirmation['ids'], (int) $_SESSION['user_id']);
		if ($deleted === null) {
			http_response_code(503);
			echo json_encode(['success' => false, 'error' => __('panel.acct.del_files_failed')]);
			return;
		}
		Database::logAudit(
			'files_cleanup',
			sprintf(
				'%d of %d files, previewed %d B',
				$deleted,
				count((array) $confirmation['ids']),
				(int) $confirmation['total_size']
			)
		);
		echo json_encode(['success' => true, 'deleted' => $deleted]);
	}

	public static function handleAdminDoc()
	{
		self::sendDoc(['storage' => ['STORAGE.md', __('panel.doc.storage_title')]]);
	}

	public static function handleUserDoc()
	{
		self::sendDoc(['api' => ['API.md', __('panel.doc.api_title')]]);
	}

	/** @param array<string, array{0: string, 1: string}> $docs */
	private static function sendDoc(array $docs): void
	{
		[$file, $title] = $docs[(string) ($_GET['name'] ?? '')] ?? ['', ''];
		$body = $file === '' ? false : @file_get_contents(PROJECT_ROOT . '/docs/' . $file);
		if ($body === false) {
			echo json_encode(['success' => false, 'error' => __('panel.doc.load_error')]);
			return;
		}
		echo json_encode([
			'success' => true,
			'title' => $title,
			'markdown' => str_replace('https://files.example.com', APP_URL, $body),
		]);
	}
}
