<?php

require_once dirname(__DIR__, 2) . '/src/includes/AdRenderer.php';

final class AdRendererCspTest extends RepoTestCase
{
	private string $previousClient = '';

	protected function setUp(): void
	{
		$this->previousClient = (string) Database::getSetting('ads_adsense_client', '');
		Database::setSetting('ads_adsense_client', 'ca-pub-test');
	}

	protected function tearDown(): void
	{
		Database::setSetting('ads_adsense_client', $this->previousClient);
	}

	public function testConsentGateUsesInertDataAndExternalScriptOnly(): void
	{
		$method = new ReflectionMethod(AdRenderer::class, 'consentGate');
		$html = (string) $method->invoke(
			null,
			'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-test'
		);

		$this->assertStringContainsString('data-loader-src="https://pagead2.googlesyndication.com/', $html);
		$this->assertStringContainsString('/assets/js/ads-consent.js?v=' . APP_VERSION, $html);
		$this->assertDoesNotMatchRegularExpression('/<script(?![^>]+src=)[^>]*>/i', $html);
		$this->assertDoesNotMatchRegularExpression('/\son(?:click|change|load|error)\s*=/i', $html);
	}

	public function testABannerKeepsItsRoomFromTheStartAndItsLinkHasAName(): void
	{
		$render = new ReflectionMethod(AdRenderer::class, 'render');
		$picture = AdBanner::dir() . '/' . str_repeat('ab', 16) . '.png';
		is_dir(dirname($picture)) || mkdir(dirname($picture), 0777, true);
		imagepng(imagecreatetruecolor(300, 80), $picture);
		$ad = ['id' => 5, 'type' => 'image', 'image_path' => basename($picture), 'image_url' => '', 'alt_text' => '', 'target_url' => 'https://shop.example/sale?x=1'];
		try {
			$html = (string) $render->invoke(null, $ad, 'home_top');
			$this->assertStringContainsString(' width="300" height="80"', $html);
			$this->assertStringNotContainsString('loading=', $html, 'near the top it is fetched at once');
			$this->assertMatchesRegularExpression('/<a [^>]*aria-label="[^"]*shop\.example"/', $html);
			$this->assertStringContainsString('role="complementary" aria-label="' . _h('ads.label') . '"', $html);
			$this->assertStringContainsString('loading="lazy"', (string) $render->invoke(null, $ad, 'home_bottom'));
		} finally {
			unlink($picture);
		}
		[$width, $height] = AdRenderer::zoneDims('home_top');
		$named = (string) $render->invoke(null, ['alt_text' => 'Winter sale'] + $ad, 'home_top');
		$this->assertStringContainsString(" width=\"$width\" height=\"$height\"", $named, 'the picture is gone: the room of the place');
		$this->assertStringContainsString('alt="Winter sale"', $named);
		$this->assertStringNotContainsString('shop.example', $named);
	}

	public function testAdsenseSlotDoesNotEmitAnInlineQueueScript(): void
	{
		$method = new ReflectionMethod(AdRenderer::class, 'render');
		$html = (string) $method->invoke(null, [
			'id' => 17,
			'type' => 'adsense',
			'adsense_slot' => '1234567890',
		], 'home_top');

		$this->assertStringContainsString('<ins class="adsbygoogle"', $html);
		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringContainsString('data-ad-slot="1234567890"', $html);
	}
}
