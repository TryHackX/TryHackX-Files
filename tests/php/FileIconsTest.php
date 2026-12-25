<?php

use PHPUnit\Framework\TestCase;

require_once PROJECT_ROOT . '/src/includes/file_icons.php';

final class FileIconsTest extends TestCase
{
	private static function fromScript(string $name, string $entry): array
	{
		$script = (string) file_get_contents(PROJECT_ROOT . '/public/assets/js/file-icons.js');
		self::assertSame(1, preg_match("/var {$name} = \\{(.*?)\n\t\\};/s", $script, $block));
		preg_match_all("/'?(\\w+)'?: {$entry}/", $block[1], $entries, PREG_SET_ORDER);
		return array_combine(array_column($entries, 1), array_map(static fn(array $found): array => array_slice($found, 2), $entries));
	}

	public function testThePagesAndTheScriptsNameEveryTypeAlike(): void
	{
		$this->assertEquals(fileIconMap(), self::fromScript('EXT', "\\['([^']+)', '([^']+)'\\]"));
		$kinds = self::fromScript('MIME_MAJOR', "'([^']+)'");
		$this->assertCount(4, $kinds);
		foreach ($kinds as $kind => [$icon]) {
			$this->assertSame($icon, fileTypeInfo('noending', $kind . '/any')['icon'], $kind);
		}
	}
}
