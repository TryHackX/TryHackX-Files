<?php

require_once dirname(__DIR__) . '/CollectionBuilder.php';
require_once dirname(__DIR__) . '/DownloadRefusal.php';
require_once dirname(__DIR__) . '/FileStreamer.php';

final class FileController
{
	private static function publicFileDto(array $file): array
	{
		$hash = FileRepository::passwordHash((string) ($file['id'] ?? ''));
		$hidden = $hash !== '' && FilePasswords::namesHidden() && !FilePasswords::previewGranted((string) $file['id'], $hash);
		return [
			'id' => (string) ($file['id'] ?? ''),
			'name' => $hidden ? __('download.protected_name') : (string) ($file['name'] ?? ''),
			'mimeType' => (string) ($file['mimeType'] ?? 'application/octet-stream'),
			'size' => (int) ($file['size'] ?? 0),
			'uploadedAt' => (int) ($file['uploadedAt'] ?? 0),
			'downloads' => (int) ($file['downloads'] ?? 0),
			'previewType' => (string) ($file['previewType'] ?? 'file'),
		];
	}

	public static function jsonInput(): array
	{
		$input = json_decode((string) file_get_contents('php://input'), true);
		return is_array($input) ? $input : [];
	}

	public static function handleGetDownloadToken()
	{
		$input = self::jsonInput();
		$id = is_string($input['id'] ?? null) ? $input['id'] : '';
		$captchaProof = is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '';

		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}

		$file = FileAccess::getFile($id);
		$refusal = $file === null
			? __('download.err_gone')
			: self::downloadRefusal('download', Database::getFileSharingState($id), $id, (int) $file['size']);
		if ($refusal !== null) {
			echo json_encode(['success' => false, 'error' => $refusal]);
			return;
		}

		$captchaWasAccepted = false;
		$hash = FileRepository::passwordHash($id);
		if ($hash !== '') {
			$password = is_string($input['pw'] ?? null) ? $input['pw'] : '';
			if ($password === '') {
				echo json_encode(['success' => false, 'require_password' => true]);
				return;
			}
			$gate = FilePasswords::gate(FilePasswords::FILE, $id, $captchaProof, true);
			if ($gate['refusal'] !== null) {
				FilePasswords::send($gate['refusal']);
				return;
			}
			$captchaWasAccepted = $gate['captcha_accepted'];
			if (strlen($password) > InputLimits::PASSWORD_MAX || !password_verify($password, $hash)) {
				echo json_encode(FilePasswords::wrong(FilePasswords::FILE, $id));
				return;
			}
			FilePasswords::right(FilePasswords::FILE, $id);
			FilePasswords::grantPreview($id, $hash);
		}

		if (!self::captchaGate($captchaProof, $captchaWasAccepted)) {
			echo json_encode(['success' => false, 'require_captcha' => true]);
			return;
		}

		$token = Database::createDownloadToken($id, getClientIP(), $_SESSION['user_id'] ?? null);
		if ($token) {
			$name = $hash !== '' ? (FileAccess::getFile($id)['name'] ?? null) : null;
			echo json_encode(['success' => true, 'token' => $token] + ($name !== null ? ['name' => $name] : []));
		} else {
			echo json_encode(['success' => false, 'error' => __('api.token_gen_failed')]);
		}
	}

	public static function captchaGate(string $proof, bool $alreadyProved = false): bool
	{
		if (!$alreadyProved && FileAccess::downloadCaptchaDue()) {
			if ($proof === '' || !Database::verifyUploadToken($proof, getClientIP())) {
				return false;
			}
			Database::deleteUploadToken($proof);
		}
		FileAccess::countDownloadForCaptcha();
		return true;
	}

	/** @param array<string, mixed> $state */
	public static function downloadRefusal(string $page, array $state, string $resource, int $bytes): ?string
	{
		$owner = !empty($state['user_id']) && (int) $state['user_id'] === (int) ($_SESSION['user_id'] ?? 0);
		$closed = $owner ? null : FileAccess::linkClosedReason($state);
		if ($closed !== null) {
			return __($page . '.err_' . $closed);
		}
		$userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
		$code = DownloadRefusal::find($resource, $bytes, $userId, getClientIP());
		return $code === null ? null : DownloadRefusal::text($code, $userId);
	}

	public static function handlePreview()
	{
		$id = $_GET['id'] ?? '';
		if (!$id)
			throw new Exception('Missing ID', 400);

		$hash = FileRepository::passwordHash($id);
		$unlocked = $hash !== '' && FilePasswords::previewGranted($id, $hash);
		if ($hash !== '' && !$unlocked) {
			http_response_code(403);
			header('Content-Type: application/json');
			echo json_encode(['success' => false, 'require_password' => true, 'error' => __('api.preview_protected')]);
			return;
		}

		$file = FileAccess::getFile($id);
		if (!$file) {
			throw new RuntimeException('file not found', 404);
		}
		if ($file['previewMime'] === '') {
			http_response_code(415);
			header('Content-Type: application/json');
			header('Cache-Control: no-store');
			echo json_encode(['success' => false, 'error' => __('api.preview_unsupported')]);
			return;
		}
		$range = FileAccess::parseByteRange($_SERVER['HTTP_RANGE'] ?? null, (int) $file['size']);
		$policy = FileAccess::previewPolicy(
			$file,
			isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
			getClientIP(),
			$range['status'] === 206 ? min($range['end'] - $range['start'] + 1, FileStreamer::STREAM_RANGE_CAP) : 0
		);
		if (!$policy['allowed']) {
			http_response_code(403);
			header('Content-Type: application/json');
			header('Cache-Control: no-store');
			echo json_encode([
				'success' => false,
				'preview_withheld' => $policy['reason'],
				'error' => __('api.preview_withheld'),
			]);
			return;
		}

		if ($unlocked) {
			FilePasswords::grantPreview($id, $hash);
		}
		FileStreamer::streamInline($id, false, $unlocked);
	}

	public static function handleEmbed()
	{
		$id = $_GET['id'] ?? '';
		if (!$id) {
			throw new Exception('Missing ID', 400);
		}

		if (Database::fileIsProtected($id)) {
			http_response_code(403);
			header('Content-Type: application/json');
			echo json_encode(['success' => false, 'error' => __('api.embed_protected')]);
			return;
		}

		$file = FileAccess::getFile($id);
		if (!$file) {
			throw new RuntimeException('file not found', 404);
		}
		if (!FileAccess::isEmbeddableImage((string) $file['mimeType'])) {
			http_response_code(415);
			header('Content-Type: application/json');
			header('Cache-Control: no-store');
			echo json_encode(['success' => false, 'error' => __('api.embed_unsupported')]);
			return;
		}
		if (FileAccess::isCountLimited(Database::getFileSharingState($id))) {
			http_response_code(403);
			header('Content-Type: application/json');
			header('Cache-Control: no-store');
			echo json_encode(['success' => false, 'error' => __('api.embed_limited')]);
			return;
		}

		if (FileAccess::embedNeedsCaptcha()) {
			http_response_code(403);
			header('Content-Type: application/json');
			header('Cache-Control: no-store');
			echo json_encode(['success' => false, 'error' => __('api.embed_captcha')]);
			return;
		}

		FileStreamer::streamInline($id, true);
	}

	public static function handlePreviewAuth()
	{
		$input = self::jsonInput();
		$id = is_string($input['id'] ?? null) ? $input['id'] : '';
		$password = is_string($input['pw'] ?? null) ? $input['pw'] : '';
		$captchaProof = is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '';

		if ($id === '') {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}
		$file = FileAccess::getFile($id);
		$previewAllowed = $file !== null && FileAccess::previewPolicy(
			$file,
			isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
			getClientIP()
		)['allowed'];

		$hash = FileRepository::passwordHash($id);
		if ($hash === '') {
			echo json_encode(['success' => true, 'preview' => $previewAllowed]);
			return;
		}
		if ($password === '') {
			echo json_encode(['success' => false, 'require_password' => true, 'error' => __('api.bad_password')]);
			return;
		}

		$gate = FilePasswords::gate(FilePasswords::FILE, $id, $captchaProof, true);
		if ($gate['refusal'] !== null) {
			FilePasswords::send($gate['refusal']);
			return;
		}
		if (strlen($password) > InputLimits::PASSWORD_MAX || !password_verify($password, $hash)) {
			echo json_encode(FilePasswords::wrong(FilePasswords::FILE, $id));
			return;
		}
		FilePasswords::right(FilePasswords::FILE, $id);
		FilePasswords::grantPreview($id, $hash);
		echo json_encode(['success' => true, 'preview' => $previewAllowed, 'name' => (string) ($file['name'] ?? '')]);
	}

	public static function handleInfo()
	{
		$id = $_GET['id'] ?? '';
		if (!$id)
			throw new Exception('Missing ID', 400);

		$file = FileAccess::getFile($id);
		if (!$file)
			throw new Exception('Not found', 404);

		$closed = FileAccess::linkClosedReason(Database::getFileSharingState((string) $id));
		if ($closed !== null) {
			http_response_code(410);
			echo json_encode(['success' => false, 'error' => __(FileAccess::CLOSED_LINK_TEXTS[$closed])]);
			return;
		}
		echo json_encode(['success' => true, 'data' => self::publicFileDto($file)]);
	}

	public static function handleFilesState(): void
	{
		$ids = sanitizeFileIdList(explode(',', is_string($_GET['ids'] ?? null) ? $_GET['ids'] : ''), 100);
		echo json_encode(['success' => true, 'files' => (object) FileRepository::states($ids)]);
	}

	public static function handleList()
	{
		$page = requestedPage();
		$perPage = min(100, max(5, (int) ($_GET['per_page'] ?? 20)));

		$search = Permissions::has('files.search_all') ? trim((string) ($_GET['search'] ?? '')) : '';

		$sort = 'uploaded_at';
		$order = 'DESC';
		if (Permissions::has('files.sort_all')) {
			$sort = (string) ($_GET['sort'] ?? 'uploaded_at');
			$order = (string) ($_GET['order'] ?? 'DESC');
		}
		if ($sort === 'owner' && !Permissions::has('files.see_owner')) {
			$sort = 'uploaded_at';
		}
		if ($sort === 'uploaded_ip' && !Permissions::has('files.see_ip')) {
			$sort = 'uploaded_at';
		}
		$sorts = [];
		if (Permissions::has('files.sort_all') && Permissions::has('tables.multi_sort')) {
			$decoded = json_decode((string) ($_GET['sorts'] ?? ''), true);
			if (is_array($decoded)) {
				foreach (array_slice($decoded, 0, 5) as $item) {
					$key = (string) ($item['key'] ?? '');
					if ($key === 'owner' && !Permissions::has('files.see_owner')) {
						continue;
					}
					if ($key === 'uploaded_ip' && !Permissions::has('files.see_ip')) {
						continue;
					}
					if (!in_array($key, ['uploaded_at', 'size', 'downloads', 'original_name', 'owner', 'uploaded_ip'], true)
						|| isset($sorts[$key])) {
						continue;
					}
					$sorts[$key] = strtoupper((string) ($item['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
				}
			}
		}

		$filters = self::authorisedFilters();
		$idsOnly = !empty($_GET['ids']) && !empty($_SESSION['is_admin']);
		$result = FileBrowser::browse([
			'page' => $page,
			'per_page' => $perPage,
			'ids_only' => $idsOnly,
			'search' => $search,
			'search_ip' => Permissions::has('files.see_ip'),
			'search_owner' => Permissions::has('files.see_owner'),
			'sort' => $sort,
			'order' => $order,
			'sorts' => $sorts,
			'filters' => $filters,
		]);

		if ($idsOnly) {
			header('Content-Type: application/json');
			echo json_encode(['success' => true, 'rows' => $result['files']]);
			return;
		}

		$showOwner = Permissions::has('files.see_owner');
		$showIp = Permissions::has('files.see_ip');
		$files = array_map(function ($f) use ($showOwner, $showIp) {
			if (!$showOwner) {
				unset($f['owner'], $f['userId']);
			}
			if (!$showIp) {
				unset($f['uploadedIP']);
			}
			return $f;
		}, $result['files']);

		sendCachedJson([
			'success' => true,
			'files' => $files,
			'total' => $result['total'],
			'truncated' => $result['truncated'] ?? 0,
			'page' => $page,
			'per_page' => $perPage,
			'applied_filters' => array_keys($filters),
		]);
	}

	private static function authorisedFilters(): array
	{
		return self::gateFilters('files.advanced_filters', [
			'filter.date'      => ['date_from', 'date_to'],
			'filter.size'      => ['size_min', 'size_max'],
			'filter.downloads' => ['dl_min', 'dl_max'],
			'filter.type'      => ['extensions', 'mime'],
			'filter.user'      => ['users'],
			'filter.ip'        => ['ips'],
			'filter.inactive'  => ['inactive_days'],
			'filter.dead'      => ['dead'],
			'filter.sharing'   => ['sharing'],
			'filter.in_collection' => ['in_collection'],
		]);
	}

	private static function authorisedMyFilters(): array
	{
		return self::gateFilters('myfiles.filters', [
			'mfilter.date'          => ['date_from', 'date_to'],
			'mfilter.size'          => ['size_min', 'size_max'],
			'mfilter.downloads'     => ['dl_min', 'dl_max'],
			'mfilter.type'          => ['extensions', 'mime'],
			'mfilter.inactive'      => ['inactive_days'],
			'mfilter.dead'          => ['dead'],
			'mfilter.sharing'       => ['sharing'],
			'mfilter.in_collection' => ['in_collection'],
		]);
	}

	/** @param array<string, list<string>> $groups */
	private static function gateFilters(string $master, array $groups): array
	{
		if (!Permissions::has($master)) {
			return [];
		}
		$raw = $_GET['filters'] ?? '';
		$in = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
		if (!is_array($in)) {
			return [];
		}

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

	public static function handleFileFacets()
	{
		$facets = FileBrowser::browseFacets();
		if (!Permissions::has('filter.ip')) {
			$facets['ips'] = [];
		}
		if (!Permissions::has('filter.user')) {
			$facets['users'] = [];
		}
		if (!Permissions::has('filter.type')) {
			$facets['extensions'] = [];
		}

		echo json_encode([
			'success' => true,
			'facets' => $facets,
			'allowed' => array_values(array_filter(
				array_keys(Permissions::FILTER_PERMS),
				fn($p) => Permissions::has($p)
			)),
		]);
	}

	public static function handleDelete()
	{
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			echo json_encode(['success' => false, 'error' => __('api.method_not_allowed')]);
			return;
		}

		$id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
		$token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
		$captchaProof = $_POST['captcha_proof'] ?? '';

		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id_or_token')]);
			return;
		}

		$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		$pdo = Database::getInstance();
		if (!$pdo) {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
			return;
		}

		$table = $prefix . 'files';
		$stmt = $pdo->prepare("SELECT `delete_token`, `user_id` FROM `{$table}` WHERE `id` = ?");
		$stmt->execute([$id]);
		$file = $stmt->fetch(PDO::FETCH_ASSOC);

		$sessionUser = (int) ($_SESSION['user_id'] ?? 0);
		$isOwner = $file
			&& $sessionUser > 0
			&& $file['user_id'] !== null
			&& (int) $file['user_id'] === $sessionUser;

		if (!$isOwner) {
			if (!$token) {
				echo json_encode(['success' => false, 'error' => __('api.missing_id_or_token')]);
				return;
			}

			$ip = getClientIP();
			$subject = filehostThrottleKey($ip);

			$failCount = Database::getSecurityEvent($subject, 'delete_fail');
			$threshold = (int) Database::getSetting('recaptcha_delete_token_threshold', 1);

			if ($threshold >= 0 && $failCount >= $threshold && Database::isRecaptchaEnabled()) {
				if (empty($captchaProof) || !Database::verifyUploadToken($captchaProof, $ip)) {
					echo json_encode(['success' => false, 'error' => __('api.captcha_required'), 'require_captcha' => true]);
					return;
				}
				Database::deleteUploadToken($captchaProof);
			}

			if (!$file) {
				echo json_encode(['success' => false, 'error' => __('api.file_not_found')]);
				return;
			}

			// Old rows hold the token as plain text, hence hash_equals().
			if (!FilePasswords::tokenMatches($token, (string) $file['delete_token'])) {
				Database::incrementSecurityEvent($subject, 'delete_fail');
				echo json_encode(['success' => false, 'error' => __('api.bad_delete_token')]);
				return;
			}

			Database::clearSecurityEvent($subject, 'delete_fail');
		}

		$deleted = FileDeletion::deleteAuthorisedFile(
			$id,
			$isOwner ? 'owner_delete' : 'delete_capability',
			$isOwner ? 'user' : 'capability',
			$isOwner ? (string) $sessionUser : null
		);

		if (!$deleted) {
			echo json_encode(['success' => false, 'error' => __('api.delete_file_failed')]);
			return;
		}

		echo json_encode(['success' => true]);
	}

	public static function handleDeleteLink()
	{
		$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
		$id = (string) ($method === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? ''));
		$token = (string) ($method === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? ''));

		$render = static function (string $heading, string $message, string $state, ?array $form = null): void {
			renderLinkPage(__('dellink.title'), $heading, $message, $state, $form);
		};

		if (!FileAccess::isValidFileId($id) || $token === '') {
			http_response_code(400);
			$render(__('dellink.bad_title'), __('api.missing_id_or_token'), 'bad');
			return;
		}

		$file = FileAccess::getFile($id);
		if (!$file) {
			http_response_code(404);
			$render(__('dellink.bad_title'), __('api.file_not_found'), 'bad');
			return;
		}

		if (!FilePasswords::tokenMatches($token, (string) $file['deleteToken'])) {
			http_response_code(403);
			$render(__('dellink.bad_title'), __('api.bad_delete_token'), 'bad');
			return;
		}

		$subject = 'delete:' . $id . ':' . $token;
		if ($method === 'GET' || !consumeLinkNonce((string) ($_POST['nonce'] ?? ''), $subject)) {
			if ($method !== 'GET') {
				http_response_code(409);
			}
			$render(
				__('dellink.confirm_title'),
				__($method === 'GET' ? 'dellink.confirm_body' : 'dellink.expired_body', ['name' => $file['name']]),
				'ask',
				[
					'action' => APP_URL . '/api.php?action=delete_link',
					'fields' => ['id' => $id, 'token' => $token, 'nonce' => issueLinkNonce($subject)],
					'buttons' => [['value' => 'yes', 'class' => 'btn-danger', 'icon' => 'fa-trash', 'label' => __('common.delete')]],
				]
			);
			return;
		}

		if (FileDeletion::deleteAuthorisedFile($id, 'delete_link', 'capability')) {
			$render(__('dellink.done_title'), __('dellink.done_body', ['name' => $file['name']]), 'ok');
		} else {
			http_response_code(500);
			$render(__('dellink.bad_title'), __('api.delete_file_failed'), 'bad');
		}
	}

	public static function handleUserFiles()
	{

		$filters = self::authorisedMyFilters();
		$result = FileBrowser::browse([
			'owner_id' => (int) $_SESSION['user_id'],
			'owner_fields' => true,
			'unpaged' => true,
			'filters' => $filters,
			'sort' => 'uploaded_at',
			'order' => 'DESC',
		]);

		$me = Database::getUserById((int) $_SESSION['user_id']);
		$retDays = GroupRepository::retentionDays(Database::getUserEffectiveGroup((int) $_SESSION['user_id']));

		sendCachedJson([
			'success' => true,
			'files' => $result['files'],
			'total' => $result['total'],
			'truncated' => $result['truncated'] ?? 0,
			'applied_filters' => array_keys($filters),
			'retention' => [
				'days' => $retDays,
				'since' => (int) ($me['group_changed_at'] ?? 0),
				'warnDays' => max(0, (int) Database::getSetting('notify_expiry_days', 3)),
			],
		]);
	}

	public static function handleMyFileFacets()
	{
		$allowed = [];
		if (Permissions::has('myfiles.filters')) {
			foreach (array_keys(Permissions::MFILTER_PERMS) as $perm) {
				if (Permissions::has($perm)) {
					$allowed[] = $perm;
				}
			}
		}
		if (Permissions::has('myfiles.coll_filters')) {
			foreach (array_keys(Permissions::MCFILTER_PERMS) as $perm) {
				if (Permissions::has($perm)) {
					$allowed[] = $perm;
				}
			}
		}

		sendCachedJson([
			'success' => true,
			'facets' => FileBrowser::ownerFacets((int) $_SESSION['user_id']),
			'allowed' => $allowed,
			'canFilterFiles' => Permissions::has('myfiles.filters'),
			'canFilterCollections' => Permissions::has('myfiles.coll_filters'),
		]);
	}

	public static function handleUserSetFileOptions()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$fileId = $input['file_id'] ?? '';
		if (!$fileId) {
			echo json_encode(['success' => false, 'error' => __('api.missing_file_id')]);
			return;
		}

		$ownerId = empty($_SESSION['is_admin']) ? (int) $_SESSION['user_id'] : null;
		$current = Database::getFileSharingState((string) $fileId);
		if (empty($current['found']) || ($ownerId !== null && (int) $current['user_id'] !== $ownerId)) {
			echo json_encode(['success' => false, 'error' => __('api.save_failed')]);
			return;
		}
		[$changes, $error] = FileSharing::changes($input, $current);
		if ($error !== '') {
			echo json_encode(['success' => false, 'error' => $error]);
			return;
		}
		$ok = Database::setFileOptions((string) $fileId, $ownerId, $changes);
		if ($ok) {
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.save_failed')]);
		}
	}

	public static function handleSetFilePassword()
	{
		$input = self::jsonInput();
		$single = !is_array($input['files'] ?? null);
		$pairs = $single ? [$input] : array_slice($input['files'], 0, CollectionBuilder::MAX_FILES + 1);
		$clear = !empty($input['clear']);
		$password = is_string($input['password'] ?? null) ? $input['password'] : '';
		$tokens = [];
		foreach ($pairs as $pair) {
			$id = is_array($pair) && is_string($pair['id'] ?? null) ? $pair['id'] : '';
			$token = is_array($pair) && is_string($pair['token'] ?? null) ? $pair['token'] : '';
			if (!FileAccess::isValidFileId($id) || $token === '') {
				echo json_encode(['success' => false, 'error' => __('api.missing_id_or_token')]);
				return;
			}
			$tokens[$id] = $token;
		}
		if ($tokens === []) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id_or_token')]);
			return;
		}
		if (count($tokens) > CollectionBuilder::MAX_FILES) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.too_many_files')]);
			return;
		}
		if (!$clear) {
			if (strlen($password) > InputLimits::PASSWORD_MAX) {
				echo json_encode(['success' => false, 'error' => __('api.password_too_long')]);
				return;
			}
			if (strlen($password) < 8) {
				echo json_encode(['success' => false, 'error' => __('api.pw_short')]);
				return;
			}
		}

		$stored = FileRepository::deleteTokens(array_map('strval', array_keys($tokens)));
		$proved = [];
		foreach ($tokens as $id => $token) {
			if (FilePasswords::tokenMatchesCounted($token, (string) ($stored[$id] ?? '')) === true) {
				$proved[] = (string) $id;
			}
		}
		$saved = $proved !== [] && FileRepository::setPasswordHash($proved, $clear ? null : PasswordPolicy::hash($password));
		$failed = array_values(array_diff(array_map('strval', array_keys($tokens)), $saved ? $proved : []));
		$answer = ['success' => $failed === [], 'protected' => !$clear, 'failed' => $failed];
		if ($failed !== []) {
			$answer['error'] = !$single || isset($stored[$failed[0]]) ? __('api.bad_token') : __('api.file_not_found');
		}
		echo json_encode($answer);
	}

	public static function handleUserDeleteFiles()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$password = $input['password'] ?? '';
		if (!is_string($password) || strlen($password) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$userId = (int) $_SESSION['user_id'];
		if (!requireAccountPasswordBudget($userId)) {
			return;
		}
		if (!Database::verifyUserPassword($userId, $password)) {
			recordWrongAccountPassword($userId);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$deleted = FileDeletion::deleteAllUserFiles($userId);
		if ($deleted === null) {
			http_response_code(503);
			echo json_encode(['success' => false, 'error' => __('panel.acct.del_files_failed')]);
			return;
		}
		echo json_encode(['success' => true, 'deleted' => $deleted]);
	}
}
