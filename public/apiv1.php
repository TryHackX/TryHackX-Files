<?php

ini_set('display_errors', 0);

define('FILEHOST_STATELESS_REQUEST', true);
define('FILEHOST_ANSWERS_JSON', true);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/Database.php';
require_once __DIR__ . '/../src/includes/RateLimiter.php';
require_once __DIR__ . '/../src/includes/CollectionBuilder.php';
require_once __DIR__ . '/../src/includes/api/ApiSupport.php';

Lang::speak('en');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, POST, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, X-API-Key, Content-Type');
header('Access-Control-Expose-Headers: X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset, Retry-After');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
	http_response_code(204);
	exit;
}

function apiv1_respond($data, int $status = 200): never
{
	http_response_code($status);
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}

function apiv1_error(string $message, int $status): never
{
	apiv1_respond(['error' => $message], $status);
}

/**
 * @param list<string> $known
 * @return array<string, mixed>
 */
function apiv1_fields(array $known): array
{
	$raw = (string) file_get_contents('php://input', false, null, 0, 1048577);
	if (strlen($raw) > 1048576) {
		apiv1_error('The request is too large', 413);
	}
	$fields = json_decode($raw, true);
	if (!is_array($fields) || $fields === [] || array_is_list($fields)) {
		apiv1_error('Send a JSON object with at least one field', 400);
	}
	$unknown = array_diff(array_keys($fields), $known);
	if ($unknown !== []) {
		apiv1_error('Unknown field: ' . implode(', ', $unknown), 400);
	}
	return $fields;
}

/**
 * @param array<string, mixed> $fields
 * @return array<string, mixed>
 */
function apiv1_sharing(array $fields): array
{
	foreach (['expiry_days' => 36500, 'max_downloads' => 2147483647] as $name => $highest) {
		if (array_key_exists($name, $fields) && (!is_int($fields[$name]) || $fields[$name] < 0 || $fields[$name] > $highest)) {
			apiv1_error("{$name} takes a whole number from 0 to {$highest}, 0 for none", 400);
		}
	}
	if (array_key_exists('one_time', $fields) && !is_bool($fields['one_time'])) {
		apiv1_error('one_time takes true or false', 400);
	}
	if (array_key_exists('on_limit_action', $fields) && !in_array($fields['on_limit_action'], ['keep', 'delete'], true)) {
		apiv1_error('on_limit_action takes "keep" or "delete"', 400);
	}
	if (array_key_exists('password', $fields)) {
		if ($fields['password'] === null) {
			$fields['clear_password'] = true;
		} elseif (!is_string($fields['password']) || $fields['password'] === '') {
			apiv1_error('password takes at least 8 characters, or null for no password', 400);
		}
	}
	return $fields;
}

/** @param array{status: int, body: array<string, mixed>} $answer */
function apiv1_refuse(array $answer): never
{
	$body = $answer['body'];
	if (isset($body['retry_after'])) {
		header('Retry-After: ' . $body['retry_after']);
		apiv1_error($body['error'], 429);
	}
	if (isset($body['wrong'])) {
		apiv1_respond(['error' => $body['error'], 'wrong' => array_column($body['wrong'], 'id')], 403);
	}
	apiv1_error(
		!empty($body['continue']) ? 'Too many files with a password in one request, ' . FilePasswords::CHECKS_PER_REQUEST . ' at most' : $body['error'],
		$answer['status'] >= 400 ? $answer['status'] : 400
	);
}

/**
 * @param array<string, mixed> $fields
 * @return list<string>
 */
function apiv1_file_ids(array $fields): array
{
	$given = $fields['file_ids'] ?? null;
	if (!is_array($given) || !array_is_list($given) || array_filter($given, 'is_string') !== $given) {
		apiv1_error('file_ids takes a list of file ids', 400);
	}
	if (isset($fields['passwords']) && !is_array($fields['passwords'])) {
		apiv1_error('passwords takes an object: file id => password', 400);
	}
	try {
		return sanitizeFileIdList($given, CollectionBuilder::MAX_FILES);
	} catch (LengthException) {
		apiv1_error('At most ' . CollectionBuilder::MAX_FILES . ' files', 413);
	}
}

set_exception_handler(static function (Throwable $e): void {
	error_log('REST API failure: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
	header('Retry-After: 30');
	apiv1_error('Temporarily unavailable, try again in a moment', 503);
});

$authHeader = $_SERVER['HTTP_AUTHORIZATION']
	?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
	?? $_SERVER['HTTP_X_API_KEY']
	?? '';
if ($authHeader === '' && function_exists('apache_request_headers')) {
	foreach (apache_request_headers() as $k => $v) {
		if (strcasecmp($k, 'Authorization') === 0 || strcasecmp($k, 'X-API-Key') === 0) {
			$authHeader = $v;
			break;
		}
	}
}

$identity = $authHeader !== '' ? Database::resolveApiKeyIdentity($authHeader) : null;
$userId = (int) ($identity['user_id'] ?? 0);
if (!$identity || !$userId) {
	header('WWW-Authenticate: Bearer');
	apiv1_error($authHeader !== '' && ApiKeyRepository::hasExpired($authHeader) ? 'This API key has expired' : 'Invalid or missing API key', 401);
}
$allow = static function (string $scope) use ($identity): void {
	if (!in_array($scope, $identity['scopes'], true)) {
		apiv1_respond(['error' => 'This API key is not allowed to do that', 'needs' => $scope], 403);
	}
};

if (MaintenanceMode::active()) {
	$keyOwner = Database::getUserById($userId);
	if (($keyOwner['role'] ?? '') !== 'admin') {
		apiv1_error(MaintenanceMode::message(), 503);
	}
}

try {
	if (Database::isBlacklisted('ip', getClientIP())) {
		apiv1_error('Your IP address has been banned.', 403);
	}
} catch (Exception $e) {
}

$rate = RateLimiter::hit('key:' . (int) $identity['id'], 'api');
header('X-RateLimit-Limit: ' . $rate['limit']);
header('X-RateLimit-Remaining: ' . $rate['remaining']);
header('X-RateLimit-Reset: ' . $rate['reset']);
if (!$rate['allowed']) {
	$retry = max(1, $rate['reset'] - time());
	header('Retry-After: ' . $retry);
	apiv1_error('Rate limit exceeded — retry in ' . $retry . 's', 429);
}

$path = trim((string) ($_GET['path'] ?? ''), '/');
$segments = $path === '' ? [] : explode('/', $path);
$method = $_SERVER['REQUEST_METHOD'] === 'HEAD' ? 'GET' : $_SERVER['REQUEST_METHOD'];

if (in_array('', $segments, true)) {
	apiv1_error('Unknown resource', 404);
}

$appUrl = APP_URL;
$fileToApi = static function (array $f): array {
	return [
		'id' => $f['id'],
		'name' => $f['original_name'],
		'mime' => $f['mime_type'] ?? '',
		'size' => (int) $f['size'],
		'sha256' => ($f['sha256'] ?? '') ?: null,
		'downloads' => (int) $f['downloads'],
		'uploaded_at' => (int) $f['uploaded_at'],
		'one_time' => !empty($f['one_time']),
		'has_password' => !empty($f['password_hash']),
		'expires_at' => isset($f['expires_at']) ? (int) $f['expires_at'] : 0,
		'max_downloads' => (int) ($f['max_downloads'] ?? 0),
		'on_limit_action' => $f['on_limit_action'] ?? 'keep',
		'url' => ShareLinks::file((string) $f['id']),
	];
};
$sharing = ['password', 'expiry_days', 'max_downloads', 'on_limit_action', 'one_time'];

$resource = $segments[0] ?? '';

if ($resource === '' || $resource === 'whoami') {
	if (count($segments) > ($resource === '' ? 0 : 1)) {
		apiv1_error('Unknown resource', 404);
	}
	if ($method !== 'GET') {
		apiv1_error('Method not allowed', 405);
	}
	$user = Database::getUserById($userId);
	apiv1_respond([
		'api' => defined('PRODUCT_NAME') ? PRODUCT_NAME : 'TryHackX Files',
		'version' => 'v1',
		'app_version' => APP_VERSION,
		'user' => [
			'id' => $userId,
			'username' => $user['username'] ?? null,
			'role' => $user['role'] ?? null,
		],
		'key' => ['scopes' => $identity['scopes'], 'expires_at' => $identity['expires_at']],
		'upload_endpoint' => $appUrl . '/api/sharex',
	]);
}

if ($resource === 'stats') {
	if (count($segments) !== 1) {
		apiv1_error('Unknown resource', 404);
	}
	if ($method !== 'GET') {
		apiv1_error('Method not allowed', 405);
	}
	$allow('read');
	$stats = Database::getUserStats($userId);
	apiv1_respond([
		'files' => (int) ($stats['files_count'] ?? 0),
		'total_size' => (int) ($stats['total_size'] ?? 0),
		'total_downloads' => (int) ($stats['total_downloads'] ?? 0),
	]);
}

if ($resource === 'files') {
	if (count($segments) > 2) {
		apiv1_error('Unknown resource', 404);
	}
	$fileId = $segments[1] ?? '';

	if ($fileId === '') {
		if ($method !== 'GET') {
			apiv1_error('Method not allowed', 405);
		}
		$allow('read');
		$perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 50)));
		$beforeAt = null;
		$beforeId = null;
		$cursor = trim((string) ($_GET['cursor'] ?? ''));
		if ($cursor !== '') {
			$decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
			$parts = $decoded !== false ? explode(':', $decoded, 2) : [];
			if (count($parts) !== 2
				|| !ctype_digit($parts[0])
				|| !FileAccess::isValidFileId($parts[1])) {
				apiv1_error('Invalid cursor', 400);
			}
			$beforeAt = (int) $parts[0];
			$beforeId = $parts[1];
		}
		$result = Database::getUserFilesPage($userId, $perPage, $beforeAt, $beforeId);
		$next = $result['next'];
		$nextCursor = $next
			? rtrim(strtr(base64_encode($next['uploaded_at'] . ':' . $next['id']), '+/', '-_'), '=')
			: null;
		apiv1_respond([
			'per_page' => $perPage,
			'next_cursor' => $nextCursor,
			'files' => array_map($fileToApi, $result['files']),
		]);
	}

	if (!FileAccess::isValidFileId($fileId)) {
		apiv1_error('Invalid file id', 400);
	}

	if ($method === 'GET') {
		$allow('read');
		$file = Database::getUserFileById($userId, $fileId);
		if (!$file) {
			apiv1_error('Not found', 404);
		}
		apiv1_respond($fileToApi($file));
	}

	if ($method === 'PATCH') {
		$allow('edit');
		$fields = apiv1_sharing(apiv1_fields($sharing));
		$current = Database::getFileSharingState($fileId);
		if (empty($current['found']) || (int) $current['user_id'] !== $userId) {
			apiv1_error('Not found', 404);
		}
		[$changes, $problem] = FileSharing::changes($fields, $current);
		if ($problem !== '') {
			apiv1_error($problem, 400);
		}
		if (!Database::setFileOptions($fileId, $userId, $changes)) {
			apiv1_error('Not found', 404);
		}
		apiv1_respond($fileToApi(Database::getUserFileById($userId, $fileId)));
	}

	if ($method === 'DELETE') {
		$allow('delete');
		if (FileDeletion::deleteOwned($fileId, $userId)) {
			apiv1_respond(['deleted' => $fileId]);
		}
		apiv1_error('Not found', 404);
	}

	apiv1_error('Method not allowed', 405);
}

if ($resource === 'collections') {
	if (count($segments) > 3 || (isset($segments[2]) && $segments[2] !== 'files')) {
		apiv1_error('Unknown resource', 404);
	}
	$rights = Permissions::ofUser(Database::getUserById($userId) ?? []);
	$needRight = static function (string $right) use ($rights): void {
		if (!in_array($right, $rights, true)) {
			apiv1_error('The group of this account is not allowed to do that with collections', 403);
		}
	};
	$needRight('myfiles.collections');
	$collectionToApi = static fn(array $c): array => [
		'id' => $c['id'],
		'name' => $c['name'],
		'file_count' => (int) $c['file_count'],
		'size' => (int) $c['total_size'],
		'downloads' => (int) $c['downloads'],
		'created_at' => (int) $c['created_at'],
		'one_time' => !empty($c['one_time']),
		'has_password' => !empty($c['password_hash']),
		'expires_at' => (int) ($c['expires_at'] ?? 0),
		'max_downloads' => (int) ($c['max_downloads'] ?? 0),
		'on_limit_action' => $c['on_limit_action'] ?? 'keep',
		'url' => ShareLinks::collection((string) $c['id']),
	];

	if (!isset($segments[1])) {
		if ($method === 'GET') {
			$allow('read');
			apiv1_respond(['collections' => array_map($collectionToApi, Database::getUserCollections($userId))]);
		}
		if ($method === 'POST') {
			$allow('edit');
			$needRight('myfiles.coll_create');
			$fields = apiv1_sharing(apiv1_fields([...$sharing, 'name', 'file_ids', 'passwords']));
			if (!is_string($fields['name'] ?? '')) {
				apiv1_error('name takes a text', 400);
			}
			apiv1_file_ids($fields);
			$answer = CollectionBuilder::create($userId, $fields, true);
			if (empty($answer['body']['success'])) {
				apiv1_refuse($answer);
			}
			apiv1_respond($collectionToApi(Database::getCollection($answer['body']['id']) ?? []) + ['skipped' => $answer['body']['rejected']], 201);
		}
		apiv1_error('Method not allowed', 405);
	}

	$collection = Database::getCollection($segments[1]);
	if ($collection === null || (int) $collection['user_id'] !== $userId) {
		apiv1_error('Not found', 404);
	}
	if (!isset($segments[2])) {
		if ($method !== 'GET') {
			apiv1_error('Method not allowed', 405);
		}
		$allow('read');
		apiv1_respond($collectionToApi($collection) + ['files' => array_map(static fn(array $f): array => [
			'id' => $f['id'],
			'name' => $f['original_name'],
			'mime' => $f['mime_type'] ?? '',
			'size' => (int) $f['size'],
		], $collection['files'])]);
	}
	if ($method !== 'POST') {
		apiv1_error('Method not allowed', 405);
	}
	$allow('edit');
	$needRight('myfiles.coll_add');
	$fields = apiv1_fields(['file_ids', 'passwords']);
	$sorted = FilePasswords::sort(apiv1_file_ids($fields), $fields['passwords'] ?? [], [], $userId);
	if ($sorted['answer'] !== null) {
		apiv1_refuse($sorted['answer']);
	}
	if (CollectionBuilder::policy() === 'require_collection_password' && empty($collection['password_hash'])
		&& CollectionBuilder::holdProtected($sorted['allowed'])) {
		apiv1_error(__('api.collection_password_required_for_protected'), 400);
	}
	$added = $sorted['allowed'] === [] ? 0 : Database::addFilesToCollection($segments[1], $sorted['allowed'], $userId);
	if ($added === CollectionRepository::FULL) {
		apiv1_error(__('api.collection_full', ['n' => CollectionRepository::MAX_MEMBERS]), 400);
	}
	if ($added === CollectionRepository::FAILED) {
		throw new RuntimeException('Files could not be added to a collection.');
	}
	apiv1_respond(['added' => $added, 'skipped' => $sorted['skipped']]);
}

apiv1_error('Unknown resource', 404);
