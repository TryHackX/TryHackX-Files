<?php

final class HttpLandmarksTest extends HttpTestCase
{
	private function assertLandmarks(string $address, int $status = 200): string
	{
		$page = self::request('GET', $address, null, ['Accept: text/html,application/xhtml+xml', 'Sec-Fetch-Mode: navigate'], false);
		$body = $page['body'];
		$this->assertSame($status, $page['status'], $address);
		$this->assertSame(1, preg_match_all('/<main\b/', $body), "$address: one main");
		$this->assertSame(1, preg_match_all('/<h1\b/', $body), "$address: one h1");
		$this->assertLessThan(strpos($body, '<h1'), strpos($body, '<main'), "$address: the h1 is inside");
		preg_match_all('/<h([1-6])\b/', substr($body, 0, (int) strpos($body, '</main>')), $levels);
		$last = 0;
		foreach ($levels[1] as $level) {
			$this->assertLessThanOrEqual($last + 1, (int) $level, "$address: no heading level is skipped");
			$last = max($last, (int) $level);
		}
		return $body;
	}

	public function testEveryPublicPageHasItsPlaceToSkipToAndItsName(): void
	{
		self::freshSession();
		self::setting('premium_enabled', '1');
		$file = self::storeFile('Holidays & more.txt', 'x');
		$collection = bin2hex(random_bytes(8));
		self::insertRow('collections', ['id' => $collection, 'name' => 'Album', 'created_at' => time(), 'delete_token' => 'x']);
		self::insertRow('collection_files', ['collection_id' => $collection, 'file_id' => $file]);
		try {
			foreach (['/', '/premium.php', '/download.php?id=' . $file, '/collection.php?id=' . $collection] as $address) {
				$body = $this->assertLandmarks($address);
				$this->assertStringContainsString('<a class="skip-link" href="#main">', $body);
				$this->assertStringContainsString('<main id="main" tabindex="-1">', $body);
			}
			$this->assertStringContainsString('<h1 class="file-name" id="fileName">Holidays &amp; more.txt</h1>', self::request('GET', '/download.php?id=' . $file)['body']);
			$this->assertLandmarks('/download.php?id=nothing-here', 404);
			$this->assertLandmarks('/collection.php?id=nothing-here', 404);
		} finally {
			self::setting('premium_enabled', '0');
		}
	}

	public function testThePanelNamesTheTabItShows(): void
	{
		self::signInAdmin();
		$english = require PROJECT_ROOT . '/src/lang/en.php';
		self::$cookies['lang'] = 'en';
		foreach (['dashboard' => 'panel.nav.dashboard', 'files' => 'panel.nav.files', 'users' => 'panel.nav.users', 'settings' => 'panel.nav.settings', 'notifications' => 'notif.title'] as $tab => $name) {
			$body = $this->assertLandmarks('/panel.php?tab=' . $tab);
			$this->assertStringContainsString('<h1 class="visually-hidden">' . $english[$name] . '</h1>', $body);
			$this->assertStringContainsString('<title>' . $english[$name] . ' - ', $body);
			$this->assertMatchesRegularExpression('~<a href="\?tab=' . $tab . '" class="tab active" aria-current="page">~', $body);
			$this->assertSame(1, substr_count($body, 'class="tab active"'));
		}
		$this->assertStringContainsString('class="sub-tab active" aria-current="page"', self::request('GET', '/panel.php?tab=settings&stab=email')['body']);
		$this->assertSame(200, self::request('GET', '/panel.php?tab=no-such-tab')['status']);
	}

	public function testTheConsentToAdsCanBeChangedOnThePagesThatAskForIt(): void
	{
		self::freshSession();
		$settings = ['ads_enabled' => '1', 'ads_adsense_client' => 'ca-pub-1234567890123456', 'ads_consent_mode' => 'bar'];
		foreach ($settings as $key => $value) {
			self::setting($key, $value);
		}
		try {
			$page = self::request('GET', '/')['body'];
			$this->assertSame(1, substr_count($page, 'data-ads-consent-open'));
			$this->assertStringContainsString('/assets/js/ads-consent.js', $page);
			$this->assertStringContainsString('role="region"', $page);
			$this->assertStringContainsString('data-loader-src=""', $page, 'no Google ad here, so nothing to load and nothing to ask about');
			self::setting('ads_consent_mode', 'off');
			$this->assertStringNotContainsString('data-ads-consent-open', self::request('GET', '/')['body']);
		} finally {
			foreach (['ads_enabled' => '0', 'ads_adsense_client' => '', 'ads_consent_mode' => 'off'] as $key => $value) {
				self::setting($key, $value);
			}
		}
	}
}
