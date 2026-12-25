<?php

require_once PROJECT_ROOT . '/src/includes/Markdown.php';

final class HttpGatesTest extends HttpTestCase
{
	/** @return array<string, array<string, mixed>> */
	private static function routes(): array
	{
		return require PROJECT_ROOT . '/src/includes/api/routes.php';
	}

	/** @param array<string, mixed> $route */
	private static function callRoute(string $action, array $route, array $payload = []): array
	{
		static $number = 0;
		$number++;
		return self::json(
			$route['methods'][0],
			'/api.php?action=' . $action,
			$route['methods'][0] === 'GET' ? null : $payload,
			'198.19.' . intdiv($number, 250) . '.' . ($number % 250 + 1)
		);
	}

	public function testEveryAccountRouteRefusesAVisitor(): void
	{
		self::freshSession();
		foreach (self::routes() as $action => $route) {
			if ($route['auth'] && $route['refusal_url'] === null) {
				$answer = self::callRoute($action, $route);
				$this->assertSame(401, $answer['status'], $action);
				$this->assertFalse($answer['success'] ?? true, $action);
			}
		}
	}

	public function testEveryRouteWithAPermissionRefusesAnOrdinaryAccount(): void
	{
		$userId = self::signInFresh('httpnoperms');
		$held = array_diff(
			Permissions::parse((string) (Database::getUserGroup($userId)['permissions'] ?? '')),
			Permissions::STAFF_ONLY
		);
		$checked = 0;
		foreach (self::routes() as $action => $route) {
			if ($route['permission'] === null || in_array($route['permission'], $held, true)) {
				continue;
			}
			$answer = self::callRoute($action, $route);
			$this->assertSame(403, $answer['status'], $action);
			$this->assertNotSame('recent_auth_required', $answer['code'] ?? null, $action);
			$checked++;
		}
		$this->assertGreaterThan(60, $checked);
		foreach (['admin_ads', 'admin_ad_action', 'admin_ad_packages'] as $action) {
			$this->assertSame(403, self::callRoute($action, self::routes()[$action])['status'], $action);
		}
	}

	public function testChangesThatTakeSomethingAwayAskForThePasswordAgain(): void
	{
		$target = self::freshUser('httptargeted');
		self::signInAdmin();
		self::ageRecentAuthentication(3600);
		$checked = 0;
		foreach (self::routes() as $action => $route) {
			if (!$route['recent_auth']) {
				continue;
			}
			$answer = self::callRoute($action, $route);
			$this->assertSame(403, $answer['status'], $action);
			$this->assertSame('recent_auth_required', $answer['code'] ?? null, $action);
			$checked++;
		}
		$this->assertGreaterThanOrEqual(25, $checked);
		foreach (['deactivate', 'ban_advanced', 'delete', 'clean'] as $change) {
			$answer = self::postJson('/api.php?action=admin_user_action', ['user_id' => $target, 'action' => $change]);
			$this->assertSame(403, $answer['status'], $change);
			$this->assertSame('recent_auth_required', $answer['code'] ?? null, $change);
		}
		$this->assertNotNull(Database::getUserById($target));
	}

	public function testOneNetworkCannotFloodTheSiteNorOneKeyTheApi(): void
	{
		self::freshSession();
		self::useUp(RateLimiter::bucketFor(self::$ip, 'write'), 'write');
		$refused = self::request('POST', '/api.php?action=get_download_token', '{}', [
			'Content-Type: application/json', 'X-CSRF-Token: ' . self::$csrf,
		]);
		$this->assertSame(429, $refused['status']);
		$this->assertGreaterThan(0, (int) ($refused['fields']['retry-after'] ?? 0));
		self::useUp(RateLimiter::bucketFor(self::$ip, 'read'), 'read');
		$this->assertSame(429, self::getJson('/api.php?action=config')['status']);
		$this->assertSame(200, self::json('GET', '/api.php?action=config', null, '198.51.100.77')['status'], 'another network is not affected');

		$key = 'fh_' . bin2hex(random_bytes(24));
		$id = (int) Database::createApiKey(self::freshUser('httpfloodkey'), hash('sha256', $key), substr($key, 0, 11), 'Flood');
		self::useUp('key:' . $id, 'api');
		$api = self::request('GET', '/api/v1/whoami', null, ['Authorization: Bearer ' . $key]);
		$this->assertSame(429, $api['status']);
		$this->assertGreaterThan(0, (int) ($api['fields']['retry-after'] ?? 0));
	}

	public function testPublicHealthSaysUpOrDownAndNothingElse(): void
	{
		$res = self::request('GET', '/api.php?action=health');
		$this->assertSame(503, $res['status'], 'no upload server is running here');
		$decoded = json_decode($res['body'], true);
		$this->assertIsArray($decoded);
		$this->assertArrayNotHasKey('version', $decoded['php']);
		$this->assertStringNotContainsString('uploads_dir', $res['body']);
		$this->assertStringNotContainsString('config_exists', $res['body']);
	}

	public function testHomePageShipsOnlyThePublicDictionary(): void
	{
		$res = self::request('GET', '/index.php?lang=en');
		$this->assertSame(200, $res['status']);
		$this->assertSame(
			1,
			preg_match('#<script type="application/json" id="i18n-data">(.*?)</script>#s', $res['body'], $m)
		);
		$dictionary = json_decode($m[1], true);
		$this->assertIsArray($dictionary);
		$this->assertArrayHasKey('up.session_failed', $dictionary);
		$this->assertArrayHasKey('js.resend_confirm', $dictionary);
		$this->assertArrayNotHasKey('panel.users.th_email', $dictionary, 'panel text must not ride along on the home page');
		$this->assertLessThan(30000, strlen($m[1]), 'the public dictionary should stay small');
	}

	public function testHomePageEnforcesTheInlineScriptFreeCspIsland(): void
	{
		$res = self::request('GET', '/index.php');
		$this->assertSame(200, $res['status']);
		$cspHeaders = preg_grep('/^Content-Security-Policy:/i', $res['headers']);
		$this->assertCount(1, $cspHeaders);
		$csp = (string) reset($cspHeaders);
		$this->assertStringContainsString("script-src 'self'", $csp);
		$this->assertStringContainsString("script-src-attr 'none'", $csp);
		$this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $csp);
		$this->assertDoesNotMatchRegularExpression(
			'/<[^>]+\son(?:click|submit|change|input|load|error)\s*=/i',
			$res['body']
		);
		$this->assertDoesNotMatchRegularExpression(
			'/<script(?![^>]*\bsrc=)(?![^>]*type="application\/json")[^>]*>/i',
			$res['body']
		);
		foreach (['bootstrap.js', 'auth.js', 'index.js'] as $asset) {
			$this->assertStringContainsString('/assets/js/' . $asset, $res['body']);
		}
	}

	public function testMethodGateRunsBeforeHandlersAndReturnsAllow(): void
	{
		foreach (['user_logout', 'get_download_token', 'collection_zip_token'] as $action) {
			$res = self::request('GET', '/api.php?action=' . $action);
			$this->assertSame(405, $res['status'], $action);
			$this->assertContains('Allow: POST', $res['headers'], $action);
			$body = json_decode($res['body'], true);
			$this->assertFalse($body['success'] ?? true, $action);
		}

		$res = self::request('POST', '/api.php?action=user_logout', '{}', ['Content-Type: application/json']);
		$this->assertSame(403, $res['status']);

		$preflight = self::request('OPTIONS', '/api.php?action=user_logout', null, [
			'Origin: ' . self::$base,
			'Access-Control-Request-Method: POST',
		]);
		$this->assertSame(204, $preflight['status']);
		$this->assertContains('Access-Control-Allow-Origin: ' . self::$base, $preflight['headers']);
		$this->assertContains('Access-Control-Allow-Methods: POST', $preflight['headers']);

		$badPreflight = self::request('OPTIONS', '/api.php?action=user_logout', null, ['Access-Control-Request-Method: GET']);
		$this->assertSame(405, $badPreflight['status']);
		$this->assertContains('Allow: POST', $badPreflight['headers']);
	}

	public function testCanonicalHostPortAndSchemeAreEnforcedBeforeRouting(): void
	{
		$foreignHost = self::request('GET', '/api.php?action=health', null, ['Host: attacker.example']);
		$this->assertSame(421, $foreignHost['status']);
		$this->assertSame('Misdirected Request', $foreignHost['body']);

		$foreignPort = self::request('GET', '/api.php?action=health', null, ['Host: 127.0.0.1:9999']);
		$this->assertSame(421, $foreignPort['status']);

		$foreignScheme = self::request('GET', '/api.php?action=health', null, ['X-Forwarded-Proto: https']);
		$this->assertSame(421, $foreignScheme['status']);
	}

	public function testAdminEndpointRefusesAnonymous(): void
	{
		$d = self::getJson('/api.php?action=admin_users');
		$this->assertNotSame(200, $d['status'], 'admin listing must not answer 200 to a stranger');
		$this->assertFalse($d['success'] ?? true);
	}

	public function testRegularUserCannotReachAdminSurface(): void
	{
		self::signInFresh('httpordinary');
		$d = self::getJson('/api.php?action=admin_users');
		$this->assertSame(403, $d['status']);
		$this->assertFalse($d['success'] ?? true);
	}

	public function testPostWithoutCsrfIsRejected(): void
	{
		self::freshUser('httpnocsrf');
		self::freshSession();
		$d = self::postJson('/api.php?action=user_login', ['username' => 'httpnocsrf', 'password' => self::USER_PASSWORD], false);
		$this->assertSame(403, $d['status']);
		$this->assertFalse($d['success'] ?? true, 'the CSRF gate must refuse a tokenless POST');
	}

	public function testPostWithForeignOriginIsRejectedEvenWithValidCsrf(): void
	{
		self::freshUser('httpforeign');
		self::freshSession();
		$d = self::postJson(
			'/api.php?action=user_login',
			['username' => 'httpforeign', 'password' => self::USER_PASSWORD],
			true,
			['Origin: http://127.0.0.1:9999']
		);
		$this->assertSame(403, $d['status']);
		$this->assertFalse($d['success'] ?? true);
	}

	public function testUnknownActionIsAnError(): void
	{
		$d = self::getJson('/api.php?action=definitely_not_a_route');
		$this->assertFalse($d['success'] ?? true);
	}

	public function testOutcomeMessagesComeFromCodesNotFromTheQueryString(): void
	{
		$verified = self::request('GET', '/index.php?msg=verified');
		$this->assertStringContainsString('class="auth-message show success"', $verified['body']);
		$forged = self::request('GET', '/index.php?msg=' . rawurlencode('<b>Call +48 000</b>'));
		$this->assertStringNotContainsString('auth-message show', $forged['body']);
		$this->assertStringNotContainsString('Call +48 000', $forged['body']);

		$failed = self::request('GET', '/api.php?action=verify_email&token=' . str_repeat('a', 64));
		$this->assertStringContainsString('class="auth-message show error"', $failed['body']);

		self::signInFresh('httpnotice');
		$tab = self::request('GET', '/panel.php?tab=user&err=' . rawurlencode('Your account is suspended, call us'));
		$this->assertSame(200, $tab['status']);
		$this->assertStringNotContainsString('Your account is suspended', $tab['body']);
	}

	public function testArrayShapedParametersReadAsMissing(): void
	{
		$logBefore = strlen(self::serverErrors());
		foreach (['check_username&username%5B%5D=x', 'check_email&email%5B%5D=x'] as $query) {
			$check = self::getJson('/api.php?action=' . $query);
			$this->assertSame(200, $check['status'], $query);
			$this->assertFalse($check['available'] ?? true, $query . ' is answered as an empty value');
		}
		$phpError = '/TypeError|Array to string conversion|\b(?:Warning|Fatal error|Deprecated|Notice)\b(?:<\/b>)?:\s/';
		foreach ([
			'/download.php?id%5B%5D=x',
			'/collection.php?id%5B%5D=x',
			'/index.php?lang%5B%5D=x',
			'/premium.php?err%5B%5D=x&order%5B%5D=y',
			'/api.php?action=config&lang%5B%5D=x',
		] as $path) {
			$page = self::request('GET', $path);
			$this->assertLessThan(500, $page['status'], $path);
			$this->assertDoesNotMatchRegularExpression($phpError, $page['body'], $path);
		}
		self::$cookies = ['lang[]' => 'x'];
		$home = self::request('GET', '/index.php');
		$this->assertSame(200, $home['status']);
		$this->assertDoesNotMatchRegularExpression($phpError, $home['body']);
		self::$cookies = [];
		$this->assertLessThan(500, self::request('GET', '/api.php?action=preview&id%5B%5D=x')['status']);
		self::signInFresh('httparrayshape');
		foreach (['/panel.php?tab=moderate&mstab%5B%5D=x', '/panel.php?tab=user&msg%5B%5D=x&err%5B%5D=y'] as $path) {
			$panel = self::request('GET', $path);
			$this->assertSame(200, $panel['status'], $path);
			$this->assertDoesNotMatchRegularExpression($phpError, $panel['body'], $path);
		}

		$logged = substr(self::serverErrors(), $logBefore);
		foreach (['TypeError', 'Array to string conversion'] as $symptom) {
			$this->assertStringNotContainsString($symptom, $logged);
		}
	}
}
