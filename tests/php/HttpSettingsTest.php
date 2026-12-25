<?php

final class HttpSettingsTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::signInAdmin();
		self::request('GET', '/index.php?lang=en');
	}

	private static function path(string $tab): string
	{
		return '/panel.php?tab=settings&stab=' . $tab;
	}

	/** @return array<string, string> */
	private static function openTab(string $tab): array
	{
		$page = new DOMDocument();
		@$page->loadHTML('<?xml encoding="utf-8"?>' . self::request('GET', self::path($tab))['body']);
		$xpath = new DOMXPath($page);
		$fields = [];
		foreach ($xpath->query('//form[@id="settingsForm"]//*[@name]') as $field) {
			$name = $field->getAttribute('name');
			if ($field->nodeName === 'select') {
				$chosen = $xpath->query('.//option[@selected]', $field);
				self::assertLessThanOrEqual(1, $chosen->length, $name . ' has one chosen option');
				$fields[$name] = ($chosen->item(0) ?? $xpath->query('.//option', $field)->item(0))->getAttribute('value');
			} elseif ($field->getAttribute('type') !== 'checkbox') {
				$fields[$name] = $field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value');
			} elseif ($field->hasAttribute('checked')) {
				$fields[$name] = 'on';
			}
		}
		self::assertSame($tab, $fields['setting_group'] ?? '');
		return $fields;
	}

	/** @param array<string, string> $fields */
	private static function save(string $tab, array $fields): string
	{
		return self::postForm(self::path($tab), ['action' => 'save_settings', 'setting_group' => $tab] + $fields)['body'];
	}

	private static function stored(string $key): string
	{
		Database::invalidateSettingsCache();
		return (string) Database::getSetting($key);
	}

	private static function said(string $body, string $kind): string
	{
		return preg_match('#<div class="alert alert-' . $kind . '"[^>]*><i[^>]*></i>\s*(.*?)</div>#s', $body, $match) === 1
			? html_entity_decode($match[1], ENT_QUOTES)
			: '';
	}

	public function testATabSavedUntouchedChangesNothing(): void
	{
		require_once PROJECT_ROOT . '/src/includes/SettingsForm.php';
		$known = ['_csrf', 'action', 'setting_group', 'settings_state', 'uploads_path', 'smtp_pass', 'safe_browsing_key'];
		foreach (CaptchaService::providers() as $provider) {
			$known[] = CaptchaService::secretKeySetting($provider);
		}
		self::setting('email_from', 'post@other-domain.example');
		self::setting('blocked_extensions', implode(',', ['exe', ...Database::ACTIVE_DOCUMENT_EXTENSIONS]));
		foreach (['general', 'site', 'storage', 'security', 'email'] as $tab) {
			$form = self::openTab($tab);
			$ours = array_keys(SettingsForm::defaults($tab));
			$unknown = array_filter(
				array_diff(array_keys($form), $known, $ours),
				static fn(string $name): bool => !str_ends_with($name, '_unit')
			);
			$this->assertSame([], array_values($unknown), $tab . ' has a field that is never stored');
			$before = array_intersect_key(Database::getAllSettings(), array_flip($ours));
			$this->assertSame('Settings saved successfully', self::said(self::save($tab, $form), 'success'), $tab);
			Database::invalidateSettingsCache();
			$this->assertSame($before, array_intersect_key(Database::getAllSettings(), $before), $tab);
		}
		$this->assertSame('post@other-domain.example', self::stored('email_from'));
	}

	public function testAnEmptiedNumberKeepsItsValueAndIsNamed(): void
	{
		foreach ([
			['security', 'panel_reauth_minutes', '45', 'Panel password window'],
			['storage', 'storage_grace_days', '21', 'Grace period for accounts over a limit (days)'],
			['general', 'audit_retention_days', '77', null],
		] as [$tab, $key, $value, $label]) {
			self::setting($key, $value);
			$form = self::openTab($tab);
			$this->assertSame($value, $form[$key]);
			$message = self::said(self::save($tab, [$key => ''] + $form), 'success');
			$this->assertStringContainsString('keep their old value', $message);
			if ($label !== null) {
				$this->assertStringContainsString($label, $message);
			}
			$this->assertSame($value, self::stored($key));
			$this->assertSame('Settings saved successfully', self::said(self::save($tab, [$key => '0'] + self::openTab($tab)), 'success'));
			$this->assertSame('0', self::stored($key), 'a typed zero is meant');
		}
	}

	public function testAnUnknownSubTabOpensTheFirstOne(): void
	{
		foreach (['nothing', '..%2Fviews_users', 'general&stab[]=x'] as $asked) {
			$body = self::request('GET', self::path($asked))['body'];
			$this->assertStringContainsString('name="setting_group" value="general"', $body, $asked);
			$this->assertStringContainsString('name="app_name"', $body, $asked);
		}
	}

	public function testANumberOutOfRangeIsNamedWithWhatWasSaved(): void
	{
		$message = self::said(self::save('security', ['recaptcha_token_lifetime' => '3000', 'panel_reauth_minutes' => '3'] + self::openTab('security')), 'success');
		$this->assertStringContainsString(self::english('panel.set.token_lifetime') . ' (1440)', $message);
		$this->assertMatchesRegularExpression('/\(5\)/', $message);
		$this->assertSame(['1440', '5'], [self::stored('recaptcha_token_lifetime'), self::stored('panel_reauth_minutes')]);
	}

	public function testSavingAnswersWithARedirectAndSpeaksOnce(): void
	{
		$sent = http_build_query(['action' => 'save_settings', '_csrf' => self::$csrf, 'app_name' => 'Renamed'] + self::openTab('general'));
		$answer = self::request('POST', self::path('general'), $sent, ['Content-Type: application/x-www-form-urlencoded'], false);
		$this->assertSame(303, $answer['status']);
		$page = self::request('GET', self::path('general'))['body'];
		$this->assertSame('Settings saved successfully', self::said($page, 'success'));
		$this->assertStringContainsString('<title>', $page);
		$this->assertStringContainsString('Renamed</title>', $page, 'the page is already drawn with the new name');
		$this->assertSame('', self::said(self::request('GET', self::path('general'))['body'], 'success'));
	}

	public function testAnOlderTabCannotUndoWhatANewerOneSaved(): void
	{
		$older = self::openTab('security');
		$newer = ['reg_ip_limit' => '4'] + self::openTab('security');
		$this->assertNotSame('', self::said(self::save('security', $newer), 'success'));

		$page = self::save('security', ['recovery_attempts_limit' => '9'] + $older);
		$this->assertStringContainsString('changed in the meantime', self::said($page, 'error'));
		$this->assertStringContainsString('name="recovery_attempts_limit" value="9"', $page, 'what was typed is still there');
		$this->assertSame(['4', '5'], [self::stored('reg_ip_limit'), (string) (Database::getSetting('recovery_attempts_limit', 5))]);

		preg_match('/name="settings_state" value="([a-f0-9]{64})"/', $page, $state);
		$this->assertNotSame('', self::said(self::save('security', ['recovery_attempts_limit' => '9', 'settings_state' => $state[1]] + $older), 'success'), 'saving again replaces it');
		$this->assertSame('9', self::stored('recovery_attempts_limit'));
	}

	public function testATabFromBeforeTheUpgradeSavesNothing(): void
	{
		self::setting('previews_by_server', '1');
		self::setting('trash_for_users', '1');
		$form = ['settings_state' => null, 'auto_delete_days' => '77'] + self::openTab('storage');
		unset($form['previews_by_server'], $form['trash_for_users']);
		$page = self::save('storage', $form);
		$this->assertStringContainsString(self::english('panel.ctl.form_older'), html_entity_decode(self::said($page, 'error')));
		$this->assertSame(['1', '1'], [self::stored('previews_by_server'), self::stored('trash_for_users')], 'it knows nothing of them');
		$this->assertStringNotContainsString('value="77"', $page, 'the page shows what is stored');
	}

	public function testARefusalByTheDatabaseSavesNothingAndSaysSo(): void
	{
		$form = self::openTab('general');
		self::setting('maintenance_message', 'before');
		$pdo = Database::getInstance();
		$pdo->exec('CREATE TRIGGER fh_refuse BEFORE UPDATE ON `' . Database::table('settings') . "` FOR EACH ROW
			IF NEW.setting_key = 'maintenance_message' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF");
		try {
			$page = self::save('general', ['app_name' => 'Half saved', 'maintenance_message' => 'after', 'settings_state' => self::openTab('general')['settings_state']] + $form);
		} finally {
			$pdo->exec('DROP TRIGGER fh_refuse');
		}
		$this->assertStringContainsString('the database refused', self::said($page, 'error'));
		$this->assertSame('', self::said($page, 'success'));
		$this->assertNotSame('Half saved', self::stored('app_name'));
		$this->assertSame('before', self::stored('maintenance_message'));
	}

	public function testARefusedFormComesBackAsItWasTypedWithoutTheSecrets(): void
	{
		$form = self::openTab('storage');
		$page = self::save('storage', [
			'max_upload_folder_mb' => '100', 'upload_folder_unit' => 'MB', 'system_max_file_size_mb' => '10', 'system_max_unit' => 'GB',
			'blocked_extensions' => 'exe, zzz', 'auto_delete_days' => '77',
		] + $form);
		$this->assertNotSame('', self::said($page, 'error'));
		$this->assertStringContainsString('exe,zzz', $page);
		$this->assertStringContainsString('name="auto_delete_days" value="77"', $page);
		$this->assertStringNotContainsString('zzz', self::stored('blocked_extensions'));

		$page = self::save('email', ['email_from' => 'nobody', 'smtp_user' => 'typed-user', 'smtp_pass' => 'typed-secret'] + self::openTab('email'));
		$this->assertStringContainsString('sender address', self::said($page, 'error'));
		$this->assertStringContainsString('typed-user', $page);
		$this->assertStringNotContainsString('typed-secret', $page);
		$this->assertSame('', (string) Database::getSecretSetting('smtp_pass', ''));
	}

	public function testTheListOfBlockedExtensionsMayBeWrittenInAnyWay(): void
	{
		$expected = implode(',', ['php', 'exe', 'sh', ...Database::ACTIVE_DOCUMENT_EXTENSIONS]);
		foreach (["php\nexe\r\nsh", 'php exe sh', 'php;exe;sh', '*.php, *.exe, .sh', 'PHP,exe,,sh,php'] as $typed) {
			$message = self::said(self::save('storage', ['blocked_extensions' => $typed] + self::openTab('storage')), 'success');
			$this->assertSame($expected, self::stored('blocked_extensions'), $typed);
			$this->assertStringNotContainsString('were not saved', $message);
		}
		$message = self::said(self::save('storage', ['blocked_extensions' => 'php tar.gz c++'] + self::openTab('storage')), 'success');
		$this->assertStringContainsString('were not saved: tar.gz, c++', $message);
		$this->assertSame(implode(',', ['php', ...Database::ACTIVE_DOCUMENT_EXTENSIONS]), self::stored('blocked_extensions'));
	}

	public function testACaptchaWithoutBothKeysIsNotSwitchedOn(): void
	{
		$on = ['recaptcha_enabled' => 'on', 'captcha_provider' => 'hcaptcha'] + self::openTab('security');
		foreach ([[], ['hcaptcha_site_key' => 'site'], ['hcaptcha_secret_key' => 'secret']] as $keys) {
			$page = self::save('security', $keys + $on);
			$this->assertStringContainsString('hCaptcha does not have both keys', self::said($page, 'error'));
			$this->assertNotSame('1', self::stored('recaptcha_enabled'));
			$this->assertSame('', (string) Database::getSecretSetting('hcaptcha_secret_key', ''), 'a refused form keeps no secret either');
		}
		$page = self::save('security', ['hcaptcha_site_key' => 'site', 'hcaptcha_secret_key' => 'secret'] + $on);
		$this->assertNotSame('', self::said($page, 'success'));
		$this->assertSame('1', self::stored('recaptcha_enabled'));
		$this->assertStringNotContainsString('hCaptcha does not have both keys', $page);

		self::setting('hcaptcha_secret_key', '');
		foreach ([self::path('security'), '/panel.php?tab=dashboard'] as $path) {
			$this->assertStringContainsString('hCaptcha does not have both keys', html_entity_decode(self::request('GET', $path)['body']), $path);
		}
	}

	public function testTheKeyForGoogleStaysSecretAndAnEmptyFieldKeepsIt(): void
	{
		self::setting('safe_browsing_key', '');
		self::setting('safe_browsing_state', '{"checked_at":5,"threats":[],"error":"API key not valid."}');
		$form = self::openTab('security');
		self::save('security', ['safe_browsing_key' => ' AIza-secret-key '] + $form);
		$this->assertStringNotContainsString('AIza', self::stored('safe_browsing_key'), 'encrypted');
		$this->assertSame('AIza-secret-key', Database::getSecretSetting('safe_browsing_key'));
		$this->assertSame('', self::stored('safe_browsing_state'), 'what was said about the old key is forgotten');
		$this->assertStringNotContainsString('AIza-secret-key', self::request('GET', '/panel.php?tab=settings&stab=security')['body']);
		self::save('security', self::openTab('security'));
		$this->assertSame('AIza-secret-key', Database::getSecretSetting('safe_browsing_key'));
		$this->assertSame('1', self::stored('safe_browsing_enabled'));
	}

	/** @return list<array<string, mixed>> */
	private static function history(): array
	{
		return self::getJson('/api.php?action=admin_settings_history')['rows'];
	}

	/** @return array<string, mixed> */
	private static function undo(int $id, bool $confirmed = false): array
	{
		return self::postJson('/api.php?action=admin_settings_undo', ['id' => $id, 'impact_confirmed' => $confirmed]);
	}

	public function testASaveIsRememberedAndTakenBackTheWayItWasMade(): void
	{
		foreach (['registration_enabled' => '1', 'user_activation_mode' => 'auto', 'session_idle_hours' => '8'] as $key => $value) {
			self::setting($key, $value);
		}
		self::save('security', self::openTab('security'));
		self::emptyTables('settings_history');
		self::save('security', self::openTab('security'));
		$this->assertSame([], self::history(), 'a form saved untouched is no change');

		$form = self::openTab('security');
		unset($form['registration_enabled']);
		self::save('security', ['user_activation_mode' => 'email', 'session_idle_hours' => '4', 'safe_browsing_key' => 'AIza-secret-key'] + $form);
		[$entry] = self::history();
		$this->assertSame(['httpadmin', self::english('panel.set.security')], [$entry['who'], $entry['where']]);
		$this->assertEquals([
			['label' => self::english('panel.set.session_idle'), 'before' => '8', 'after' => '4'],
			['label' => self::english('panel.set.registration'), 'before' => 'on', 'after' => 'off'],
			['label' => self::english('panel.set.activation_mode'), 'before' => self::english('panel.set.activation_auto'), 'after' => self::english('panel.set.activation_email')],
			['label' => self::english('panel.set.safe_browsing_key')],
		], $entry['changes']);

		self::setting('session_idle_hours', '8');
		$this->assertCount(2, self::history()[0]['undo'], 'what somebody has put right already is left out');
		$this->assertTrue(self::undo($entry['id'])['success']);
		$this->assertSame(['1', 'auto', '8'], array_map(self::stored(...), [
			'registration_enabled', 'user_activation_mode', 'session_idle_hours',
		]));
		$this->assertSame('AIza-secret-key', Database::getSecretSetting('safe_browsing_key'), 'a key stays');
		[$undone, $first] = self::history();
		$this->assertSame([$entry['at'], []], [$undone['undoes'], $first['undo']]);
		$this->assertSame(self::english('panel.hist.nothing'), self::undo($entry['id'])['error']);
		$this->assertTrue(self::undo($undone['id'])['success'], 'an undo can be undone');
		$this->assertSame('email', self::stored('user_activation_mode'));
		self::undo(self::history()[0]['id']);
	}

	public function testTakingBackASaveThatDeletesFilesAsksFirst(): void
	{
		self::setting('auto_delete_days', '10');
		self::save('storage', ['auto_delete_days' => '0'] + self::openTab('storage'));
		$this->assertSame('0', self::stored('auto_delete_days'));
		$id = self::storeFile('old.txt', 'x', ['uploaded_at' => time() - 40 * 86400]);
		[$entry] = self::history();
		$refused = self::undo($entry['id']);
		$this->assertSame([false, '0'], [$refused['success'], self::stored('auto_delete_days')]);
		$this->assertNotSame('', $refused['confirm']['text']);
		$this->assertTrue(self::undo($entry['id'], true)['success']);
		$this->assertSame('10', self::stored('auto_delete_days'));
		self::setting('auto_delete_days', '0');
		Database::getInstance()->prepare('DELETE FROM `' . Database::table('files') . '` WHERE `id` = ?')->execute([$id]);
	}

	public function testTheSettingsOfAdsAndPremiumAreRememberedToo(): void
	{
		self::setting('ads_warn_days', '3');
		self::setting('premium_title', 'Before');
		$this->assertTrue(self::postJson('/api.php?action=admin_ads_settings', ['ads_warn_days' => '9'])['success']);
		$this->assertTrue(self::postJson('/api.php?action=admin_premium_settings', ['premium_title' => 'After'])['success']);
		[$premium, $ads] = self::history();
		$this->assertSame([['label' => self::english('panel.prem.page_title'), 'before' => 'Before', 'after' => 'After']], $premium['changes']);
		$this->assertTrue(self::undo($premium['id'])['success']);
		$this->assertTrue(self::undo($ads['id'])['success']);
		$this->assertSame(['3', 'Before'], [self::stored('ads_warn_days'), self::stored('premium_title')]);
	}

	public function testTheHistoryNamesEachFieldAsItsFormDoes(): void
	{
		require_once PROJECT_ROOT . '/src/includes/SettingsForm.php';
		$checked = 0;
		foreach (['general', 'site', 'storage', 'security', 'email'] as $tab) {
			$page = new DOMDocument();
			@$page->loadHTML('<?xml encoding="utf-8"?>' . self::request('GET', self::path($tab))['body']);
			$xpath = new DOMXPath($page);
			$fields = (new ReflectionMethod(SettingsForm::class, 'fields'))->invoke(null, $tab);
			foreach ($fields as $key => $field) {
				$label = self::english($field[['switch' => 2, 'choice' => 3, 'text' => 3][$field[0]] ?? 4]);
				$around = $xpath->query('//form[@id="settingsForm"]//*[@name="' . $key . '"]/ancestor::*[contains(@class, "form-group")][1]')->item(0);
				$this->assertNotNull($around, $key);
				$this->assertStringContainsStringIgnoringCase($label, preg_replace('/\s+/', ' ', $around->textContent), $key);
				$checked++;
			}
		}
		$this->assertGreaterThan(70, $checked);
	}

	public function testMailNeedsAUsableSenderAndServer(): void
	{
		self::setting('email_from', 'post@example.test');
		foreach (['', 'jan kowalski@example.test', 'noreply@localhost:8080'] as $address) {
			$page = self::save('email', ['email_from' => $address] + self::openTab('email'));
			$this->assertStringContainsString('sender address', self::said($page, 'error'), $address);
			$this->assertSame('post@example.test', self::stored('email_from'));
		}
		$page = self::save('email', ['email_method' => 'smtp', 'smtp_host' => ''] + self::openTab('email'));
		$this->assertStringContainsString('SMTP server address', self::said($page, 'error'));
		$this->assertNotSame('smtp', self::stored('email_method'));
	}

	public function testMailEncryptionIsOnUnlessItWasSwitchedOff(): void
	{
		Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` = 'smtp_encryption'");
		self::serverSettingsChanged();
		$form = self::openTab('email');
		$this->assertSame('tls', $form['smtp_encryption']);
		self::save('email', $form);
		$this->assertSame('tls', self::stored('smtp_encryption'));
		self::setting('smtp_encryption', '');
		$this->assertSame('', self::openTab('email')['smtp_encryption']);
	}

	public function testSecretsOfAnotherKeyAreNamedInThePanel(): void
	{
		$foreign = 'enc:v1:' . base64_encode(random_bytes(60));
		self::setting('smtp_pass', $foreign);
		self::setting('turnstile_secret_key', $foreign);
		foreach (['/panel.php?tab=dashboard', self::path('general'), self::path('premium')] as $path) {
			$body = html_entity_decode(self::request('GET', $path)['body']);
			$this->assertStringContainsString(self::english('panel.set.smtp_pass') . ', Cloudflare Turnstile (' . self::english('panel.set.secret_key') . ')', $body, $path);
			$this->assertStringNotContainsString($foreign, $body);
		}
	}

	public function testPremiumAndAdsArriveFilledIn(): void
	{
		Database::setSettings([
			'premium_enabled' => '1', 'premium_title' => 'Our "prices"', 'premium_intro' => "Line <1>\nLine 2", 'invoice_seller' => 'Company X',
			'ads_enabled' => '1', 'ads_txt_content' => 'google.com, pub-1, DIRECT', 'ads_zones_disabled' => 'index_top', 'ads_max_banner_kb' => '2048',
			'ads_consent_mode' => 'google', 'ads_grace_days' => '33',
		]);
		self::serverSettingsChanged();
		$premium = self::request('GET', self::path('premium'))['body'];
		$this->assertStringContainsString('id="premEnabled" checked', $premium);
		$this->assertStringContainsString('value="Our &quot;prices&quot;"', $premium);
		$this->assertStringContainsString("Line &lt;1&gt;\nLine 2</textarea>", $premium);
		$ads = self::request('GET', self::path('ads'))['body'];
		foreach (['id="adsEnabled" checked', 'google.com, pub-1, DIRECT</textarea>', 'Company X</textarea>', 'id="adsGraceDays" value="33"', 'id="adsMaxBanner" value="2"'] as $part) {
			$this->assertStringContainsString($part, $ads);
		}
		$this->assertMatchesRegularExpression('/<option value="google" selected>/', $ads);
		$this->assertStringNotContainsString('id="adsSellingEnabled" checked', $ads);
	}

	public function testAnEmptiedNumberOfTheAdsKeepsItsValue(): void
	{
		self::setting('ads_grace_days', '33');
		self::setting('invoice_buyer_years', '10');
		$premium = self::postJson('/api.php?action=admin_premium_settings', ['invoice_buyer_years' => '']);
		$this->assertSame(['10', '10'], [self::stored('invoice_buyer_years'), $premium['settings']['invoice_buyer_years'] ?? null]);
		$this->assertStringContainsString('keep their old value', $premium['notes']);
		$saved = self::postJson('/api.php?action=admin_ads_settings', ['ads_grace_days' => '', 'ads_warn_days' => '99', 'invoice_seller' => 'Company Y']);
		$this->assertTrue($saved['success'] ?? false, json_encode($saved));
		$this->assertSame(['33', '30', 'Company Y'], [self::stored('ads_grace_days'), self::stored('ads_warn_days'), self::stored('invoice_seller')]);
		$this->assertStringContainsString('(30)', $saved['notes']);
		$this->assertStringContainsString('keep their old value', $saved['notes']);
	}

	public function testAClosedPanelExplainsWhatHappenedToTheForm(): void
	{
		self::setting('panel_reauth_minutes', '30');
		$form = self::openTab('general');
		self::ageSessionTime('panel_auth_at', 7200);
		$page = self::save('general', $form);
		$this->assertStringContainsString('value="panel_reauth"', $page);
		$this->assertStringContainsString('Nothing has been saved yet', html_entity_decode($page));
	}
}
