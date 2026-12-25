<?php

require_once __DIR__ . '/Theme.php';

final class CheckoutHtml
{
	private const BLOCKED_TAGS = [
		'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input',
		'button', 'select', 'textarea', 'base', 'meta', 'link', 'style', 'svg', 'math',
		'template', 'noscript', 'video', 'audio', 'source', 'track', 'canvas', 'dialog',
	];

	public static function problem(string $html): ?string
	{
		$tags = implode('|', self::BLOCKED_TAGS);
		if (preg_match('/<\s*\/?\s*(' . $tags . ')(?![a-z0-9-])/i', $html, $match) === 1) {
			return '<' . strtolower($match[1]) . '>';
		}
		if (preg_match('/<[^>]*\son[a-z]+\s*=/i', $html) === 1) {
			return 'on…= attribute';
		}
		if (preg_match(
			'/(?:href|src|action|formaction|data|poster|xlink:href)\s*=\s*["\']?\s*(?:(?:javascript|vbscript)\s*:|data\s*:(?!\s*image\/(?:png|jpe?g|gif|webp)[;,]))/i',
			$html
		) === 1) {
			return 'javascript:/data: URL';
		}
		return null;
	}

	public static function render(string $html): string
	{
		return self::problem($html) === null ? $html : '';
	}

	public static function isHandOffUrl(string $url): bool
	{
		if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1
			|| filter_var($url, FILTER_VALIDATE_URL) === false) {
			return false;
		}
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host = strtolower(trim((string) $parts['host'], '[]'));
		return $scheme === 'https'
			|| ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true));
	}

	public static function handOffPage(string $url): ?string
	{
		if (!self::isHandOffUrl($url)) {
			return null;
		}
		$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$appUrl = filehostUrl();
		$version = defined('APP_VERSION') ? (string) APP_VERSION : '';
		$appName = filehostAppName();
		$lang = class_exists('Lang') ? Lang::current() : 'en';
		return '<!DOCTYPE html><html lang="' . $h($lang) . '"' . Theme::attributes() . '><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
			. Theme::script($appUrl)
			. '<meta name="robots" content="noindex, nofollow">'
			. '<title>' . $h(__('checkout.handoff_title')) . ($appName !== '' ? ' - ' . $h($appName) : '') . '</title>'
			. '<style>'
			. ':root{color-scheme:dark;--bg:#0b0c10;--card:#15171f;--line:rgba(255,255,255,.08);--text:#e6e8ef;--muted:#9aa1b5;--accent:#3b82f6;}'
			. '.light{color-scheme:light;--bg:#fafafa;--card:#fff;--line:#e4e4e7;--text:#09090b;--muted:#52525b;}'
			. '*{box-sizing:border-box;margin:0;padding:0;}'
			. 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:var(--bg);color:var(--text);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;}'
			. '.box{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:36px;max-width:440px;width:100%;text-align:center;}'
			. 'h1{font-size:20px;margin-bottom:10px;}p{color:var(--muted);line-height:1.6;margin-bottom:22px;}'
			. 'a.btn{display:inline-block;padding:12px 26px;border-radius:10px;background:var(--accent);color:#fff;text-decoration:none;font-weight:600;}'
			. '</style></head><body><main class="box">'
			. '<h1>' . $h(__('checkout.handoff_title')) . '</h1>'
			. '<p>' . $h(__('checkout.handoff_body')) . '</p>'
			. '<a class="btn" id="checkoutContinue" href="' . $h($url) . '">' . $h(__('checkout.handoff_continue')) . '</a>'
			. '</main><script src="' . $h($appUrl) . '/assets/js/checkout-continue.js?v=' . $h($version) . '" defer></script>'
			. '</body></html>';
	}

	public static function sendHandOff(string $url): bool
	{
		$page = self::handOffPage($url);
		if ($page === null) {
			return false;
		}
		http_response_code(200);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store, private');
		header('X-Robots-Tag: noindex, nofollow');
		echo $page;
		return true;
	}
}
