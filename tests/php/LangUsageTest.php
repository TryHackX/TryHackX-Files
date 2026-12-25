<?php

use PHPUnit\Framework\TestCase;

final class LangUsageTest extends TestCase
{
	private function codeBase(): string
	{
		$blob = '';
		foreach (['public', 'src', 'scripts', 'sidecar'] as $dir) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator(PROJECT_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS)
			);
			foreach ($iterator as $file) {
				$path = str_replace('\\', '/', $file->getPathname());
				if (!$file->isFile()
					|| str_contains($path, '/src/lang/')
					|| str_contains($path, '/fontawesome/')
					|| !in_array($file->getExtension(), ['php', 'js', 'py'], true)) {
					continue;
				}
				$blob .= "\n" . file_get_contents($path);
			}
		}
		return $blob;
	}

	public function testEveryTranslationKeyIsReferencedSomewhere(): void
	{
		$english = require PROJECT_ROOT . '/src/lang/en.php';
		$code = $this->codeBase();

		$prefixes = [];
		preg_match_all('/[\'"`]([a-z0-9_]+(?:\.[a-z0-9_]+)*[._])[\'"`]\s*[+.]/i', $code, $concat);
		preg_match_all('/[\'"`]([a-z0-9_]+(?:\.[a-z0-9_]+)*[._])\$\{/i', $code, $template);
		foreach (array_merge($concat[1], $template[1]) as $prefix) {
			$prefixes[$prefix] = true;
		}

		preg_match_all('/"([a-z0-9_]+(?:\.[a-z0-9_]+)*[._])\{/i', $code, $inserted);
		foreach ($inserted[1] as $prefix) {
			$prefixes[$prefix] = true;
		}
		preg_match_all('/[\'"`]([a-z0-9]+(?:\.[a-z0-9_]+)+)[\'"`]/', $code, $whole);
		$written = array_fill_keys($whole[1], true);

		$unused = [];
		foreach (array_keys($english) as $key) {
			if (isset($written[$key])) {
				continue;
			}
			foreach (array_keys($prefixes) as $prefix) {
				if (str_starts_with((string) $key, (string) $prefix)) {
					continue 2;
				}
			}
			$unused[] = $key;
		}

		$this->assertSame(
			[],
			$unused,
			"These translation keys are not referenced by any PHP, JS or Python file.\n"
			. 'Delete them from all four src/lang files, or use them: ' . implode(', ', $unused)
		);
	}

	public function testEveryTextThatIsAskedForExists(): void
	{
		$english = require PROJECT_ROOT . '/src/lang/en.php';
		preg_match_all('/(?<![\w$>])(?:__|_h|t|window\.t|Lang::t)\(\s*[\'"`]([a-z0-9]+(?:\.[a-z0-9_]+)+)[\'"`]\s*[,)]/', $this->codeBase(), $asked);
		$this->assertGreaterThan(1500, count(array_unique($asked[1])));
		$this->assertSame([], array_values(array_diff(array_unique($asked[1]), array_keys($english))));
	}

	public function testATextWithMarkupIsNeverPrintedAsPlainText(): void
	{
		$marked = array_keys(array_filter(require PROJECT_ROOT . '/src/lang/en.php', static fn($text): bool => is_string($text) && preg_match('/<\/?[a-z][^>]*>/i', $text) === 1));
		$this->assertNotSame([], $marked);
		$wrong = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PROJECT_ROOT . '/src/includes', FilesystemIterator::SKIP_DOTS)) as $file) {
			preg_match_all("/\b_h\('([a-z0-9_.]+)'/", (string) file_get_contents((string) $file), $printed);
			$wrong = [...$wrong, ...array_intersect($printed[1], $marked)];
		}
		foreach (glob(PROJECT_ROOT . '/public/*.php') ?: [] as $page) {
			preg_match_all("/\b_h\('([a-z0-9_.]+)'/", (string) file_get_contents($page), $printed);
			$wrong = [...$wrong, ...array_intersect($printed[1], $marked)];
		}
		$this->assertSame([], $wrong);
	}

	public function testOneThingHasOneName(): void
	{
		$rules = [
			'pl' => '/\bemail|uploadu|dwuskładnik|\bquot[aęy]\b|\bworker|"|\.\.\./iu',
			'en' => '/\bemail|\blog(ged|ging)? (in|out)\b|two-factor sign-in|"|\.\.\./iu',
			'es' => '/"|\.\.\./u',
			'zh' => '/"|\.\.\./u',
		];
		$google = ['panel.set.captcha_min_score_hint', 'panel.set.captcha_recaptcha_v2', 'panel.set.captcha_recaptcha_v3'];
		foreach ($rules as $language => $rule) {
			$texts = array_filter(require PROJECT_ROOT . "/src/lang/$language.php", 'is_string');
			$words = preg_replace('/<code>.*?<\/code>|<[^>]+>|:[a-z_]+|\{[a-z_]+\}|\S+@\S+|filehost-[a-z-]+/s', '', array_diff_key($texts, ['panel.prem.api_fields' => 1]));
			$this->assertSame([], preg_grep($rule, $words), $language);
			$this->assertSame([], array_values(array_diff(array_keys(preg_grep('/reCAPTCHA/i', $texts)), $google)), $language);
		}
	}
}
