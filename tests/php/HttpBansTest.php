<?php

final class HttpBansTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::truncate('blacklists');
	}

	private static function bans(): int
	{
		return (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('blacklists') . '`')->fetchColumn();
	}

	private static function lastAudit(string $action): string
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT `details` FROM `' . Database::table('audit_log') . '` WHERE `action` = ? ORDER BY `id` DESC LIMIT 1'
		);
		$stmt->execute([$action]);
		return (string) $stmt->fetchColumn();
	}

	private static function accountAction(int $userId, string $action, array $options = []): array
	{
		return self::postJson('/api.php?action=admin_user_action', [
			'user_id' => $userId,
			'action' => $action,
			'ban_options' => $options,
		]);
	}

	public function testABannedAddressSeesTheReasonEverywhereAndItsNeighbourNothing(): void
	{
		$id = self::signInFresh('httpbannedip');
		$key = 'fh_' . bin2hex(random_bytes(24));
		Database::createApiKey($id, hash('sha256', $key), substr($key, 0, 11), 'Ban test');
		$own = self::$ip;
		$until = time() + 3600;
		$this->assertTrue(BanRepository::add('ip', $own, $until, 'Crawling <b>all</b> night'));

		foreach (['/index.php', '/download.php?id=x', '/collection.php?id=x', '/premium.php', '/panel.php'] as $page) {
			$answer = self::request('GET', $page);
			$this->assertSame(403, $answer['status'], $page);
			$this->assertStringContainsString('Crawling &lt;b&gt;all&lt;/b&gt; night', $answer['body'], $page);
			$this->assertStringContainsString(Clock::date($until, 'pl') . date(', H:i', $until), $answer['body'], $page);
			$this->assertStringContainsString('no-store', $answer['fields']['cache-control'] ?? '', $page);
		}
		$api = self::getJson('/api.php?action=config');
		$this->assertSame(403, $api['status']);
		$this->assertStringContainsString(Clock::date($until, 'pl') . date(', H:i', $until), $api['error']);
		$this->assertStringContainsString('Crawling', $api['error']);
		$whoami = static fn(): int => self::request('GET', '/api/v1/whoami', null, ['Authorization: Bearer ' . $key])['status'];
		$this->assertSame(403, $whoami());

		self::$ip = '203.0.113.201';
		$this->assertNotSame($own, self::$ip);
		$this->assertSame(200, self::request('GET', '/index.php')['status']);
		$this->assertSame(200, self::getJson('/api.php?action=config')['status']);
		$this->assertSame(200, $whoami());
	}

	public function testOnlyAnAdministratorAlreadySignedInPassesABan(): void
	{
		self::signInAdmin();
		$session = self::$cookies;
		$this->assertTrue(BanRepository::add('ip', self::$ip));
		$this->assertSame(200, self::request('GET', '/panel.php?tab=users')['status']);
		$list = self::getJson('/api.php?action=admin_ip_bans');
		$this->assertSame(200, $list['status']);

		self::$cookies = [];
		$this->assertSame(403, self::getJson('/api.php?action=session')['status']);
		$login = self::json('POST', '/api.php?action=user_login', ['username' => self::ADMIN, 'password' => self::ADMIN_PASSWORD]);
		$this->assertSame(403, $login['status']);

		self::$cookies = $session;
		$this->assertTrue(self::postJson('/api.php?action=admin_unban_ip', ['id' => $list['bans'][0]['id']])['success'] ?? false);
		$this->assertSame(0, self::bans());
		$this->assertSame('ip ' . self::$ip, self::lastAudit('ban_removed'));
	}

	public function testABanLastsAsLongAsChosenAndOnlyValidOnesAreSaved(): void
	{
		self::signInAdmin();
		$ban = static fn(array $fields): array => self::postJson('/api.php?action=admin_ban_ip', $fields);
		$this->assertTrue($ban(['type' => 'ip', 'value' => '203.0.113.9', 'expires_in' => '3600', 'reason' => str_repeat('ż', 300)])['success'] ?? false);
		$row = BanRepository::details('ip', '203.0.113.9');
		$this->assertEqualsWithDelta(time() + 3600, (int) $row['expires_at'], 5);
		$this->assertSame(str_repeat('ż', 255), $row['reason']);
		$this->assertTrue($ban(['type' => 'ip', 'value' => '203.0.113.10', 'expires_in' => PHP_INT_MAX])['success'] ?? false);
		$this->assertLessThanOrEqual(time() + BanRepository::LONGEST_SECONDS, (int) BanRepository::details('ip', '203.0.113.10')['expires_at']);
		$this->assertTrue($ban(['type' => 'ip', 'value' => '203.0.113.11', 'expires_in' => '0'])['success'] ?? false);
		$this->assertNull(BanRepository::details('ip', '203.0.113.11')['expires_at']);

		$before = self::bans();
		foreach ([
			['type' => 'foo', 'value' => 'x'],
			['type' => 'ip', 'value' => '10.0.0.0/24'],
			['type' => 'ip', 'value' => '10.0.0.300'],
			['type' => 'email', 'value' => 'not-an-address'],
			['type' => 'username', 'value' => 'two words'],
			['type' => 'ip', 'value' => ''],
			['type' => 'ip', 'value' => self::$ip],
		] as $wrong) {
			$this->assertSame(422, $ban($wrong)['status'], json_encode($wrong));
		}
		$this->assertSame($before, self::bans());
		$own = self::postJson('/api.php?action=admin_ban_ip&lang=en', ['value' => self::$ip]);
		$this->assertSame(self::english('api.ban_own_address'), $own['error'] ?? '');
	}

	public function testTheListOfBansHasPagesAndASearch(): void
	{
		for ($i = 1; $i <= 25; $i++) {
			BanRepository::add('ip', '198.51.100.' . $i);
		}
		BanRepository::add('email', 'someone_else@example.net');
		self::signInAdmin();
		$list = static fn(string $query): array => self::getJson('/api.php?action=admin_ip_bans' . $query);
		$first = $list('');
		$this->assertSame(26, $first['total']);
		$this->assertCount(20, $first['bans']);
		$second = $list('&page=2');
		$this->assertCount(6, $second['bans']);
		$this->assertSame([], array_intersect(array_column($first['bans'], 'id'), array_column($second['bans'], 'id')));
		$this->assertSame($first['bans'], $list('&page=0')['bans']);
		$oldest = end($second['bans']);
		$this->assertTrue(self::postJson('/api.php?action=admin_unban_ip', ['id' => $oldest['id']])['success'] ?? false);
		$this->assertSame(25, $list('')['total']);

		$this->assertSame(['someone_else@example.net'], array_column($list('&search=ONE_ELSE')['bans'], 'value'));
		$this->assertSame(0, $list('&search=%25')['total']);
	}

	public function testATimedBlockOfAnAccountEndsByItself(): void
	{
		$id = self::freshUser('httptimed');
		$off = self::freshUser('httpswitchedoff');
		$waiting = self::freshUser('httpnotyet', self::USER_PASSWORD, ['is_active' => 0]);
		self::signInAdmin();
		$block = ['expires_in' => '3600', 'reason' => 'Spam in reports'];
		$answer = self::accountAction($id, 'ban_advanced', $block);
		$this->assertTrue($answer['success'] ?? false, json_encode($answer));
		$this->assertEqualsWithDelta(time() + 3600, (int) $answer['until'], 5);
		$this->assertTrue(self::accountAction($off, 'deactivate')['success'] ?? false);
		$this->assertNull(self::accountAction($waiting, 'ban_advanced', $block)['until'], 'the end of a ban approves nobody');
		$this->assertStringContainsString("ban_advanced on user #$id httptimed until", self::lastBan('httptimed'));
		$this->assertStringContainsString('reason: Spam in reports', self::lastBan('httptimed'));

		self::freshSession();
		$refused = self::signIn('httptimed');
		$this->assertFalse($refused['success'] ?? true);
		$this->assertStringContainsString(Clock::date((int) $answer['until'], 'pl') . date(', H:i', (int) $answer['until']), $refused['error']);
		$this->assertStringContainsString('Spam in reports', $refused['error']);
		$this->assertArrayNotHasKey('inactive', $refused);

		Database::getInstance()->exec('UPDATE `' . Database::table('users') . '` SET `banned_until` = ' . (time() - 1) . ' WHERE `banned_until` IS NOT NULL');
		$this->assertTrue(self::signIn('httptimed')['success'] ?? false);
		$user = Database::getUserById($id);
		$this->assertSame([1, null, null, null], [(int) $user['is_active'], $user['banned_at'], $user['banned_until'], $user['ban_reason']]);
		$this->assertSame(0, AccountCredentials::endExpiredBans());
		$this->assertFalse(self::signIn('httpswitchedoff')['success'] ?? true, 'a switched-off account waits for an administrator');
		$this->assertFalse(self::signIn('httpnotyet')['success'] ?? true);
	}

	private static function lastBan(string $username): string
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT `details` FROM `' . Database::table('audit_log') . "` WHERE `action` = 'user_action' AND `details` LIKE ? ORDER BY `id` DESC LIMIT 1"
		);
		$stmt->execute(['ban_advanced on user #% ' . $username . ' %']);
		return (string) $stmt->fetchColumn();
	}

	public function testTheAnswerSaysWhatWasBlockedAndEnablingTakesItOff(): void
	{
		$known = self::freshUser('httpknown', self::USER_PASSWORD, ['registered_ip' => '2001:db8:5:6::/64']);
		$unknown = self::freshUser('httpunknown');
		$own = self::freshUser('httpathome');
		self::signInAdmin();
		self::storeFile('home.txt', 'home', ['user_id' => $own, 'uploaded_ip' => self::$ip]);
		$everything = ['ban_email' => true, 'ban_name' => true, 'ban_ip' => true];

		$answer = self::accountAction($known, 'ban_advanced', $everything);
		$this->assertSame([
			['type' => 'email', 'value' => 'httpknown@example.test'],
			['type' => 'username', 'value' => 'httpknown'],
			['type' => 'ip', 'value' => '2001:db8:5:6::/64'],
		], $answer['applied']);
		$this->assertSame([], $answer['skipped']);
		$this->assertTrue(BanRepository::isBanned('ip', '2001:db8:5:6::99'));

		$this->assertSame([['type' => 'ip', 'why' => 'unknown']], self::accountAction($unknown, 'ban_advanced', ['ban_ip' => true])['skipped']);
		$this->assertSame([['type' => 'ip', 'why' => 'own']], self::accountAction($own, 'ban_advanced', ['ban_ip' => true])['skipped']);
		$this->assertSame(3, self::bans());
		$this->assertTrue(BanRepository::add('ip', '203.0.113.50', null, 'someone else'));

		$lifted = self::accountAction($known, 'activate')['lifted'];
		$this->assertCount(3, $lifted);
		$this->assertSame(1, self::bans(), 'only what came with this account');
		$this->assertSame(1, (int) Database::getUserById($known)['is_active']);
	}

	public function testAnActivationLinkDoesNotUndoABlock(): void
	{
		self::setting('user_activation_mode', 'email');
		self::setting('email_resend_cooldown', '0');
		$register = static function (string $name): array {
			self::freshSession();
			return self::postJson('/api.php?action=user_register', [
				'username' => $name, 'email' => $name . '@example.net', 'password' => self::USER_PASSWORD, 'password_confirm' => self::USER_PASSWORD,
			]);
		};
		$this->assertTrue($register('httpspammer')['success'] ?? false);
		$first = (int) Database::getUserByEmailOrUsername('httpspammer')['id'];
		$link = html_entity_decode((string) (self::lastMail('httpspammer@example.net')['html_body'] ?? ''), ENT_QUOTES);
		$this->assertSame(1, preg_match('/action=verify_email&token=([a-f0-9]{64})/', $link, $token));

		self::signInAdmin();
		$this->assertTrue(self::accountAction($first, 'ban_advanced', [])['success'] ?? false);
		self::freshSession();
		self::request('GET', '/api.php?action=verify_email&token=' . $token[1]);
		$this->assertSame(0, (int) Database::getUserById($first)['is_active']);

		self::signInAdmin();
		$this->assertTrue(self::accountAction($first, 'activate')['success'] ?? false);
		$this->assertTrue(self::accountAction($first, 'deactivate')['success'] ?? false);
		self::freshSession();
		$refused = self::signIn('httpspammer');
		$this->assertFalse($refused['success'] ?? true);
		$this->assertArrayNotHasKey('inactive', $refused);
		$this->assertFalse(AccountRegistration::resendActivation('httpspammer@example.net')['success']);
		$this->assertSame(1, self::mailCount('httpspammer@example.net'));
	}

	public function testTheAuditLogKeepsTheNameOfWhatIsGone(): void
	{
		$id = self::freshUser('httpgone');
		self::signInAdmin();
		$group = self::postJson('/api.php?action=admin_group_save', ['name' => 'Short lived', 'permissions' => []]);
		$this->assertTrue($group['success'] ?? false, json_encode($group));
		$this->assertTrue(self::postJson('/api.php?action=admin_group_delete', ['id' => $group['id']])['success'] ?? false);
		$this->assertSame('group #' . $group['id'] . ' Short lived', self::lastAudit('group_deleted'));
		$this->assertTrue(self::accountAction($id, 'delete')['success'] ?? false);
		$this->assertSame("delete on user #$id httpgone", self::lastAudit('user_action'));
	}
}
