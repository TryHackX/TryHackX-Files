<?php

require_once PROJECT_ROOT . '/src/includes/IconPacks.php';
require_once __DIR__ . '/IconPackage.php';

final class IconPacksTest extends RepoTestCase
{
	private string $zip;

	protected function setUp(): void
	{
		$this->zip = DATA_DIR . '/icon-package.zip';
		$this->tearDown();
	}

	protected function tearDown(): void
	{
		array_map(static fn(array $pack): bool => IconPacks::remove($pack['id']), IconPacks::all());
		@unlink($this->zip);
		foreach (['icon_pack', 'icon_style'] as $key) {
			Database::setSetting($key, $key === 'icon_style' ? 'solid' : '');
		}
	}

	/** @param array<string, mixed> $change */
	private function add(array $change = []): array
	{
		return IconPacks::import(IconPackage::build($this->zip, $change));
	}

	/** @param array<string, mixed> $change */
	private function refusal(array $change): string
	{
		try {
			$this->add($change);
		} catch (IconPackRefused $refused) {
			return $refused->getMessage();
		}
		return 'taken';
	}

	public function testOnlyFontsAndNamesAreTakenFromAPackage(): void
	{
		$pack = $this->add(['extra' => ['fontawesome-pro-7.3.1-web/js/all.js' => 'evil()', '../../outside.txt' => 'x', 'fontawesome-pro-7.3.1-web/webfonts/fa-solid-900.ttf' => 'x']]);
		$this->assertSame(['pro', '7.3.1', ['solid', 'regular', 'duotone'], true], [$pack['edition'], $pack['version'], $pack['styles'], $pack['brands']]);
		$this->assertSame('Font Awesome Pro 7.3.1', IconPacks::title($pack));
		$this->assertSame([$pack], IconPacks::all());
		$files = array_map(basename(...), glob(IconPacks::directory() . '/' . $pack['id'] . '/*') ?: []);
		$this->assertEqualsCanonicalizing(['solid.woff2', 'regular.woff2', 'duotone.woff2', 'brands.woff2', 'names.json', 'pack.json'], $files);

		$this->assertSame($pack['id'], IconPacks::import($this->zip)['id'], 'the same package is not kept twice');
		$this->assertCount(1, glob(IconPacks::directory() . '/{,.}[!.]*', GLOB_BRACE) ?: []);
		$this->assertTrue(IconPacks::remove($pack['id']));
		$this->assertSame([], IconPacks::all());
	}

	public function testTheStylesheetIsWrittenHereForTheIconsOfThisSite(): void
	{
		$pack = $this->add(['icons' => ['never-used' => '\\f999']]);
		$plain = IconPacks::css($pack, 'regular', false);
		foreach (['.fa-lock{--fa:"\\f023"}', '.fa-plus{--fa:"\\2b"}', '.fa-google{--fa:"\\f1a0"}', 'src:url(regular.woff2)', '"FH Icons","FH Icons Solid"', '@keyframes fh-icon-spin'] as $part) {
			$this->assertStringContainsString($part, $plain);
		}
		foreach (['never-used', 'evil', 'example.org', 'fa-ext-', 'fa-own-files', 'opacity'] as $part) {
			$this->assertStringNotContainsString($part, $plain);
		}
		$better = IconPacks::css($pack, 'solid', true);
		$this->assertGreaterThan(strrpos($better, '.fa-lock{--fa:"\\f023"}'), strrpos($better, '.fa-lock{--fa:"\\e998"}'), 'the better one has the last word');
		foreach (['.fa-own-files{--fa:"\\e18e"}', '.fa-ext-zip{--fa:"\\e5ee"}', '.fa-ext-epub{--fa:"\\e0c0"}'] as $part) {
			$this->assertStringContainsString($part, $better);
		}
		$this->assertStringNotContainsString('.fa-ext-mp3', $better, 'the package has no such icon');
	}

	public function testBothLayersOfADuotoneIconAreDrawn(): void
	{
		$this->assertStringContainsString('.fa-solid::after{content:var(--fa);opacity:.4;font-feature-settings:"ss01"}', IconPacks::css($this->add(), 'duotone', false));
		$old = IconPacks::css($this->add(['version' => '6.5.2']), 'duotone', false);
		$this->assertStringContainsString('.fa-solid::after{content:var(--fa2);opacity:.4}', $old);
		$this->assertStringContainsString('.fa-lock{--fa:"\\f023";--fa2:"\\f023\\f023"}', $old);
	}

	public function testWhatIsNotAWholePackageIsRefusedAndLeavesNothing(): void
	{
		foreach ([
			'version' => ['version' => '5.15.4'],
			'incomplete' => ['styles' => ['fa-regular-400']],
			'damaged' => ['font' => 'not a font'],
			'too_big' => ['font' => 'wOF2' . str_repeat("\0", 4194304)],
			'two_packages' => ['extra' => ['other/css/all.css' => 'x']],
			'not_font_awesome' => ['edition' => 'Copy'],
		] as $reason => $change) {
			$this->assertSame($reason, $this->refusal($change));
		}
		$zip = new ZipArchive();
		$zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString('photo.txt', 'x');
		$zip->close();
		foreach (['not_font_awesome' => null, 'not_a_zip' => 'PK no zip'] as $reason => $bytes) {
			$bytes === null || file_put_contents($this->zip, $bytes);
			try {
				IconPacks::import($this->zip);
				$this->fail($reason);
			} catch (IconPackRefused $refused) {
				$this->assertSame($reason, $refused->getMessage());
			}
		}
		$this->assertSame([], glob(IconPacks::directory() . '/{,.}[!.]*', GLOB_BRACE) ?: []);
	}

	public function testEveryReasonHasItsWords(): void
	{
		preg_match_all("/IconPackRefused\\('([a-z_]+)'/", (string) file_get_contents(PROJECT_ROOT . '/src/includes/IconPacks.php'), $reasons);
		$this->assertGreaterThan(9, count(array_unique($reasons[1])));
		$needed = [...array_map(static fn(string $reason): string => "panel.icons.err_$reason", array_values(array_unique($reasons[1]))), ...array_values(IconPacks::styleChoices())];
		$this->assertSame([], array_values(array_diff($needed, array_keys(require PROJECT_ROOT . '/src/lang/en.php'))));
	}

	public function testTheSiteDrawsAPackageOnlyWhileItIsThere(): void
	{
		$own = '/assets/fontawesome/css/all.min.css?v=' . APP_VERSION;
		$this->assertSame($own, IconPacks::stylesheet());
		$pack = $this->add();
		$this->assertSame($own, IconPacks::stylesheet(), 'adding is not choosing');
		Database::setSetting('icon_pack', $pack['id']);
		$this->assertMatchesRegularExpression('~^/iconpacks/' . $pack['id'] . '/solid-better-[0-9a-f]{8}\.css$~', IconPacks::stylesheet());
		Database::setSetting('icon_style', 'thin');
		$this->assertStringContainsString('/solid-better-', IconPacks::stylesheet(), 'a style that the package lacks');
		Database::setSetting('icon_style', 'regular');
		$this->assertStringContainsString('/regular-better-', IconPacks::stylesheet());
		IconPacks::remove($pack['id']);
		$this->assertSame($own, IconPacks::stylesheet());
	}

	public function testItsAddressReachesTheSiteThroughApache(): void
	{
		$address = IconPacks::address($this->add(), 'solid', true);
		$this->assertDoesNotMatchRegularExpression('~^/(icons|manual|javascript|cgi-bin)/~', $address, 'Apache on Debian answers these itself');
		preg_match_all('/^\s*RewriteRule \^(iconpacks\S+)\$ icons\.php\?pack=\$1&file=\$2 \[L\]$/m', (string) file_get_contents(PROJECT_ROOT . '/public/.htaccess'), $rules);
		$this->assertCount(1, $rules[1]);
		$this->assertSame(1, preg_match('~^' . $rules[1][0] . '$~', ltrim($address, '/'), $asked));
		$this->assertNotNull(IconPacks::serve($asked[1], $asked[2]));
	}

	public function testOnlyItsFontsAndStylesheetsAreServed(): void
	{
		$pack = $this->add();
		$sheet = basename(IconPacks::address($pack, 'regular', false));
		$this->assertSame(['type' => 'text/css; charset=utf-8', 'body' => IconPacks::css($pack, 'regular', false)], IconPacks::serve($pack['id'], $sheet));
		foreach (['solid', 'brands'] as $font) {
			$this->assertSame('font/woff2', IconPacks::serve($pack['id'], "$font.woff2")['type'] ?? null);
		}
		foreach ([[$pack['id'], 'pack.json'], [$pack['id'], 'names.json'], [$pack['id'], 'thin.woff2'], [$pack['id'], 'thin-plain-00000000.css'], [$pack['id'], '../' . $pack['id'] . '/solid.woff2'],
			[$pack['id'], "solid.woff2\n"], ['..', 'solid.woff2'], ['pro-7.3.1-00000000', 'solid.woff2'], ['', '']] as [$id, $file]) {
			$this->assertNull(IconPacks::serve($id, $file), "$id $file");
		}
	}

	public function testTheListOfUsedIconsIsTrue(): void
	{
		$used = [];
		foreach (['src/includes', 'public'] as $folder) {
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PROJECT_ROOT . '/' . $folder, FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file) {
				$path = strtr((string) $file, '\\', '/');
				if (preg_match('/\.(php|js)$/', $path) === 1 && !str_contains($path, '/fontawesome/') && !str_ends_with($path, '/IconPacks.php')) {
					preg_match_all('/(?<![\w-])fa-([a-z0-9]+(?:-[a-z0-9]+)*)(?![\w-])/', (string) file_get_contents($path), $found);
					$used = array_merge($used, $found[1]);
				}
			}
		}
		$not = ['solid', 'regular', 'brands', 'spin', 'ext', 'own-files'];
		$this->assertEqualsCanonicalizing(array_values(array_diff(array_unique($used), $not)), IconPacks::used(), 'src/includes/icon_names.php');
	}
}
