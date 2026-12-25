<?php

final class LanguagePackTest extends RepoTestCase
{
	private const LINK = 'panel.prem.pp_sandbox_note';

	protected function tearDown(): void
	{
		foreach (glob(LanguagePack::directory() . '/*') ?: [] as $file) {
			unlink($file);
		}
		Lang::invalidateCache();
	}

	/** @return array<string, string> */
	private static function english(callable $wanted): array
	{
		return array_filter(Lang::shipped('en'), $wanted);
	}

	private static function save(string $code, array $strings): void
	{
		self::assertTrue(LanguagePack::write($code, $strings));
		Lang::invalidateCache();
	}

	public function testATextMayUseOnlyTheMarkupOfTheEnglishOne(): void
	{
		$plain = (string) array_key_first(self::english(static fn(string $text): bool => !str_contains($text, '<')));
		$strong = (string) array_key_first(self::english(static fn(string $text): bool => substr_count($text, '<') === 2 && str_contains($text, '<strong>')));
		$linked = self::english(static fn(string $text): bool => str_contains($text, '<a '));
		$link = (string) array_key_first($linked);
		preg_match('/<a [^>]*>/', $linked[$link], $match);
		foreach ([
			[$plain, 'Zwykły tekst & znaki "\'', true],
			[$plain, 'a < b', false],
			[$plain, '<strong>x</strong>', false],
			[$plain, '<button data-fh-click="deleteEverything()">x</button>', false],
			[$strong, 'Tekst <strong>ważny</strong>', true],
			[$strong, 'Tekst <em>ważny</em><br><code>x</code>', true],
			[$strong, 'Tekst <strong>bez końca', false],
			[$strong, 'Tekst </strong>na opak<strong> x </strong>', false],
			[$strong, '<strong class="fixed" data-fh-click="x()">ważny</strong>', false],
			[$strong, '<STRONG onclick=x>ważny</STRONG>', false],
			[$strong, '<script>x</script>', false],
			[$strong, '<strong>ważny</strong><img src=x onerror=y', false],
			[$link, 'Zobacz ' . $match[0] . 'tutaj</a>', true],
			[$link, 'Zobacz <a href="https://evil.example/">tutaj</a>', false],
			[$link, 'Zobacz ' . str_replace('<a ', '<a data-fh-click="x()" ', $match[0]) . 'tutaj</a>', false],
		] as [$key, $text, $kept]) {
			$checked = LanguagePack::check([$key => $text]);
			$this->assertSame($kept ? [$key => $text] : [], $checked['strings'], $text);
			$this->assertSame($kept ? [] : [$key], $checked['skipped']['markup'], $text);
		}
	}

	public function testWhatCannotBeShownIsLeftOutAndNamed(): void
	{
		$named = (string) array_key_first(self::english(static fn(string $text): bool => str_contains($text, ':name') && !str_contains($text, '<')));
		$keys = array_slice(array_keys(self::english(static fn(string $text): bool => !str_contains($text, ':') && !str_contains($text, '<'))), 0, 5);
		$checked = LanguagePack::check([
			$keys[0] => 'dobry', $keys[1] => '  ', $keys[2] => ['tablica'], $keys[3] => "z\xC3\x28y", $keys[4] => str_repeat('x', 10001),
			$named => 'bez zmiennej', 'no.such.key' => 'x', 7 => 'y',
		]);
		$this->assertSame([$keys[0] => 'dobry', $named => 'bez zmiennej'], $checked['strings']);
		$this->assertSame(['unknown' => ['no.such.key', '7'], 'markup' => [], 'invalid' => array_slice($keys, 1)], $checked['skipped']);
		$this->assertSame([$named], $checked['unfilled']);
	}

	public function testTheLanguagesOfTheProgramPassWithoutALoss(): void
	{
		foreach (Lang::SHIPPED as $code) {
			$checked = LanguagePack::check(Lang::shipped($code));
			$this->assertSame([[], [], [], []], [...array_values($checked['skipped']), $checked['unfilled']], $code);
			$this->assertSame(Lang::shipped($code), $checked['strings'], $code);
			$this->assertSame([], array_keys(array_diff_key(Lang::shipped('en'), $checked['strings'])), $code);
		}
	}

	public function testAMissingTextIsEnglishAndAThreeLetterCodeWorksInMail(): void
	{
		$english = Lang::shipped('en');
		self::save('fil', ['common.save' => 'I-save']);
		$this->assertSame('I-save', Lang::translateFor('fil', 'common.save'));
		$this->assertSame($english['common.cancel'], Lang::translateFor('fil', 'common.cancel'));
		$this->assertSame(Lang::shipped('pl')['common.cancel'], Lang::translateFor('pl', 'common.cancel'));
		$this->assertSame($english['common.cancel'], Lang::translateFor('en', 'common.cancel'));
		$this->assertSame('no.such.key', Lang::translateFor('fil', 'no.such.key'));
		$this->assertSame('FIL', Lang::available()['fil']);
		$this->assertSame(Lang::SHIPPED, array_slice(array_keys(Lang::available()), 0, 4));
	}

	public function testAnOwnVersionOfAShippedLanguageWinsAndBuiltInOnesCannotBeReplaced(): void
	{
		$spanish = Lang::shipped('es');
		foreach (['es', 'en', 'pl'] as $code) {
			self::save($code, ['common.save' => 'cambiado']);
		}
		$this->assertSame('cambiado', Lang::translateFor('es', 'common.save'));
		$this->assertSame($spanish['common.cancel'], Lang::translateFor('es', 'common.cancel'));
		$this->assertSame(Lang::shipped('en')['common.save'], Lang::translateFor('en', 'common.save'));
		$this->assertSame(Lang::shipped('pl')['common.save'], Lang::translateFor('pl', 'common.save'));
	}

	public function testAFileChangedByHandIsCheckedAgainWhenItIsRead(): void
	{
		self::save('de', ['common.save' => 'Speichern']);
		$path = LanguagePack::directory() . '/de.json';
		file_put_contents($path, json_encode(['common.save' => '<img src=x>', 'common.cancel' => 'Abbrechen']));
		$this->assertSame(['common.cancel' => 'Abbrechen'], LanguagePack::read('de'));
		file_put_contents($path, '{"common.save": "half');
		$this->assertSame([], LanguagePack::read('de'));
		foreach (['../de', 'DE', 'd', 'deutsch', "de\n"] as $code) {
			$this->assertFalse(LanguagePack::write($code, ['common.save' => 'x']), $code);
			$this->assertFalse(LanguagePack::exists($code), $code);
		}
		$this->assertSame(['de'], LanguagePack::codes());
	}

	public function testOldLanguageFilesAreCopiedOnce(): void
	{
		$old = DATA_DIR . '/old-lang';
		mkdir($old);
		foreach (['de' => ['common.save' => 'Speichern', 'common.cancel' => '<b>x</b>', 'gone.key' => 'x'], 'es' => ['common.save' => 'viejo'], 'broken' => []] as $code => $strings) {
			file_put_contents("{$old}/{$code}.php", '<?php return ' . var_export($strings, true) . ';');
		}
		LanguagePack::importOldFiles($old);
		$this->assertSame(['de'], LanguagePack::codes());
		$this->assertSame(['common.save' => 'Speichern'], LanguagePack::read('de'));
		self::save('de', ['common.save' => 'Sichern']);
		LanguagePack::importOldFiles($old);
		$this->assertSame(['common.save' => 'Sichern'], LanguagePack::read('de'));
		$this->assertFileExists($old . '/de.php', 'the old version may be needed again');
		self::removeTree($old);
	}
}
