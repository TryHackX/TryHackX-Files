<?php

require_once dirname(__DIR__) . '/brand.php';
require_once __DIR__ . '/InputLimits.php';

const FILEHOST_FREE_DISK_MB = 5120;
const FILEHOST_GUEST_DAILY_MB = 2048;
const FILEHOST_QUARANTINE_DAYS = 14;
const FILEHOST_QUARANTINE_MAX_MB = 10240;

function formatSize($bytes, ?string $language = null): string
{
	$value = max(0, (int) ($bytes ?? 0));
	$units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
	for ($i = 0; $value >= 1024 && $i < count($units) - 1; $i++) {
		$value /= 1024;
	}
	$text = preg_replace('/\.00\z/', '', number_format($value, 2, '.', ''));
	if (class_exists('Lang', false)) {
		$separator = $language === null
			? Lang::t('common.decimal_separator')
			: Lang::translateFor($language, 'common.decimal_separator');
		$text = str_replace('.', $separator, $text);
	}
	return $text . ' ' . $units[$i];
}

function filehostDefaultFreeDiskMb(string $directory): int
{
	$total = is_dir($directory) ? @disk_total_space($directory) : false;
	return $total === false || $total <= 0
		? FILEHOST_FREE_DISK_MB
		: max(1, min(FILEHOST_FREE_DISK_MB, (int) ($total / 1048576 / 10)));
}

function filehostLoadConfiguration(string $projectRoot): bool
{
	if (getenv('FH_TEST_MODE') === '1') {
		$nonce = (string) getenv('TEST_HTTP_NONCE');
		if (preg_match('/\A[0-9a-f]{16,64}\z/D', $nonce) !== 1) {
			throw new RuntimeException('TEST_HTTP_NONCE must be the nonce of the test run.');
		}
		$constants = [
			'DB_HOST' => getenv('TEST_DB_HOST') ?: 'localhost',
			'DB_USER' => getenv('TEST_DB_USER') ?: 'root',
			'DB_PASS' => (string) getenv('TEST_DB_PASS'),
			'DB_NAME' => getenv('TEST_DB_NAME') ?: 'filehost_test',
			'DB_PREFIX' => 'fh_',
			'APP_SECRET_KEY' => 'test-secret-key-0123456789abcdef',
			'TEST_PASSWORD_COST' => 4,
			'APP_CANONICAL_URL' => getenv('FILEHOST_CANONICAL_URL') ?: 'http://localhost',
			'DATA_PATH' => $projectRoot . '/tests/php/.tmp-data-http-' . $nonce,
			'UPLOADS_PATH' => $projectRoot . '/tests/php/.tmp-uploads-http-' . $nonce,
		];
		$trustedProxies = trim((string) getenv('TEST_TRUSTED_PROXIES'));
		if ($trustedProxies !== '') {
			$constants['TRUSTED_PROXIES'] = $trustedProxies;
		}
		foreach ($constants as $name => $value) {
			define($name, $value);
		}
		return true;
	}
	$file = $projectRoot . '/config/config.local.php';
	if (!is_file($file)) {
		return false;
	}
	require_once $file;
	return true;
}

function filehostAppName(): string
{
	if (defined('APP_NAME')) {
		return (string) APP_NAME;
	}
	$stored = class_exists('Database', false) ? (string) Database::getSetting('app_name', '') : '';
	return InputLimits::appName($stored) ?: PRODUCT_NAME;
}

function filehostUrl(string $path = ''): string
{
	static $reported = false;
	$base = defined('APP_URL') ? (string) APP_URL : '';
	if ($base === '') {
		$base = defined('APP_CANONICAL_URL')
			? (string) APP_CANONICAL_URL
			: (string) getenv('FILEHOST_CANONICAL_URL');
		$base = rtrim(trim($base), '/');
	}
	if ($base === '' && !$reported) {
		$reported = true;
		error_log('APP_CANONICAL_URL is not set: links in e-mails and notifications have no site address.');
	}
	return $base . $path;
}

function filehostResolveStoragePath(?string $configured, string $default, string $projectRoot): string
{
	$path = rtrim(str_replace('\\', '/', trim((string) $configured)), '/');
	if ($path === '') {
		return $default;
	}
	return preg_match('#^(//|/|[A-Za-z]:/)#', $path) === 1 ? $path : $projectRoot . '/' . ltrim($path, '/');
}

function filehostRealPath(string $path): string
{
	$missing = [];
	$parent = rtrim(str_replace('\\', '/', $path), '/');
	while ($parent !== '' && realpath($parent) === false && dirname($parent) !== $parent) {
		array_unshift($missing, basename($parent));
		$parent = rtrim(str_replace('\\', '/', dirname($parent)), '/');
	}
	$parts = explode('/', rtrim(str_replace('\\', '/', (string) realpath($parent !== '' ? $parent : '/')), '/'));
	foreach ($missing as $part) {
		if ($part === '..') {
			array_pop($parts);
		} elseif ($part !== '.') {
			$parts[] = $part;
		}
	}
	return implode('/', $parts);
}

function filehostPathsOverlap(string $first, string $second): bool
{
	[$one, $two] = array_map(static function (string $path): string {
		$real = filehostRealPath($path) . '/';
		return DIRECTORY_SEPARATOR === '\\' ? strtolower($real) : $real;
	}, [$first, $second]);
	return str_starts_with($one, $two) || str_starts_with($two, $one);
}

/** @return list<array{0: string, 1: string}>|null */
function filehostDefinitions(string $source): ?array
{
	try {
		$tokens = array_values(array_filter(
			token_get_all($source, TOKEN_PARSE),
			static fn(array|string $token): bool => !is_array($token)
				|| !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
		));
	} catch (ParseError) {
		return null;
	}
	$text = static fn(int $index): string => is_array($tokens[$index] ?? '') ? $tokens[$index][1] : (string) ($tokens[$index] ?? '');
	$found = [];
	$depth = 0;
	foreach ($tokens as $index => $token) {
		$depth += match (is_array($token) ? $token[0] : $token) {
			'{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES => 1,
			'}' => -1,
			default => 0,
		};
		if (is_array($token) && in_array($token[0], [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
			return null;
		}
		if (strtolower(ltrim($text($index), '\\')) !== 'define' || $text($index + 1) !== '(') {
			continue;
		}
		$before = $index === 0 ? ';' : $text($index - 1);
		if ($depth !== 0 || !(in_array($before, [';', '}'], true) || str_starts_with($before, '<?'))) {
			return null;
		}
		$value = '';
		$open = 1;
		for ($i = $index + 4; $open > 0 && isset($tokens[$i]); $i++) {
			$open += ['(' => 1, ')' => -1][$text($i)] ?? 0;
			$value .= $open > 0 ? $text($i) : '';
		}
		$found[] = [trim($text($index + 2), "'\""), $value];
	}
	return $found;
}

function filehostWriteLocalConstant(string $name, string $value, ?string $file = null, ?string &$problem = null): bool
{
	$problem = 'save';
	$file ??= PROJECT_ROOT . '/config/config.local.php';
	$current = @file_get_contents($file);
	if ($current === false) {
		return false;
	}
	$line = "define('" . $name . "', " . var_export($value, true) . ');';
	$pattern = "/^[ \t]*define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"].*$/m";
	$updated = preg_match($pattern, $current)
		? preg_replace_callback($pattern, static fn(): string => $line, $current, 1)
		: rtrim($current, "\r\n") . "\n" . $line . "\n";
	if (!is_string($updated)) {
		return false;
	}
	$others = static fn(?array $definitions): array => array_values(array_filter(
		$definitions ?? [],
		static fn(array $definition): bool => $definition[0] !== $name
	));
	$before = filehostDefinitions($current);
	$after = filehostDefinitions($updated);
	$written = array_values(array_filter($after ?? [], static fn(array $definition): bool => $definition[0] === $name));
	if ($before === null || $written !== filehostDefinitions("<?php\n" . $line) || $others($before) !== $others($after)) {
		$problem = 'unusual';
		return false;
	}
	$temp = $file . '.tmp.' . bin2hex(random_bytes(6));
	$umask = umask(0077);
	$complete = @file_put_contents($temp, $updated, LOCK_EX) === strlen($updated);
	umask($umask);
	if ($complete) {
		$mode = @fileperms($file);
		if ($mode !== false) {
			@chmod($temp, $mode & 0777);
		}
		if (@rename($temp, $file)) {
			filehostForgetCompiled($file);
			return true;
		}
	}
	@unlink($temp);
	$written = @file_put_contents($file, $updated, LOCK_EX) !== false;
	filehostForgetCompiled($file);
	return $written;
}

function filehostForgetCompiled(string $file): void
{
	if (function_exists('opcache_invalidate')) {
		@opcache_invalidate($file, true);
	}
}
