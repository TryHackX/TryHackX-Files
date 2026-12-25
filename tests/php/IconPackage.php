<?php

/** A small zip that looks like the one from fontawesome.com; nothing of the real packages is in this repository. */
final class IconPackage
{
	/** @param array<string, mixed> $change version, edition, styles (fonts), icons (name => code), root, font (bytes), extra (path => bytes) */
	public static function build(string $path, array $change = []): string
	{
		$is = $change + ['version' => '7.3.1', 'edition' => 'Pro', 'root' => 'fontawesome-pro-7.3.1-web/', 'font' => "wOF2 a font\0", 'extra' => [], 'icons' => [],
			'styles' => ['fa-solid-900', 'fa-regular-400', 'fa-duotone-900', 'fa-brands-400', 'fa-jelly-regular-400']];
		$icons = $is['icons'] + self::codes();
		$variable = version_compare($is['version'], '6.6', '>=');
		$rules = '';
		foreach ($icons as $name => $code) {
			$rules .= $variable ? ".fa-$name{--fa:\"$code\"}" : ".fa-$name:before{content:\"$code\"}";
		}
		$head = "/*!\n * Font Awesome {$is['edition']} {$is['version']} by @fontawesome - https://fontawesome.com\n */\n";
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString($is['root'] . 'css/fontawesome.min.css', $head . '.fa-sharp{evil:url(https://example.org/x)}' . $rules);
		$zip->addFromString($is['root'] . 'css/brands.min.css', $head . ($variable ? '.fa-google{--fa:"\f1a0"}' : '.fa-google:before{content:"\f1a0"}'));
		foreach ($is['styles'] as $font) {
			$zip->addFromString($is['root'] . "webfonts/$font.woff2", $is['font'] . $font);
		}
		foreach ($is['extra'] as $name => $bytes) {
			$zip->addFromString($name, $bytes);
		}
		$zip->close();
		return $path;
	}

	/** @return array<string, string> Every icon of the site and those that fit better, each with a code of its own. */
	private static function codes(): array
	{
		$names = array_diff(IconPacks::used(), ['google', 'own-files']);
		$codes = array_combine($names, array_map(static fn(int $n): string => '\\' . dechex(0xf100 + $n), range(1, count($names))));
		return ['plus' => '\\+', 'lock' => '\\f023', 'lock-keyhole' => '\\e998', 'folder-user' => '\\e18e', 'file-zip' => '\\e5ee', 'book-open-cover' => '\\e0c0'] + $codes;
	}
}
