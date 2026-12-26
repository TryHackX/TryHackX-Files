<?php
/*
 * Sends the queue of letters.
 *   php scripts/mail-worker.php --limit=25                     one batch, for cron
 *   php scripts/mail-worker.php --loop --limit=25 --sleep=5    the service
 *   php scripts/mail-worker.php --requeue-dead                 the letters that were given up on go again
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
if (!defined('APP_VERSION')) {
	define('APP_VERSION', '2.83.3');
}
if (!defined('APP_URL')) {
	fwrite(STDERR, "APP_CANONICAL_URL is required.\n");
	exit(1);
}

Database::invalidateSettingsCache();
if ((int) Database::getSetting('schema_version', 0) !== Database::CURRENT_SCHEMA_VERSION
	|| (string) Database::getSetting('schema_ready', '0') !== '1') {
	fwrite(STDERR, "Database schema is not ready for this worker.\n");
	exit(2);
}

if (in_array('--requeue-dead', $argv, true)) {
	echo MailService::requeueDead() . " message(s) will be sent again.\n";
	exit(0);
}

$loop = in_array('--loop', $argv, true);
$minimalLogs = in_array(
	strtolower(trim((string) getenv('FILEHOST_MINIMAL_LOGS'))),
	['1', 'true', 'yes', 'on'],
	true
);
$quiet = $minimalLogs || in_array('--quiet', $argv, true);
$limit = 25;
$sleepSeconds = 5;
foreach ($argv as $arg) {
	if (preg_match('/^--limit=(\d+)$/', $arg, $match)) {
		$limit = max(1, min(100, (int) $match[1]));
	} elseif (preg_match('/^--sleep=(\d+)$/', $arg, $match)) {
		$sleepSeconds = max(1, min(60, (int) $match[1]));
	}
}
$workerId = (gethostname() ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(8));
$lastPruneDay = '';
$watchdog = MailWorkerWatchdog::fromEnvironment();
$stop = new MailWorkerStop();
$heartbeat = static function () use ($watchdog, $stop): bool {
	$watchdog->ping();
	return !$stop->asked();
};

$lastTransportWarningAt = 0;
$lastErrorSignature = '';
$lastErrorAt = 0;
$lastSettingsRefresh = time();

do {
	if ($loop && time() - $lastSettingsRefresh >= 15) {
		Database::forgetLocalSettingsCache();
		Clock::useSiteZone();
		$lastSettingsRefresh = time();
	}
	if (MailService::method() === 'php'
		&& MailService::noNewPrivileges()
		&& MailService::phpMailGuard() === 'off'
		&& time() - $lastTransportWarningAt >= 3600) {
		$lastTransportWarningAt = time();
		fwrite(
			STDERR,
			'[' . date('Y-m-d H:i:s') . '] mail-worker: calling PHP mail() under NoNewPrivileges'
			. ' with the safeguard disabled. If this host delivers through a setgid postdrop,'
			. ' the call will not return and this worker will be restarted by its watchdog'
			. ' until the transport or the safeguard changes.' . PHP_EOL
		);
	}

	$watchdog->ping();
	$result = MailService::processBatch(
		$workerId,
		$limit,
		MailService::DEFAULT_LEASE_SECONDS,
		null,
		$heartbeat
	);
	$today = date('Y-m-d');
	if ($lastPruneDay !== $today) {
		$result['pruned'] = MailService::prune();
		$lastPruneDay = $today;
	}
	$result['queue'] = MailService::stats();
	$watchdog->ping();
	$watchdog->status(sprintf(
		'pending=%d sending=%d dead=%d',
		$result['queue']['pending'],
		$result['queue']['sending'],
		$result['queue']['dead']
	));

	MailService::publishRuntime($result['queue']);

	$error = (string) ($result['error'] ?? '');
	if ($result['dead'] > 0) {
		fwrite(
			STDERR,
			'[' . date('Y-m-d H:i:s') . '] mail-worker gave up on ' . $result['dead']
			. ' message(s) after their retry budget: ' . $error . PHP_EOL
		);
		$lastErrorSignature = '';
		$lastErrorAt = time();
	} elseif ($error !== '') {
		$signature = hash('sha256', $error);
		if ($signature !== $lastErrorSignature || time() - $lastErrorAt >= 300) {
			$lastErrorSignature = $signature;
			$lastErrorAt = time();
			fwrite(
				STDERR,
				'[' . date('Y-m-d H:i:s') . '] mail-worker could not deliver '
				. $result['retried'] . ' of ' . $result['claimed'] . ' claimed message(s), '
				. 'retrying with a growing delay: ' . $error . PHP_EOL
			);
		}
	}

	if (!$quiet) {
		fwrite(
			STDOUT,
			'[' . date('Y-m-d H:i:s') . '] mail-worker '
			. json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL
		);
	}
	if ($loop && !$stop->asked()) {
		sleep($result['claimed'] > 0 ? 1 : $sleepSeconds);
	}
} while ($loop && !$stop->asked());

final class MailWorkerStop
{
	private bool $asked = false;

	public function __construct()
	{
		if (!function_exists('pcntl_async_signals')) {
			return;
		}
		pcntl_async_signals(true);
		foreach ([SIGTERM, SIGINT] as $signal) {
			pcntl_signal($signal, function (): void {
				$this->asked = true;
			});
		}
	}

	public function asked(): bool
	{
		return $this->asked;
	}
}

// The watchdog is the only thing that notices a worker blocked inside mail().
final class MailWorkerWatchdog
{
	/** @var resource|null */
	private $socket = null;
	private float $interval = 0.0;
	private float $lastPingAt = 0.0;

	public static function fromEnvironment(): self
	{
		$watchdog = new self();
		$path = (string) (getenv('NOTIFY_SOCKET') ?: '');
		$microseconds = (int) (getenv('WATCHDOG_USEC') ?: '0');
		$owner = (string) (getenv('WATCHDOG_PID') ?: '');
		if ($path === '' || $path[0] === '@' || $microseconds <= 0) {
			return $watchdog;
		}
		if ($owner !== '' && (int) $owner !== getmypid()) {
			return $watchdog;
		}
		$errno = 0;
		$error = '';
		$socket = @stream_socket_client('udg://' . $path, $errno, $error, 1);
		if (!is_resource($socket)) {
			fwrite(
				STDERR,
				'mail-worker: cannot open the systemd notify socket: '
				. ($error !== '' ? $error : 'unknown error') . PHP_EOL
			);
			return $watchdog;
		}
		$watchdog->socket = $socket;
		$watchdog->interval = $microseconds / 2000000;
		return $watchdog;
	}

	public function ping(): void
	{
		if ($this->socket === null) {
			return;
		}
		$now = microtime(true);
		if ($this->lastPingAt > 0.0 && $now - $this->lastPingAt < $this->interval) {
			return;
		}
		$this->lastPingAt = $now;
		@fwrite($this->socket, "WATCHDOG=1\n");
	}

	public function status(string $summary): void
	{
		if ($this->socket === null) {
			return;
		}
		@fwrite($this->socket, 'STATUS=' . str_replace(["\r", "\n"], ' ', $summary) . "\n");
	}
}
