<?php

require_once PROJECT_ROOT . '/src/includes/Theme.php';

final class ThemeTest extends RepoTestCase
{
	protected function tearDown(): void
	{
		unset($_COOKIE['theme']);
		Database::setSetting('default_theme', 'auto');
	}

	public function testTheVisitorDecidesThenTheSite(): void
	{
		$this->assertSame(' data-theme="auto"', Theme::attributes());
		Database::setSetting('default_theme', 'light');
		$this->assertSame(' data-theme="light" class="light"', Theme::attributes());
		$_COOKIE['theme'] = 'dark';
		$this->assertSame(' data-theme="dark"', Theme::attributes());
		foreach (['"><script>', ['light'], ''] as $strange) {
			$_COOKIE['theme'] = $strange;
			$this->assertSame('light', Theme::chosen());
		}
		Database::setSetting('default_theme', 'pink');
		$this->assertSame('auto', Theme::chosen());
	}

	public function testEveryPageOfTheSiteHasTheTheme(): void
	{
		$pages = 0;
		foreach (['public', 'src/includes'] as $folder) {
			foreach (glob(PROJECT_ROOT . "/{$folder}/*.php") ?: [] as $file) {
				$source = (string) file_get_contents($file);
				if (basename($file) === 'install.php' || !preg_match('/^(?:.*return \')?<!DOCTYPE html>/m', $source)) {
					continue;
				}
				$pages++;
				$this->assertStringContainsString('Theme::attributes()', $source, basename($file));
				$this->assertMatchesRegularExpression('/Theme::script\(|head_meta\.php/', $source, basename($file));
				$this->assertStringNotContainsString("\$_COOKIE['theme']", $source, basename($file));
			}
		}
		$this->assertGreaterThanOrEqual(10, $pages);
	}
}
