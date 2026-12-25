<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class HttpLanguageChoiceTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		foreach (['enabled_languages', Lang::LIST_SWITCHER, Lang::LIST_USERS] as $setting) {
			self::setting($setting, '');
		}
		self::setting('default_language', 'pl');
		self::freshSession();
	}

	private static function language(string $path = '/index.php', ?string $browser = null): string
	{
		$page = self::request('GET', $path, null, $browser === null ? [] : ['Accept-Language: ' . $browser])['body'];
		preg_match('/<html lang="([a-z]+)"/', $page, $match);
		return $match[1] ?? '';
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function browsers(): array
	{
		return [
			'a language the site has' => ['1', 'es-ES,es;q=0.9,en;q=0.5', 'es'],
			'the second choice' => ['1', 'de-DE,de;q=0.9,en;q=0.5', 'en'],
			'none of them' => ['1', 'de-DE,de;q=0.9', 'pl'],
			'a robot without a language' => ['1', '', 'pl'],
			'detection switched off' => ['0', 'es-ES,es;q=0.9', 'pl'],
		];
	}

	#[DataProvider('browsers')]
	public function testWhoeverPickedNothingGetsTheLanguageOfTheBrowser(string $detect, string $browser, string $expected): void
	{
		self::setting('detect_browser_language', $detect);
		$this->assertSame($expected, self::language('/index.php', $browser));
		$this->assertSame('zh', self::language('/index.php?lang=zh', $browser));
		$this->assertSame('zh', self::language('/index.php', $browser), 'a choice comes first');
	}

	public function testALanguageHiddenFromVisitorsIsNotPickedForThem(): void
	{
		self::setting(Lang::LIST_USERS, 'pl,en');
		$this->assertSame('en', self::language('/index.php', 'es-ES,es;q=0.9,en;q=0.5'));
	}

	/** @return array<string, mixed> */
	private static function account(int $id): array
	{
		return Database::getUserById($id) ?? [];
	}

	public function testThePickInTheHeaderLastsForSomebodySignedIn(): void
	{
		$id = self::signInFresh('httplanguage', ['language' => 'pl']);
		$this->assertSame('pl', self::language());
		$this->assertSame('en', self::language('/index.php?lang=en'));
		$this->assertSame('en', self::language());
		$this->assertSame('en', self::language('/premium.php'));
		$refused = self::postJson('/api.php?action=user_set_language', ['language' => 'xx']);
		$this->assertSame(Lang::shipped('en')['api.lang_unknown'], $refused['error'] ?? '', 'the answers of the server too');
		$this->assertSame('pl', self::account($id)['language'], 'opening a link changes no account');

		self::postJson('/api.php?action=user_logout', []);
		self::signIn('httplanguage');
		$this->assertSame('pl', self::language(), 'the account speaks its own language again');
	}

	public function testSavingALanguageReplacesThePick(): void
	{
		$id = self::signInFresh('httpsaved', ['language' => 'pl']);
		$this->assertSame('en', self::language('/index.php?lang=en'));
		$this->assertTrue(self::postJson('/api.php?action=user_set_language', ['language' => 'es'])['success'] ?? false);
		$this->assertSame(['es', 'es'], [self::language(), self::account($id)['language']]);
	}

	public function testALanguageNotOfferedForAccountsLastsForTheSession(): void
	{
		self::setting(Lang::LIST_USERS, 'pl,en');
		$id = self::signInFresh('httphidden', ['language' => 'pl']);
		$this->assertSame('es', self::language('/index.php?lang=es'));
		$this->assertFalse(self::postJson('/api.php?action=user_set_language', ['language' => 'es'])['success'] ?? true);
		$this->assertSame(['es', 'pl'], [self::language(), self::account($id)['language']]);
	}

	public function testTheFirstPageOfARememberedVisitorIsInTheirLanguage(): void
	{
		self::setting('login_remember_enabled', '1');
		$id = self::freshUser('httpreturning', self::USER_PASSWORD, ['language' => 'en']);
		self::freshSession();
		self::$cookies[RememberTokenRepository::COOKIE] = RememberTokenRepository::issue($id, 86400, '203.0.113.9', 'Laptop/1.0');
		$this->assertSame('en', self::language());
	}

	public function testThePanelIsLoadedAgainInAnotherLanguage(): void
	{
		self::signInAdmin();
		$this->assertMatchesRegularExpression('/<body[^>]* data-lang-reload>/', self::request('GET', '/panel.php')['body']);
		$this->assertStringNotContainsString('data-lang-reload', self::request('GET', '/index.php')['body'], 'an upload may be running there');
	}
}
