<?php

final class UploadSessionController
{
	public static function handleUploadStatus(): void
	{
		header('Cache-Control: no-store');
		$id = strtolower(trim((string) ($_GET['id'] ?? '')));
		if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		echo json_encode([
			'success' => true,
			'status' => ActiveDownloadRepository::uploadStatus($id) ?? 'finished',
		]);
	}

	public static function handleVerifyCaptcha()
	{
		$ip = getClientIP();
		if (Database::isRecaptchaEnabled()) {
			RateLimiter::enforce(RateLimiter::bucketFor($ip, 'auth', 'verify_captcha'), 'auth');

			$input = json_decode(file_get_contents('php://input'), true);
			$captchaResponse = $input['captcha_response'] ?? '';

			if (empty($captchaResponse)) {
				http_response_code(400);
				echo json_encode(['success' => false, 'error' => __('api.captcha_missing')]);
				return;
			}

			if (!Database::verifyRecaptcha($captchaResponse, $ip)) {
				http_response_code(403);
				echo json_encode(['success' => false, 'error' => __('api.captcha_failed')]);
				return;
			}
		}

		$token = Database::createUploadToken($ip, $_SESSION['user_id'] ?? null);
		if (!$token) {
			http_response_code(500);
			echo json_encode(['success' => false, 'error' => __('api.token_gen_failed')]);
			return;
		}

		echo json_encode(['success' => true, 'token' => $token] + (Database::getTokenInfo($token, $ip) ?: []));
	}

	public static function handleUploadPassword(): void
	{
		$input = readBoundedJsonBody(16384);
		$word = static fn(string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
		if (!UploadPasswords::allowed($word('upload_token'), $word('part_key'), getClientIP())) {
			http_response_code(403);
			echo json_encode(['success' => false, 'code' => 'session', 'error' => __('api.missing_token')]);
			return;
		}
		[$changes, $error] = FileSharing::changes(
			['password' => $word('password')],
			['downloads' => 0, 'max_downloads' => 0, 'one_time' => 0]
		);
		if ($error !== '' || !isset($changes['password_hash'])) {
			$error = $error ?: __('api.pw_short');
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => $error]);
			return;
		}
		$key = UploadPasswords::keep((string) $changes['password_hash']);
		echo json_encode($key === null
			? ['success' => false, 'error' => __('api.token_gen_failed')]
			: ['success' => true, 'key' => $key, 'expires_in' => UploadPasswords::LIFETIME]);
	}

	public static function handleTokenInfo()
	{
		$token = $_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '';
		$ip = getClientIP();

		if (empty($token)) {
			echo json_encode([
				'success' => false,
				'error' => __('api.missing_token'),
				'max_size' => UploadRefusal::maxSize(isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null),
			]);
			return;
		}

		$size = filter_var($_GET['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]);
		$info = Database::getTokenInfo($token, $ip, $size);
		if ($info) {
			echo json_encode(['success' => true] + $info);
		} else {
			echo json_encode(['success' => false, 'valid' => false]);
		}
	}
}
