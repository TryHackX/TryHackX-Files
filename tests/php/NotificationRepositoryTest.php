<?php

require_once PROJECT_ROOT . '/src/includes/api/NotificationController.php';

final class NotificationRepositoryTest extends RepoTestCase
{
	private int $userId;

	protected function setUp(): void
	{
		$this->truncate('mail_outbox', 'notifications', 'notification_prefs');
		applyTestNotificationDefaults();
		$this->userId = $this->makeUser();
	}

	public function testRepeatsOfTheSameSubjectStackIntoOneRow(): void
	{
		for ($i = 0; $i < 5; $i++) {
			NotificationRepository::push($this->userId, 'file.downloaded', 'a.png', '', [], 'file.downloaded:a');
		}

		$res = NotificationRepository::browse($this->userId, 10);
		$this->assertCount(1, $res['items']);
		$this->assertSame(5, (int) $res['items'][0]['count']);
		$this->assertSame(1, $res['unread']);
	}

	public function testDifferentSubjectsDoNotStack(): void
	{
		NotificationRepository::push($this->userId, 'file.downloaded', 'a.png', '', [], 'file.downloaded:a');
		NotificationRepository::push($this->userId, 'file.downloaded', 'b.png', '', [], 'file.downloaded:b');

		$this->assertSame(2, NotificationRepository::browse($this->userId, 10)['total']);
	}

	public function testReadingClosesTheStack(): void
	{
		NotificationRepository::push($this->userId, 'file.downloaded', 'a.png', '', [], 'file.downloaded:a');
		NotificationRepository::markAllRead($this->userId);
		NotificationRepository::push($this->userId, 'file.downloaded', 'a.png', '', [], 'file.downloaded:a');

		$res = NotificationRepository::browse($this->userId, 10);
		$this->assertSame(2, $res['total']);
		$this->assertSame(1, $res['unread']);
		$this->assertSame(1, (int) $res['items'][0]['count']);
	}

	public function testEmptyGroupKeyNeverStacks(): void
	{
		NotificationRepository::push($this->userId, 'plan.granted', 'Pro');
		NotificationRepository::push($this->userId, 'plan.granted', 'Pro');

		$this->assertSame(2, NotificationRepository::browse($this->userId, 10)['total']);
	}

	public function testBulkBumpRaisesTheCountInOneCall(): void
	{
		NotificationRepository::push($this->userId, 'file.deleted', 'old.zip', '', [], 'file.deleted:retention', 40);

		$items = NotificationRepository::browse($this->userId, 10)['items'];
		$this->assertCount(1, $items);
		$this->assertSame(40, (int) $items[0]['count']);
	}

	public function testSilentRowsAreWrittenAlreadyRead(): void
	{
		NotificationRepository::push($this->userId, 'plan.expiring', 'Pro', '', [], 'plan.expiring:1', 1, true);

		$res = NotificationRepository::browse($this->userId, 10);
		$this->assertSame(1, $res['total']);
		$this->assertSame(0, $res['unread'], 'a silent row must not light up the bell');
	}

	public function testAOnceKeyStaysClaimedAfterTheRowIsRead(): void
	{
		$this->assertTrue(NotificationRepository::push($this->userId, 'plan.expiring', 'Pro', '', [], 'plan.expiring:1', 1, false, 'plan.expiring:1'));
		NotificationRepository::markAllRead($this->userId);
		$this->assertFalse(
			NotificationRepository::push($this->userId, 'plan.expiring', 'Pro', '', [], 'plan.expiring:1', 1, false, 'plan.expiring:1'),
			'a warning already given stays given after it is read'
		);
	}

	public function testMarkReadAndDeleteAreScopedToTheOwner(): void
	{
		$other = $this->makeUser();
		NotificationRepository::push($this->userId, 'plan.granted', 'Pro');
		$mine = NotificationRepository::browse($this->userId, 10)['items'][0]['id'];

		$this->assertSame(0, NotificationRepository::markRead($other, [(int) $mine]));
		$this->assertSame(1, NotificationRepository::browse($this->userId, 10)['unread']);

		$this->assertSame(0, NotificationRepository::delete($other, [(int) $mine]));
		$this->assertSame(1, NotificationRepository::browse($this->userId, 10)['total']);
	}

	public function testClearReadOnlyKeepsWhatHasNotBeenDealtWith(): void
	{
		NotificationRepository::push($this->userId, 'plan.granted', 'Pro');
		NotificationRepository::markAllRead($this->userId);
		NotificationRepository::push($this->userId, 'plan.revoked', 'Pro');

		$this->assertSame(1, NotificationRepository::clear($this->userId, true));
		$res = NotificationRepository::browse($this->userId, 10);
		$this->assertSame(1, $res['total']);
		$this->assertSame(1, $res['unread']);
	}

	public function testUnknownTypeIsNeverAllowed(): void
	{
		$this->assertFalse(Notifications::allows($this->userId, 'nope.nothing'));
	}

	public function testAccountPreferenceOverridesTheDefault(): void
	{
		$this->assertTrue(Notifications::allows($this->userId, 'file.downloaded'));

		Notifications::saveUserPrefs($this->userId, ['file.downloaded' => ['app' => false]]);
		$this->assertFalse(Notifications::allows($this->userId, 'file.downloaded'));
	}

	public function testOperatorVetoBeatsTheAccountPreference(): void
	{
		Notifications::saveUserPrefs($this->userId, ['file.downloaded' => ['app' => true]]);
		Notifications::saveDefaults(['file.downloaded' => ['enabled' => false, 'app' => true]]);

		$this->assertFalse(Notifications::allows($this->userId, 'file.downloaded'));
		$this->assertSame(
			[],
			array_filter(Notifications::userMatrix($this->userId), fn($r) => $r['type'] === 'file.downloaded'),
			'a vetoed type is not offered as a choice either'
		);
	}

	public function testMailIsRefusedForTypesThatAreNotMailable(): void
	{
		Notifications::saveUserPrefs($this->userId, ['file.downloaded' => ['app' => true, 'mail' => true]]);
		$this->assertFalse(
			Notifications::allows($this->userId, 'file.downloaded', 'mail'),
			'a repeating event must not become e-mail however it is configured'
		);
	}

	public function testSendWritesNothingForAMutedType(): void
	{
		Notifications::saveUserPrefs($this->userId, ['plan.granted' => ['app' => false, 'mail' => false]]);
		Notifications::send($this->userId, 'plan.granted', ['subject' => 'Pro']);

		$this->assertSame(0, NotificationRepository::browse($this->userId, 10)['total']);
	}

	public function testChannelRestrictionPreventsAnAppOnlyBroadcastFromQueuingMail(): void
	{
		Notifications::saveDefaults([
			'system.announcement' => ['enabled' => true, 'app' => true, 'mail' => true],
		]);
		$this->assertTrue(Notifications::send($this->userId, 'system.announcement', [
			'subject' => 'App only',
			'channels' => ['app'],
		]));

		$this->assertSame(1, NotificationRepository::browse($this->userId, 10)['total']);
		$this->assertSame(
			0,
			(int) Database::getInstance()->query(
				"SELECT COUNT(*) FROM `" . Database::table('mail_outbox') . "`"
			)->fetchColumn()
		);
	}

	public function testEmbedNotificationsAreOffUntilAskedFor(): void
	{
		$this->assertFalse(Notifications::TYPES['file.embedded']['app']);
		$this->assertFalse(Notifications::TYPES['file.embedded']['mailable']);

		Database::setSetting('notification_defaults', '');
		$this->assertFalse(Notifications::allows($this->userId, 'file.embedded'));

		applyTestNotificationDefaults();
		Notifications::saveUserPrefs($this->userId, ['file.embedded' => ['app' => true]]);
		$this->assertTrue(Notifications::allows($this->userId, 'file.embedded'));
		$this->assertFalse(
			Notifications::allows($this->userId, 'file.embedded', 'mail'),
			'an event that repeats per page view must never become e-mail'
		);
	}

	public function testAListThatNeverLoadedChangesNothing(): void
	{
		Notifications::saveUserPrefs($this->userId, ['file.downloaded' => ['app' => false]]);
		$before = [Notifications::defaults(), NotificationRepository::prefs($this->userId)];
		foreach ([[], ['no.such' => ['app' => true]], ['file.downloaded' => 'yes']] as $input) {
			$this->assertFalse(Notifications::saveDefaults($input));
			$this->assertFalse(Notifications::saveUserPrefs($this->userId, $input));
		}
		$this->assertSame($before, [Notifications::defaults(), NotificationRepository::prefs($this->userId)]);
	}

	public function testASavedPartOfTheListLeavesTheRestAlone(): void
	{
		$before = Notifications::defaults();
		$this->assertTrue(Notifications::saveDefaults(['file.downloaded' => ['enabled' => false]]));
		$this->assertSame(['enabled' => false, 'app' => false, 'mail' => false], Notifications::defaults()['file.downloaded']);
		$this->assertSame(array_diff_key($before, ['file.downloaded' => 1]), array_diff_key(Notifications::defaults(), ['file.downloaded' => 1]));
	}

	public function testAChoiceSurvivesATypeThatWasSwitchedOffForAWhile(): void
	{
		Notifications::saveDefaults(['file.expiring' => ['enabled' => true, 'app' => true, 'mail' => true]]);
		Notifications::saveUserPrefs($this->userId, ['file.expiring' => ['app' => true, 'mail' => false]]);
		Notifications::saveDefaults(['file.expiring' => ['enabled' => false, 'app' => true, 'mail' => true]]);

		$screen = array_column(Notifications::userMatrix($this->userId), null, 'type');
		$this->assertArrayNotHasKey('file.expiring', $screen);
		$this->assertTrue(Notifications::saveUserPrefs($this->userId, $screen));

		Notifications::saveDefaults(['file.expiring' => ['enabled' => true, 'app' => true, 'mail' => true]]);
		$this->assertFalse(Notifications::allows($this->userId, 'file.expiring', 'mail'));
	}

	public function testOnceSuppressesRepeats(): void
	{
		for ($i = 0; $i < 3; $i++) {
			Notifications::send($this->userId, 'plan.expiring', [
				'subject' => 'Pro',
				'group' => 'plan.expiring:12345',
				'once' => true,
			]);
		}

		$res = NotificationRepository::browse($this->userId, 10);
		$this->assertSame(1, $res['total']);
		$this->assertSame(1, (int) $res['items'][0]['count']);
	}

	private function warn(): bool
	{
		return Notifications::send($this->userId, 'plan.expiring', ['subject' => 'Pro', 'group' => 'plan.expiring:777', 'once' => true, 'link' => '/premium']);
	}

	private static function mails(): int
	{
		return (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('mail_outbox') . '`')->fetchColumn();
	}

	private function mailsOn(): void
	{
		Database::setSetting('email_from', 'noreply@example.test');
		Notifications::saveUserPrefs($this->userId, ['plan.expiring' => ['app' => true, 'mail' => true]]);
	}

	/** @return array<string, array{0: callable(int): int}> */
	public static function waysToTidyUp(): array
	{
		return [
			'the whole list' => [static fn(int $user): int => NotificationRepository::clear($user)],
			'one of them' => [static fn(int $user): int => NotificationRepository::delete($user, array_column(NotificationRepository::browse($user)['items'], 'id'))],
			'what was read' => [static function (int $user): int {
				NotificationRepository::markAllRead($user);
				return NotificationRepository::clear($user, true);
			}],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('waysToTidyUp')]
	public function testAWarningThatWasRemovedDoesNotComeBack(callable $tidy): void
	{
		$this->mailsOn();
		for ($i = 0; $i < 3; $i++) {
			$this->assertSame($i === 0, $this->warn());
			$this->assertSame($i === 0 ? 1 : 0, $tidy($this->userId));
			$this->assertSame([0, 0, 0], [NotificationRepository::browse($this->userId)['total'], NotificationRepository::unreadCount($this->userId), NotificationRepository::freshCount($this->userId)]);
		}
		$this->assertSame(1, self::mails());
	}

	public function testAWarningPushedOutByOthersIsNotMailedAgain(): void
	{
		$this->mailsOn();
		$this->warn();
		NotificationRepository::markAllRead($this->userId);
		for ($i = 0; $i < 505; $i++) {
			NotificationRepository::push($this->userId, 'file.deleted', 'f' . $i);
		}
		$this->assertSame(500, NotificationRepository::browse($this->userId)['total']);
		$this->warn();
		$this->assertSame(1, self::mails());
	}

	public function testRemovedWarningsTakeNoRoomOnTheList(): void
	{
		$this->warn();
		NotificationRepository::clear($this->userId);
		for ($i = 0; $i < 500; $i++) {
			NotificationRepository::push($this->userId, 'file.deleted', 'f' . $i);
		}
		$this->assertSame(500, NotificationRepository::browse($this->userId)['total']);
		$this->assertFalse($this->warn(), 'and are remembered');
	}

	public function testAnEventWithoutAKeyIsReallyDeleted(): void
	{
		Notifications::send($this->userId, 'file.deleted', ['subject' => 'a.txt']);
		$this->assertSame(1, NotificationRepository::clear($this->userId));
		$this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('notifications') . '`')->fetchColumn());
	}

	public function testAFailureIsLoggedOnceForEachKind(): void
	{
		$table = Database::table('notifications');
		$pdo = Database::getInstance();
		$log = tempnam(sys_get_temp_dir(), 'fhlog');
		$before = ini_set('error_log', $log);
		$pdo->exec("RENAME TABLE `{$table}` TO `{$table}_away`");
		try {
			for ($i = 0; $i < 3; $i++) {
				$this->assertFalse(Notifications::send($this->userId, 'security.webhook', ['subject' => 'secret name']));
			}
		} finally {
			$pdo->exec("RENAME TABLE `{$table}_away` TO `{$table}`");
			ini_set('error_log', (string) $before);
		}
		$written = (string) file_get_contents($log);
		unlink($log);
		$this->assertSame(1, substr_count($written, 'security.webhook'));
		$this->assertStringNotContainsString('secret name', $written);
	}

	public function testBroadcastRespectsMutesAndIgnoresARetry(): void
	{
		$muted = $this->makeUser();
		Notifications::saveUserPrefs($muted, ['system.announcement' => ['app' => false]]);
		$count = function (int $userId): int {
			$stmt = Database::getInstance()->prepare(
				"SELECT COUNT(*) FROM `" . Database::table('notifications') . "` WHERE `user_id` = ? AND `type` = 'system.announcement'"
			);
			$stmt->execute([$userId]);
			return (int) $stmt->fetchColumn();
		};

		$announce = static fn(): int => NotificationRepository::pushMany(Notifications::audience()['app'], 'system.announcement', 'Maintenance tonight', '/panel', 'broadcast:test:1');
		$first = $announce();
		$this->assertGreaterThanOrEqual(1, $first);
		$this->assertSame(1, $count($this->userId));
		$this->assertSame(0, $count($muted), 'a muted account stays muted');

		$this->assertSame(0, $announce());
		$this->assertSame(1, $count($this->userId), 'a retried broadcast adds nothing');
	}

	public function testABroadcastRetryAcrossTheBucketBoundaryKeepsTheFirstKey(): void
	{
		$now = 600 * 3000000 + 2;
		$window = intdiv($now, 600);
		$pdo = Database::getInstance();
		$age = function (string $table, int $seconds) use ($pdo, $now): void {
			$pdo->exec("UPDATE `" . Database::table($table) . "` SET `created_at` = " . ($now - $seconds));
		};

		$this->assertSame($window, NotificationController::broadcastWindow('app', 'standard', 'Maintenance tonight', '', '', $now));
		$this->assertGreaterThanOrEqual(1, NotificationRepository::pushMany(
			Notifications::audience()['app'],
			'system.announcement',
			'Maintenance tonight',
			'/panel',
			'broadcast:' . sha1('Maintenance tonight') . ':' . ($window - 1)
		));
		$age('notifications', 5);
		$this->assertSame($window - 1, NotificationController::broadcastWindow('app', 'standard', 'Maintenance tonight', '', '', $now));
		$this->assertSame($window, NotificationController::broadcastWindow('app', 'standard', 'Another message', '', '', $now));
		$age('notifications', 700);
		$this->assertSame($window, NotificationController::broadcastWindow('app', 'standard', 'Maintenance tonight', '', '', $now), 'an older send is not a retry');

		$batchId = sha1("standard\0Planned work\0The site is down at night.") . ':' . ($window - 1);
		Database::setSetting('email_from', 'noreply@example.test');
		$this->assertTrue(MailService::send('notif@example.com', 'Planned work', 'The site is down at night.', 'broadcast:' . $batchId . ':' . $this->userId));
		$age('mail_outbox', 5);
		$this->assertSame($window - 1, NotificationController::broadcastWindow('email', 'standard', '', 'Planned work', 'The site is down at night.', $now));
		$this->assertSame($window, NotificationController::broadcastWindow('email', 'html', '', 'Planned work', 'The site is down at night.', $now));
	}

	public function testRenderProducesTheFieldsTheListNeeds(): void
	{
		NotificationRepository::push($this->userId, 'file.downloaded', 'raport.pdf', '/x', [], 'g', 3);
		$row = NotificationRepository::browse($this->userId, 1)['items'][0];
		$out = Notifications::render($row);

		$this->assertSame('file.downloaded', $out['type']);
		$this->assertSame('fa-download', $out['icon']);
		$this->assertSame('/x', $out['link']);
		$this->assertSame(3, $out['count']);
		$this->assertTrue($out['unread']);
		$this->assertIsInt($out['at']);
	}
}
