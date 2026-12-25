<?php

declare(strict_types=1);

require_once __DIR__ . '/../InstallerSecurity.php';

final class InstallerAccess
{
	private const ATTEMPTS = 5;
	private const ATTEMPT_WINDOW = 900;
	private const SESSION_SECONDS = 3600;

	public readonly string $config;
	public readonly string $lock;
	public readonly string $claim;
	private string $address;
	private string $secret;

	public function __construct(string $root)
	{
		$this->config = $root . '/config/config.local.php';
		$this->lock = $root . '/data/install.lock';
		$this->claim = $root . '/data/install.bootstrap.claim';
		$this->address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		$this->secret = trim((string) (getenv('FILEHOST_INSTALL_TOKEN') ?: ''));
	}

	public function requireOpen(): void
	{
		if (filehostInstallerState(file_exists($this->config), file_exists($this->lock)) !== 'open') {
			self::notFound();
		}
	}

	public function requireSecretAndAddress(): void
	{
		if (!filehostInstallerSecretIsStrong($this->secret)) {
			error_log(PRODUCT_NAME . ' installer disabled: set a non-placeholder FILEHOST_INSTALL_TOKEN of at least 32 characters.');
			self::notFound();
		}
		if (!filehostInstallerIpIsAllowed($this->address, (string) (getenv('FILEHOST_INSTALL_ALLOW_IPS') ?: ''))) {
			$this->explainOnce('address', $this->address . ' is not on the installer list. Add it to FILEHOST_INSTALL_ALLOW_IPS and reload the web server.');
			self::notFound();
		}
	}

	public function authorized(): bool
	{
		if (!file_exists($this->claim)) {
			return false;
		}
		$held = $_SESSION['installer_authorization'] ?? null;
		if (is_array($held)
			&& abs(time() - (int) ($held['authorized_at'] ?? 0)) <= self::SESSION_SECONDS
			&& hash_equals((string) ($held['ip'] ?? ''), $this->address)
			&& hash_equals((string) ($held['secret_fingerprint'] ?? ''), hash('sha256', $this->secret))
			&& hash_equals((string) ($held['claim'] ?? ''), trim((string) @file_get_contents($this->claim)))) {
			return true;
		}
		$this->explainOnce('claim', 'the secret was already used in another browser session. To start again, delete ' . $this->claim);
		self::notFound();
	}

	public function unlock(string $csrf, string $provided): never
	{
		$this->requireOpen();
		if (!hash_equals((string) $_SESSION['installer_csrf'], $csrf)) {
			self::refuse('The session expired. Refresh the page and try again.');
		}
		if (!$this->attemptAllowed()) {
			self::refuse('Too many attempts. Try again in 15 minutes.');
		}
		if (!hash_equals(hash('sha256', $this->secret), hash('sha256', $provided))) {
			self::refuse('Invalid installer secret.');
		}
		if (!self::makeDirectory(dirname($this->claim))) {
			self::refuse('The secure installer state could not be prepared.');
		}
		$claim = bin2hex(random_bytes(32));
		$handle = @fopen($this->claim, 'x+b');
		if ($handle === false) {
			self::refuse('Another session already claimed the installer. Further recovery must be performed offline.');
		}
		if (!self::writeAndClose($handle, $this->claim, $claim . "\n")) {
			self::refuse('The installer state could not be persisted. Further recovery must be performed offline.');
		}
		session_regenerate_id(true);
		$_SESSION['installer_authorization'] = [
			'ip' => $this->address,
			'secret_fingerprint' => hash('sha256', $this->secret),
			'claim' => $claim,
			'authorized_at' => time(),
		];
		$_SESSION['installer_csrf'] = bin2hex(random_bytes(32));
		unset($_SESSION['installer_bootstrap_error']);
		@unlink($this->attemptsFile());
		self::backToPage();
	}

	public static function notFound(): never
	{
		http_response_code(404);
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		header('X-Frame-Options: DENY');
		header('Referrer-Policy: no-referrer');
		if (isset($_GET['api'])) {
			header('Content-Type: application/json; charset=utf-8');
			exit('{"success":false,"error":"Not found"}');
		}
		header('Content-Type: text/plain; charset=utf-8');
		exit('Not found');
	}

	public static function makeDirectory(string $path): bool
	{
		return is_dir($path) || @mkdir($path, 0755, true) || is_dir($path);
	}

	/** @param resource $handle */
	public static function writeAndClose($handle, string $path, string $content): bool
	{
		$written = fwrite($handle, $content) === strlen($content) && fflush($handle) && (!function_exists('fsync') || fsync($handle));
		fclose($handle);
		@chmod($path, 0600);
		return $written;
	}

	private function explainOnce(string $reason, string $message): void
	{
		$marker = sys_get_temp_dir() . '/filehost-installer-note-' . hash('sha256', $this->config . $reason . $this->address);
		if (!is_file($marker) || (int) @filemtime($marker) <= time() - self::ATTEMPT_WINDOW) {
			@touch($marker);
			error_log(PRODUCT_NAME . ' installer: ' . $message);
		}
	}

	private static function refuse(string $message): never
	{
		$_SESSION['installer_bootstrap_error'] = $message;
		self::backToPage();
	}

	private static function backToPage(): never
	{
		header('Location: install.php', true, 303);
		exit;
	}

	private function attemptsFile(): string
	{
		return sys_get_temp_dir() . '/filehost-installer-' . hash('sha256', $this->config . $this->address) . '.json';
	}

	private function attemptAllowed(): bool
	{
		$handle = @fopen($this->attemptsFile(), 'c+b');
		if ($handle === false) {
			return false;
		}
		if (!flock($handle, LOCK_EX)) {
			fclose($handle);
			return false;
		}
		$counted = json_decode((string) stream_get_contents($handle), true);
		$started = (int) ($counted['window'] ?? 0);
		$attempts = (int) ($counted['attempts'] ?? 0);
		if ($started > time() || time() - $started >= self::ATTEMPT_WINDOW) {
			[$started, $attempts] = [time(), 0];
		}
		$allowed = $attempts < self::ATTEMPTS;
		if ($allowed) {
			$content = (string) json_encode(['window' => $started, 'attempts' => $attempts + 1]);
			rewind($handle);
			$allowed = ftruncate($handle, 0) && fwrite($handle, $content) === strlen($content) && fflush($handle);
		}
		flock($handle, LOCK_UN);
		fclose($handle);
		return $allowed;
	}
}
