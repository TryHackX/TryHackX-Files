<?php

final class MailController
{
	public static function handleQueue(): void
	{
		$test = $_GET['test'] ?? null;
		echo json_encode(['success' => true] + MailService::overview() + [
			'test' => is_string($test) ? MailService::state('mail-test:' . $test) : null,
		]);
	}

	public static function handleTest(): void
	{
		RateLimiter::enforce('mail-test:' . (int) $_SESSION['user_id'], 'mail_test');
		$email = (string) (getCurrentUser()['email'] ?? '');
		$key = bin2hex(random_bytes(16));
		$params = ['app' => filehostAppName(), 'when' => Clock::moment(time())];
		$queued = MailService::send(
			$email,
			__('mail.test_subject', $params),
			__('mail.test_body', $params),
			'mail-test:' . $key,
			Lang::current(),
			time() + 3600
		);
		echo json_encode($queued
			? ['success' => true, 'test' => $key, 'email' => $email]
			: ['success' => false, 'error' => __('panel.mail.test_not_queued')]);
	}

	public static function handleResend(): void
	{
		$count = MailService::requeueDead();
		Database::logAudit('mail_requeued', (string) $count);
		echo json_encode(['success' => true, 'count' => $count]);
	}
}
