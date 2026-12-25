<?php

final class HttpLanguagesTest extends HttpTestCase
{
	private const DIRECTORY = TEST_HTTP_DATA . '/lang';

	protected function setUp(): void
	{
		parent::setUp();
		self::removeTree(self::DIRECTORY);
		foreach (['enabled_languages', Lang::LIST_SWITCHER, Lang::LIST_USERS] as $setting) {
			Database::setSetting($setting, '');
		}
		self::setting('default_language', 'en');
		self::signInAdmin();
	}

	private static function call(string $action, array $payload): array
	{
		return self::postJson('/api.php?action=admin_language_' . $action, $payload);
	}

	/** @return array<string, mixed> */
	private static function row(string $code): array
	{
		return array_column(self::getJson('/api.php?action=admin_languages')['languages'], null, 'code')[$code] ?? [];
	}

	public function testALanguageIsAddedShownFilledInAndRemoved(): void
	{
		$english = Lang::shipped('en');
		$half = array_slice($english, 0, intdiv(count($english), 2), true);
		$changes = ['home.drop_text' => 'Ilagay dito ang mga file', 'common.close' => '<button data-fh-click="x()">x</button>', 'old.key' => 'x'];
		$answer = self::call('upload', ['code' => 'fil', 'strings' => $changes + $half]);
		$this->assertTrue($answer['success'], json_encode($answer));
		$this->assertFalse($answer['enabled'], 'it can be finished before anybody sees it');
		$this->assertSame(['unknown' => ['n' => 1, 'keys' => ['old.key']], 'markup' => ['n' => 1, 'keys' => ['common.close']]], $answer['left_out']);
		$row = self::row('fil');
		$this->assertSame([false, true, false, count($english)], [$row['enabled'], $row['added'], $row['shipped'], $row['total']]);
		$this->assertSame((int) floor(100 * $row['strings'] / $row['total']), $row['coverage']);
		$this->assertLessThan(51, $row['coverage']);
		$this->assertSame('pl,en,es,zh', Database::getSetting('enabled_languages', ''));

		$this->assertTrue(self::call('toggle', ['code' => 'fil', 'enabled' => true])['success']);
		self::freshSession();
		self::setting('default_language', '');
		$page = self::request('GET', '/index.php', null, ['Accept-Language: fil-PH,fil;q=0.9,en;q=0.5'])['body'];
		self::setting('default_language', 'en');
		$this->assertStringContainsString('Ilagay dito ang mga file', $page);
		$this->assertStringContainsString('<html lang="fil"', $page);
		$this->assertStringNotContainsString(Lang::shipped('pl')['common.cancel'] . '<', $page, 'a gap is English, not Polish');

		self::signInAdmin();
		$missing = self::getJson('/api.php?action=admin_language_export&code=fil&missing=1')['strings'];
		$this->assertSame($row['total'] - $row['strings'], count($missing));
		$this->assertTrue(self::call('upload', ['code' => 'fil', 'strings' => $missing, 'keep' => true])['success']);
		$this->assertSame([100, true], [self::row('fil')['coverage'], self::row('fil')['enabled']]);
		$this->assertSame('Ilagay dito ang mga file', self::getJson('/api.php?action=admin_language_export&code=fil')['strings']['home.drop_text']);

		self::setting('default_language', 'fil');
		$this->assertTrue(self::call('delete', ['code' => 'fil'])['success']);
		$this->assertSame([[], 'pl', 'pl,en,es,zh'], [self::row('fil'), Database::getSetting('default_language', ''), Database::getSetting('enabled_languages', '')]);
	}

	public function testEnglishCopiedToANewCodeLosesNothing(): void
	{
		$this->assertTrue(self::call('duplicate', ['source' => 'en', 'code' => 'qqe'])['success']);
		$this->assertSame(100, self::row('qqe')['coverage']);
		$this->assertSame('api.lang_exists', self::errorKey(self::call('duplicate', ['source' => 'en', 'code' => 'qqe'])));
		$exported = self::getJson('/api.php?action=admin_language_export&code=en')['strings'];
		$answer = self::call('upload', ['code' => 'qqf', 'strings' => $exported]);
		$this->assertSame([], $answer['left_out']);
		$this->assertSame($exported, self::getJson('/api.php?action=admin_language_export&code=qqf')['strings']);
	}

	public function testAShippedLanguageIsChangedAndRestored(): void
	{
		$this->assertTrue(self::call('upload', ['code' => 'es', 'strings' => ['common.save' => 'Grabar']])['success']);
		$this->assertSame([true, true, true, 100], [self::row('es')['added'], self::row('es')['shipped'], self::row('es')['enabled'], self::row('es')['coverage']]);
		$this->assertTrue(self::call('delete', ['code' => 'es'])['success']);
		$this->assertSame([false, true], [self::row('es')['added'], self::row('es')['enabled']]);
		$this->assertSame('api.lang_builtin', self::errorKey(self::call('delete', ['code' => 'es'])));
		$this->assertSame('api.lang_builtin_upload', self::errorKey(self::call('upload', ['code' => 'en', 'strings' => ['common.save' => 'x']])));
	}

	public function testAFailedSaveSaysWhyAndLeavesTheListAlone(): void
	{
		file_put_contents(self::DIRECTORY, 'not a folder');
		try {
			foreach ([['upload', ['code' => 'de', 'strings' => ['common.save' => 'Speichern']]], ['duplicate', ['source' => 'en', 'code' => 'de']]] as [$action, $payload]) {
				$this->assertSame('api.lang_write_failed', self::errorKey(self::call($action, $payload)));
				$this->assertSame('', Database::getSetting('enabled_languages', 'x'));
			}
		} finally {
			unlink(self::DIRECTORY);
		}
	}

	private static function errorKey(array $answer): string
	{
		self::assertFalse($answer['success'] ?? true, json_encode($answer));
		return (string) array_search($answer['error'], Lang::shipped('en'), true);
	}
}
