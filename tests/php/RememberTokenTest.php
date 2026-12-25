<?php

require_once dirname(__DIR__, 2) . '/src/includes/api/ApiSupport.php';

final class RememberTokenTest extends RepoTestCase
{
	private int $userId = 0;

	protected function setUp(): void
	{
		$this->truncate('remember_tokens', 'audit_log');
		Database::setSetting('login_remember_enabled', '1');
		Database::setSetting('login_remember_max_days', 30);
		Database::setSetting('panel_reauth_minutes', 30);
		Database::setSetting('panel_reauth_scope', 'staff');

		$this->userId = self::makeUser();
		$_SESSION = [];
		$_COOKIE = [];
	}

	protected function tearDown(): void
	{
		$_SESSION = [];
		$_COOKIE = [];
	}

	private function rows(): array
	{
		return Database::getInstance()->query(
			"SELECT * FROM `" . Database::table('remember_tokens') . "` ORDER BY `id`"
		)->fetchAll(PDO::FETCH_ASSOC);
	}

	public function testTheAdministratorsCeilingBindsEveryRequestedDuration(): void
	{
		Database::setSetting('login_remember_max_days', 7);

		$this->assertSame(0, RememberTokenRepository::resolveLifetime(0), 'session-only stays session-only');
		$this->assertSame(1800, RememberTokenRepository::resolveLifetime(1800));
		$this->assertSame(604800, RememberTokenRepository::resolveLifetime(2592000), '30 days is capped at 7');
		$this->assertSame(604800, RememberTokenRepository::resolveLifetime(-1), '"as long as allowed" is the cap');

		Database::setSetting('login_remember_enabled', '0');
		$this->assertSame(0, RememberTokenRepository::resolveLifetime(-1), 'nothing is granted when it is off');
	}

	public function testOnlyHashesAreStoredAndTheSecretRotatesOnEveryUse(): void
	{
		$cookie = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Test/1.0');
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}:[a-f0-9]{64}\z/D', $cookie);
		[$series, $secret] = explode(':', $cookie);

		$row = $this->rows()[0];
		$this->assertSame(hash('sha256', $series), $row['series'], 'the series is stored hashed');
		$this->assertSame(hash('sha256', $secret), $row['token_hash'], 'so is the secret');
		$this->assertStringNotContainsString($secret, json_encode($row), 'nothing replayable is kept');

		[$userId, $rotated, $expiresAt] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Test/1.0');
		$this->assertSame($this->userId, $userId);
		$this->assertNotSame($cookie, $rotated, 'the secret must not survive a use');
		$this->assertSame($series, explode(':', $rotated)[0], 'the device keeps its series');
		$this->assertSame((int) $row['expires_at'], $expiresAt, 'using it does not extend the deadline');
		$this->assertCount(1, $this->rows(), 'rotation replaces, it does not accumulate');

		[$again] = RememberTokenRepository::consume($rotated, '203.0.113.9', 'Test/1.0');
		$this->assertSame($this->userId, $again, 'the replacement works exactly once too');
	}

	public function testReplayingAnOldSecretDestroysEveryTokenForTheAccount(): void
	{
		$laptop = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Laptop/1.0');
		$phone = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.10', 'Phone/1.0');
		$this->assertCount(2, $this->rows());

		[, $rotated] = RememberTokenRepository::consume($laptop, '203.0.113.9', 'Laptop/1.0');
		$this->assertNotSame('', $rotated);
		$versionBefore = (int) Database::getUserById($this->userId)['session_version'];

		Database::getInstance()->exec(
			"UPDATE `" . Database::table('remember_tokens') . "` SET `last_used_at` = " . (time() - 660)
		);
		[$userId, $reissued] = RememberTokenRepository::consume($laptop, '198.51.100.7', 'Thief/1.0');
		$this->assertSame(0, $userId, 'a replayed cookie authenticates nobody');
		$this->assertSame('', $reissued);
		$this->assertSame([], $this->rows(), 'and neither party keeps a token');
		$this->assertSame(
			$versionBefore + 1,
			(int) Database::getUserById($this->userId)['session_version'],
			'nor a session: whichever browser restored one with the cookie is signed out too'
		);

		[$phoneUser] = RememberTokenRepository::consume($phone, '203.0.113.10', 'Phone/1.0');
		$this->assertSame(0, $phoneUser, 'the whole family goes, not just the copied device');

		$audit = Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('audit_log') . "`
			 WHERE `action` = 'remember_token_reuse'"
		)->fetchColumn();
		$this->assertSame(1, (int) $audit, 'a theft leaves a trace');
	}

	public function testParallelRequestsFromOneBrowserShareTheRotation(): void
	{
		$cookie = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Tabs/1.0');
		$versionBefore = (int) Database::getUserById($this->userId)['session_version'];
		$reuseRows = static fn(): int => (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('audit_log') . "` WHERE `action` = 'remember_token_reuse'"
		)->fetchColumn();
		$reuseBefore = $reuseRows();

		[$first, $rotated] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Tabs/1.0');
		[$second, $sameRotation] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Tabs/1.0');

		$this->assertSame($this->userId, $first);
		$this->assertSame($this->userId, $second, 'the racing tab is let in');
		$this->assertSame($rotated, $sameRotation, 'and handed the secret the first tab got');
		$this->assertCount(1, $this->rows());
		$this->assertSame($versionBefore, (int) Database::getUserById($this->userId)['session_version']);
		$this->assertSame($reuseBefore, $reuseRows(), 'no theft is reported');

		[$third, $next] = RememberTokenRepository::consume($sameRotation, '203.0.113.9', 'Tabs/1.0');
		$this->assertSame($this->userId, $third);
		$this->assertNotSame($rotated, $next);

		[$stale] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Tabs/1.0');
		$this->assertSame(0, $stale);
		$this->assertSame([], $this->rows());
	}

	public function testAnAnswerLostOnTheWayDoesNotSignEveryDeviceOut(): void
	{
		$cookie = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Phone/1.0');
		[, $rotated] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Phone/1.0');
		Database::getInstance()->exec(
			"UPDATE `" . Database::table('remember_tokens') . "` SET `last_used_at` = " . (time() - 300)
		);
		[$userId, $again] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Phone/1.0');
		$this->assertSame($this->userId, $userId);
		$this->assertSame($rotated, $again);
		$this->assertSame(0, RememberTokenRepository::takeEndedNotice($this->userId));
	}

	public function testTheOwnerIsToldWhenEveryDeviceWasSignedOut(): void
	{
		$this->truncate('notifications');
		$cookie = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Phone/1.0');
		[, $second] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Phone/1.0');
		RememberTokenRepository::consume($second, '203.0.113.9', 'Phone/1.0');
		[$userId] = RememberTokenRepository::consume($cookie, '198.51.100.7', 'Copy/1.0');
		$this->assertSame(0, $userId);

		$notices = Database::getInstance()->query(
			"SELECT `user_id`, `type`, `data` FROM `" . Database::table('notifications') . "`"
		)->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $notices);
		$this->assertSame($this->userId, (int) $notices[0]['user_id']);
		$this->assertSame('security.devices', $notices[0]['type']);
		$this->assertSame('198.51.100.7', json_decode((string) $notices[0]['data'], true)['ip']);
		$this->assertEqualsWithDelta(time(), RememberTokenRepository::takeEndedNotice($this->userId), 5);
		$this->assertSame(0, RememberTokenRepository::takeEndedNotice($this->userId), 'said once');
	}

	public function testAnExpiredTokenIsRefusedAndRemoved(): void
	{
		$cookie = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Test/1.0');
		Database::getInstance()->exec(
			"UPDATE `" . Database::table('remember_tokens') . "` SET `expires_at` = " . (time() - 1)
		);

		[$userId] = RememberTokenRepository::consume($cookie, '203.0.113.9', 'Test/1.0');
		$this->assertSame(0, $userId);
		$this->assertSame([], $this->rows());
	}

	public function testAMalformedCookieIsRejectedWithoutTouchingTheTable(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Test/1.0');

		foreach (['', 'nonsense', str_repeat('a', 64), str_repeat('z', 64) . ':' . str_repeat('z', 64)] as $bad) {
			[$userId] = RememberTokenRepository::consume($bad, '203.0.113.9', 'Test/1.0');
			$this->assertSame(0, $userId, "accepted a malformed cookie: {$bad}");
		}
		$this->assertCount(1, $this->rows(), 'a bad cookie must not delete a good token');
	}

	public function testChangingTheCredentialSignsEveryDeviceOut(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Laptop/1.0');
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.10', 'Phone/1.0');
		$this->assertCount(2, $this->rows());

		$this->assertTrue(Database::updateUserPassword($this->userId, 'Another-password-1'));

		$this->assertSame([], $this->rows(), 'a token outliving the password would be a bypass');
	}

	public function testDeletingTheAccountTakesItsTokensWithIt(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Laptop/1.0');
		$this->assertCount(1, $this->rows());

		$this->assertTrue(Database::deleteUser($this->userId));

		$this->assertSame([], $this->rows(), 'the foreign key has to carry this, not the caller');
	}

	public function testRevocationClearsEveryToken(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Laptop/1.0');
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.10', 'Phone/1.0');
		$this->assertSame(2, RememberTokenRepository::forgetUser($this->userId));
		$this->assertSame([], $this->rows());
	}

	public function testSigningOtherDevicesOutKeepsTheOneAsking(): void
	{
		$here = RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Phone/1.0');
		RememberTokenRepository::issue($this->userId, 86400, '198.51.100.7', 'LostLaptop/1.0');
		RememberTokenRepository::issue($this->userId, 86400, '198.51.100.8', 'OldTablet/1.0');

		$this->assertSame(2, RememberTokenRepository::forgetOthers($this->userId, $here));

		$left = $this->rows();
		$this->assertCount(1, $left);
		$this->assertSame('Phone/1.0', $left[0]['user_agent']);
		[$userId] = RememberTokenRepository::consume($here, '203.0.113.9', 'Phone/1.0');
		$this->assertSame($this->userId, $userId, 'and it still works');
	}

	public function testWithoutACurrentTokenEverythingIsRevoked(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '198.51.100.7', 'LostLaptop/1.0');
		RememberTokenRepository::issue($this->userId, 86400, '198.51.100.8', 'OldTablet/1.0');

		$this->assertSame(2, RememberTokenRepository::forgetOthers($this->userId, ''));
		$this->assertSame([], $this->rows());
	}

	public function testTurningTheFeatureOffCanRevokeEveryOutstandingToken(): void
	{
		RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Laptop/1.0');
		$this->assertSame(1, RememberTokenRepository::forgetAll());
		$this->assertSame([], $this->rows());
	}

	public function testTheOldestDevicesFallOffPastTheCeiling(): void
	{
		for ($index = 0; $index < 12; $index++) {
			RememberTokenRepository::issue($this->userId, 86400, '203.0.113.9', 'Device' . $index);
			Database::getInstance()->exec(
				"UPDATE `" . Database::table('remember_tokens') . "`
				 SET `last_used_at` = " . (time() - 100 + $index) . " WHERE `user_agent` = 'Device{$index}'"
			);
		}
		RememberTokenRepository::prune($this->userId);

		$agents = array_column($this->rows(), 'user_agent');
		$this->assertCount(10, $agents, 'a device list is not an append-only log');
		$this->assertNotContains('Device0', $agents);
		$this->assertContains('Device11', $agents);
	}

	public function testThePanelGateAppliesToStaffAndExpiresWhenIdle(): void
	{
		$admin = ['id' => 1, 'role' => 'admin'];
		$plain = ['id' => 2, 'role' => 'user'];

		$this->assertTrue(panelReauthApplies($admin));
		$this->assertFalse(panelReauthApplies($plain), 'the default scope is staff only');

		Database::setSetting('panel_reauth_scope', 'all');
		$this->assertTrue(panelReauthApplies($plain));
		Database::setSetting('panel_reauth_scope', 'staff');

		$_SESSION['panel_auth_at'] = time();
		$this->assertTrue(panelAuthorizationValid($admin));

		$_SESSION['panel_auth_at'] = time() - panelReauthWindow() - 1;
		$this->assertFalse(panelAuthorizationValid($admin), 'an idle window has to close');
		$this->assertTrue(panelAuthorizationValid($plain), 'without ever touching a plain user');

		touchPanelAuthorization();
		$this->assertTrue(panelAuthorizationValid($admin));
	}

	public function testASessionWithNoPasswordBehindItNeverOpensThePanel(): void
	{
		$admin = ['id' => 1, 'role' => 'admin'];

		$_SESSION = ['user_id' => 1];

		$this->assertFalse(panelAuthorizationValid($admin));
		$this->assertFalse(hasRecentAuthentication(), 'nor may it satisfy a destructive action');
	}

	public function testTheGateCanBeTurnedOffEntirely(): void
	{
		Database::setSetting('panel_reauth_minutes', 0);
		$_SESSION = [];

		$this->assertSame(0, panelReauthWindow());
		$this->assertFalse(panelReauthApplies(['id' => 1, 'role' => 'admin']));
		$this->assertTrue(panelAuthorizationValid(['id' => 1, 'role' => 'admin']));
	}
}
