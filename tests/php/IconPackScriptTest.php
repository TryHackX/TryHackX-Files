<?php

require_once PROJECT_ROOT . '/src/includes/IconPacks.php';
require_once __DIR__ . '/IconPackage.php';

final class IconPackScriptTest extends RepoTestCase
{
	protected function tearDown(): void
	{
		Database::setSetting('icon_pack', '');
		Database::setSetting('icon_style', 'solid');
	}

	public function testAPackageIsAddedUsedAndRemovedFromTheCommandLine(): void
	{
		$zip = IconPackage::build(DATA_DIR . '/icon-package.zip', ['version' => '6.7.2']);
		[$code, $output] = self::runScript('icon-pack.php', ['add', $zip]);
		unlink($zip);
		$this->assertSame(0, $code, $output);
		$this->assertMatchesRegularExpression('/^pro-6\.7\.2-[0-9a-f]{8} +Font Awesome Pro 6\.7\.2, \d+ icons, styles: solid regular duotone$/m', $output);
		$id = strtok($output, ' ');

		$this->assertSame(64, self::runScript('icon-pack.php', ['use', $id, 'thin'])[0], 'a style that it lacks');
		$this->assertSame(0, self::runScript('icon-pack.php', ['use', $id, 'regular'])[0]);
		Database::invalidateSettingsCache();
		$this->assertSame([$id, 'regular'], [Database::getSetting('icon_pack'), Database::getSetting('icon_style')]);
		$this->assertStringContainsString("In use: $id, regular", self::runScript('icon-pack.php')[1]);
		$this->assertSame(64, self::runScript('icon-pack.php', ['remove', $id])[0], 'in use');

		$this->assertSame(0, self::runScript('icon-pack.php', ['use', 'built-in'])[0]);
		$this->assertSame(0, self::runScript('icon-pack.php', ['remove', $id])[0]);
		$this->assertSame([], IconPacks::all());
		foreach ([['add', __FILE__], ['use', $id], ['nothing']] as $arguments) {
			$this->assertSame(64, self::runScript('icon-pack.php', $arguments)[0], implode(' ', $arguments));
		}
	}
}
