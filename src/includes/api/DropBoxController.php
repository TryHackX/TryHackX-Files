<?php

final class DropBoxController
{
	private static function answer(array $body, int $status = 200): void
	{
		http_response_code($status);
		echo json_encode($body);
	}

	public static function handleList(): void
	{
		self::answer(['success' => true, 'boxes' => array_map(DropBoxes::shown(...), DropBoxes::ofUser((int) $_SESSION['user_id']))]);
	}

	public static function handleSave(): void
	{
		$saved = DropBoxes::save((int) $_SESSION['user_id'], readBoundedJsonBody(16384));
		if ($saved['error'] !== '') {
			self::answer(['success' => false, 'error' => $saved['error']], 422);
			return;
		}
		$box = DropBoxes::find($saved['id']);
		self::answer(['success' => true, 'box' => $box === null ? null : DropBoxes::shown($box)]);
	}

	public static function handleDelete(): void
	{
		$userId = (int) $_SESSION['user_id'];
		$answer = BulkController::each(static fn(string $id): ?string => DropBoxes::delete($id, $userId) ? null : __('api.box_not_found'));
		if ($answer !== null) {
			echo json_encode($answer);
		}
	}

	/** @return array<string, mixed>|null */
	private static function openBox(array $input): ?array
	{
		$box = DropBoxes::find(is_string($input['box'] ?? null) ? $input['box'] : '');
		if ($box !== null && DropBoxes::isOpen($box)) {
			return $box;
		}
		self::answer(['success' => false, 'code' => 'drop_box', 'error' => __('drop.closed')], 410);
		return null;
	}

	public static function handleUnlock(): void
	{
		$input = readBoundedJsonBody(16384);
		$box = self::openBox($input);
		if ($box === null) {
			return;
		}
		if (!DropBoxes::unlocked($box)) {
			$id = (string) $box['id'];
			$gate = FilePasswords::gate(FilePasswords::DROP_BOX, $id, is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '', true);
			if ($gate['refusal'] !== null) {
				FilePasswords::send($gate['refusal']);
				return;
			}
			$password = is_string($input['password'] ?? null) ? $input['password'] : '';
			if (strlen($password) > InputLimits::PASSWORD_MAX || !password_verify($password, (string) $box['password_hash'])) {
				self::answer(FilePasswords::wrong(FilePasswords::DROP_BOX, $id));
				return;
			}
			FilePasswords::right(FilePasswords::DROP_BOX, $id);
			DropBoxes::unlock($box);
		}
		self::answer(['success' => true]);
	}

	public static function handleSession(): void
	{
		$input = readBoundedJsonBody(16384);
		$box = self::openBox($input);
		if ($box === null) {
			return;
		}
		if (!DropBoxes::unlocked($box)) {
			self::answer(['success' => false, 'require_password' => true, 'code' => 'drop_box', 'error' => __('drop.password_again')]);
			return;
		}
		$ip = getClientIP();
		if (Database::isRecaptchaEnabled()) {
			$proof = is_string($input['captcha_proof'] ?? null) ? $input['captcha_proof'] : '';
			if ($proof === '' || !Database::verifyUploadToken($proof, $ip)) {
				self::answer(['success' => false, 'require_captcha' => true, 'error' => __('api.captcha_required')]);
				return;
			}
			Database::deleteUploadToken($proof);
		}
		$token = DropBoxes::openSession($box, $ip);
		if ($token === null) {
			self::answer(['success' => false, 'error' => __('api.token_gen_failed')], 500);
			return;
		}
		self::answer(['success' => true, 'token' => $token] + (Database::getTokenInfo($token, $ip) ?: []));
	}
}
