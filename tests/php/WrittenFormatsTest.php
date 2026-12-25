<?php

final class WrittenFormatsTest extends RepoTestCase
{
	/** @return array{sizes: list<array{0: int, 1: array<string, string>}>, days: list<array{0: string, 1: array<string, string>}>} */
	private static function examples(): array
	{
		return json_decode((string) file_get_contents(__DIR__ . '/fixtures/written-formats.json'), true, 512, JSON_THROW_ON_ERROR);
	}

	public function testDaysAndSizesFollowTheLanguage(): void
	{
		$examples = self::examples();
		foreach ($examples['sizes'] as [$bytes, $expected]) {
			foreach ($expected as $language => $text) {
				$this->assertSame($text, formatSize($bytes, $language), $language);
			}
		}
		foreach ($examples['days'] as [$day, $expected]) {
			foreach ($expected as $language => $text) {
				$this->assertSame($text, Clock::date((int) strtotime($day), $language), $language);
			}
		}
		$this->assertSame('0 B', formatSize(null, 'pl'));
		$this->assertSame('0 B', formatSize(-5, 'pl'));
	}

	public function testAMessageIsWrittenInTheLanguageOfItsReader(): void
	{
		$this->truncate('users', 'notifications', 'notification_prefs', 'mail_outbox');
		$message = static fn(string $language, string $type, array $data): string =>
			(new ReflectionMethod(Notifications::class, 'renderMessage'))->invoke(null, $type, 'a.txt', 1, $data, $language);
		$end = (int) strtotime('2026-10-10 12:00');
		foreach (['pl' => '10 paź 2026', 'en' => 'Oct 10, 2026'] as $language => $day) {
			$this->assertStringContainsString($day, $message($language, 'plan.granted', Notifications::until($end)));
			$this->assertStringContainsString($day . ', 12:00 ', $message($language, 'security.devices', ['when' => ['moment' => $end], 'ip' => '?']));
		}
		$many = ['date' => ['days' => [[$end, 3], [$end + 86400, 1]], 'more' => true]];
		$this->assertStringContainsString('Oct 10, 2026 (3), Oct 11, 2026 (1), …', $message('en', 'file.expiring', $many));
		$this->assertStringContainsString('1,91 MiB', $message('pl', 'storage.reclaimed', ['size' => ['size' => 2000000], 'files' => 1]));
		$this->assertStringContainsString('10.10.2026', $message('en', 'plan.granted', ['until' => '10.10.2026']), 'as an older version stored it');
	}
}
