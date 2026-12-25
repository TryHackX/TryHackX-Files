<?php

require_once __DIR__ . '/SiteOptions.php';

final class ShareLinks
{
	/** @return array{file: string, collection: string, drop: string} */
	public static function prefixes(): array
	{
		return SiteOptions::on('short_links')
			? ['file' => filehostUrl('/f/'), 'collection' => filehostUrl('/c/'), 'drop' => filehostUrl('/d/')]
			: ['file' => filehostUrl('/download.php?id='), 'collection' => filehostUrl('/collection.php?id='), 'drop' => filehostUrl('/drop.php?id=')];
	}

	public static function file(string $id): string
	{
		return self::prefixes()['file'] . rawurlencode($id);
	}

	public static function collection(string $id): string
	{
		return self::prefixes()['collection'] . rawurlencode($id);
	}

	public static function dropBox(string $id): string
	{
		return self::prefixes()['drop'] . rawurlencode($id);
	}

	private static function open(array $sharing): bool
	{
		return empty($sharing['password_hash']) && empty($sharing['one_time']) && empty($sharing['max_downloads']) && empty($sharing['expires_at']);
	}

	/**
	 * @param array<string, mixed> $file
	 * @param array<string, mixed> $sharing
	 */
	public static function fileCard(string $id, array $file, array $sharing): string
	{
		if (!self::open($sharing)) {
			return self::card(__('share.file'), __('share.text', ['site' => APP_NAME]), self::file($id));
		}
		$mime = (string) ($file['mimeType'] ?? '');
		return self::card(
			(string) $file['name'],
			formatSize((int) $file['size']) . ' · ' . fileTypeShort((string) $file['name'], $mime)['short'],
			self::file($id),
			preg_match('#^(?:image|video)/#', $mime) === 1 ? filehostUrl('/api/thumb?id=' . rawurlencode($id)) : ''
		);
	}

	/** @param array<string, mixed> $collection */
	public static function collectionCard(array $collection): string
	{
		$url = self::collection((string) $collection['id']);
		return self::open($collection)
			? self::card((string) $collection['name'], __('share.collection_text', ['n' => (int) $collection['file_count'], 'size' => formatSize((int) $collection['total_size'])]), $url)
			: self::card(__('share.collection'), __('share.text', ['site' => APP_NAME]), $url);
	}

	private static function card(string $title, string $text, string $url, string $picture = ''): string
	{
		if (!SiteOptions::on('link_cards')) {
			return '';
		}
		$tags = array_filter([
			'og:site_name' => APP_NAME,
			'og:type' => 'website',
			'og:title' => $title,
			'og:description' => $text,
			'og:url' => $url,
			'og:image' => $picture,
			'twitter:card' => $picture === '' ? 'summary' : 'summary_large_image',
		], static fn(string $value): bool => $value !== '');
		$out = '';
		foreach ($tags as $name => $value) {
			$out .= '<meta ' . (str_starts_with($name, 'og:') ? 'property' : 'name') . '="' . $name . '" content="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . "\n";
		}
		return $out;
	}
}
