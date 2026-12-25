<?php

require_once PROJECT_ROOT . '/src/includes/ShareLinks.php';
require_once PROJECT_ROOT . '/src/includes/file_icons.php';

final class ShareLinksTest extends RepoTestCase
{
	private const FILE = ['name' => '"Best" <b>photo</b>.jpg', 'size' => 2048, 'mimeType' => 'image/jpeg'];

	protected function tearDown(): void
	{
		foreach (['short_links', 'link_cards'] as $setting) {
			Database::setSetting($setting, '1');
		}
	}

	public function testTheAddressIsShortUnlessTheServerCannotReadIt(): void
	{
		$this->assertStringEndsWith('/f/abc', ShareLinks::file('abc'));
		$this->assertStringEndsWith('/c/abc', ShareLinks::collection('abc'));
		Database::setSetting('short_links', '0');
		$this->assertStringEndsWith('/download.php?id=abc', ShareLinks::file('abc'));
		$this->assertStringEndsWith('/collection.php?id=abc', ShareLinks::collection('abc'));
	}

	public function testTheServerLeadsTheShortAddressesToTheirPages(): void
	{
		$rules = (string) file_get_contents(PROJECT_ROOT . '/public/.htaccess');
		foreach (['f' => 'download.php', 'c' => 'collection.php'] as $short => $page) {
			$this->assertSame(1, preg_match('/^\s*RewriteRule (\^' . $short . '\/\S+) ' . preg_quote($page, '/') . '\?id=\$1 \[L,QSA\]$/m', $rules, $rule), $page);
			$this->assertSame(1, preg_match('#' . $rule[1] . '#', $short . '/0123456789abcdef', $id));
			$this->assertSame('0123456789abcdef', $id[1]);
			$this->assertSame(0, preg_match('#' . $rule[1] . '#', $short . '/a/b'));
		}
	}

	public function testACardTellsWhatIsOpenAndNothingAboutTheRest(): void
	{
		$open = ShareLinks::fileCard('abc', self::FILE, ['password_hash' => null, 'max_downloads' => 0, 'expires_at' => null, 'one_time' => 0]);
		$this->assertStringContainsString('content="&quot;Best&quot; &lt;b&gt;photo&lt;/b&gt;.jpg"', $open);
		$this->assertMatchesRegularExpression('/og:description" content="2 KiB · [^"]+"/u', $open);
		$this->assertStringContainsString('/api/thumb?id=abc"', $open);
		foreach ([['password_hash' => 'x'], ['one_time' => 1], ['max_downloads' => 3], ['expires_at' => time() + 60]] as $closed) {
			$card = ShareLinks::fileCard('abc', self::FILE, $closed);
			$this->assertStringNotContainsString('photo', $card, json_encode($closed));
			$this->assertStringNotContainsString('KiB', $card, json_encode($closed));
			$this->assertStringNotContainsString('og:image', $card, json_encode($closed));
			$this->assertStringContainsString('og:site_name', $card);
		}
		$text = ShareLinks::fileCard('abc', ['name' => 'a.txt', 'size' => 1, 'mimeType' => 'text/plain'], []);
		$this->assertStringNotContainsString('og:image', $text);
		Database::setSetting('link_cards', '0');
		$this->assertSame('', ShareLinks::fileCard('abc', self::FILE, []));
	}

	public function testACollectionHasItsCard(): void
	{
		$row = ['id' => 'c1', 'name' => 'Holiday', 'file_count' => 3, 'total_size' => 3072];
		$this->assertStringContainsString('og:title" content="Holiday"', ShareLinks::collectionCard($row));
		$this->assertStringNotContainsString('Holiday', ShareLinks::collectionCard($row + ['password_hash' => 'x']));
	}
}
