<?php

require_once PROJECT_ROOT . '/src/includes/SitePages.php';

final class HttpSitePagesTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('site_pages', 'audit_log', 'rate_limits');
		self::setting('site_pages_index', '');
		self::setting('contact_email', '');
	}

	/** @return array<string, mixed> */
	private static function write(string $page, string $body, int $known = 0, string $language = 'en'): array
	{
		return self::postJson('/api.php?action=admin_site_page_save', ['page' => $page, 'language' => $language, 'body' => $body, 'known' => $known]);
	}

	private static function register(string $name): ?int
	{
		$made = self::postJson('/api.php?action=user_register', ['username' => $name, 'email' => $name . '@example.test', 'password' => self::USER_PASSWORD]);
		self::assertTrue($made['success'] ?? false, json_encode($made));
		$row = Database::getInstance()->prepare('SELECT `terms_accepted_at` FROM `' . Database::table('users') . '` WHERE `username` = ?');
		$row->execute([$name]);
		$at = $row->fetchColumn();
		return $at === null ? null : (int) $at;
	}

	public function testWithoutTextsNothingPointsAtThePages(): void
	{
		$this->assertSame(404, self::request('GET', '/page.php?name=rules')['status']);
		$this->assertSame(404, self::request('GET', '/page.php?name=nothing')['status']);
		$home = self::request('GET', '/index.php?lang=en')['body'];
		$this->assertStringNotContainsString('/rules"', $home);
		$this->assertStringNotContainsString('consent-note', $home);
		self::refreshCsrf();
		$this->assertNull(self::register('before_rules'));
	}

	public function testAWrittenPageIsLinkedShownAndAcceptedWithAnAccount(): void
	{
		self::signInAdmin();
		$this->assertTrue(self::write('rules', "# Be nice\n\nNo <b>bold</b> moves.")['success'] ?? false);
		$this->assertTrue(self::write('privacy', 'We keep [[what?]]')['success'] ?? false);
		self::freshSession();

		$page = self::request('GET', '/page.php?name=rules&lang=en');
		$this->assertSame(200, $page['status']);
		$this->assertStringContainsString('<h2>Be nice</h2>', $page['body']);
		$this->assertStringContainsString('No &lt;b&gt;bold&lt;/b&gt; moves.', $page['body']);
		$this->assertSame(404, self::request('GET', '/page.php?name=privacy')['status'], 'a draft');

		$home = self::request('GET', '/index.php?lang=en')['body'];
		$this->assertStringContainsString(self::$base . '/rules"', $home);
		$this->assertStringNotContainsString(self::$base . '/privacy"', $home);
		$this->assertSame(2, substr_count($home, 'class="consent-note"'), 'under the upload field and under the sign-up form');
		self::refreshCsrf();
		$this->assertEqualsWithDelta(time(), self::register('after_rules'), 60);
	}

	public function testATextChangedElsewhereIsNotOverwritten(): void
	{
		self::signInAdmin();
		$first = self::write('contact', 'One');
		$this->assertSame(409, self::write('contact', 'Two')['status']);
		$read = self::getJson('/api.php?action=admin_site_page&page=contact&language=en');
		$this->assertSame(['One', $first['updated_at'], self::ADMIN], [$read['body'], $read['updated_at'], $read['updated_by']]);
		$this->assertStringContainsString('{email}', $read['template']);
		$this->assertTrue(self::write('contact', 'Two', $first['updated_at'])['success'] ?? false);
		$this->assertSame(404, self::write('other', 'x')['status']);
		$this->assertSame(404, self::write('rules', 'x', 0, 'xx')['status']);
		$this->assertSame(422, self::write('rules', str_repeat('a', SitePages::LONGEST + 1))['status']);
		$this->assertStringContainsString('<strong>x</strong>', self::postJson('/api.php?action=admin_site_page_preview', ['body' => '**x**'])['html'] ?? '');
	}

	public function testOnlyAnAdministratorWritesThem(): void
	{
		self::signInFresh('page_writer');
		$this->assertSame(403, self::write('rules', 'Mine')['status']);
		$this->assertSame(403, self::getJson('/api.php?action=admin_site_pages')['status']);
		$this->assertSame(403, self::postJson('/api.php?action=admin_site_page_preview', ['body' => 'x'])['status']);
	}

	public function testRobotsAndSecurityHaveTheirFiles(): void
	{
		$robots = self::request('GET', '/robotstxt.php');
		$this->assertStringContainsString('Disallow: /api', $robots['body']);
		$this->assertStringNotContainsString('Set-Cookie', implode("\n", $robots['headers'] ?? []));
		$this->assertSame(404, self::request('GET', '/securitytxt.php')['status']);
		self::setting('contact_email', 'security@example.test');
		$security = self::request('GET', '/securitytxt.php')['body'];
		$this->assertStringContainsString("Contact: mailto:security@example.test\n", $security);
		$this->assertSame(1, preg_match('/^Expires: (\S+)$/m', $security, $expires));
		$this->assertGreaterThan(time() + 90 * 86400, strtotime($expires[1]));
		$this->assertLessThan(time() + 365 * 86400, strtotime($expires[1]));
	}

	public function testAWrongContactAddressIsRefused(): void
	{
		self::signInAdmin();
		$form = ['setting_group' => 'site', 'upload_parallel' => '3', 'contact_email' => 'not an address'];
		$page = self::postForm('/panel.php?tab=settings&stab=site&lang=en', $form + ['action' => 'save_settings']);
		$this->assertStringContainsString(self::english('panel.ctl.contact_bad'), $page['body']);
		$this->assertSame('', (string) Database::getSetting('contact_email', ''));
	}

	public function testAWrongAddressShowsAPageOfTheSiteAndAProgramGetsData(): void
	{
		$page = self::request('GET', '/error.php?lang=en', null, ['Accept: text/html,*/*']);
		$this->assertSame(404, $page['status']);
		$this->assertStringContainsString(self::english('error.not_found_text'), $page['body']);
		$program = self::request('GET', '/error.php?lang=en', null, ['Accept: */*']);
		$this->assertSame(404, $program['status']);
		$this->assertFalse(json_decode($program['body'], true)['success'] ?? null);
	}

	public function testPagesOfFilesStayOutOfSearchResultsUnlessTheOwnerWantsThem(): void
	{
		$id = self::storeFile('open.txt', 'hello');
		$noindex = '<meta name="robots" content="noindex">';
		$this->assertStringContainsString($noindex, self::request('GET', '/download.php?id=' . $id)['body']);
		self::setting('search_engines', '1');
		$this->assertStringNotContainsString($noindex, self::request('GET', '/download.php?id=' . $id)['body']);
	}
}
