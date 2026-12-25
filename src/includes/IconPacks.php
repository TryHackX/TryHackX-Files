<?php

require_once __DIR__ . '/SiteOptions.php';

final class IconPackRefused extends RuntimeException
{
	/** @param array<string, int|string> $params */
	public function __construct(string $reason, public readonly array $params = [])
	{
		parent::__construct($reason);
	}
}

/**
 * A Font Awesome package of the operator's own, usually Pro, whose licence keeps it out of this repository. From the zip
 * that fontawesome.com gives, only two things are taken: the fonts, and the names of the icons with their code points.
 * The stylesheet visitors get is written here (css()), for the icons this site draws; nothing of the package's is served.
 */
final class IconPacks
{
	/** style => [its font in the package, weight]. The rest of what Pro has holds only some of the icons. */
	public const STYLES = [
		'solid' => ['fa-solid-900', 900],
		'regular' => ['fa-regular-400', 400],
		'light' => ['fa-light-300', 300],
		'thin' => ['fa-thin-100', 100],
		'duotone' => ['fa-duotone-900', 900],
		'duotone-regular' => ['fa-duotone-regular-400', 400],
		'duotone-light' => ['fa-duotone-light-300', 300],
		'duotone-thin' => ['fa-duotone-thin-100', 100],
		'sharp-solid' => ['fa-sharp-solid-900', 900],
		'sharp-regular' => ['fa-sharp-regular-400', 400],
		'sharp-light' => ['fa-sharp-light-300', 300],
		'sharp-thin' => ['fa-sharp-thin-100', 100],
		'sharp-duotone-solid' => ['fa-sharp-duotone-solid-900', 900],
		'sharp-duotone-regular' => ['fa-sharp-duotone-regular-400', 400],
		'sharp-duotone-light' => ['fa-sharp-duotone-light-300', 300],
		'sharp-duotone-thin' => ['fa-sharp-duotone-thin-100', 100],
	];

	/** The icon of the site => one that says the same better, drawn when the package has it. */
	private const BETTER = [
		'box' => 'box-taped',
		'broom' => 'broom-wide',
		'chart-line' => 'chart-line-up',
		'download' => 'arrow-down-to-line',
		'face-frown' => 'file-slash',
		'flask' => 'flask-gear',
		'font' => 'font-case',
		'heart-pulse' => 'wave-pulse',
		'inbox' => 'inbox-in',
		'link' => 'link-simple',
		'lock' => 'lock-keyhole',
		'lock-open' => 'lock-keyhole-open',
		'own-files' => 'folder-user',
		'unlock' => 'lock-keyhole-open',
		'upload' => 'arrow-up-from-line',
		'wand-magic-sparkles' => 'sparkles',
	];

	/** Extensions with an icon of their own (the class fa-ext-…, fileIconHtml() and file-icons.js). */
	private const EXTENSIONS = [
		'aif' => 'file-aiff', 'aiff' => 'file-aiff', 'asc' => 'file-signature', 'bin' => 'file-binary', 'cad' => 'file-cad',
		'cer' => 'file-certificate', 'crt' => 'file-certificate', 'css' => 'file-css', 'csv' => 'file-csv', 'dat' => 'file-binary',
		'diff' => 'file-plus-minus', 'doc' => 'file-doc', 'docx' => 'file-doc', 'dwg' => 'file-cad', 'dxf' => 'file-cad',
		'eps' => 'file-eps', 'epub' => 'book-open-cover', 'exe' => 'window', 'gif' => 'file-gif', 'gpg' => 'file-lock',
		'htm' => 'file-html', 'html' => 'file-html', 'icns' => 'file-icns', 'jpeg' => 'file-jpg', 'jpg' => 'file-jpg', 'js' => 'file-js',
		'json' => 'file-brackets-curly', 'kdbx' => 'file-lock', 'key' => 'file-certificate', 'md' => 'file-md', 'mid' => 'file-midi',
		'midi' => 'file-midi', 'mobi' => 'book-open-cover', 'mov' => 'file-mov', 'mp3' => 'file-mp3', 'mp4' => 'file-mp4',
		'patch' => 'file-plus-minus', 'pdf' => 'file-pdf', 'pem' => 'file-certificate', 'png' => 'file-png', 'ppt' => 'file-ppt',
		'pptx' => 'file-ppt', 'sig' => 'file-signature', 'svg' => 'file-svg', 'tex' => 'file-tex', 'txt' => 'file-txt',
		'wav' => 'file-wav', 'xls' => 'file-xls', 'xlsx' => 'file-xls', 'xml' => 'file-xml', 'zip' => 'file-zip',
	];

	private const ID = '/^(free|pro)-(\d{1,2}\.\d{1,3}\.\d{1,3})-[0-9a-f]{8}$/D';
	private const OLDEST = 6;
	private const NEWEST = 7;
	private const MAX_ENTRIES = 250000;
	private const MAX_FONT = 4194304;
	private const MAX_CSS = 4194304;
	private const MAX_PACKS = 10;
	private const CSS_SHAPE = 1;
	/** Not /icons/: Apache on Debian answers that one itself, from its own folder. */
	private const PLACE = '/iconpacks/';

	/* ── what is installed ── */

	public static function directory(): string
	{
		return DATA_DIR . DIRECTORY_SEPARATOR . 'icons';
	}

	/** @return array{id: string, edition: string, version: string, added: int, icons: int, bytes: int, styles: list<string>, brands: bool}|null */
	public static function get(string $id): ?array
	{
		if (preg_match(self::ID, $id, $m) !== 1) {
			return null;
		}
		$pack = json_decode((string) @file_get_contents(self::path($id, 'pack.json')), true);
		if (!is_array($pack)) {
			return null;
		}
		$styles = array_values(array_intersect(array_keys(self::STYLES), (array) ($pack['styles'] ?? [])));
		return [
			'id' => $id,
			'edition' => $m[1],
			'version' => $m[2],
			'added' => (int) ($pack['added'] ?? 0),
			'icons' => (int) ($pack['icons'] ?? 0),
			'bytes' => (int) ($pack['bytes'] ?? 0),
			'styles' => $styles,
			'brands' => !empty($pack['brands']),
		];
	}

	/** @return list<array{id: string, edition: string, version: string, added: int, icons: int, bytes: int, styles: list<string>, brands: bool}> */
	public static function all(): array
	{
		$packs = array_filter(array_map(static fn(string $folder): ?array => self::get(basename($folder)), glob(self::directory() . '/*', GLOB_ONLYDIR) ?: []));
		usort($packs, static fn(array $a, array $b): int => version_compare($b['version'], $a['version']) ?: $b['added'] <=> $a['added']);
		return $packs;
	}

	/** @param array{edition: string, version: string} $pack */
	public static function title(array $pack): string
	{
		return 'Font Awesome ' . ucfirst($pack['edition']) . ' ' . $pack['version'];
	}

	/** @return array<string, string> For the settings: '' stands for the icons that come with the site. */
	public static function choices(): array
	{
		return ['' => 'site.icon_pack_own'] + array_column(array_map(static fn(array $pack): array => [$pack['id'], self::title($pack)], self::all()), 1, 0);
	}

	/** @return array<string, string> */
	public static function styleChoices(): array
	{
		return array_combine(array_keys(self::STYLES), array_map(static fn(string $style): string => 'site.icon_style_' . str_replace('-', '_', $style), array_keys(self::STYLES)));
	}

	/* ── what visitors get ── */

	/** The address of the stylesheet with the icons, under the site's own. */
	public static function stylesheet(): string
	{
		$own = '/assets/fontawesome/css/all.min.css?v=' . (defined('APP_VERSION') ? APP_VERSION : '');
		if (!class_exists('Database') || !defined('DATA_DIR')) {
			return $own;
		}
		try {
			$pack = self::get((string) Database::getSetting('icon_pack', ''));
			return $pack === null ? $own : self::address($pack, SiteOptions::choice('icon_style'), SiteOptions::on('icon_better'));
		} catch (Throwable) {
			return $own;
		}
	}

	/** @param array{id: string, styles: list<string>} $pack */
	public static function address(array $pack, string $style, bool $better): string
	{
		$style = in_array($style, $pack['styles'], true) ? $style : 'solid';
		$name = $style . ($better ? '-better' : '-plain');
		return self::PLACE . $pack['id'] . '/' . $name . '-' . substr(sha1(self::CSS_SHAPE . json_encode([self::BETTER, self::EXTENSIONS, self::used()])), 0, 8) . '.css';
	}

	/** @return array{type: string, file: string}|array{type: string, body: string}|null What public/icons.php answers. */
	public static function serve(string $id, string $file): ?array
	{
		$pack = self::get($id);
		if ($pack === null) {
			return null;
		}
		if (preg_match('/^([a-z-]+)-(better|plain)-[0-9a-f]{8}\.css$/D', $file, $m) === 1) {
			return in_array($m[1], $pack['styles'], true) ? ['type' => 'text/css; charset=utf-8', 'body' => self::css($pack, $m[1], $m[2] === 'better')] : null;
		}
		$font = basename($file, '.woff2');
		if ($file !== $font . '.woff2' || !(in_array($font, $pack['styles'], true) || ($font === 'brands' && $pack['brands']))) {
			return null;
		}
		$path = self::path($id, $file);
		return is_file($path) ? ['type' => 'font/woff2', 'file' => $path] : null;
	}

	/** @param array{id: string, version: string, styles: list<string>, brands: bool} $pack */
	public static function css(array $pack, string $style, bool $better): string
	{
		$names = json_decode((string) @file_get_contents(self::path($pack['id'], 'names.json')), true) ?: [];
		$family = 'FH Icons';
		$face = static fn(string $suffix, string $font, int $weight): string =>
			'@font-face{font-family:"' . $family . $suffix . '";font-style:normal;font-weight:' . $weight . ';font-display:block;src:url(' . $font . '.woff2) format("woff2")}' . "\n";

		$outline = in_array('regular', $pack['styles'], true) ? 'regular' : 'solid';
		$css = $face('', $style, self::STYLES[$style][1]) . $face(' Solid', 'solid', 900) . $face(' Regular', $outline, 400)
			. ($pack['brands'] ? $face(' Brands', 'brands', 400) : '')
			. ".fa-solid,.fa-regular,.fa-brands{display:inline-block;font-style:normal;font-variant:normal;line-height:1;text-rendering:auto;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}\n"
			// An icon that the chosen style does not have is drawn from the plain one.
			. ".fa-solid{font-family:\"$family\",\"$family Solid\";font-weight:" . self::STYLES[$style][1] . "}\n"
			. ".fa-regular{font-family:\"$family Regular\",\"$family Solid\";font-weight:400}\n"
			. ".fa-brands{font-family:\"$family Brands\";font-weight:400}\n"
			. ".fa-solid::before,.fa-regular::before,.fa-brands::before{content:var(--fa)}\n";
		$layered = str_contains($style, 'duotone');
		$twice = $layered && version_compare($pack['version'], '7', '<');   // up to 6 the second layer is the sign written twice
		if ($layered) {
			$css .= ".fa-solid{position:relative}\n.fa-solid::before{position:absolute}\n"
				. ".fa-solid::after{content:var(" . ($twice ? '--fa2' : '--fa') . ');opacity:.4' . ($twice ? '' : ';font-feature-settings:"ss01"') . "}\n";
		}
		$css .= ".fa-spin{animation:fh-icon-spin 2s linear infinite}\n@keyframes fh-icon-spin{to{transform:rotate(360deg)}}\n"
			. "@media (prefers-reduced-motion:reduce){.fa-spin{animation-duration:6s}}\n";

		$rule = static function (string $class, string $icon) use ($names, $twice): string {
			$code = $names[$icon] ?? null;
			return $code === null ? '' : ".fa-$class{--fa:\"\\$code\"" . ($twice ? ";--fa2:\"\\$code\\$code\"" : '') . "}\n";
		};
		foreach (self::used() as $name) {
			$css .= $rule($name, $name);
		}
		if ($better) {
			foreach (self::BETTER as $name => $icon) {
				$css .= $rule($name, $icon);
			}
			foreach (self::EXTENSIONS as $extension => $icon) {
				$css .= $rule('ext-' . $extension, $icon);
			}
		}
		return $css;
	}

	/** @return list<string> The icons this site draws; tests/php/IconPacksTest.php keeps the list true. */
	public static function used(): array
	{
		return require __DIR__ . '/icon_names.php';
	}

	/* ── adding and removing ── */

	/** @return array{id: string, edition: string, version: string, added: int, icons: int, bytes: int, styles: list<string>, brands: bool} */
	public static function import(string $zip): array
	{
		if (!class_exists('ZipArchive')) {
			throw new IconPackRefused('no_zip_extension');
		}
		$archive = new ZipArchive();
		if ($archive->open($zip, ZipArchive::RDONLY) !== true) {
			throw new IconPackRefused('not_a_zip');
		}
		try {
			[$sheets, $fonts] = self::contents($archive);
			$css = self::read($archive, $sheets['fontawesome'] ?? $sheets['all'], self::MAX_CSS);
			if (preg_match('/Font Awesome (Free|Pro)\b[^\d]{0,12}(\d{1,2})\.(\d{1,3})\.(\d{1,3})/', substr($css, 0, 400), $m) !== 1) {
				throw new IconPackRefused('not_font_awesome');
			}
			$version = "$m[2].$m[3].$m[4]";
			if ((int) $m[2] < self::OLDEST || (int) $m[2] > self::NEWEST) {
				throw new IconPackRefused('version', ['version' => $version]);
			}
			$names = self::names($css) + (isset($sheets['brands']) ? self::names(self::read($archive, $sheets['brands'], self::MAX_CSS)) : []);
			$missing = array_diff(self::used(), array_keys($names), ['google', 'own-files']);
			if (!isset($fonts['solid']) || count($missing) > 10) {
				throw new IconPackRefused('incomplete');
			}
			return self::store($archive, strtolower($m[1]), $version, $names, $fonts);
		} finally {
			$archive->close();
		}
	}

	public static function remove(string $id): bool
	{
		if (preg_match(self::ID, $id) !== 1 || !is_dir(self::path($id))) {
			return false;
		}
		self::clear(self::path($id));
		return !is_dir(self::path($id));
	}

	/** @return array{array<string, int>, array<string, int>} The places in the archive of the stylesheets and of the fonts. */
	private static function contents(ZipArchive $archive): array
	{
		if ($archive->numFiles > self::MAX_ENTRIES) {
			throw new IconPackRefused('too_many_files');
		}
		$sheets = $fonts = $roots = [];
		$wanted = array_flip(array_column(self::STYLES, 0));
		$styles = array_keys(self::STYLES);
		for ($i = 0; $i < $archive->numFiles; $i++) {
			$name = strtr((string) $archive->getNameIndex($i), '\\', '/');
			if (preg_match('~^(|.*/)css/(fontawesome|brands|all)(?:\.min)?\.css$~D', $name, $m) === 1) {
				$sheets[$m[2]] = $i;
				$roots[$m[1]] = true;
			} elseif (preg_match('~^(|.*/)webfonts/(fa-[a-z0-9-]+)\.woff2$~D', $name, $m) === 1) {
				if (isset($wanted[$m[2]])) {
					$fonts[$styles[$wanted[$m[2]]]] = $i;
				} elseif ($m[2] === 'fa-brands-400') {
					$fonts['brands'] = $i;
				}
			}
		}
		if (count($roots) > 1) {
			throw new IconPackRefused('two_packages');
		}
		if (!isset($sheets['fontawesome']) && !isset($sheets['all'])) {
			throw new IconPackRefused('not_font_awesome');
		}
		return [$sheets, $fonts];
	}

	/** What an archive says about the size of a file is not believed. */
	private static function read(ZipArchive $archive, int $index, int $most): string
	{
		$stream = $archive->getStream((string) $archive->getNameIndex($index));
		$bytes = $stream === false ? false : stream_get_contents($stream, $most + 1);
		if ($bytes === false || $bytes === '') {
			throw new IconPackRefused('damaged');
		}
		if (strlen($bytes) > $most) {
			throw new IconPackRefused('too_big', ['file' => basename((string) $archive->getNameIndex($index)), 'max' => formatSize($most)]);
		}
		return $bytes;
	}

	/** @return array<string, string> name => code point in hex; in 7 and 6.6+ a variable, before that the content of ::before */
	private static function names(string $css): array
	{
		$names = [];
		preg_match_all('/((?:\.fa-[a-z0-9-]+(?:::?before)?\s*,?\s*)+)\{\s*(?:--fa|content)\s*:\s*"\\\\([0-9a-f]{1,6}|[^0-9a-z])\s?"/i', $css, $rules, PREG_SET_ORDER);
		foreach ($rules as [, $selectors, $code]) {
			$code = ctype_xdigit($code) ? strtolower($code) : dechex(ord($code));
			preg_match_all('/\.fa-([a-z0-9-]+)/', $selectors, $found);
			foreach ($found[1] as $name) {
				$names[$name] = $code;
			}
		}
		return $names;
	}

	/**
	 * @param array<string, string> $names
	 * @param array<string, int> $fonts
	 * @return array{id: string, edition: string, version: string, added: int, icons: int, bytes: int, styles: list<string>, brands: bool}
	 */
	private static function store(ZipArchive $archive, string $edition, string $version, array $names, array $fonts): array
	{
		$making = self::directory() . '/.new-' . bin2hex(random_bytes(6));
		if (!@mkdir($making, 0o770, true)) {
			throw new IconPackRefused('not_writable', ['path' => self::directory()]);
		}
		try {
			ksort($names);
			$sum = hash_init('sha256');
			hash_update($sum, (string) json_encode($names));
			$total = 0;
			foreach ($fonts as $style => $index) {
				$bytes = self::read($archive, $index, self::MAX_FONT);
				if (!str_starts_with($bytes, 'wOF2')) {
					throw new IconPackRefused('damaged');
				}
				hash_update($sum, $style . hash('sha256', $bytes));
				self::write("$making/$style.woff2", $bytes);
				$total += strlen($bytes);
			}
			$id = "$edition-$version-" . substr(hash_final($sum), 0, 8);
			$styles = array_values(array_intersect(array_keys(self::STYLES), array_keys($fonts)));
			self::write("$making/names.json", (string) json_encode($names));
			self::write("$making/pack.json", (string) json_encode(['added' => time(), 'icons' => count(array_unique($names)), 'bytes' => $total, 'styles' => $styles, 'brands' => isset($fonts['brands'])]));
			$known = self::get($id);
			if ($known !== null) {
				return $known;
			}
			if (count(self::all()) >= self::MAX_PACKS) {
				throw new IconPackRefused('too_many_packs', ['max' => self::MAX_PACKS]);
			}
			if (!@rename($making, self::path($id)) || ($pack = self::get($id)) === null) {
				throw new IconPackRefused('not_writable', ['path' => self::directory()]);
			}
			return $pack;
		} finally {
			self::clear($making);
		}
	}

	private static function write(string $path, string $bytes): void
	{
		if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
			throw new IconPackRefused('not_writable', ['path' => self::directory()]);
		}
	}

	private static function path(string $id, string $file = ''): string
	{
		return self::directory() . DIRECTORY_SEPARATOR . $id . ($file === '' ? '' : DIRECTORY_SEPARATOR . $file);
	}

	private static function clear(string $folder): void
	{
		foreach (glob($folder . '/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($folder);
	}
}
