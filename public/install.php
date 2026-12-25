<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/brand.php';
foreach (['CanonicalUrl', 'DatabaseServerVersion', 'InputLimits', 'LocalConfig', 'UploadServer', 'installer/InstallerAccess', 'installer/InstallerSteps'] as $file) {
	require_once "{$root}/src/includes/{$file}.php";
}
InputLimits::discardStructuredRequestInput();

$access = new InstallerAccess($root);
$access->requireOpen();
$access->requireSecretAndAddress();

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('FILEHOST_INSTALLER');
session_set_cookie_params([
	'path' => '/',
	'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
	'httponly' => true,
	'samesite' => 'Strict',
]);
session_start();
$_SESSION['installer_csrf'] ??= bin2hex(random_bytes(32));

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src-attr 'none'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$authorized = $access->authorized();
if (isset($_GET['api'])) {
	header('Content-Type: application/json; charset=utf-8');
	$answer = static function (int $status, array $data): never {
		http_response_code($status);
		exit(json_encode($data, JSON_UNESCAPED_UNICODE));
	};
	if (!$authorized) {
		InstallerAccess::notFound();
	}
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		header('Allow: POST');
		$answer(405, ['success' => false, 'error' => 'Method not allowed.']);
	}
	if (!hash_equals($_SESSION['installer_csrf'], (string) ($_SERVER['HTTP_X_INSTALLER_CSRF'] ?? ''))) {
		$answer(403, ['success' => false, 'error' => 'Invalid security token. Refresh the page.']);
	}
	try {
		$input = json_decode((string) file_get_contents('php://input'), true);
		$steps = new InstallerSteps($root, $access, $_SESSION);
		$answer(200, ['success' => true] + $steps->run((string) $_GET['api'], is_array($input) ? $input : []));
	} catch (InstallerRefusal $e) {
		$answer($e->status, ['success' => false, 'error' => $e->getMessage()] + $e->details);
	} catch (Throwable $e) {
		$answer(500, ['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
	}
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bootstrap_token'])) {
	$access->unlock((string) ($_POST['installer_bootstrap_csrf'] ?? ''), (string) $_POST['bootstrap_token']);
}

$refusal = (string) ($_SESSION['installer_bootstrap_error'] ?? '');
unset($_SESSION['installer_bootstrap_error']);
try {
	$address = filehostNormalizeCanonicalUrl((string) (getenv('FILEHOST_CANONICAL_URL') ?: ''));
} catch (InvalidArgumentException) {
	$address = '';
}
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="en">

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="robots" content="noindex, nofollow">
	<?php if ($authorized): ?>
		<meta name="filehost-installer-csrf" content="<?= $escape($_SESSION['installer_csrf']) ?>">
	<?php endif; ?>
	<title><?= $escape(PRODUCT_NAME) ?> Installer</title>
	<link rel="stylesheet" href="assets/css/install.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/install.css') ?>">
</head>

<body>
	<div class="bg">
		<div class="orb orb-1"></div>
		<div class="orb orb-2"></div>
		<div class="orb orb-3"></div>
		<div class="bg-grid"></div>
	</div>

	<div class="wrap">
		<div class="brand">
			<div class="brand-icon">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
					<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
					<polyline points="17 8 12 3 7 8" />
					<line x1="12" y1="3" x2="12" y2="15" />
				</svg>
			</div>
			<h1><?= $escape(PRODUCT_NAME) ?> <span>· Installer</span></h1>
		</div>

		<div class="card">
			<?php if (!$authorized): ?>
				<div class="locked">
					<div class="ico">🔐</div>
					<h2>Installer authorization</h2>
					<p>Enter the one-time bootstrap secret configured on the server as
						<code>FILEHOST_INSTALL_TOKEN</code>.</p>
					<?php if ($refusal !== ''): ?>
						<div class="alert err show"><?= $escape($refusal) ?></div>
					<?php endif; ?>
					<form method="post" action="install.php">
						<input type="hidden" name="installer_bootstrap_csrf" value="<?= $escape($_SESSION['installer_csrf']) ?>">
						<div class="field">
							<label for="bootstrap_token">Installer secret</label>
							<input type="password" id="bootstrap_token" name="bootstrap_token"
								required minlength="32" maxlength="1024" autocomplete="one-time-code">
						</div>
						<button type="submit" class="btn btn-primary btn-wide">
							Authorize installation
						</button>
					</form>
				</div>
			<?php else: ?>
				<div class="stepper" id="stepper">
					<div class="step-dot active" data-step="1"><div class="bar"></div><span class="lbl">Environment</span></div>
					<div class="step-dot" data-step="2"><div class="bar"></div><span class="lbl">Database</span></div>
					<div class="step-dot" data-step="3"><div class="bar"></div><span class="lbl">Administrator</span></div>
					<div class="step-dot" data-step="4"><div class="bar"></div><span class="lbl">Installation</span></div>
				</div>

				<div class="panels">
					<section class="panel show" id="panel-1">
						<h2>Environment checks</h2>
						<p class="sub">Checking PHP, required extensions, directory permissions and the Python upload server.</p>

						<div class="checks" id="checks"></div>
						<div class="alert err" id="env-alert"></div>

						<div class="actions">
							<button class="btn btn-ghost" id="recheckBtn">
								<span class="btn-txt">Check again</span>
							</button>
							<button class="btn btn-primary" id="toStep2" disabled>
								<span class="btn-txt">Next →</span>
							</button>
						</div>
					</section>

					<section class="panel" id="panel-2">
						<h2>Database connection</h2>
						<p class="sub">Enter MySQL or MariaDB credentials. The database will be created when it does not exist.</p>

						<div class="grid2">
							<div class="field">
								<label for="db_host">Host</label>
								<input type="text" id="db_host" value="localhost" autocomplete="off">
							</div>
							<div class="field">
								<label for="db_name">Database name</label>
								<input type="text" id="db_name" value="filehost" autocomplete="off">
							</div>
							<div class="field">
								<label for="db_user">User</label>
								<input type="text" id="db_user" value="root" autocomplete="off">
							</div>
							<div class="field">
								<label for="db_pass">Password</label>
								<input type="password" id="db_pass" value="" maxlength="1024" autocomplete="new-password">
							</div>
						</div>
						<div class="field">
							<label for="db_prefix">Table prefix</label>
							<input type="text" id="db_prefix" value="fh_" autocomplete="off">
							<div class="hint">Allows multiple installations in one database. Use lowercase letters, numbers and "_".</div>
						</div>
						<div class="field">
							<label for="uploads_path">Uploads directory (optional)</label>
							<input type="text" id="uploads_path" value="" autocomplete="off" placeholder="default: uploads/ in the project directory">
							<div class="hint">Leave empty to use <code>uploads/</code>. You may use another volume, for example <code>D:/filehost-uploads</code> or <code>/mnt/storage/uploads</code>. The directory must be writable.</div>
						</div>
						<div class="field">
							<label for="lock_uploads_path" class="choice">
								<input type="checkbox" id="lock_uploads_path">
								<span>Lock the uploads path in the administration panel</span>
							</label>
							<div class="hint">When locked, the path can be changed <strong>only</strong> by editing <code>config/config.local.php</code>.</div>
						</div>

						<div class="alert" id="db-alert"></div>

						<div class="actions">
							<button class="btn btn-ghost" data-back="1"><span class="btn-txt">← Back</span></button>
							<div class="btn-row">
								<button class="btn btn-ghost" id="testDbBtn">
									<span class="spinner"></span><span class="btn-txt">Test connection</span>
								</button>
								<button class="btn btn-primary" id="toStep3" disabled><span class="btn-txt">Next →</span></button>
							</div>
						</div>
					</section>

					<section class="panel" id="panel-3">
						<h2>Administrator account</h2>
						<p class="sub">The first account receives permanent full access to every management function.</p>

						<div class="field">
							<label for="app_name">Service name</label>
							<input type="text" id="app_name" value="<?= $escape(PRODUCT_NAME) ?>" maxlength="50">
						</div>
						<div class="field">
							<label for="canonical_url">Canonical public URL</label>
							<input type="url" id="canonical_url" value="<?= $escape($address) ?>"
								placeholder="https://files.example.com" required maxlength="2048"
								autocomplete="url">
							<div class="hint">The full public HTTP(S) URL, optionally including a port and base path.
								Every security-sensitive link uses only this address.</div>
						</div>
						<div class="grid2">
							<div class="field">
								<label for="adm_user">User name</label>
								<input type="text" id="adm_user" value="admin" minlength="3" maxlength="32"
									pattern="[A-Za-z0-9_.\-]{3,32}" autocomplete="off">
							</div>
							<div class="field">
								<label for="adm_email">E-mail</label>
								<input type="email" id="adm_email" maxlength="254" placeholder="admin@example.com" autocomplete="off">
							</div>
						</div>
						<div class="field">
							<label for="adm_pass">Password</label>
							<input type="password" id="adm_pass" minlength="8" maxlength="72" autocomplete="new-password">
							<div class="strength"><i id="strengthBar"></i></div>
							<div class="reqs">
								<span data-req="len">8+ characters</span>
								<span data-req="upper">Uppercase letter</span>
								<span data-req="digit">Number</span>
								<span data-req="special">Special character</span>
							</div>
						</div>
						<div class="field">
							<label for="adm_pass2">Repeat password</label>
							<input type="password" id="adm_pass2" minlength="8" maxlength="72" autocomplete="new-password">
						</div>

						<div class="actions">
							<button class="btn btn-ghost" data-back="2"><span class="btn-txt">← Back</span></button>
							<button class="btn btn-primary" id="toStep4" disabled><span class="btn-txt">Install ✦</span></button>
						</div>
					</section>

					<section class="panel" id="panel-4">
						<div id="installing">
							<h2>Installing…</h2>
							<p class="sub">The application is being configured. Keep this tab open.</p>

							<div class="tasks" id="tasks"></div>
							<div class="progress"><i id="progressBar"></i></div>
							<div class="alert err" id="install-alert"></div>
							<div class="actions" id="retryActions" hidden>
								<button class="btn btn-ghost" id="editDetailsBtn" data-back="2"><span class="btn-txt">← Edit details</span></button>
								<button class="btn btn-primary" id="retryBtn"><span class="btn-txt">Retry installation</span></button>
							</div>
						</div>

						<div class="success-wrap" id="success" hidden>
							<div class="success-circle">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
									<polyline points="20 6 9 17 4 12" class="checkmark" />
								</svg>
							</div>
							<h2>Installation complete! 🎉</h2>
							<p class="sub"><?= $escape(PRODUCT_NAME) ?> is ready.</p>

							<div class="summary" id="summaryBox"></div>

							<div class="hint-box" id="pythonHint" hidden>
								<b>⚠ The Python upload server is not running.</b> Start it before accepting uploads:<br>
								<?php if (PHP_OS_FAMILY === 'Windows'): ?>
									<code>python -m venv venv</code> → <code>venv\Scripts\python -m pip install --require-hashes -r requirements-lock.txt</code> →
									<code>venv\Scripts\python upload_server.py</code>
								<?php else: ?>
									<code>python3 -m venv venv</code> → <code>venv/bin/python -m pip install --require-hashes -r requirements-lock.txt</code> →
									<code>venv/bin/python upload_server.py</code> (or use the systemd service described in README)
								<?php endif; ?>
							</div>

							<div class="btn-row centered">
								<a href="index.php" class="btn btn-primary">Open home page</a>
								<a href="panel.php" class="btn btn-ghost">Administration panel</a>
							</div>
						</div>
					</section>
				</div>
			<?php endif; ?>
		</div>

		<footer><?= $escape(PRODUCT_NAME) ?> Installer · PHP <?= $escape(PHP_VERSION) ?> · <?= $escape(PHP_OS_FAMILY) ?></footer>
	</div>

	<?php if ($authorized): ?>
	<script src="assets/js/install.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/install.js') ?>" defer></script>
	<?php endif; ?>
</body>

</html>
