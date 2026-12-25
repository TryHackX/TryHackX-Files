<?php

final class HttpNotificationsTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('mail_outbox', 'notifications', 'notification_prefs', 'audit_log');
		self::setting('notification_defaults', '');
		self::setting('email_from', 'noreply@example.test');
	}

	/** @param array<string, mixed> $changes */
	private static function announce(array $changes): array
	{
		return self::postJson('/api.php?action=admin_notification_broadcast&lang=en', $changes + [
			'channel' => 'email', 'format' => 'standard', 'message' => '', 'subject' => 'Maintenance', 'email_body' => 'Tonight at ten.',
		]);
	}

	private static function mailsOn(): void
	{
		self::setting('notification_defaults', (string) json_encode(['system.announcement' => ['enabled' => true, 'app' => true, 'mail' => true]]));
	}

	private static function queued(): int
	{
		return (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('mail_outbox') . '`')->fetchColumn();
	}

	public function testAnAnnouncementThatReachesNobodySaysSo(): void
	{
		self::freshUser('httpreader');
		self::signInAdmin();
		$audience = self::getJson('/api.php?action=admin_notification_audience');
		$active = count(NotificationRepository::allUserIds());
		$this->assertSame([true, $active, 0], [$audience['success'] ?? false, $audience['app'] ?? null, $audience['mail'] ?? null]);

		$nobody = self::announce([]);
		$this->assertFalse($nobody['success']);
		$this->assertStringContainsString('No account has announcements by e-mail', $nobody['error']);
		$this->assertSame(0, self::queued());

		self::mailsOn();
		$this->assertSame($active, self::getJson('/api.php?action=admin_notification_audience')['mail'] ?? null);
		$sent = self::announce([]);
		$this->assertSame([true, 0, $active], [$sent['success'], $sent['appSent'] ?? null, $sent['emailQueued'] ?? null]);
		$this->assertSame($active, self::queued());

		self::setting('email_from', 'nobody');
		$broken = self::announce(['subject' => 'Another one']);
		$this->assertFalse($broken['success']);
		$this->assertStringContainsString('sender address', $broken['error']);
	}

	public function testEveryReaderGetsTheFooterInTheirLanguage(): void
	{
		self::freshUser('httpenglish', self::USER_PASSWORD, ['language' => 'en']);
		self::freshUser('httpdefault');
		self::setting('default_language', 'pl');
		self::mailsOn();
		self::signInAdmin();
		foreach (['standard' => 'Tonight at ten.', 'html' => '<p>Tonight at <b>ten</b>.</p><script>x()</script>'] as $format => $body) {
			$this->assertTrue(self::announce(['format' => $format, 'email_body' => $body, 'subject' => 'Maintenance ' . $format])['success']);
			$this->assertStringContainsString('Message sent by', self::lastMail('httpenglish@example.test')['html_body']);
			$this->assertStringContainsString('Wiadomość wysłana', self::lastMail('httpdefault@example.test')['html_body']);
		}
		$html = self::lastMail('httpenglish@example.test')['html_body'];
		$this->assertStringContainsString('<p>Tonight at <b>ten</b>.</p>', $html);
		$this->assertStringNotContainsString('x()', $html);
	}

	public function testAMessageThatIsOnlyAPictureIsRefused(): void
	{
		self::mailsOn();
		self::signInAdmin();
		foreach (['<img src="https://example.test/a.png">', '<p>&nbsp; <br></p>'] as $body) {
			$refused = self::announce(['format' => 'html', 'email_body' => $body]);
			$this->assertFalse($refused['success'], $body);
			$this->assertStringContainsString('Add some text', $refused['error']);
		}
		$this->assertSame(0, self::queued());
	}

	public function testLookingAtTheHistoryPutsTheBellOut(): void
	{
		$user = self::signInFresh('httpbell');
		foreach (['a.txt', 'b.txt'] as $name) {
			Notifications::send($user, 'file.downloaded', ['subject' => $name]);
		}
		$count = static fn(): array => array_intersect_key(self::getJson('/api.php?action=notification_count'), ['fresh' => 0, 'unread' => 0]);
		$this->assertEquals(['fresh' => 2, 'unread' => 2], $count());
		$history = self::getJson('/api.php?action=notifications&page=1');
		$this->assertSame([2, 2], [$history['fresh'], $history['unread']]);
		Database::getInstance()->prepare('UPDATE `' . Database::table('notifications') . '` SET `updated_at` = `updated_at` - 5 WHERE `user_id` = ?')->execute([$user]);
		$this->assertTrue(self::postJson('/api.php?action=notification_seen', [])['success']);
		$this->assertEquals(['fresh' => 0, 'unread' => 2], $count());
		$this->assertSame([0, 2], [self::getJson('/api.php?action=notifications&page=1')['fresh'], self::getJson('/api.php?action=notifications&page=1')['unread']]);
	}

	public function testStaffHearOnlyAboutWhatTheyMayOpen(): void
	{
		$group = (int) GroupRepository::getBySlug('moderator')['id'];
		$rights = static fn(string $permissions): bool => Database::getInstance()
			->prepare('UPDATE `' . Database::table('groups') . '` SET `permissions` = ? WHERE `id` = ?')->execute([$permissions, $group]);
		$rights('moderation.reports.view');
		$moderator = self::signInFresh('httpstaff', ['role' => 'moderator', 'staff_group_id' => $group]);
		$told = static function (int $user): array {
			$stmt = Database::getInstance()->prepare('SELECT DISTINCT `type` FROM `' . Database::table('notifications') . '` WHERE `user_id` = ? ORDER BY `type`');
			$stmt->execute([$user]);
			return $stmt->fetchAll(PDO::FETCH_COLUMN);
		};
		$offered = static fn(): array => array_values(array_intersect(
			array_column(self::getJson('/api.php?action=notification_prefs')['types'], 'type'),
			['report.new', 'ad.submitted', 'payment.stuck', 'user.pending']
		));
		foreach (['report.new', 'ad.submitted', 'payment.stuck', 'user.pending'] as $type) {
			Notifications::tellStaff($type, ['subject' => 'x']);
		}
		$admin = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		$this->assertSame(['report.new'], $told($moderator));
		$this->assertSame(['ad.submitted', 'payment.stuck', 'report.new', 'user.pending'], $told($admin));
		$this->assertSame(['report.new'], $offered());

		$rights('ads.approve,moderation.reports.view');
		Notifications::tellStaff('ad.submitted', ['subject' => 'x']);
		$this->assertSame(['ad.submitted', 'report.new'], $told($moderator));
		$this->assertEqualsCanonicalizing(['report.new', 'ad.submitted'], $offered());
		self::signInAdmin();
		$this->assertEqualsCanonicalizing(['report.new', 'ad.submitted', 'payment.stuck', 'user.pending'], $offered());
	}

	public function testMailsToANewAccountSpeakTheLanguageItWasMadeIn(): void
	{
		self::setting('default_language', 'pl');
		self::setting('user_activation_mode', 'auto');
		self::freshSession();
		self::freshAddress();
		self::request('GET', '/index.php?lang=en');
		$made = self::postJson('/api.php?action=user_register', [
			'username' => 'httpnewcomer', 'email' => 'httpnewcomer@example.test', 'password' => self::USER_PASSWORD, 'password_confirm' => self::USER_PASSWORD,
		]);
		$this->assertTrue($made['success'] ?? false, json_encode($made));
		$user = Database::getUserByEmailOrUsername('httpnewcomer');
		$this->assertSame('en', $user['language']);
		Notifications::send((int) $user['id'], 'security.password');
		$this->assertStringContainsString(Lang::shipped('en')['notif.type.security.password'], self::lastMail('httpnewcomer@example.test')['subject']);

		self::freshUser('httpoldtimer');
		self::freshSession();
		self::freshAddress();
		self::request('GET', '/index.php?lang=en');
		$this->assertTrue(self::postJson('/api.php?action=recover_password', ['input' => 'httpoldtimer'])['success'] ?? false);
		$this->assertStringContainsString('Message sent by', self::lastMail('httpoldtimer@example.test')['html_body']);
		$this->assertStringContainsString(Lang::shipped('en')['mail.reset_button'], self::lastMail('httpoldtimer@example.test')['html_body']);
	}
}
