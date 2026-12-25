<?php

use PHPUnit\Framework\TestCase;

require_once PROJECT_ROOT . '/src/includes/Lang.php';

final class FrontendTemplatesTest extends TestCase
{
	private const PUBLIC_SCRIPTS = [
		'bootstrap', 'api', 'util', 'ui', 'notifications', 'file-icons', 'captcha', 'uploader', 'index', 'auth',
		'download', 'collection', 'premium', 'ads', 'ads-consent', 'adsense-slots', 'site-footer',
		'reauth-captcha', 'invoice',
	];

	private function source(string $relative): string
	{
		$contents = file_get_contents(PROJECT_ROOT . '/' . $relative);
		$this->assertIsString($contents, $relative);
		return $contents;
	}

	private function renderErrorPage(string $theme, string $icon = 'fa-ban'): string
	{
		$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/render_error_page.php')
			. ' ' . escapeshellarg($theme) . ' ' . escapeshellarg($icon);
		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$this->assertIsResource($process);
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$this->assertSame(0, proc_close($process), $err);
		$this->assertSame('', $err);
		return $out;
	}

	public function testNoticePageShowsAnIconNotEscapedMarkup(): void
	{
		$html = $this->renderErrorPage('dark');
		$this->assertStringContainsString('<i class="fa-solid fa-ban" aria-hidden="true"></i>', $html);
		$this->assertStringNotContainsString('&lt;i', $html, 'the icon must not be printed as text');
		$this->assertStringContainsString('/assets/fontawesome/css/all.min.css', $html);
		$this->assertStringNotContainsString('<script>alert(1)</script>', $html);
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
	}

	public function testNoticePageOnlyAcceptsABareIconName(): void
	{
		$html = $this->renderErrorPage('dark', '"><script>alert(1)</script>');
		$this->assertStringNotContainsString('<script>alert(1)</script>', $html);
		$this->assertStringContainsString('<i class="fa-solid scriptalert1script" aria-hidden="true"></i>', $html);
		$html = $this->renderErrorPage('dark', '');
		$this->assertStringContainsString('fa-circle-info', $html, 'a missing icon falls back to a neutral one');
	}

	public function testNoticePageFollowsTheThemeCookie(): void
	{
		$this->assertStringContainsString(' data-theme="light" class="light">', $this->renderErrorPage('light'));
		$this->assertStringContainsString(' data-theme="dark">', $this->renderErrorPage('dark'));
		$this->assertStringContainsString(' data-theme="auto">', $this->renderErrorPage('something-else'));
	}

	public function testCallersPassIconNamesNotMarkup(): void
	{
		foreach (['src/includes/IpBan.php', 'public/premium.php', 'src/includes/MaintenanceMode.php'] as $file) {
			$source = $this->source($file);
			$this->assertDoesNotMatchRegularExpression('/\$pageIcon\s*=\s*\'<i /', $source, $file);
			$this->assertMatchesRegularExpression('/\$pageIcon\s*=\s*\'fa-[a-z0-9-]+\';/', $source, $file);
		}
	}

	public function testEveryTemplateEscapesTheSiteName(): void
	{
		$files = array_merge(
			glob(PROJECT_ROOT . '/public/*.php') ?: [],
			glob(PROJECT_ROOT . '/src/includes/*.php') ?: [],
			glob(PROJECT_ROOT . '/src/includes/panel/*.php') ?: []
		);
		$echoes = 0;
		foreach ($files as $file) {
			$source = (string) file_get_contents($file);
			preg_match_all('/<\?=((?:(?!\?>).)*(?:\bAPP_NAME\b|filehostAppName)(?:(?!\?>).)*)\?>/s', $source, $matches);
			foreach ($matches[1] as $echo) {
				$echoes++;
				$this->assertStringContainsString(
					'htmlspecialchars(',
					$echo,
					basename($file) . ' prints the site name unescaped: <?=' . $echo . '?>'
				);
			}
		}
		$this->assertGreaterThanOrEqual(9, $echoes, 'the scan should find the titles and the header');
	}

	/** @return list<string> */
	private function translationKeysUsedBy(string $script): array
	{
		$code = $this->source('public/assets/js/' . $script . '.js');
		$keys = [];
		preg_match_all('/(?<![A-Za-z0-9_$])(?:t|msg)\(/', $code, $calls, PREG_OFFSET_CAPTURE);
		foreach ($calls[0] as [$match, $offset]) {
			$depth = 1;
			$argument = '';
			for ($i = $offset + strlen($match), $n = strlen($code); $i < $n && $depth > 0; $i++) {
				$char = $code[$i];
				if ($char === '(') {
					$depth++;
				} elseif ($char === ')') {
					$depth--;
					if ($depth === 0) {
						break;
					}
				} elseif ($char === ',' && $depth === 1) {
					break;
				}
				$argument .= $char;
			}
			if (preg_match_all('/([\'"`])([a-z0-9_]+(?:\.[a-z0-9_]+)+)\1/i', $argument, $literals)) {
				foreach ($literals[2] as $key) {
					$keys[$key] = true;
				}
			}
		}
		return array_keys($keys);
	}

	public function testPublicDictionaryCoversEveryKeyThePublicScriptsAskFor(): void
	{
		$public = Lang::forBrowser('public');
		$english = require PROJECT_ROOT . '/src/lang/en.php';
		$missing = [];
		$total = 0;
		foreach (self::PUBLIC_SCRIPTS as $script) {
			foreach ($this->translationKeysUsedBy($script) as $key) {
				$total++;
				if (!array_key_exists($key, $english)) {
					$missing[] = "$script uses $key which does not exist";
				} elseif (!array_key_exists($key, $public)) {
					$missing[] = "$script uses $key which the public pages do not ship (add its prefix to Lang::PUBLIC_PREFIXES)";
				}
			}
		}
		$this->assertGreaterThan(80, $total, 'the scan should have found the scripts\' keys');
		$this->assertSame([], $missing);
	}

	public function testPublicDictionaryIsASmallSubsetAndFullStaysFull(): void
	{
		$full = Lang::forBrowser('full');
		$public = Lang::forBrowser('public');
		$this->assertSame(Lang::all(), $full);
		$this->assertSame(Lang::all(), Lang::forBrowser('anything-else'), 'unknown scopes get everything, never less');
		$this->assertNotEmpty($public);
		$this->assertLessThan(count($full) / 4, count($public), 'public pages must not ship the panel dictionary');
		foreach (array_keys($public) as $key) {
			$this->assertArrayHasKey($key, $full);
		}
		$this->assertArrayNotHasKey('panel.users.th_email', $public);
		$this->assertArrayHasKey('up.remove_ask', $public);
	}

	public function testPagesDeclareTheirDictionaryScope(): void
	{
		foreach (['index', 'download', 'collection', 'premium'] as $page) {
			$this->assertStringContainsString("\$i18nScope = 'public';", $this->source("public/$page.php"), $page);
		}
		$this->assertStringContainsString('$i18nScope = $scripts;', $this->source('public/panel.php'));
		$head = $this->source('src/includes/i18n_head.php');
		$this->assertStringContainsString('Lang::forBrowser($i18nScope)', $head);
		$this->assertStringNotContainsString('Lang::all()', $head);
	}

	public function testEveryPanelScriptBringsTheTextsItNames(): void
	{
		$this->assertSame(1, preg_match('/\$scripts = array_keys\(array_filter\(\[(.*?)\n\]\)\);/s', $this->source('public/panel.php'), $list));
		preg_match_all("/'([a-z-]+)' =>/", $list[1], $scripts);
		$this->assertGreaterThan(25, count($scripts[1]));
		$english = require PROJECT_ROOT . '/src/lang/en.php';
		$starting = static fn(string $start): array => array_filter(array_keys($english), static fn(string $key): bool => str_starts_with($key, $start));
		$missing = [];
		foreach (['bootstrap', ...$scripts[1]] as $script) {
			$shipped = Lang::forBrowser(['panel', $script]);
			$code = $this->source('public/assets/js/' . $script . '.js');
			preg_match_all('/[\'"`]([a-z0-9]+(?:[._][a-z0-9_]+)+)[\'"`]/', $code, $whole);
			preg_match_all('/[\'"`]([a-z0-9]+\.[a-z0-9_.]*_)(?=[\'"`]\s*\+|\$\{)/', $code, $starts);
			$used = array_filter($whole[1], static fn(string $key): bool => isset($english[$key]));
			foreach (array_unique($starts[1]) as $start) {
				$used = [...$used, ...$starting($start)];
			}
			foreach (array_diff(array_unique($used), array_keys($shipped)) as $key) {
				$missing[] = "$script names $key which its pages do not ship (add it to Lang::SCRIPT_PREFIXES)";
			}
			foreach (array_diff($this->translationKeysUsedBy($script), array_keys($english)) as $key) {
				if (!str_ends_with($key, '_') || $starting($key) === []) {
					$missing[] = "$script uses $key which does not exist";
				}
			}
		}
		$this->assertSame([], $missing);
		$this->assertSame([], array_values(array_diff(array_keys(Lang::SCRIPT_PREFIXES), $scripts[1])), 'a list for a script that is gone');
	}

	public function testThePanelLeavesOutTheTextsItsScriptsDoNotRead(): void
	{
		$weight = static fn(string|array $scope): int => strlen(json_encode(Lang::forBrowser($scope), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$this->assertLessThan($weight('full') * 0.05, $weight(['panel']));
		$this->assertLessThan($weight('full') * 0.12, $weight(['panel', 'panel-file-tools', 'panel-filters', 'panel-myfiles', 'panel-collections', 'panel-file-options', 'file-passwords', 'panel-account-tools']));
		$this->assertArrayNotHasKey('panel.mu.saved', Lang::forBrowser(['panel', 'panel-files', 'panel-file-options']));
		$this->assertArrayHasKey('panel.mu.saved', Lang::forBrowser(['panel', 'panel-groups']));
	}

	public function testTheBackgroundStandsStillOnPhonesAndForPeopleWhoLimitMotion(): void
	{
		$css = $this->source('public/assets/css/background.css');
		$start = strpos($css, '@media (min-width: 769px) and (prefers-reduced-motion: no-preference) {');
		$this->assertNotFalse($start);
		$inside = substr($css, $start, strpos($css, "\n}\n", $start) - $start);
		$this->assertSame(3, substr_count($inside, 'animation:'));
		$this->assertStringNotContainsString('animation:', str_replace($inside, '', $css));
		$this->assertStringNotContainsString('will-change', str_replace($inside, '', $css));
	}
}
