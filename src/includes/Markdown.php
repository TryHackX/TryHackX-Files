<?php

final class Markdown
{
	public static function render(string $md): string
	{
		$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $md));
		$out = [];
		$listType = null;
		$para = [];

		$closeList = function () use (&$out, &$listType) {
			if ($listType !== null) {
				$out[] = '</' . $listType . '>';
				$listType = null;
			}
		};
		$closePara = function () use (&$out, &$para) {
			if ($para) {
				$out[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
				$para = [];
			}
		};

		foreach ($lines as $line) {
			$trimmed = trim($line);

			if ($trimmed === '') {
				$closePara();
				$closeList();
				continue;
			}
			if (preg_match('/^(#{1,4})\s+(.*)$/', $trimmed, $m)) {
				$closePara();
				$closeList();
				$level = strlen($m[1]) + 1;
				$out[] = "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
				continue;
			}
			if (preg_match('/^(-{3,}|\*{3,})$/', $trimmed)) {
				$closePara();
				$closeList();
				$out[] = '<hr>';
				continue;
			}
			if (preg_match('/^[-*+]\s+(.*)$/', $trimmed, $m)) {
				$closePara();
				if ($listType !== 'ul') {
					$closeList();
					$out[] = '<ul>';
					$listType = 'ul';
				}
				$out[] = '<li>' . self::inline($m[1]) . '</li>';
				continue;
			}
			if (preg_match('/^\d+[.)]\s+(.*)$/', $trimmed, $m)) {
				$closePara();
				if ($listType !== 'ol') {
					$closeList();
					$out[] = '<ol>';
					$listType = 'ol';
				}
				$out[] = '<li>' . self::inline($m[1]) . '</li>';
				continue;
			}

			$closeList();
			$para[] = $trimmed;
		}

		$closePara();
		$closeList();

		return implode("\n", $out);
	}

	private static function inline(string $s): string
	{
		$s = htmlspecialchars(str_replace("\x02", '', $s), ENT_QUOTES, 'UTF-8');
		$held = [];
		$hold = static function (string $html) use (&$held): string {
			$held[] = $html;
			return "\x02" . (count($held) - 1) . "\x02";
		};
		$s = (string) preg_replace_callback(
			'/`([^`]+)`/',
			static fn(array $m): string => $hold('<code>' . $m[1] . '</code>'),
			$s
		);
		$target = '((?:https?:\/\/|\/(?!\/))(?:[^()\s]|\([^()\s]*\))*|mailto:[\w.+%-]+@[\w.-]+)';
		$s = (string) preg_replace_callback(
			'/\[([^\]]+)\]\(' . $target . '\)/',
			static fn(array $m): string => $hold(
				'<a href="' . $m[2] . '"' . ($m[2][0] === 'h' ? ' target="_blank" rel="noopener noreferrer"' : '') . '>'
			) . $m[1] . $hold('</a>'),
			$s
		);
		$s = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
		$s = (string) preg_replace('/(^|[^*])\*(?!\s)([^*\n]+)(?<!\s)\*(?!\*)/', '$1<em>$2</em>', $s);
		return (string) preg_replace_callback(
			"/\x02(\d+)\x02/",
			static fn(array $m): string => $held[(int) $m[1]],
			$s
		);
	}
}
