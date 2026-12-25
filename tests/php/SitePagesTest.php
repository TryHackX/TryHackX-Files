<?php

require_once PROJECT_ROOT . '/src/includes/SiteOptions.php';
require_once PROJECT_ROOT . '/src/includes/SitePages.php';

final class SitePagesTest extends RepoTestCase
{
	private const SETTINGS = ['site_pages_index', 'contact_email', 'auto_delete_days', 'default_language', 'traffic_detail_days', 'report_retention_months'];

	/** @var array<string, mixed> */
	private array $before = [];

	protected function setUp(): void
	{
		self::emptyTables('site_pages');
		$this->before = Database::getAllSettings();
		foreach (['site_pages_index', 'contact_email', 'auto_delete_days'] as $setting) {
			Database::setSetting($setting, '');
		}
	}

	private static function speak(string $language): void
	{
		(new ReflectionProperty(Lang::class, 'current'))->setValue(null, $language);
		(new ReflectionProperty(Lang::class, 'booted'))->setValue(null, true);
	}

	protected function tearDown(): void
	{
		self::speak('pl');
		$forget = Database::getInstance()->prepare('DELETE FROM `' . Database::table('settings') . '` WHERE `setting_key` = ?');
		foreach (self::SETTINGS as $setting) {
			isset($this->before[$setting]) ? Database::setSetting($setting, (string) $this->before[$setting]) : $forget->execute([$setting]);
		}
		Database::invalidateSettingsCache();
	}

	public function testAPageIsShownOnceItsTextIsFinished(): void
	{
		$this->assertSame([], SitePages::shown());
		SitePages::save('rules', 'pl', 'Prowadzi: [[nazwa]]', 0);
		$this->assertSame(['rules' => ['pl' => 'draft'], 'privacy' => [], 'contact' => []], SitePages::states());
		$this->assertSame([], SitePages::shown());
		$this->assertNull(SitePages::find('rules'));

		SitePages::save('rules', 'pl', 'Prowadzi: Jan', 0);
		SitePages::save('contact', 'en', 'Write to us', 0);
		$this->assertSame(['rules', 'contact'], SitePages::shown());

		SitePages::save('rules', 'pl', "  \n", 0);
		$this->assertSame(['contact'], SitePages::shown());
	}

	public function testAVisitorReadsTheirLanguageElseTheOneOfTheSiteElseAny(): void
	{
		Database::setSetting('default_language', 'pl');
		SitePages::save('rules', 'es', 'es', 0);
		self::speak('en');
		$this->assertSame('es', SitePages::find('rules')['lang'], 'better any than none');
		SitePages::save('rules', 'pl', 'pl', 0);
		$this->assertSame('pl', SitePages::find('rules')['lang'], 'the language of the site');
		SitePages::save('rules', 'en', 'en', 0);
		$this->assertSame('en', SitePages::find('rules')['lang']);
	}

	public function testNumbersComeFromTheSettingsAndALineAboutNothingDisappears(): void
	{
		self::speak('pl');
		Database::setSetting('traffic_detail_days', '1');
		Database::setSetting('report_retention_months', '3');
		$text = "Dziennik: {log_days}, zgłoszenia: {report_months}.\n\n- Pliki usuwamy po {file_days}.\n- Pisz: [{email}](mailto:{email}).\n- {unknown} zostaje";
		$html = SitePages::html($text);
		$this->assertStringContainsString('Dziennik: 1 dzień, zgłoszenia: 3 miesiące.', $html);
		$this->assertStringNotContainsString('Pliki usuwamy', $html);
		$this->assertStringNotContainsString('Pisz', $html);
		$this->assertStringContainsString('{unknown} zostaje', $html);

		Database::setSetting('auto_delete_days', '30');
		Database::setSetting('contact_email', 'kontakt@example.test');
		$html = SitePages::html($text);
		$this->assertStringContainsString('<li>Pliki usuwamy po 30 dni.</li>', $html);
		$this->assertStringContainsString('<a href="mailto:kontakt@example.test">kontakt@example.test</a>', $html);
	}

	public function testATextNeverBringsMarkup(): void
	{
		$html = SitePages::html('<script>evil()</script> [x](javascript:evil()) [y](mailto:a@b.c?subject="><img src=x>)');
		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringNotContainsString('<img', $html);
		$this->assertStringNotContainsString('href="javascript', $html);
	}

	public function testDaysAndMonthsHaveTheirPolishEndings(): void
	{
		self::speak('pl');
		$this->assertSame(
			['1 dzień', '2 dni', '30 dni', '1 miesiąc', '3 miesiące', '12 miesięcy', '22 miesiące', '25 miesięcy'],
			[Lang::days(1), Lang::days(2), Lang::days(30), Lang::months(1), Lang::months(3), Lang::months(12), Lang::months(22), Lang::months(25)]
		);
		self::speak('en');
		$this->assertSame(['1 day', '2 days', '1 month', '12 months'], [Lang::days(1), Lang::days(2), Lang::months(1), Lang::months(12)]);
	}

	public function testEveryLanguageHasItsTemplatesWithTheSameValuesAndGaps(): void
	{
		$known = array_keys(SitePages::values());
		foreach (array_keys(SitePages::PAGES) as $page) {
			$english = SitePages::template($page, 'en');
			preg_match_all('/\{([a-z_]+)\}/', $english, $values);
			$this->assertNotSame([], $values[1], $page);
			$this->assertSame([], array_diff($values[1], $known), $page);
			foreach (Lang::SHIPPED as $language) {
				$text = SitePages::template($page, $language);
				preg_match_all('/\{([a-z_]+)\}/', $text, $own);
				$this->assertSame($values[1], $own[1], "$page, $language");
				$this->assertCount(count(SitePages::gaps($english)), SitePages::gaps($text), "$page, $language");
				$this->assertSame(substr_count($english, "\n# "), substr_count($text, "\n# "), "$page, $language");
				$this->assertSame($language === 'en', $text === $english, "$page, $language");
			}
			$this->assertSame($english, SitePages::template($page, 'de'), 'a language added later starts from the English text');
		}
		$this->assertSame('', SitePages::template('rules', '../en') === SitePages::template('rules', 'en') ? '' : 'read something else');
	}

	public function testTheServerKnowsTheAddressOfEveryPage(): void
	{
		preg_match('/RewriteRule \^\(([a-z|]+)\)\/\?\$ page\.php\?name=\$1/', (string) file_get_contents(PROJECT_ROOT . '/public/.htaccess'), $rule);
		$this->assertSame(array_keys(SitePages::PAGES), explode('|', $rule[1] ?? ''));
	}
}
