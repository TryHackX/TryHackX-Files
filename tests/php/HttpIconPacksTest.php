<?php

require_once PROJECT_ROOT . '/src/includes/IconPacks.php';
require_once __DIR__ . '/IconPackage.php';

final class HttpIconPacksTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::setting('icon_pack', '');
	}

	/** @return array<string, mixed> */
	private static function send(string $file): array
	{
		$boundary = bin2hex(random_bytes(8));
		$body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"icons.zip\"\r\nContent-Type: application/zip\r\n\r\n" . file_get_contents($file) . "\r\n--$boundary--\r\n";
		$answer = self::request('POST', '/api.php?action=admin_icons_add', $body, ["Content-Type: multipart/form-data; boundary=$boundary", 'X-CSRF-Token: ' . self::$csrf]);
		return json_decode($answer['body'], true) + ['status' => $answer['status']];
	}

	public function testAPackageIsAddedServedInUseAndRemoved(): void
	{
		$zip = IconPackage::build(DATA_DIR . '/icon-package.zip');
		self::signInFresh('no_admin');
		$this->assertSame(403, self::send($zip)['status']);

		self::freshSession();
		self::signInAdmin();
		self::request('GET', '/index.php?lang=en');
		$this->assertSame([], self::getJson('/api.php?action=admin_icons')['packs']);
		$refused = self::send(__FILE__);
		$this->assertSame([400, self::english('panel.icons.err_not_a_zip')], [$refused['status'], $refused['error']]);

		$added = self::send($zip);
		unlink($zip);
		$this->assertTrue($added['success'], json_encode($added));
		$this->assertSame([$added['added']], array_column($added['packs'], 'id'));
		$pack = $added['packs'][0];
		$this->assertSame(['Font Awesome Pro 7.3.1', ['solid', 'regular', 'duotone']], [$pack['title'], $pack['styles']]);

		self::setting('icon_pack', $pack['id']);
		self::serverSettingsChanged();
		$page = self::request('GET', '/index.php')['body'];
		$this->assertStringContainsString('<link rel="stylesheet" href="' . $pack['sheets'][1]['solid'] . '">', $page);
		$this->assertStringNotContainsString('fontawesome/css', $page);
		$this->assertSame(409, self::postJson('/api.php?action=admin_icons_remove', ['id' => $pack['id']])['status'], 'in use');

		self::freshSession();
		$sheet = self::request('GET', '/icons.php?pack=' . $pack['id'] . '&file=' . basename($pack['sheets'][1]['solid']));
		$this->assertSame(200, $sheet['status']);
		$this->assertStringContainsString('.fa-ext-zip{', $sheet['body']);
		$font = self::request('GET', '/icons.php?pack=' . $pack['id'] . '&file=solid.woff2');
		$this->assertSame([200, 'wOF2'], [$font['status'], substr($font['body'], 0, 4)]);
		foreach (['', '?pack[]=x&file[]=y', '?pack=' . $pack['id'] . '&file=pack.json'] as $query) {
			$this->assertSame(404, self::request('GET', '/icons.php' . $query)['status'], $query);
		}

		self::setting('icon_pack', '');
		self::serverSettingsChanged();
		self::signInAdmin();
		$this->assertSame(404, self::postJson('/api.php?action=admin_icons_remove', ['id' => '../icons'])['status']);
		$this->assertSame([], self::postJson('/api.php?action=admin_icons_remove', ['id' => $pack['id']])['packs']);
	}
}
