<?php

final class HttpPanelTest extends HttpTestCase
{
	public function testAuthenticatedPanelUsesStrictCspAndDeclarativeEvents(): void
	{
		self::signInFresh('httppaneluser');
		$res = self::request('GET', '/panel.php?tab=user');
		$this->assertSame(200, $res['status']);
		$cspHeaders = preg_grep('/^Content-Security-Policy:/i', $res['headers']);
		$this->assertCount(1, $cspHeaders);
		$csp = (string) reset($cspHeaders);
		$this->assertStringContainsString("script-src-attr 'none'", $csp);
		$this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $csp);
		$this->assertDoesNotMatchRegularExpression(
			'/<[^>]+\son(?:click|submit|change|input|load|error|keydown|keyup)\s*=/i',
			$res['body']
		);
		$this->assertStringContainsString('data-fh-submit=', $res['body']);
		$basePos = strpos($res['body'], '/assets/css/base.css');
		$this->assertNotFalse($basePos);
		$this->assertLessThan(strpos($res['body'], '/assets/css/panel.css'), $basePos);
		foreach ([
			'css/panel-forms.css', 'css/panel-shell.css', 'css/panel-features.css', 'css/panel-premium.css',
			'css/panel-ads-admin.css', 'js/panel-tabs.js', 'js/panel-account-tools.js',
			'js/panel-settings.js', 'js/panel-languages.js', 'js/panel-events.js',
		] as $asset) {
			$this->assertStringContainsString('/assets/' . $asset, $res['body']);
		}
	}

	public function testAdminLoginAndUsersList(): void
	{
		self::signInAdmin();
		$users = self::getJson('/api.php?action=admin_users');
		$this->assertTrue($users['success'] ?? false, 'admin listing should answer the admin');

		$found = self::getJson('/api.php?action=admin_users&search=' . rawurlencode('HTTPADM'));
		$this->assertSame([self::ADMIN], array_column($found['users'] ?? [], 'username'));
		$this->assertSame(1, $found['total'] ?? null);
		$none = self::getJson('/api.php?action=admin_users&search=' . rawurlencode('no-such-account-%'));
		$this->assertSame([], $none['users'] ?? null);

		$panel = self::request('GET', '/panel.php?tab=users');
		$this->assertSame(200, $panel['status']);
	}

	public function testEachScreenGetsTheScriptsItsButtonsNeedAndNoOthers(): void
	{
		$screens = [
			'tab=dashboard' => ['panel-chart', 'panel-dashboard'],
			'tab=files' => ['panel-file-tools', 'panel-filters', 'panel-files', 'panel-collections', 'panel-file-options', 'panel-bulk-options', 'panel-settings'],
			'tab=users' => ['panel-docs', 'panel-users', 'panel-groups', 'panel-moderation', 'panel-my-premium', 'panel-premium'],
			'tab=moderate&mstab=reports' => ['panel-moderation'],
			'tab=moderate&mstab=audit' => ['panel-moderation'],
			'tab=moderate&mstab=blocked' => ['panel-moderation'],
			'tab=moderate&mstab=trash' => ['panel-trash', 'panel-moderation'],
			'tab=moderate&mstab=ads' => ['panel-moderation', 'panel-chart', 'panel-ads-common', 'panel-ads'],
			'tab=settings&stab=general' => ['panel-docs', 'panel-settings'],
			'tab=settings&stab=storage' => ['panel-docs', 'panel-settings'],
			'tab=settings&stab=email' => ['panel-docs', 'panel-settings', 'panel-mail'],
			'tab=settings&stab=system' => ['panel-docs', 'panel-settings', 'panel-settings-history'],
			'tab=settings&stab=groups' => ['panel-docs', 'panel-settings', 'panel-groups'],
			'tab=settings&stab=languages' => ['panel-docs', 'panel-settings', 'panel-languages'],
			'tab=settings&stab=premium' => ['panel-docs', 'panel-settings', 'panel-plans'],
			'tab=settings&stab=ads' => ['panel-docs', 'panel-settings', 'panel-ads-common', 'panel-ads'],
			'tab=settings&stab=notifications' => ['panel-notifications', 'panel-docs', 'panel-settings'],
			'tab=myfiles' => ['panel-docs', 'panel-account-tools', 'panel-file-tools', 'panel-filters', 'panel-myfiles', 'panel-collections', 'panel-file-options', 'panel-bulk-options'],
			'tab=user' => ['panel-account-tools', 'panel-settings', 'panel-languages'],
			'tab=notifications' => ['panel-notifications'],
		];
		$everywhere = ['panel-dialogs', 'panel-lists', 'panel-table-sort', 'panel-table-fit', 'panel-tabs', 'panel-events'];
		$check = function (array $screens) use ($everywhere): void {
			foreach ($screens as $address => $expected) {
				$body = self::request('GET', '/panel.php?' . $address)['body'];
				preg_match_all('~/assets/js/([a-z-]+)\.js\?~', $body, $scripts);
				$modules = array_values(array_diff(preg_grep('/^panel-/', $scripts[1]), $everywhere));
				$this->assertSame($expected, $modules, $address);
				$code = implode('', array_map(static fn(string $name): string => (string) file_get_contents(PROJECT_ROOT . "/public/assets/js/$name.js"), $scripts[1]));
				preg_match_all('/ data-fh-(?:click|change|input|submit|keydown)="([^"]+)"/', $body, $handlers);
				foreach (array_unique($handlers[1]) as $handler) {
					preg_match_all('/(?<![.\w])([a-z]\w+)\(/', $handler, $calls);
					foreach ($calls[1] as $call) {
						$this->assertMatchesRegularExpression('/\b' . $call . '\b/', $code, "$address: nothing on the page answers $call()");
					}
				}
			}
		};
		self::signInAdmin();
		$check($screens);
		self::signInFresh('plainperson');
		$check(array_intersect_key($screens, array_flip(['tab=myfiles', 'tab=user', 'tab=notifications'])));
	}

	public function testAdminPanelViewsRenderAfterTemplateSplit(): void
	{
		$views = [
			'/panel.php?tab=dashboard' => 'id="dashFiles"',
			'/panel.php?tab=files' => 'id="filesBody"',
			'/panel.php?tab=users' => 'id="usersBody"',
			'/panel.php?tab=moderate&mstab=reports' => 'id="reportsBody"',
			'/panel.php?tab=moderate&mstab=tracking' => 'name="threshold"',
			'/panel.php?tab=moderate&mstab=audit' => 'id="auditBody"',
			'/panel.php?tab=myfiles' => 'id="myFilesBody"',
			'/panel.php?tab=settings&stab=general' => 'name="app_name"',
			'/panel.php?tab=settings&stab=storage' => 'name="uploads_path"',
			'/panel.php?tab=settings&stab=security' => 'name="registration_enabled"',
			'/panel.php?tab=settings&stab=email' => 'id="emailMethod"',
			'/panel.php?tab=settings&stab=groups' => 'id="settingsGroupsBody"',
			'/panel.php?tab=settings&stab=languages' => 'id="languagesBody"',
			'/panel.php?tab=settings&stab=premium' => 'id="plansBody"',
			'/panel.php?tab=settings&stab=ads' => 'id="adsSettingsMessage"',
			'/panel.php?tab=settings&stab=notifications' => 'id="notifDefaultsBody"',
			'/panel.php?tab=settings&stab=system' => 'name="cron_enabled"',
			'/panel.php?tab=notifications' => 'id="notifPageList"',
			'/panel.php?tab=user' => 'id="userStatsContainer"',
		];

		self::signInAdmin();
		foreach ($views as $path => $marker) {
			$response = self::request('GET', $path);
			$this->assertSame(200, $response['status'], $path);
			$this->assertStringContainsString($marker, $response['body'], $path);
		}

		$legacyPermissions = self::request('GET', '/panel.php?tab=moderate&mstab=permissions');
		$this->assertSame(200, $legacyPermissions['status']);
		$this->assertStringContainsString('id="reportsBody"', $legacyPermissions['body']);
		$this->assertStringNotContainsString('href="?tab=moderate&mstab=permissions"', $legacyPermissions['body']);

		$premiumSettings = self::request('GET', '/panel.php?tab=settings&stab=premium');
		$this->assertStringContainsString('id="promoFormScope"', $premiumSettings['body']);
		$this->assertStringContainsString('id="promoFormPlan"', $premiumSettings['body']);
	}

	public function testSecurityTabOffersEveryCaptchaProviderWithoutPrefillingSecrets(): void
	{
		self::signInAdmin();
		$response = self::request('GET', '/panel.php?tab=settings&stab=security');
		$this->assertSame(200, $response['status']);
		$body = $response['body'];
		$this->assertStringContainsString('name="captcha_provider"', $body);
		$this->assertStringContainsString('name="recaptcha_min_score"', $body);

		foreach (['turnstile', 'recaptcha_v3', 'recaptcha_v2', 'hcaptcha'] as $provider) {
			$this->assertStringContainsString('data-captcha-provider="' . $provider . '"', $body, $provider . ' has no key block');
			$this->assertStringContainsString(
				'name="' . CaptchaService::siteKeySetting($provider) . '"',
				$body,
				$provider . ' has no site-key field'
			);
			$this->assertStringContainsString(
				'name="' . CaptchaService::secretKeySetting($provider) . '" value=""',
				$body,
				$provider . ' prefills its secret into the page'
			);
		}
	}

	public function testTheGateStopsAcceptingGuessesAfterTooManyAttempts(): void
	{
		self::setting('login_remember_enabled', '1');
		self::setting('panel_reauth_minutes', 30);
		self::setting('panel_reauth_scope', 'staff');
		self::signInAdmin(3600);
		self::closeBrowser();
		$gate = self::request('GET', '/panel.php?tab=dashboard');
		$this->assertStringContainsString('value="panel_reauth"', $gate['body']);
		self::refreshCsrf();
		$confirm = static fn(string $password): string => self::postForm(
			'/panel.php',
			['action' => 'panel_reauth', 'password' => $password]
		)['body'];

		$body = '';
		$spent = 0;
		for ($attempt = 1; $attempt <= 30; $attempt++) {
			$body = $confirm('DefinitelyNotIt1!');
			$spent = $attempt;
			if (!str_contains($body, 'value="panel_reauth"')) {
				break;
			}
		}
		$this->assertLessThan(30, $spent, 'the gate never stopped accepting guesses');
		$this->assertStringNotContainsString('value="panel_reauth"', $body, 'once the limit is spent the form itself is withdrawn');
		$this->assertStringContainsString('class="auth-message error show"', $body);
		$this->assertStringNotContainsString('id="dashFiles"', $confirm(self::ADMIN_PASSWORD));

		self::truncate('rate_limits');
		self::refreshCsrf();
		$this->assertStringContainsString('id="dashFiles"', $confirm(self::ADMIN_PASSWORD));
	}

	public function testThePanelGateReturnsToTheRequestedView(): void
	{
		self::setting('login_remember_enabled', '1');
		self::signInAdmin(3600);
		self::closeBrowser();
		$gate = self::request('GET', '/panel.php?tab=users');
		$this->assertStringContainsString('value="panel_reauth"', $gate['body']);
		self::refreshCsrf();
		$back = self::postForm('/panel.php?tab=users', ['action' => 'panel_reauth', 'password' => self::ADMIN_PASSWORD]);
		$this->assertSame(200, $back['status']);
		$this->assertStringContainsString('id="usersBody"', $back['body']);

		$stillIn = self::request('GET', '/panel.php?logout=1&tab=users');
		$this->assertStringContainsString('id="usersBody"', $stillIn['body']);
	}

	public function testPrivilegeGrantingActionsNeedAFreshPassword(): void
	{
		self::setting('login_remember_enabled', '1');
		self::signInAdmin(3600);
		self::closeBrowser();
		self::refreshCsrf();

		$payload = [
			'username' => 'httpgranted',
			'email' => 'httpgranted@example.pl',
			'password' => 'Granted1Pass!',
			'role' => 'admin',
			'auto_activate' => true,
		];
		$refused = self::postJson('/api.php?action=admin_create_user', $payload);
		$this->assertSame(403, $refused['status']);
		$this->assertSame('recent_auth_required', $refused['code'] ?? null);
		$this->assertNull(Database::getUserByEmailOrUsername('httpgranted'));

		$wrong = self::postJson('/api.php?action=user_reauth', ['password' => 'NotIt1Pass!']);
		$this->assertFalse($wrong['success'] ?? true);
		$right = self::postJson('/api.php?action=user_reauth', ['password' => self::ADMIN_PASSWORD]);
		$this->assertTrue($right['success'] ?? false, json_encode($right));

		$created = self::postJson('/api.php?action=admin_create_user', $payload);
		$this->assertTrue($created['success'] ?? false, json_encode($created));
		$account = Database::getUserByEmailOrUsername('httpgranted');
		$this->assertNotNull($account);

		$this->assertSame(0, (int) $account['storage_limit']);
		$group = Database::getUserEffectiveGroup((int) $account['id']);
		$this->assertSame(
			((int) ($group['storage_quota_mb'] ?? 0)) * 1024 * 1024,
			StorageEnforcer::limitsFor((int) $account['id'])['quota']
		);
		$row = Database::getInstance()->query(
			"SELECT `details`, `username` FROM `" . Database::table('audit_log') . "`
			 WHERE `action` = 'user_created' ORDER BY `id` DESC LIMIT 1"
		)->fetch(PDO::FETCH_ASSOC);
		$this->assertIsArray($row, 'no user_created audit row');
		$this->assertStringContainsString('#' . (int) $account['id'], (string) $row['details']);
		$this->assertStringContainsString('role admin', (string) $row['details']);
		$this->assertSame(self::ADMIN, $row['username'], 'the row names who created the account');
	}

	public function testPanelDataNeedsThePasswordLikeThePanelItself(): void
	{
		$actions = ['admin_users', 'list', 'premium_payments', 'admin_audit_log', 'admin_ip_bans', 'admin_dashboard'];
		self::setting('login_remember_enabled', '1');
		self::signInAdmin(3600);
		self::closeBrowser();
		self::refreshCsrf();
		foreach ($actions as $action) {
			$answer = self::getJson('/api.php?action=' . $action);
			$this->assertSame(403, $answer['status'], $action);
			$this->assertSame('recent_auth_required', $answer['code'] ?? null, $action);
			$this->assertSame(['status', 'success', 'error', 'code'], array_keys($answer), $action);
		}
		$write = self::postJson('/api.php?action=admin_premium_settings', ['title' => 'Taken over']);
		$this->assertSame('recent_auth_required', $write['code'] ?? null);
		$this->assertTrue(self::getJson('/api.php?action=user_files')['success'] ?? false, 'their own files stay open');

		$this->assertTrue(self::postJson('/api.php?action=user_reauth', ['password' => self::ADMIN_PASSWORD])['success'] ?? false);
		foreach ($actions as $action) {
			$this->assertSame(200, self::getJson('/api.php?action=' . $action)['status'], $action);
		}
	}

	public function testQuietRefreshesDoNotKeepThePanelOpen(): void
	{
		self::setting('panel_reauth_minutes', '30');
		self::signInAdmin();
		$poll = static fn(): int => self::request('GET', '/api.php?action=admin_users', null, ['X-FH-Poll: 1'])['status'];

		self::ageSessionTime('panel_auth_at', 1700);
		$this->assertSame(200, $poll());
		self::ageSessionTime('panel_auth_at', 200);
		$this->assertSame(403, $poll(), 'half an hour without a click closes the panel');

		self::signInAdmin();
		self::ageSessionTime('panel_auth_at', 1700);
		$this->assertSame(200, self::getJson('/api.php?action=admin_users')['status']);
		self::ageSessionTime('panel_auth_at', 200);
		$this->assertSame(200, $poll(), 'a click moves the window');
	}

	public function testAnOrdinaryAccountCannotFloodTheAuditLogThroughTheGate(): void
	{
		self::signInFresh('httpgateflood');
		$rows = static fn(): int => (int) Database::getInstance()->query(
			'SELECT COUNT(*) FROM `' . Database::table('audit_log') . "` WHERE `action` LIKE 'panel_reauth%'"
		)->fetchColumn();
		$before = $rows();
		for ($i = 0; $i < 15; $i++) {
			self::request('POST', '/panel.php', 'action=panel_reauth', ['Content-Type: application/x-www-form-urlencoded'], false);
		}
		$this->assertSame($before, $rows());

		self::signInAdmin();
		$admin = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		self::useUp('reauth:' . $admin . ':' . filehostThrottleKey(self::$ip), 'auth');
		for ($i = 0; $i < 5; $i++) {
			self::request('POST', '/panel.php', 'action=panel_reauth', ['Content-Type: application/x-www-form-urlencoded'], false);
		}
		$this->assertSame($before + 1, $rows(), 'one line per window says the same');
	}

	public function testTheGateCaptchaFollowsTheAccountNotTheSession(): void
	{
		self::setting('login_remember_enabled', '1');
		self::signInAdmin(3600);
		self::switchCaptchaOn();
		for ($i = 0; $i < 3; $i++) {
			self::closeBrowser();
			$gate = self::request('GET', '/panel.php');
			$this->assertStringNotContainsString('id="reauthCaptcha"', $gate['body'], 'attempt ' . $i);
			self::refreshCsrf();
			self::postForm('/panel.php', ['action' => 'panel_reauth', 'password' => 'NotIt' . $i . 'Pass!']);
		}
		self::closeBrowser();
		$this->assertStringContainsString('id="reauthCaptcha"', self::request('GET', '/panel.php')['body']);
	}

	public function testAPasswordLongerThanTheCurrentLimitStillOpensThePanel(): void
	{
		self::setting('login_remember_enabled', '1');
		self::setting('input_password_max', '20');
		self::signInAdmin(3600);
		self::closeBrowser();
		$gate = self::request('GET', '/panel.php')['body'];
		$this->assertMatchesRegularExpression('/id="reauthPassword"[^>]*maxlength="' . InputLimits::HARD_PASSWORD_MAX . '"/s', $gate);
	}

	public function testAnotherAdministratorCannotWipeTheOwnersFiles(): void
	{
		$owner = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		$file = self::storeFile('owner.txt', 'owned', ['user_id' => $owner]);
		$this->assertTrue((bool) self::freshUser('httpsecondadmin', self::USER_PASSWORD, ['role' => 'admin']));
		$this->assertTrue(self::signIn('httpsecondadmin')['success'] ?? false);
		$wipe = static fn(): array => self::postJson('/api.php?action=admin_user_action', ['user_id' => $owner, 'action' => 'clean']);
		$this->assertFalse($wipe()['success'] ?? true);
		$this->assertNotNull(Database::getUserFileById($owner, $file));

		self::signInAdmin();
		$this->assertTrue($wipe()['success'] ?? false, 'the owner may');
		$this->assertNull(Database::getUserFileById($owner, $file));
	}

	public function testSavingStorageSettingsKeepsActiveDocumentTypesBlocked(): void
	{
		self::signInAdmin();
		$saved = self::postForm('/panel.php?tab=settings&stab=storage', [
			'action' => 'save_settings',
			'setting_group' => 'storage',
			'blocked_extensions' => 'exe, .SVG',
			'max_upload_folder_mb' => '0',
			'upload_folder_unit' => 'MB',
			'system_max_file_size_mb' => '10240',
			'system_max_unit' => 'MB',
			'auto_delete_days' => '0',
			'thumbnail_max_px' => (string) Database::getSetting('thumbnail_max_px', 400),
		]);
		$this->assertSame(200, $saved['status']);
		Database::invalidateSettingsCache();
		$blocked = explode(',', (string) Database::getSetting('blocked_extensions', ''));
		foreach (array_merge(['exe', 'svg'], Database::ACTIVE_DOCUMENT_EXTENSIONS) as $extension) {
			$this->assertContains($extension, $blocked);
		}
	}

	public function testStorageSizesAreSavedInTheChosenUnit(): void
	{
		self::signInAdmin();
		$path = '/panel.php?tab=settings&stab=storage';
		$form = [
			'action' => 'save_settings', 'setting_group' => 'storage', 'blocked_extensions' => 'exe',
			'max_upload_folder_mb' => '0', 'system_max_file_size_mb' => '10240', 'auto_delete_days' => '0',
			'min_free_disk_mb' => '3', 'min_free_disk_unit' => 'GB', 'guest_daily_upload_mb' => '1.5',
			'guest_daily_upload_unit' => 'GB', 'file_quarantine_days' => '21', 'file_quarantine_max_mb' => '700',
			'file_quarantine_max_unit' => 'MB', 'upload_resume_hours' => '0', 'upload_part_mb' => '500', 'download_resume_hours' => '900', 'download_finish_minutes' => '5',
		];
		$this->assertSame(200, self::postForm($path, $form)['status']);
		Database::invalidateSettingsCache();
		foreach ([
			'min_free_disk_mb' => '3072', 'guest_daily_upload_mb' => '1536', 'file_quarantine_days' => '21',
			'file_quarantine_max_mb' => '700', 'upload_resume_hours' => '0', 'upload_part_mb' => '90', 'download_resume_hours' => '168', 'download_finish_minutes' => '5',
		] as $key => $value) {
			$this->assertSame($value, (string) Database::getSetting($key), $key);
		}
		unset($form['min_free_disk_mb'], $form['guest_daily_upload_mb'], $form['file_quarantine_max_mb']);
		$this->assertSame(200, self::postForm($path, $form)['status']);
		Database::invalidateSettingsCache();
		$this->assertSame('3072', (string) Database::getSetting('min_free_disk_mb'), 'a form without the field changes nothing');
		$body = self::request('GET', $path)['body'];
		$this->assertMatchesRegularExpression('/name="min_free_disk_mb" value="3".*?value="GB" selected/s', $body);
	}

	public function testAChangeThatRemovesFilesHasToBeConfirmed(): void
	{
		self::signInAdmin();
		self::emptyTables('files');
		self::storeFile('old.txt', 'content', ['uploaded_at' => time() - 400 * 86400]);
		self::setting('auto_delete_days', '0');
		$path = '/panel.php?tab=settings&stab=storage';
		$form = [
			'action' => 'save_settings', 'setting_group' => 'storage', 'system_max_file_size_mb' => '10240',
			'auto_delete_days' => '20', 'storage_enforce' => '1', 'storage_grace_days' => '33',
		];
		$stored = static function (): array {
			Database::invalidateSettingsCache();
			return [(string) Database::getSetting('auto_delete_days'), (string) Database::getSetting('storage_grace_days', 15)];
		};
		$before = $stored();

		$asked = self::postJson('/api.php?action=admin_storage_impact&lang=en', array_diff_key($form, ['action' => 1]));
		foreach ([': 1 (7 B)', ' 20 days'] as $told) {
			$this->assertStringContainsString($told, $asked['confirm']['text'] ?? json_encode($asked));
		}
		$harmless = self::postJson('/api.php?action=admin_storage_impact', ['auto_delete_days' => '0'] + $form);
		$this->assertSame([true, null], [$harmless['success'], $harmless['confirm']]);

		$this->assertStringContainsString('alert alert-error', self::postForm($path, $form)['body']);
		$this->assertSame($before, $stored(), 'nothing of the form is saved');
		self::postForm($path, $form + ['impact_confirmed' => '1']);
		$this->assertSame(['20', '33'], $stored());
		$this->assertEqualsWithDelta(time(), (int) Database::getSetting('auto_delete_since'), 60);
	}

	public function testAGroupChangeThatRemovesFilesAsksFirst(): void
	{
		self::signInAdmin();
		$user = self::freshUser('httpgrouped');
		self::storeFile('mine.txt', 'content', ['user_id' => $user]);
		$group = ['name' => 'Short', 'auto_delete_days' => 9, 'permissions' => []];
		$created = self::postJson('/api.php?action=admin_group_save', $group);
		$this->assertTrue($created['success'] ?? false, json_encode($created));

		$move = ['user_id' => $user, 'group_id' => $created['id']];
		$asked = self::postJson('/api.php?action=admin_set_user_group&lang=en', $move);
		$this->assertFalse($asked['success']);
		$this->assertStringContainsString('9 days', $asked['confirm']['text']);
		$this->assertNull(Database::getUserById($user)['group_id']);
		$this->assertTrue(self::postJson('/api.php?action=admin_set_user_group', $move + ['confirmed' => true])['success']);

		$shorter = ['id' => $created['id'], 'auto_delete_days' => 3] + $group;
		$asked = self::postJson('/api.php?action=admin_group_save&lang=en', $shorter);
		$this->assertStringContainsString('3 days', $asked['confirm']['text'] ?? json_encode($asked));
		$this->assertSame(9, (int) Database::getGroupById((int) $created['id'])['auto_delete_days']);
		$this->assertTrue(self::postJson('/api.php?action=admin_group_save', $shorter + ['confirmed' => true])['success']);
		$longer = ['id' => $created['id'], 'auto_delete_days' => 60] + $group;
		$this->assertTrue(self::postJson('/api.php?action=admin_group_save', $longer)['success']);
	}

	public function testSettingsThatDeleteFilesBelongToTheStorageTab(): void
	{
		self::signInAdmin();
		foreach (['storage_enforce' => '1', 'storage_grace_days' => '21', 'collection_upload_exempt' => '1', 'collection_protected_file_policy' => 'remember_access'] as $key => $value) {
			self::setting($key, $value);
		}
		$storage = self::request('GET', '/panel.php?tab=settings&stab=storage')['body'];
		$security = self::request('GET', '/panel.php?tab=settings&stab=security')['body'];
		foreach (['storage_enforce', 'storage_enforce_file_size', 'storage_grace_days', 'collection_upload_exempt', 'collection_protected_file_policy', 'auto_delete_days'] as $name) {
			$this->assertSame(1, substr_count($storage, 'name="' . $name . '"'), $name);
			$this->assertStringNotContainsString('name="' . $name . '"', $security);
		}
		self::postForm('/panel.php?tab=settings&stab=security', ['action' => 'save_settings', 'setting_group' => 'security']);
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('storage_enforce'));
		$this->assertSame('21', (string) Database::getSetting('storage_grace_days'));
		$this->assertSame('1', (string) Database::getSetting('collection_upload_exempt'));
		$this->assertSame('remember_access', (string) Database::getSetting('collection_protected_file_policy'));
	}

	public function testTheCleanupButtonIsThereWithoutAutomaticRemoval(): void
	{
		self::signInAdmin();
		self::setting('auto_delete_days', '0');
		$this->assertStringContainsString('data-fh-click="confirmCleanup()"', self::request('GET', '/panel.php?tab=files')['body']);
	}

	public function testAnAccountSeesWhatWasRemovedForItsLimit(): void
	{
		$user = self::signInFresh('httpoverquota', ['storage_limit' => 10, 'limits_over_since' => time() - 90 * 86400, 'limits_over_kinds' => 1]);
		self::storeFile('one.txt', '123456789', ['user_id' => $user, 'id' => 'overq1', 'uploaded_at' => time() - 50]);
		self::storeFile('two.txt', '123456789', ['user_id' => $user, 'id' => 'overq2']);
		self::setting('storage_enforce', '1');
		self::setting('storage_grace_days', '15');

		self::setting('cron_last_attempt', (string) (time() - 600));
		$this->assertStringNotContainsString('id="limitRemoved"', self::request('GET', '/panel.php?tab=myfiles')['body']);
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/overq1', 'the housekeeping does it');

		self::setting('cron_last_attempt', (string) (time() - 7300));
		$page = self::request('GET', '/panel.php?tab=myfiles')['body'];
		$this->assertStringContainsString('id="limitRemoved"', $page);
		$this->assertStringContainsString('<strong id="myTotalFiles">1</strong>', $page);
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/overq1');
	}

	public function testTheDashboardNamesWhatNeedsAttention(): void
	{
		self::signInAdmin();
		$table = Database::table('settings');
		$store = static function (string $key, string $value) use ($table): void {
			Database::getInstance()->prepare("REPLACE INTO `{$table}` (`setting_key`, `setting_value`) VALUES (?, ?)")
				->execute([$key, $value]);
		};
		self::setting('min_free_disk_mb', '0');
		self::setting('file_quarantine_days', '14');
		$store('cron_last_error', '');
		$store('cron_last_run', (string) time());
		$this->assertStringNotContainsString('id="adminWarnings"', self::request('GET', '/panel.php')['body']);

		$store('cron_last_error', 'storage: <b>broken</b>');
		$store('cron_last_attempt', (string) (time() - 60));
		$store('cron_last_run', (string) (time() - 3 * 86400));
		self::insertRow('file_deletion_queue', ['file_id' => 'waiting1', 'created_at' => time() - 7200]);
		file_put_contents(TEST_HTTP_DATA . '/storage-report.json', json_encode([
			'checked_at' => time(), 'missing_count' => 1, 'missing' => ['lost1', '<i>'], 'orphan_count' => 2,
			'orphan_bytes' => 3145728, 'orphans' => ['alone1', 'alone2'],
		]));
		try {
			$dashboard = self::request('GET', '/panel.php')['body'];
			$this->assertStringContainsString('id="adminWarnings"', $dashboard);
			$this->assertStringContainsString('storage: &lt;b&gt;broken&lt;/b&gt;', $dashboard);
			$this->assertSame(1, preg_match('#id="adminWarnings".*?</ul>#s', $dashboard, $box));
			$this->assertSame(5, substr_count($box[0], '<li>'), $box[0]);
			$this->assertStringContainsString('3 MiB', $dashboard);

			$storage = self::request('GET', '/panel.php?tab=settings&stab=storage')['body'];
			$this->assertStringContainsString('alone1, alone2', $storage);
			$this->assertStringContainsString('<code>lost1</code>', $storage);
			$this->assertStringContainsString('alert alert-error', $storage, 'copies pile up without the housekeeping');
			$system = self::request('GET', '/panel.php?tab=settings&stab=system')['body'];
			$this->assertStringContainsString('storage: &lt;b&gt;broken&lt;/b&gt;', $system);
		} finally {
			unlink(TEST_HTTP_DATA . '/storage-report.json');
			self::emptyTables('file_deletion_queue');
		}
	}

	public function testAFolderInsideTheSiteIsNoPlaceForFiles(): void
	{
		self::signInAdmin();
		$form = ['action' => 'save_settings', 'setting_group' => 'storage', 'system_max_file_size_mb' => '10240'];
		foreach (['public/stolen', PROJECT_ROOT . '/public/stolen', TEST_HTTP_DATA . '/files'] as $path) {
			$page = self::postForm('/panel.php?tab=settings&stab=storage&lang=en', $form + ['uploads_path' => $path]);
			$this->assertStringContainsString('overlaps public', $page['body'], $path);
		}
		$this->assertDirectoryDoesNotExist(PROJECT_ROOT . '/public/stolen');
		$this->assertDirectoryDoesNotExist(PROJECT_ROOT . '/public/public');
		$this->assertDirectoryDoesNotExist(TEST_HTTP_DATA . '/files');
	}

	public function testAWrongPathToPhpIsSavedWithAWarning(): void
	{
		self::signInAdmin();
		$path = '/panel.php?tab=settings&stab=system';
		foreach (['/no/such/php' => true, PHP_BINARY => false, '' => false] as $binary => $warned) {
			$page = self::postForm($path, ['action' => 'save_cron', 'cron_enabled' => '1', 'cron_php_binary' => $binary]);
			$this->assertSame($warned, str_contains($page['body'], 'alert alert-error'), $binary);
			Database::invalidateSettingsCache();
			$this->assertSame($binary, (string) Database::getSetting('cron_php_binary'));
		}
	}

	public function testTheSiteNameIsAlwaysPlainText(): void
	{
		self::setting('app_name', '</title><meta http-equiv="refresh" content="0"> & Co');
		foreach (['/index.php', '/download.php?id=doesnotexist1', '/collection.php?id=doesnotexist1'] as $page) {
			$body = self::request('GET', $page)['body'];
			$this->assertStringNotContainsString('<meta http-equiv="refresh"', $body, $page);
			$this->assertStringContainsString(
				'/title meta http-equiv=&quot;refresh&quot; content=&quot;0&quot; &amp; Co',
				$body,
				$page
			);
		}

		self::signInAdmin();
		$name = "<b>Files</b>\r\n" . str_repeat('x', 60);
		$saved = self::postForm('/panel.php?tab=settings&stab=general', [
			'action' => 'save_settings',
			'setting_group' => 'general',
			'app_name' => $name,
			'default_language' => 'en',
			'audit_retention_days' => '30',
		]);
		$this->assertSame(200, $saved['status']);
		$this->assertStringContainsString('alert alert-success', $saved['body']);
		Database::invalidateSettingsCache();
		$stored = (string) Database::getSetting('app_name');
		$this->assertSame(InputLimits::appName($name), $stored);
		$this->assertStringNotContainsString('<', $stored);
		$this->assertSame(InputLimits::APP_NAME_MAX, mb_strlen($stored));
	}

	public function testPanelSettingsNeedAFreshPassword(): void
	{
		self::setting('smtp_host', 'smtp.example.test');
		self::setting('panel_reauth_minutes', '30');
		self::setting('panel_reauth_scope', 'staff');
		self::setting('cron_php_binary', '');
		$mailForm = [
			'action' => 'save_settings',
			'setting_group' => 'email',
			'email_method' => 'smtp',
			'email_from' => 'noreply@example.test',
			'email_from_name' => 'FileHostTest',
			'email_resend_cooldown' => '30',
			'smtp_port' => '587',
			'smtp_user' => '',
			'smtp_encryption' => 'tls',
			'email_php_mail_guard' => 'fail',
		];
		$mailPath = '/panel.php?tab=settings&stab=email';

		self::signInAdmin();
		$this->assertStringContainsString('id="emailMethod"', self::request('GET', $mailPath)['body']);
		self::ageRecentAuthentication(3600);

		$mail = self::postForm($mailPath, $mailForm + ['smtp_host' => 'mail.attacker.example']);
		$this->assertSame(403, $mail['status']);
		$this->assertStringContainsString('value="panel_reauth"', $mail['body']);
		$this->assertStringContainsString('class="reauth-notice"', $mail['body']);
		$this->assertStringContainsString('name="reauth_reason" value="settings"', $mail['body']);
		$gateOff = self::postForm('/panel.php?tab=settings&stab=security', [
			'action' => 'save_settings',
			'setting_group' => 'security',
			'panel_reauth_minutes' => '0',
		]);
		$this->assertSame(403, $gateOff['status']);
		$binary = self::postForm('/panel.php?tab=settings&stab=system', [
			'action' => 'save_cron',
			'cron_enabled' => '1',
			'cron_php_binary' => '/tmp/not-php',
		]);
		$this->assertSame(403, $binary['status']);
		Database::invalidateSettingsCache();
		$this->assertSame('smtp.example.test', (string) Database::getSetting('smtp_host'));
		$this->assertSame('30', (string) Database::getSetting('panel_reauth_minutes'));
		$this->assertSame('', (string) Database::getSetting('cron_php_binary', ''));

		$wrong = self::postForm($mailPath, [
			'action' => 'panel_reauth',
			'reauth_reason' => 'settings',
			'password' => 'NotThePassword1!',
		]);
		$this->assertSame(403, $wrong['status']);
		$this->assertStringContainsString('value="panel_reauth"', $wrong['body']);
		$this->assertStringContainsString('class="auth-message error show"', $wrong['body']);
		$this->assertStringContainsString('class="reauth-notice"', $wrong['body']);
		$this->assertStringNotContainsString('id="emailMethod"', $wrong['body']);
		$stillStale = self::postForm($mailPath, $mailForm + ['smtp_host' => 'mail.attacker.example']);
		$this->assertSame(403, $stillStale['status'], 'a wrong password confirms nothing');

		$back = self::postForm($mailPath, ['action' => 'panel_reauth', 'password' => self::ADMIN_PASSWORD]);
		$this->assertSame(200, $back['status']);
		$this->assertStringContainsString('id="emailMethod"', $back['body']);
		$saved = self::postForm($mailPath, $mailForm + ['smtp_host' => 'smtp2.example.test']);
		$this->assertSame(200, $saved['status']);
		Database::invalidateSettingsCache();
		$this->assertSame('smtp2.example.test', (string) Database::getSetting('smtp_host'));
	}

	public function testEachTabCarriesOnlyTheDialogsItCanOpen(): void
	{
		$dialogs = static function (string $query): array {
			preg_match_all('/<div class="modal-bg[^"]*" id="([A-Za-z]+)"/', self::request('GET', '/panel.php?' . $query)['body'], $found);
			return array_values(array_diff($found[1], ['confirmModal', 'cmdPalette', 'shortcutsModal']));
		};
		self::signInFresh('nobodyspecial');
		$this->assertSame(['passwordConfirmModal', 'recoveryCodesModal'], $dialogs('tab=user'));
		$this->assertSame([], $dialogs('tab=notifications'));
		$own = $dialogs('tab=myfiles');
		$this->assertContains('fileOptionsModal', $own);
		$this->assertContains('createApiKeyModal', $own);
		foreach (['groupsModal', 'planModal', 'planGrantModal', 'createUserModal', 'adFormModal', 'filtersModal', 'cleanupModal'] as $staff) {
			$this->assertNotContains($staff, $own);
		}
		$page = self::request('GET', '/panel.php?tab=user')['body'];
		$this->assertLessThan(60000, strlen($page), 'it was 284 KB');
		$this->assertStringNotContainsString('<!--', $page);

		self::signInAdmin();
		$this->assertSame(['trafficRangeModal', 'topFilesModal'], $dialogs('tab=dashboard'));
		$this->assertSame(['reportDetailsModal', 'deleteReportedModal', 'rejectReportModal'], $dialogs('tab=moderate&mstab=reports'));
		$this->assertSame(['groupsModal', 'docModal'], $dialogs('tab=settings&stab=groups'));
		$this->assertSame(['docModal'], $dialogs('tab=settings&stab=nonsense'));
		foreach ([
			'tab=files' => ['filtersModal', 'cleanupModal', 'collSettingsModal'], 'tab=users' => ['createUserModal', 'ipBansModal', 'planGrantModal'],
			'tab=settings&stab=premium' => ['planModal', 'pluginModal', 'promoFormModal'], 'tab=settings&stab=languages' => ['languageUploadModal'],
		] as $query => $needed) {
			$this->assertSame([], array_values(array_diff($needed, $dialogs($query))), $query);
		}
	}

	public function testTheBackgroundMovesOnlyOnPublicPagesAndCanBeStopped(): void
	{
		self::freshSession();
		$moves = static fn(string $path): bool => str_contains(self::request('GET', $path)['body'], 'class="bg-wrap is-moving"');
		$this->assertTrue($moves('/'));
		self::signInAdmin();
		$this->assertFalse($moves('/panel.php?tab=user'));
		self::setting('background_motion', '0');
		try {
			$this->assertFalse($moves('/'));
		} finally {
			self::setting('background_motion', '1');
		}
	}

	public function testTheListsOfferWhatTheGroupMayDo(): void
	{
		$group = static fn(array $permissions): array => ['group_id' => (int) Database::saveGroup(null, [
			'name' => 'Team ' . bin2hex(random_bytes(3)), 'permissions' => $permissions,
		])['id']];
		self::signInFresh('onlycollections', $group(['myfiles.collections', 'myfiles.coll_filters', 'mcfilter.size']));
		$this->assertStringContainsString('id="myFiltersBtn"', self::request('GET', '/panel.php?tab=myfiles')['body']);

		$columns = static function (): int {
			preg_match('/<table class="collections-table">.*?<\/thead>/s', self::request('GET', '/panel.php?tab=files')['body'], $table);
			return substr_count($table[0], '<th');
		};
		self::signInFresh('viewer', $group(['files.view_all', 'collections.view_all']));
		$this->assertSame(5 + 1, $columns(), 'the heading row itself counts as one');
		self::signInFresh('cleaner', $group(['files.view_all', 'collections.view_all', 'collections.delete_all', 'files.see_owner']));
		$this->assertSame(7 + 1, $columns());
	}
}
