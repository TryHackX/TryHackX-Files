<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/includes/Markdown.php';

final class MarkdownTest extends TestCase
{
	private function line(string $source): string
	{
		$html = Markdown::render($source);
		$this->assertStringStartsWith('<p>', $html);
		return substr(rtrim($html), 3, -4);
	}

	public function testEmphasisDoesNotReachIntoLinksAndCode(): void
	{
		$link = static fn(string $url, string $text): string => '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $text . '</a>';
		foreach ([
			'See https://a.example/*x* and *this*' => 'See https://a.example/<em>x</em> and <em>this</em>',
			'[one](https://a.example/a*b) and [two](https://a.example/c*d)' => $link('https://a.example/a*b', 'one') . ' and ' . $link('https://a.example/c*d', 'two'),
			'`a*b` and `c*d`' => '<code>a*b</code> and <code>c*d</code>',
			'`[x](https://a.example)`' => '<code>[x](https://a.example)</code>',
			'[**bold** link](/help)' => '<a href="/help"><strong>bold</strong> link</a>',
			'[wiki](https://a.example/A_(b))' => $link('https://a.example/A_(b)', 'wiki'),
			'**5** * 3 * 2' => '<strong>5</strong> * 3 * 2',
			'*one* and *two*' => '<em>one</em> and <em>two</em>',
		] as $source => $expected) {
			$this->assertSame($expected, $this->line($source), $source);
		}
	}

	public function testNothingWrittenByAPersonBecomesMarkup(): void
	{
		foreach ([
			'<script>alert(1)</script>',
			'[x](javascript:alert(1))',
			'[x](//evil.example)',
			'[x](data:text/html,1)',
			'`<img src=x onerror=alert(1)>`',
			"\x020\x02 and \x029\x02",
		] as $source) {
			$html = $this->line($source);
			$this->assertDoesNotMatchRegularExpression('/<(?!\/?code>)[a-z]/i', $html, $source);
			$this->assertStringNotContainsString("\x02", $html);
		}
		$quoted = $this->line('[a](https://a.example/"onmouseover="x)');
		$this->assertStringContainsString('href="https://a.example/&quot;onmouseover=&quot;x"', $quoted);
	}
}
