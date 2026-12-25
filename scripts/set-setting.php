<?php
/*
 * Settings that have no field in the panel.
 *   php scripts/set-setting.php                     all of them with their values
 *   php scripts/set-setting.php NAME VALUE          change one
 *   php scripts/set-setting.php NAME --default      back to the default
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script is CLI-only.\n");
}

require_once dirname(__DIR__) . '/src/includes/CliGuard.php';
CliGuard::refuseRoot();

$argv = $_SERVER['argv'] ?? [];

require_once dirname(__DIR__) . '/src/includes/CliBootstrap.php';
CliBootstrap::start();
require_once dirname(__DIR__) . '/src/includes/UploadServer.php';

const SETTINGS = [
	'preview_max_per_ip' => [12, 1, 1000, 'films and large previews the upload server sends to one address at once'],
	'php_stream_max_global' => [4, 1, 1000, 'large previews and embeds PHP streams at once, whole server, when the upload server does not send them'],
	'php_stream_max_per_ip' => [2, 1, 1000, 'the same for one address'],
	'php_small_stream_max_global' => [8, 1, 1000, 'answers of up to 1 MiB and embedded pictures of up to 8 MiB at once, whole server'],
	'php_small_stream_max_per_ip' => [6, 1, 1000, 'the same for one address'],
	'php_stream_wait_seconds' => [3, 0, 10, 'seconds a request waits for a free place, 0 = refused at once'],
	'php_stream_max_seconds' => [300, 30, 86400, 'seconds one of these answers may take'],
	'download_token_ttl' => [900, 60, 86400, 'seconds a download link may wait for its first use'],
	'metrics_token' => ['', null, null, 'bearer token that opens /metrics to other machines, at least 16 characters'],
	'recaptcha_expected_hostname' => ['', null, null, 'host name every CAPTCHA answer must carry'],
	'recaptcha_expected_action' => ['', null, null, 'action every reCAPTCHA v3 answer must carry'],
];

$stop = static function (string $reason): never {
	fwrite(STDERR, $reason . "\n");
	exit(64);
};

$name = (string) ($argv[1] ?? '');
if ($name === '') {
	foreach (SETTINGS as $key => [$default, $lowest, $highest, $meaning]) {
		$value = (string) Database::getSetting($key, $default);
		$shown = $key === 'metrics_token' && $value !== '' ? '(set)' : ($value === '' ? '(empty)' : $value);
		$range = $lowest === null ? '' : ", {$lowest} to {$highest}";
		printf("%-28s %-10s default %s%s\n%-28s %s\n", $key, $shown, $default === '' ? '(empty)' : $default, $range, '', $meaning);
	}
	exit(0);
}
if (!isset(SETTINGS[$name])) {
	$stop("No such setting: {$name}. Known ones: " . implode(', ', array_keys(SETTINGS)));
}
if (!array_key_exists(2, $argv) || count($argv) > 3) {
	$stop("Give one value, or --default: php scripts/set-setting.php {$name} VALUE");
}
[$default, $lowest, $highest] = SETTINGS[$name];
$value = $argv[2] === '--default' ? (string) $default : trim($argv[2]);
if ($lowest !== null && (preg_match('/\A\d{1,9}\z/', $value) !== 1 || (int) $value < $lowest || (int) $value > $highest)) {
	$stop("{$name} takes a whole number from {$lowest} to {$highest}.");
}
if ($lowest === null && (strlen($value) > 255 || preg_match('/\A[\x21-\x7E]*\z/', $value) !== 1)) {
	$stop("{$name} takes up to 255 characters without spaces.");
}
if ($name === 'metrics_token' && $value !== '' && strlen($value) < 16) {
	$stop('The token has to have at least 16 characters.');
}
if (!Database::setSetting($name, $value)) {
	fwrite(STDERR, "The setting could not be saved.\n");
	exit(1);
}
Database::logAudit('setting_changed', $name . ($name === 'metrics_token' ? '' : ' = ' . ($value === '' ? '(empty)' : $value)) . ' (command line)');
UploadServer::reload();
echo "{$name} saved. PHP uses it from the next request, the upload server within a minute.\n";
