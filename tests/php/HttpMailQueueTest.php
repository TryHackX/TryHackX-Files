<?php

final class HttpMailQueueTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('mail_outbox', 'rate_limits', 'audit_log');
		self::setting('email_from', 'noreply@example.test');
	}

	private static function work(bool $delivered): void
	{
		MailService::processBatch('http-worker', 10, 120, static function () use ($delivered): bool {
			if (!$delivered) {
				throw new RuntimeException('SMTP connect to 127.0.0.1:25 failed: Connection refused (111).');
			}
			return true;
		});
	}

	public function testATestMessageTellsHowItWent(): void
	{
		self::signInAdmin();
		$sent = self::postJson('/api.php?action=admin_mail_test', []);
		$this->assertTrue($sent['success'] ?? false, json_encode($sent));
		$state = static fn(): ?array => self::getJson('/api.php?action=admin_mail_queue&test=' . $sent['test'])['test'];
		$this->assertSame(['status' => 'pending', 'error' => ''], $state());
		self::work(false);
		$this->assertStringContainsString('Connection refused', $state()['error']);
		Database::getInstance()->exec('UPDATE `' . Database::table('mail_outbox') . '` SET `next_attempt_at` = 0');
		self::work(true);
		$this->assertSame(['status' => 'sent', 'error' => ''], $state());
		$this->assertSame(1, self::mailCount($sent['email']));
		$this->assertNull(self::getJson('/api.php?action=admin_mail_queue&test=unknown')['test']);
	}

	public function testTestMessagesHaveALimit(): void
	{
		self::signInAdmin();
		$answers = [];
		for ($i = 0; $i < 8; $i++) {
			$answers[] = self::postJson('/api.php?action=admin_mail_test', [])['status'];
		}
		$this->assertSame([200, 429], [$answers[0], end($answers)]);
	}

	public function testFailedMessagesAreListedAndGoBackToTheQueue(): void
	{
		$this->assertTrue(MailService::send('reader@example.test', 'Subject', 'Secret body', 'failed'));
		$this->assertTrue(MailService::send('waiting@example.test', 'Subject', 'Body', 'waiting'));
		Database::getInstance()->exec('UPDATE `' . Database::table('mail_outbox') . "` SET `max_attempts` = 1 WHERE `to_email` = 'reader@example.test'");
		self::work(false);

		self::signInAdmin();
		$queue = self::getJson('/api.php?action=admin_mail_queue');
		$this->assertSame([1, 1, 0], [$queue['dead'], $queue['waiting'], $queue['sent_today']]);
		$this->assertEqualsCanonicalizing(['dead', 'pending'], array_column($queue['failures'], 'status'));
		$this->assertStringNotContainsString('Secret body', (string) json_encode($queue));

		$this->assertSame(1, self::postJson('/api.php?action=admin_mail_resend', [])['count'] ?? null);
		$this->assertSame([0, 2], [self::getJson('/api.php?action=admin_mail_queue')['dead'], self::getJson('/api.php?action=admin_mail_queue')['waiting']]);
	}

	public function testOnlyAnAdministratorSeesTheQueue(): void
	{
		self::signInFresh('httpnomail');
		$this->assertSame(403, self::getJson('/api.php?action=admin_mail_queue')['status']);
		$this->assertSame(403, self::postJson('/api.php?action=admin_mail_test', [])['status']);
		self::signInAdmin();
		$email = self::request('GET', '/panel.php?tab=settings&stab=email')['body'];
		$this->assertStringContainsString('id="mailQueue"', $email);
		$this->assertStringContainsString('/assets/js/panel-mail.js', $email);
		$this->assertStringNotContainsString('/assets/js/panel-mail.js', self::request('GET', '/panel.php?tab=settings&stab=general')['body']);
	}

	public function testLinksThatExpireCarryTheirTerm(): void
	{
		self::setting('notification_defaults', '');
		$user = self::freshUser('httpterm');
		self::freshSession();
		self::freshAddress();
		$this->assertTrue(self::postJson('/api.php?action=recover_password', ['input' => 'httpterm'])['success'] ?? false);
		$this->assertEqualsWithDelta(time() + 900, (int) self::lastMail('httpterm@example.test')['expires_at'], 60);
		Notifications::send($user, 'security.password');
		$this->assertNull(self::lastMail('httpterm@example.test')['expires_at']);
	}
}
