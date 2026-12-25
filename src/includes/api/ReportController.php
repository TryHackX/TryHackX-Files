<?php

final class ReportController
{
	public const INFO_MAX = 5000;

	private static function text(mixed $value, int $maxLength): string
	{
		$value = trim(is_scalar($value) ? (string) $value : '');
		return mb_substr($value, 0, $maxLength, 'UTF-8');
	}

	private static function safeHttpUrl(string $value): bool
	{
		if ($value === '') {
			return true;
		}
		if (strlen($value) > 255 || preg_match('/[\x00-\x20\x7f]/', $value)) {
			return false;
		}
		$parts = parse_url($value);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return false;
		}
		$scheme = strtolower((string) $parts['scheme']);
		return in_array($scheme, ['http', 'https'], true)
			&& !isset($parts['user'])
			&& !isset($parts['pass'])
			&& filter_var($value, FILTER_VALIDATE_URL) !== false;
	}

	public static function reporterText(string $key, array $params): string
	{
		return Lang::translateFor(self::reporterLanguage(), $key, $params);
	}

	private static function reporterLanguage(): string
	{
		return (string) Database::getSetting('default_language', 'pl');
	}

	public static function handleReportFile()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		if (!is_array($input)) {
			http_response_code(400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_json')]);
			return;
		}

		$fileId = self::text($input['file_id'] ?? '', 32);
		$captchaProof = $input['captcha_proof'] ?? $input['captcha_response'] ?? '';
		$ip = getClientIP();

		if (!FileAccess::isValidFileId($fileId)) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.missing_file_id')]);
			return;
		}

		if (ReportRepository::sentFromNetwork($ip) >= ReportRepository::NETWORK_HARD_LIMIT) {
			http_response_code(429);
			echo json_encode([
				'success' => false,
				'error' => __('api.report_limit'),
				'error_kind' => 'rate',
			]);
			return;
		}

		$reportThresholdCount = (int) Database::getSetting('recaptcha_report_threshold_count', 5);
		$recaptchaReportRequired = false;

		if ($reportThresholdCount !== -1) {
			$recaptchaReportRequired = Database::getReportCount($ip) >= $reportThresholdCount;
		}

		if ($recaptchaReportRequired && Database::isRecaptchaEnabled()) {
			if (empty($captchaProof) || !Database::verifyUploadToken($captchaProof, $ip)) {
				echo json_encode([
					'success' => false,
					'error' => __('api.captcha_invalid'),
					'error_kind' => 'captcha',
					'require_captcha' => true,
				]);
				return;
			}
			Database::deleteUploadToken($captchaProof);
			Database::markReportVerified($ip);
		}

		$data = [
			'name' => self::text($input['name'] ?? '', 100),
			'email' => self::text($input['email'] ?? '', 255),
			'entity' => self::text($input['entity'] ?? '', 255), // E.g. Copyright Holder
			'org' => self::text($input['org'] ?? '', 255),
			'title' => self::text($input['title'] ?? '', 255),   // Type of violation, e.g. "Copyright Infringement"
			'link' => self::text($input['link'] ?? '', 255),
			'info' => self::text($input['info'] ?? '', self::INFO_MAX)
		];

		$missing = [];
		foreach (['name', 'email', 'entity', 'org', 'title', 'info'] as $field) {
			if ($data[$field] === '') {
				$missing[] = __('report.field_' . $field);
			}
		}

		if (!empty($missing)) {
			echo json_encode([
				'success' => false,
				'error' => __('api.fill_required') . implode(', ', $missing) . '.',
				'error_kind' => 'validation',
			]);
			return;
		}

		if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
			echo json_encode(['success' => false, 'error' => __('api.bad_email'), 'error_kind' => 'validation']);
			return;
		}
		if (!self::safeHttpUrl($data['link'])) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.bad_report_link'), 'error_kind' => 'validation']);
			return;
		}

		if (ReportRepository::alreadyReported($ip, $fileId)) {
			echo json_encode(['success' => true, 'duplicate' => true]);
			return;
		}

		$result = Database::addReport($fileId, $data);

		if ($result['success']) {
			Notifications::tellStaff('report.new', [
				'subject' => (string) ($data['title'] ?? $fileId),
				'group' => 'report.new:' . $fileId,
				'link' => APP_URL . '/panel.php?tab=moderate',
			], (int) ($_SESSION['user_id'] ?? 0));
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => $result['error'] ?? __('api.db_error')]);
		}
	}

	public static function handleGetReportedFiles()
	{
		sendCachedJson(['success' => true] + ReportRepository::page(($_GET['state'] ?? '') !== 'closed', requestedPage()));
	}

	public static function handleGetReportDetails()
	{
		$id = (int) ($_GET['id'] ?? 0);
		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}

		$details = ReportRepository::details($id);
		if ($details) {
			$details['copies'] = $details['file_id'] !== null && Permissions::has('moderation.files.delete')
				? count(BlockedFiles::copiesOf(BlockedFiles::checksumOf((string) $details['file_id']), (string) $details['file_id']))
				: 0;
			unset($details['resolved_by']);
			if (!Permissions::has('files.see_ip')) {
				unset($details['ip_address']);
			}
			echo json_encode(['success' => true, 'report' => $details]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.report_not_found')]);
		}
	}

	/** @return array<string, mixed>|null */
	private static function openReport(int $id): ?array
	{
		if ($id < 1) {
			echo json_encode(['success' => false, 'error' => __('api.missing_report_id')]);
			return null;
		}
		$report = ReportRepository::details($id);
		if ($report === null || $report['status'] !== ReportRepository::OPEN) {
			http_response_code($report === null ? 404 : 409);
			echo json_encode(['success' => false, 'error' => __($report === null ? 'api.report_not_found' : 'api.report_closed')]);
			return null;
		}
		return $report;
	}

	/** @param array<string, mixed> $report */
	private static function settle(array $report, string $status, string $note = ''): bool
	{
		$id = (int) $report['id'];
		$name = (string) ($report['original_name'] ?? $report['file_name'] ?? '-');
		if (!ReportRepository::resolve($id, $status, (int) $_SESSION['user_id'], (string) ($_SESSION['user_name'] ?? ''), $note)) {
			return false;
		}
		Database::logAudit('report_' . $status, "#{$id}, file: {$name}" . ($note !== '' ? ', reason: ' . $note : ''));
		$email = (string) $report['reporter_email'];
		if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$params = ['id' => $id, 'file' => $name, 'title' => $report['report_title'], 'reason' => $note !== '' ? $note : '-', 'app' => APP_NAME];
			MailService::send(
				$email,
				self::reporterText('report.mail_subject_' . $status, $params),
				self::reporterText('report.mail_body_' . $status, $params),
				"report-{$status}:{$id}",
				self::reporterLanguage()
			);
		}
		return true;
	}

	public static function handleRejectReport()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$report = self::openReport((int) ($input['report_id'] ?? 0));
		if ($report === null) {
			return;
		}
		$done = self::settle($report, ReportRepository::REJECTED, self::text($input['reason'] ?? '', 2000));
		echo json_encode($done ? ['success' => true] : ['success' => false, 'error' => __('api.report_closed')]);
	}

	public static function handleCloseReport()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$report = self::openReport((int) ($input['report_id'] ?? 0));
		if ($report === null) {
			return;
		}
		if ($report['file_id'] !== null) {
			http_response_code(409);
			echo json_encode(['success' => false, 'error' => __('api.report_file_exists')]);
			return;
		}
		$done = self::settle($report, ReportRepository::GONE);
		echo json_encode($done ? ['success' => true] : ['success' => false, 'error' => __('api.report_closed')]);
	}

	public static function handleDeleteReportedFile()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$fileId = self::text($input['file_id'] ?? '', 32);
		$reportId = (int) ($input['report_id'] ?? 0);
		if (!FileAccess::isValidFileId($fileId)) {
			http_response_code(422);
			echo json_encode(['success' => false, 'error' => __('api.missing_file_id')]);
			return;
		}
		if ($reportId > 0) {
			$report = self::openReport($reportId);
			if ($report === null) {
				return;
			}
			if (!hash_equals((string) $report['file_id'], $fileId)) {
				http_response_code(409);
				echo json_encode(['success' => false, 'error' => __('api.report_file_mismatch')]);
				return;
			}
		}
		$reports = ReportRepository::openFor($fileId);
		if ($reports === [] && empty($_SESSION['is_admin'])) {
			http_response_code(409);
			echo json_encode(['success' => false, 'error' => __('api.report_none_for_file')]);
			return;
		}
		$file = FileAccess::getFile($fileId);
		$name = (string) ($file['name'] ?? '');
		$sum = BlockedFiles::checksumOf($fileId);
		if (!FileDeletion::deleteFileAdmin($fileId, (int) $_SESSION['user_id'], 'report_delete')) {
			echo json_encode(['success' => false, 'error' => __('api.delete_file_failed')]);
			return;
		}
		Database::logAudit('report_file_deleted', "id: {$fileId}, file: {$name}, reports: " . count($reports));
		self::settleAll($reports);
		$answer = ['success' => true, 'answered' => count($reports), 'copies' => 0];
		if (!empty($input['block'])) {
			$answer['blocked'] = BlockedFiles::block($sum, $name, (int) ($file['size'] ?? 0), (int) $_SESSION['user_id']);
			if ($answer['blocked']) {
				Database::logAudit('file_blocked', "{$name}, sha256: {$sum}");
			}
		}
		if (!empty($input['copies'])) {
			$answer['copies'] = BlockedFilesController::deleteCopies($sum)['deleted'];
		}
		echo json_encode($answer);
	}

	/** @param list<array<string, mixed>> $reports */
	public static function settleAll(array $reports): void
	{
		foreach ($reports as $report) {
			self::settle($report, ReportRepository::REMOVED);
		}
	}
}
