<?php

require_once PROJECT_ROOT . '/src/includes/SystemHealth.php';

final class SafeBrowsingTest extends RepoTestCase
{
	private const NOW = 1800000000;
	private const HOUR = 3600;

	/** @var list<string> */
	private array $asked = [];

	protected function setUp(): void
	{
		$this->truncate('users', 'notifications', 'notification_prefs');
		self::makeUser(['username' => 'boss', 'role' => 'admin']);
		Database::setSetting('safe_browsing_state', '');
		Database::setSetting('safe_browsing_enabled', '1');
		Database::setSecretSetting('safe_browsing_key', 'a key & more');
	}

	protected function tearDown(): void
	{
		ProviderHttp::setTransport(null);
		Database::setSecretSetting('safe_browsing_key', '');
		Database::setSetting('safe_browsing_state', '');
	}

	private function answers(int $status, string $body): void
	{
		ProviderHttp::setTransport(function (string $url) use ($status, $body): array {
			$this->asked[] = $url;
			return ['status' => $status, 'body' => $body];
		});
	}

	/** @param list<list<string>> $types */
	private function googleSays(array $types): void
	{
		$this->answers(200, (string) json_encode([
			'threats' => array_map(static fn(array $of): array => ['url' => 'x', 'threatTypes' => $of], $types), 'cacheDuration' => '300s',
		]));
	}

	/** @return list<string> */
	private static function messages(): array
	{
		$render = new ReflectionMethod(Notifications::class, 'renderMessage');
		$rows = Database::getInstance()->query('SELECT * FROM `' . Database::table('notifications') . '` ORDER BY `id`')->fetchAll(PDO::FETCH_ASSOC);
		return array_map(static fn(array $row): string => $render->invoke(null, $row['type'], '', 1, json_decode((string) $row['data'], true) ?: [], 'en'), $rows);
	}

	public function testNothingIsAskedWithoutAKeyOrWhenSwitchedOff(): void
	{
		$this->googleSays([['MALWARE']]);
		Database::setSetting('safe_browsing_enabled', '0');
		$this->assertSame('switched off', SafeBrowsing::sweep(self::NOW));
		Database::setSetting('safe_browsing_enabled', '1');
		Database::setSecretSetting('safe_browsing_key', '');
		$this->assertSame('switched off', SafeBrowsing::sweep(self::NOW));
		$this->assertSame([], $this->asked);
		$this->assertArrayNotHasKey('browsers', SystemHealth::checks());
	}

	public function testGoogleIsAskedOnceADayAndOnlyAboutTheAddressOfTheSite(): void
	{
		$this->answers(200, '{"cacheDuration":"300s"}');
		foreach ([0, 1, 23, 24, 25] as $hour) {
			SafeBrowsing::sweep(self::NOW + $hour * self::HOUR);
		}
		$this->assertCount(2, $this->asked);
		parse_str((string) parse_url($this->asked[0], PHP_URL_QUERY), $sent);
		$this->assertEquals(['urls' => filehostUrl('/'), 'alt' => 'json', 'key' => 'a key & more'], $sent);
		$this->assertStringStartsWith('https://safebrowsing.googleapis.com/v5/urls:search?', $this->asked[0]);
		$this->assertSame([], self::messages());
		$this->assertSame('ok', SystemHealth::checks()['browsers']['state']);
	}

	public function testAWarningIsToldOnceAndSoIsItsEnd(): void
	{
		$this->googleSays([['MALWARE', 'SOCIAL_ENGINEERING'], ['MALWARE', 'SOMETHING_NEW']]);
		SafeBrowsing::sweep(self::NOW);
		$this->assertSame('down', SystemHealth::checks()['browsers']['state']);
		$this->assertSame(0, SystemHealth::report(['browsers' => ['state' => 'down']], self::NOW + 86400)['told'], 'one letter is enough');
		SafeBrowsing::sweep(self::NOW + self::HOUR - 1);
		SafeBrowsing::sweep(self::NOW + self::HOUR);
		$this->assertCount(2, $this->asked, 'every hour while something is wrong');
		$this->googleSays([]);
		SafeBrowsing::sweep(self::NOW + 2 * self::HOUR);
		SafeBrowsing::sweep(self::NOW + 27 * self::HOUR);
		[$warned, $cleared] = self::messages();
		$this->assertStringContainsString('(malware, phishing, another reason)', $warned);
		$this->assertStringContainsString('took the warning back', $cleared);
		$this->assertCount(2, self::messages());
	}

	public function testNoAnswerChangesNoVerdictAndSaysWhy(): void
	{
		$this->googleSays([['MALWARE']]);
		SafeBrowsing::sweep(self::NOW);
		$this->answers(400, '{"error":{"code":400,"message":"API key not valid."}}');
		$this->assertStringContainsString('API key not valid.', SafeBrowsing::sweep(self::NOW + self::HOUR));
		$this->assertSame(['MALWARE'], SafeBrowsing::state()['threats']);
		$this->assertCount(1, self::messages());

		Database::setSetting('safe_browsing_state', '');
		foreach ([[0, ''], [502, '<html>'], [200, 'not JSON']] as $i => [$status, $body]) {
			$this->answers($status, $body);
			SafeBrowsing::sweep(self::NOW + (10 + $i) * self::HOUR);
			$this->assertNotSame('', SafeBrowsing::state()['error'], $body);
			$this->assertSame('warn', SystemHealth::checks()['browsers']['state']);
		}
		$this->assertCount(1, self::messages());
	}
}
