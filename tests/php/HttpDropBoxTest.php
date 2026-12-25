<?php

final class HttpDropBoxTest extends HttpTestCase
{
	private const BOX = ['title' => 'Wedding photos', 'note' => "All of <b>them</b>\nplease", 'days' => 5, 'megabytes' => 10, 'files' => 3];

	protected static function serverEnvironment(): array
	{
		return self::startCaptchaProvider();
	}

	private static function allow(string $permissions): void
	{
		Database::getInstance()->prepare('UPDATE `' . Database::table('groups') . '` SET `permissions` = ? WHERE `is_default` = 1')->execute([$permissions]);
	}

	protected function tearDown(): void
	{
		self::allow('myfiles.collections');
		parent::tearDown();
	}

	private static function save(array $fields): array
	{
		return self::postJson('/api.php?action=drop_box_save', $fields);
	}

	private static function owner(string $name, array $fields = []): array
	{
		self::allow('myfiles.collections,myfiles.drop_boxes');
		self::signInFresh($name);
		$saved = self::save($fields + self::BOX);
		self::assertTrue($saved['success'], json_encode($saved));
		return $saved['box'];
	}

	private static function page(string $id): array
	{
		return self::request('GET', '/drop.php?id=' . $id);
	}

	public function testABoxIsMadeChangedAndDeletedByItsOwner(): void
	{
		$box = self::owner('boxowner', ['password' => 'a long password']);
		$this->assertSame(['Wedding photos', true, 0, 3, 0, 10 * 1048576, true], [
			$box['name'], $box['open'], $box['files'], $box['maxFiles'], $box['bytes'], $box['maxBytes'], $box['hasPassword'],
		]);
		$this->assertEqualsWithDelta(time() + 5 * 86400, $box['until'], 5);
		$this->assertStringEndsWith('/d/' . $box['id'], $box['url']);
		$this->assertStringContainsString('/c/', $box['collection'], 'its collection waits for the files');

		$changed = self::save(['id' => $box['id'], 'title' => 'Photos', 'note' => '', 'megabytes' => 20, 'clear_password' => true])['box'];
		$this->assertSame(['Photos', '', 20 * 1048576, $box['until'], 3, false], [
			$changed['name'], $changed['note'], $changed['maxBytes'], $changed['until'], $changed['maxFiles'], $changed['hasPassword'],
		], 'what was not sent stays');
		$this->assertFalse(self::save(['id' => $box['id'], 'title' => 'Photos', 'days' => 0])['box']['open']);

		$this->assertCount(1, self::getJson('/api.php?action=drop_boxes')['boxes']);
		$this->assertSame([$box['id']], self::postJson('/api.php?action=drop_boxes_delete', ['ids' => [$box['id']]])['deleted']);
		$this->assertSame([], self::getJson('/api.php?action=drop_boxes')['boxes']);
		$collections = Database::getInstance()->prepare('SELECT COUNT(*) FROM `' . Database::table('collections') . '` WHERE `id` = ?');
		$collections->execute([basename($box['collection'])]);
		$this->assertSame(1, (int) $collections->fetchColumn(), 'the files that have arrived stay together');
	}

	public function testLimitsAndRightsHold(): void
	{
		$box = self::owner('boxlimits');
		foreach ([
			['title' => ' '], ['days' => 0], ['days' => 91], ['days' => 'soon'], ['megabytes' => 0], ['megabytes' => 2049], ['files' => 201], ['password' => 'short'],
		] as $wrong) {
			$this->assertSame(422, self::save($wrong + self::BOX)['status'], json_encode($wrong));
		}
		self::setting('drop_box_count', 1);
		$this->assertStringContainsString('1', self::save(self::BOX)['error']);

		self::signInFresh('boxstranger');
		$this->assertSame(422, self::save(['id' => $box['id'], 'title' => 'Mine now'])['status']);
		$this->assertSame([], self::postJson('/api.php?action=drop_boxes_delete', ['ids' => [$box['id']]])['deleted']);

		self::allow('myfiles.collections');
		self::signInFresh('boxwithout');
		$this->assertSame(403, self::save(self::BOX)['status']);
		$this->assertSame(403, self::getJson('/api.php?action=drop_boxes')['status']);
		$this->assertDoesNotMatchRegularExpression('/id="boxesBody"|href="\?tab=boxes"/', self::request('GET', '/panel.php?tab=boxes')['body']);
		$this->assertSame(410, self::page($box['id'])['status'], 'a group that lost the right takes no files either');
	}

	public function testTheSenderSeesTheBoxAndNothingOfItsOwner(): void
	{
		$box = self::owner('boxsecretname');
		self::freshSession();
		$page = self::page($box['id']);
		$this->assertSame(200, $page['status']);
		$this->assertStringContainsString('Wedding photos</h1>', $page['body']);
		$this->assertStringContainsString("All of &lt;b&gt;them&lt;/b&gt;<br />\nplease", $page['body']);
		$this->assertStringContainsString('content="noindex"', $page['body']);
		foreach (['boxsecretname', basename($box['collection'])] as $secret) {
			$this->assertStringNotContainsString($secret, $page['body']);
		}
		$this->assertSame(404, self::page('nothing0such')['status']);
		Database::getInstance()->prepare('UPDATE `' . Database::table('drop_boxes') . '` SET `expires_at` = ? WHERE `id` = ?')->execute([time() - 1, $box['id']]);
		$this->assertSame(410, self::page($box['id'])['status']);
		$closed = self::postJson('/api.php?action=drop_session', ['box' => $box['id']]);
		$this->assertSame([410, 'drop_box'], [$closed['status'], $closed['code']]);
	}

	public function testASessionOfABoxBelongsToItsOwnerAndKnowsItsRoom(): void
	{
		$box = self::owner('boxsession');
		$owner = (int) Database::getInstance()->query('SELECT `id` FROM `' . Database::table('users') . "` WHERE `username` = 'boxsession'")->fetchColumn();
		self::freshSession();
		$session = self::postJson('/api.php?action=drop_session', ['box' => $box['id']]);
		$this->assertSame([true, 10 * 1048576], [$session['success'], $session['max_size']]);
		$row = Database::getInstance()->prepare('SELECT `user_id`, `drop_box_id` FROM `' . Database::table('upload_tokens') . '` WHERE `token` = ?');
		$row->execute([$session['token']]);
		$this->assertEquals(['user_id' => $owner, 'drop_box_id' => $box['id']], $row->fetch(PDO::FETCH_ASSOC));

		$ask = static fn(int $size): ?array => json_decode(self::request('GET', '/api.php?action=token_info&size=' . $size, null, ['X-Upload-Token: ' . $session['token']])['body'], true)['refused'];
		$this->assertNull($ask(10 * 1048576));
		$this->assertSame('drop_box', $ask(10 * 1048576 + 1)['code']);
		foreach (range(1, 3) as $n) {
			$file = self::storeFile("f$n.txt", 'x', ['user_id' => $owner]);
			self::insertRow('collection_files', ['collection_id' => basename($box['collection']), 'file_id' => $file, 'position' => $n]);
		}
		$this->assertStringContainsString('no more files', $ask(1)['detail']);

		self::insertRow('settings', ['setting_key' => 'drop_box_count', 'setting_value' => '0']);
		self::serverSettingsChanged();
		$this->assertSame(410, self::page($box['id'])['status'], 'switched off for the whole site');
	}

	public function testAPasswordStandsBeforeThePageAndTheSession(): void
	{
		$box = self::owner('boxlocked', ['password' => 'a long password']);
		self::freshSession();
		$this->assertStringNotContainsString('Wedding', self::page($box['id'])['body'], 'not even the title');
		$this->assertTrue(self::postJson('/api.php?action=drop_session', ['box' => $box['id']])['require_password']);

		$unlock = static fn(string $password): array => self::postJson('/api.php?action=drop_unlock', ['box' => $box['id'], 'password' => $password]);
		$this->assertTrue($unlock('wrong password')['wrong_password']);
		$this->assertTrue($unlock('a long password')['success']);
		$this->assertStringContainsString('Wedding photos</h1>', self::page($box['id'])['body']);
		$this->assertTrue(self::postJson('/api.php?action=drop_session', ['box' => $box['id']])['success']);

		Database::getInstance()->prepare('UPDATE `' . Database::table('drop_boxes') . '` SET `password_hash` = ? WHERE `id` = ?')->execute(['another', $box['id']]);
		$this->assertStringNotContainsString('Wedding', self::page($box['id'])['body'], 'a new password asks again');

		self::setting('file_password_attempts', 3);
		for ($i = 0; $i < 3; $i++) {
			$last = $unlock('wrong password');
		}
		$this->assertSame(429, $last['status']);
	}

	public function testWithACaptchaTheSessionNeedsAProof(): void
	{
		$box = self::owner('boxcaptcha');
		self::freshSession();
		self::switchCaptchaOn();
		$this->assertTrue(self::postJson('/api.php?action=drop_session', ['box' => $box['id']])['require_captcha']);
		$proof = (string) self::postJson('/api.php?action=verify_captcha', ['captcha_response' => 'solved'])['token'];
		$this->assertTrue(self::postJson('/api.php?action=drop_session', ['box' => $box['id'], 'captcha_proof' => $proof])['success']);
		$this->assertTrue(self::postJson('/api.php?action=drop_session', ['box' => $box['id'], 'captcha_proof' => $proof])['require_captcha'], 'one proof opens one session');
	}
}
