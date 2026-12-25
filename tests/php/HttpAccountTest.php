<?php

require_once PROJECT_ROOT . '/src/includes/Totp.php';

final class HttpAccountTest extends HttpTestCase
{
	/** @return list<string> */
	private static function notices(int $userId): array
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT `type` FROM `' . Database::table('notifications') . '` WHERE `user_id` = ? ORDER BY `id`'
		);
		$stmt->execute([$userId]);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	private static function audited(string $action, ?int $userId): int
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT COUNT(*) FROM `' . Database::table('audit_log') . '` WHERE `action` = ? AND `user_id` <=> ?'
		);
		$stmt->execute([$action, $userId]);
		return (int) $stmt->fetchColumn();
	}

	private static function muteEverything(int $userId): void
	{
		$answer = self::postJson('/api.php?action=notification_prefs_save', [
			'prefs' => array_fill_keys(array_keys(Notifications::TYPES), ['app' => false, 'mail' => false]),
		]);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
		NotificationRepository::warmPrefs([$userId]);
	}

	private static function linkFrom(string $address): string
	{
		$body = html_entity_decode((string) (self::lastMail($address)['html_body'] ?? ''), ENT_QUOTES);
		self::assertSame(1, preg_match('#href=[\'"]' . preg_quote(self::$base, '#') . '(/api\.php\?action=user_verify_email_change&token=[a-f0-9]{64})#', $body, $match), $body);
		return $match[1];
	}

	private static function answerLink(string $link, string $answer): array
	{
		$page = self::request('GET', $link);
		self::assertSame(200, $page['status'], $page['body']);
		self::assertSame(1, preg_match('/name="nonce" value="([a-f0-9]{64})"/', $page['body'], $match));
		parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
		return self::request('POST', '/api.php?action=user_verify_email_change', http_build_query([
			'token' => $query['token'], 'nonce' => $match[1], 'answer' => $answer,
		]), ['Content-Type: application/x-www-form-urlencoded']);
	}

	private static function askForAddress(string $address): void
	{
		$answer = self::postJson('/api.php?action=user_request_email_change', [
			'new_email' => $address,
			'password' => self::USER_PASSWORD,
		]);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
	}

	public function testOnlyAPressOfTheButtonMovesAnAccountToAnotherAddress(): void
	{
		self::setting('notification_defaults', '');
		$id = self::signInFresh('httpmove');
		$owner = self::$cookies;
		self::askForAddress('moved+tag@example.net');
		$stage = static fn(): ?string => Database::getUserById($id)['email_change_stage'];
		$first = self::linkFrom('httpmove@example.test');
		$this->assertStringContainsString('60', (string) self::lastMail('httpmove@example.test')['html_body'], 'the link says how long it lives');

		self::$cookies = [];
		$scanner = self::request('GET', $first . '&lang=en');
		$this->assertSame('old', $stage(), 'a program that opens links decides nothing');
		$this->assertStringContainsString('moved+tag@example.net', $scanner['body']);
		$this->assertStringContainsString('no-store', $scanner['fields']['cache-control'] ?? '');
		parse_str((string) parse_url($first, PHP_URL_QUERY), $query);
		$forged = self::request('POST', '/api.php?action=user_verify_email_change', http_build_query([
			'token' => $query['token'], 'nonce' => str_repeat('0', 64), 'answer' => 'yes',
		]), ['Content-Type: application/x-www-form-urlencoded']);
		$this->assertSame(403, $forged['status']);
		$this->assertSame('old', $stage());

		$this->assertSame(200, self::answerLink($first, 'yes')['status']);
		$this->assertSame('new', $stage());
		$this->assertSame(410, self::request('GET', $first)['status'], 'the first link is used up');

		self::$cookies = $owner;
		$done = self::answerLink(self::linkFrom('moved+tag@example.net'), 'yes');
		$this->assertSame(200, $done['status']);
		$this->assertSame('moved+tag@example.net', Database::getUserById($id)['email']);
		$this->assertSame(200, self::getJson('/api.php?action=user_stats')['status'], 'this browser stays signed in');
		$this->assertSame(1, self::audited('email_changed', $id));
		$this->assertSame(['security.email'], self::notices($id));
		$this->assertSame(1, self::mailCount('httpmove@example.test') - 1, 'one message about the change to the old address');
		$this->assertSame(1, self::mailCount('moved+tag@example.net') - 1, 'and one to the new');
	}

	private static function moveFor(int $userId, string $email): array
	{
		return self::postJson('/api.php?action=admin_user_change_email&lang=en', ['user_id' => $userId, 'email' => $email]);
	}

	public function testAnAdministratorMovesAnAccountOnceItsNewMailboxAgrees(): void
	{
		self::setting('notification_defaults', '');
		$id = self::signInFresh('httplostbox', ['last_email_change_at' => time(), 'language' => 'es']);
		$session = self::$cookies;
		Database::createApiKey($id, hash('sha256', 'x'), 'fh_x', 'script');
		self::signInAdmin();
		$admin = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		$logged = self::audited('user_email_change_started', $admin);
		$asked = self::moveFor($id, ' found@example.net ');
		$this->assertTrue($asked['success'], json_encode($asked));
		$this->assertStringContainsString('found@example.net', $asked['message']);
		$this->assertSame('httplostbox@example.test', Database::getUserById($id)['email'], 'nothing has changed yet');
		$listed = array_column(self::getJson('/api.php?action=admin_users&search=httplostbox')['users'], null, 'username')['httplostbox'];
		$this->assertSame('found@example.net', $listed['pending_email']);
		$this->assertSame($logged + 1, self::audited('user_email_change_started', $admin));

		$notice = self::lastMail('httplostbox@example.test');
		$this->assertStringContainsString('found@example.net', $notice['html_body']);
		$this->assertStringNotContainsString('token=', $notice['html_body'], 'the old mailbox cannot confirm it');
		$letter = self::lastMail('found@example.net');
		$this->assertStringContainsString('El administrador', $letter['html_body'], 'in the language of the account');
		$this->assertStringContainsString('<strong>24</strong>', $letter['html_body']);

		self::$cookies = [];
		$this->assertSame(200, self::answerLink(self::linkFrom('found@example.net'), 'yes')['status']);
		$this->assertSame('found@example.net', Database::getUserById($id)['email']);
		$this->assertSame(0, Database::countUserApiKeys($id));
		self::$cookies = $session;
		$this->assertSame(401, self::getJson('/api.php?action=user_stats')['status'], 'whoever was signed in is not any more');
		$this->assertStringContainsString('found@example.net', self::lastMail('httplostbox@example.test')['html_body']);
	}

	public function testWhoMayMoveWhoseAccount(): void
	{
		$owner = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		$second = self::freshUser('httpsecondadmin', self::USER_PASSWORD, ['role' => 'admin']);
		$third = self::freshUser('httpthirdadmin', self::USER_PASSWORD, ['role' => 'admin']);
		$user = self::freshUser('httpplainuser');
		$this->assertTrue(self::signIn('httpsecondadmin')['success']);
		$refused = static fn(int $id, string $email = 'taken.over@example.net'): string => (string) (self::moveFor($id, $email)['error'] ?? '');
		$only = self::english('api.admin_email_owner_only');
		$this->assertSame([$only, $only, self::english('api.email_change_own')], [$refused($owner), $refused($third), $refused($second)]);
		$this->assertSame([self::english('api.email_taken'), self::english('api.bad_email'), self::english('api.user_not_found')], [
			$refused($user, 'httpthirdadmin@example.test'), $refused($user, 'no address'), $refused(999999),
		]);
		self::insertRow('blacklists', ['type' => 'email', 'value' => 'banned@example.net', 'created_at' => time()]);
		$this->assertSame(self::english('api.email_blocked'), $refused($user, 'banned@example.net'));
		$this->assertSame(0, self::mailCount('taken.over@example.net') + self::mailCount('banned@example.net'));
		$this->assertTrue(self::moveFor($user, 'plain@example.net')['success']);

		self::signInAdmin();
		$this->assertTrue(self::moveFor($third, 'third@example.net')['success'], 'the owner of the installation may');
		self::signInFresh('httpnoadmin');
		$this->assertSame(403, self::moveFor($user, 'mine@example.net')['status']);
	}

	public function testNoThisWasNotMeCancelsTheChange(): void
	{
		$id = self::signInFresh('httprefuse');
		self::askForAddress('refused@example.net');
		self::$cookies = [];
		$link = self::linkFrom('httprefuse@example.test');
		$answer = self::answerLink($link . '&lang=en', 'no');
		$this->assertSame(200, $answer['status']);
		$user = Database::getUserById($id);
		$this->assertNull($user['pending_email']);
		$this->assertSame('httprefuse@example.test', $user['email']);
		$this->assertSame(410, self::request('GET', $link)['status']);
		$this->assertSame(1, self::audited('email_change_refused', $id));
	}

	public function testANewPasswordStopsAnAddressChangeThatWasUnderWay(): void
	{
		$id = self::signInFresh('httphalfway');
		self::askForAddress('thief@example.net');
		$this->assertSame(200, self::answerLink(self::linkFrom('httphalfway@example.test'), 'yes')['status']);
		$second = self::linkFrom('thief@example.net');
		$this->assertTrue(self::postJson('/api.php?action=user_change_password', [
			'current_password' => self::USER_PASSWORD,
			'new_password' => 'After1Pass!',
		])['success'] ?? false);
		$this->assertSame(410, self::request('GET', $second)['status']);
		$this->assertSame('httphalfway@example.test', Database::getUserById($id)['email']);
	}

	public function testTheAccountTabSaysWhichMailboxToOpen(): void
	{
		$id = self::signInFresh('httpinbox', ['language' => 'en']);
		self::askForAddress('second@example.net');
		$tab = static fn(): string => html_entity_decode(self::request('GET', '/panel.php?tab=user&lang=en')['body'], ENT_QUOTES);
		$this->assertStringContainsString(self::english('panel.acct.check_inbox_old'), $tab());
		Database::getInstance()->exec('UPDATE `' . Database::table('users') . "` SET `email_change_stage` = 'new' WHERE `id` = " . $id);
		$this->assertStringContainsString(self::english('panel.acct.check_inbox'), $tab());
	}

	public function testAPasswordSetFromTheMailedLinkIsAnnouncedAndWrittenDown(): void
	{
		self::setting('notification_defaults', '');
		$id = self::signInFresh('httpreset');
		self::muteEverything($id);
		self::freshSession();
		$this->assertTrue(self::postJson('/api.php?action=recover_password', ['input' => 'httpreset'])['success'] ?? false);
		$body = html_entity_decode((string) (self::lastMail('httpreset@example.test')['html_body'] ?? ''), ENT_QUOTES);
		$this->assertSame(1, preg_match('/[?&]action=reset&token=([a-f0-9]{64})/', $body, $match));
		$reset = static fn(string $password): bool => (bool) (self::postJson('/api.php?action=reset_password_submit', [
			'token' => $match[1],
			'password' => $password,
		])['success'] ?? false);
		$this->assertTrue($reset('After1Pass!'));
		$this->assertFalse($reset('Again1Pass!'), 'the link works once');

		$this->assertTrue(self::signIn('httpreset', 'After1Pass!')['success'] ?? false);
		$this->assertFalse(self::signIn('httpreset')['success'] ?? true);
		$this->assertSame(['security.password'], self::notices($id), 'even with every notification switched off');
		$this->assertSame(2, self::mailCount('httpreset@example.test'));
		$this->assertSame(1, self::audited('password_reset', $id));
	}

	public function testAKeyIsAnnouncedToAnAccountThatMutedItsWarnings(): void
	{
		self::setting('notification_defaults', '');
		$id = self::signInFresh('httpmuted');
		self::muteEverything($id);
		$this->assertTrue(self::postJson('/api.php?action=user_create_api_key', ['label' => 'Planted', 'scopes' => ['upload', 'read']])['success'] ?? false);
		$this->assertSame(['security.api_key'], self::notices($id));
		$this->assertSame(1, self::mailCount('httpmuted@example.test'));
		$prefs = array_column(self::getJson('/api.php?action=notification_prefs')['types'] ?? [], null, 'type');
		$this->assertTrue($prefs['security.api_key']['locked']);
		$this->assertTrue($prefs['security.api_key']['mail']);
		$this->assertFalse($prefs['file.expiring']['locked']);
		$this->assertFalse($prefs['file.expiring']['mail']);
	}

	public function testAPasswordSetByAnAdministratorDoesNotShowTheirAddress(): void
	{
		self::setting('notification_defaults', '');
		$id = self::freshUser('httpadminset');
		self::signInAdmin();
		$this->assertTrue(self::postJson('/api.php?action=admin_update_user', [
			'user_id' => $id,
			'password' => 'Fresh2Pass!',
		])['success'] ?? false);
		$this->assertSame(['security.password_admin'], self::notices($id));
		$mail = self::lastMail('httpadminset@example.test');
		$this->assertIsArray($mail);
		$this->assertStringNotContainsString(self::$ip, $mail['html_body']);
		$this->assertNotSame('', self::$ip);
	}

	public function testTheAccountHolderIsToldAboutTwoFactorChanges(): void
	{
		$id = self::signInFresh('httptwofactor', ['language' => 'en']);
		$setup = self::postJson('/api.php?action=user_2fa_setup', ['password' => self::USER_PASSWORD]);
		$this->assertTrue($setup['success'] ?? false, json_encode($setup));
		$newKey = static fn(): mixed => Database::createApiKey($id, hash('sha256', random_bytes(8)), 'fh_test', 'ShareX');
		$newKey();
		$newKey();
		$confirm = self::postJson('/api.php?action=user_2fa_confirm', ['code' => Totp::codeAt($setup['secret'], time())]);
		$this->assertTrue($confirm['success'] ?? false, json_encode($confirm));
		$this->assertCount(10, $confirm['recovery_codes']);
		$this->assertSame(2, $confirm['revoked_keys'], 'the answer says that the keys are gone');
		$this->assertSame(0, Database::countUserApiKeys($id));
		$codes = self::postJson('/api.php?action=user_2fa_recovery_codes', ['password' => self::USER_PASSWORD]);
		$this->assertSame([true, 0], [$codes['success'] ?? false, $codes['revoked_keys'] ?? null]);
		$newKey();
		$off = self::postJson('/api.php?action=user_2fa_disable', ['password' => self::USER_PASSWORD]);
		$this->assertSame([true, 1], [$off['success'] ?? false, $off['revoked_keys'] ?? null]);
		$this->assertSame(['security.2fa', 'security.2fa', 'security.2fa'], self::notices($id));
		$messages = array_reverse(array_column(self::getJson('/api.php?action=notifications&lang=en')['items'] ?? [], 'message'));
		foreach (['on', 'codes', 'off'] as $i => $variant) {
			$this->assertSame(str_replace(':ip', self::$ip, self::english('notif.msg.security.2fa_' . $variant)), $messages[$i]);
		}
	}

	public function testTurningTheSecondStepOnAndOffAskForThePasswordInTheirOwnWords(): void
	{
		self::signInFresh('httplabels');
		$page = new DOMDocument();
		@$page->loadHTML('<?xml encoding="UTF-8">' . self::request('GET', '/panel.php?tab=user')['body']);
		$find = new DOMXPath($page);
		$labels = [];
		foreach (['twofaSetupPass', 'twofaOffPass'] as $field) {
			$this->assertNotNull($page->getElementById($field));
			$labels[] = trim((string) $find->evaluate('string(//label[@for="' . $field . '"])'));
		}
		$this->assertCount(2, array_unique(array_filter($labels)));
	}

	public function testAWebhookCannotPointIntoTheServer(): void
	{
		$id = self::signInFresh('httphookinside');
		foreach (['http://127.0.0.1/hook', 'http://[::1]/hook', 'http://localhost/hook', 'file:///etc/passwd'] as $url) {
			$answer = self::postJson('/api.php?action=user_create_webhook', ['url' => $url, 'events' => ['upload']]);
			$this->assertFalse($answer['success'] ?? true, $url);
		}
		$this->assertSame(0, Database::countUserWebhooks($id));
	}

	public function testAKeyOrAWebhookNeedsARecentlyTypedPassword(): void
	{
		$userId = self::signInFresh('httpstanding');
		self::ageRecentAuthentication(3600);
		$key = self::postJson('/api.php?action=user_create_api_key', ['label' => 'Laptop', 'scopes' => ['upload', 'read']]);
		$hook = self::postJson('/api.php?action=user_create_webhook', ['url' => 'https://1.1.1.1/hook', 'events' => ['upload']]);
		foreach ([$key, $hook] as $answer) {
			$this->assertSame(403, $answer['status']);
			$this->assertSame('recent_auth_required', $answer['code'] ?? null);
		}
		$this->assertSame(0, Database::countUserApiKeys($userId));
		$this->assertSame(0, Database::countUserWebhooks($userId));
	}

	public function testRecoveryMailUsesRecipientsSavedLanguage(): void
	{
		self::freshUser('httpenglish', self::USER_PASSWORD, ['language' => 'en']);
		self::freshSession();
		$response = self::postJson('/api.php?action=recover_password', ['input' => 'httpenglish']);
		$this->assertSame(200, $response['status']);
		$this->assertTrue($response['success'] ?? false, json_encode($response));

		$mail = self::lastMail('httpenglish@example.test');
		$this->assertIsArray($mail);
		$this->assertSame('Password reset - FileHostTest', $mail['subject']);
		$this->assertStringContainsString('We received a request to reset', $mail['html_body']);
		$this->assertStringNotContainsString('Otrzymaliśmy prośbę', $mail['html_body']);
	}

	public function testRecoveryIsNotResentForTheSameAccountWithinMinutes(): void
	{
		self::freshUser('httprecover');
		self::freshSession();
		$first = self::postJson('/api.php?action=recover_password', ['input' => 'httprecover']);
		$this->assertTrue($first['success'] ?? false, json_encode($first));
		$this->assertSame(1, self::mailCount('httprecover@example.test'));
		$second = self::postJson('/api.php?action=recover_password', ['input' => 'httprecover']);
		$this->assertTrue($second['success'] ?? false, 'the answer looks the same');
		$this->assertSame(1, self::mailCount('httprecover@example.test'), 'but nothing new was queued');
	}

	public function testLanguageLinksDropThePasswordResetToken(): void
	{
		$marker = 'resetmarker' . bin2hex(random_bytes(6));
		$page = self::request('GET', '/index.php?action=reset&token=' . $marker . '&msg=verified&page=2');
		$this->assertSame(200, $page['status']);
		$this->assertStringNotContainsString($marker, $page['body'], 'the token is printed nowhere, language links included');
		preg_match_all('/<a href="([^"]*)"\s+class="lang-opt/', $page['body'], $links);
		$this->assertNotEmpty($links[1], 'the header offers the language switch');
		foreach ($links[1] as $href) {
			$query = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
			$this->assertDoesNotMatchRegularExpression('/action=|msg=/', $query);
			$this->assertStringContainsString('page=2', $query, 'ordinary parameters still follow the switch');
		}
	}

	public function testChangingThePasswordKeepsThisBrowserSignedIn(): void
	{
		self::signInFresh('httppwchange');
		$changed = self::postJson('/api.php?action=user_change_password', [
			'current_password' => self::USER_PASSWORD,
			'new_password' => 'After1Pass!',
		]);
		$this->assertTrue($changed['success'] ?? false, json_encode($changed));
		$this->assertTrue(self::getJson('/api.php?action=notification_count')['success'] ?? false);
	}

	public function testChangingThePasswordKeepsThisBrowserRemembered(): void
	{
		self::setting('login_remember_enabled', '1');
		$userId = self::freshUser('httpkeepremembered');
		$this->assertTrue(self::signIn('httpkeepremembered', self::USER_PASSWORD, 3600)['success'] ?? false);
		$device = self::$cookies['fh_remember'] ?? '';
		$this->assertNotSame('', $device);

		$changed = self::postJson('/api.php?action=user_change_password', [
			'current_password' => self::USER_PASSWORD,
			'new_password' => 'After1Pass!',
		]);
		$this->assertTrue($changed['success'] ?? false, json_encode($changed));
		$this->assertNotSame($device, self::$cookies['fh_remember'] ?? '', 'a new device token replaces the revoked one');

		$rows = Database::getInstance()->prepare(
			"SELECT `expires_at` FROM `" . Database::table('remember_tokens') . "` WHERE `user_id` = ?"
		);
		$rows->execute([$userId]);
		$expires = $rows->fetchAll(PDO::FETCH_COLUMN);
		$this->assertCount(1, $expires);
		$this->assertLessThanOrEqual(time() + 3600, (int) $expires[0], 'for no longer than the old one had left');

		self::closeBrowser();
		$this->assertTrue(self::getJson('/api.php?action=notification_count')['success'] ?? false);
	}
}
