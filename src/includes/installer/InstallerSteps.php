<?php

declare(strict_types=1);

final class InstallerRefusal extends RuntimeException
{
	/** @param array<string, mixed> $details */
	public function __construct(string $message, public readonly int $status = 400, public readonly array $details = [])
	{
		parent::__construct($message);
	}
}

final class InstallerSteps
{
	private const MIN_PHP = '8.1.0';
	private const ACCOUNT_QUOTA_MB = 500;
	private const EXTENSIONS = [
		'pdo_mysql' => null,
		'curl' => null,
		'mbstring' => null,
		'openssl' => null,
		'fileinfo' => 'the kind of a file is guessed from its name',
		'gd' => 'advertisement banners cannot be cropped',
		'dom' => 'messages to all users written in HTML go out as plain text',
		'zip' => 'a Font Awesome package of your own cannot be added',
	];

	/** @param array<string, mixed> $session */
	public function __construct(private string $root, private InstallerAccess $access, private array &$session)
	{
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function run(string $step, array $input): array
	{
		return match ($step) {
			'requirements' => ['checks' => $this->requirements()],
			'python_health' => ['python' => self::uploadServer()],
			'test_db' => $this->testDatabase($input),
			'db_prepare' => $this->prepareDatabase(),
			'create_tables' => $this->createTables(),
			'default_settings' => $this->saveSettings($input),
			'create_admin' => $this->createAdministrator($input),
			'write_config' => $this->writeConfiguration(),
			'finalize' => $this->finish(),
			default => throw new InstallerRefusal('Unknown action.'),
		};
	}

	/** @return list<array{id: string, label: string, status: string, detail: string}> */
	private function requirements(): array
	{
		$check = static fn(string $id, string $label, string $status, string $detail): array => compact('id', 'label', 'status', 'detail');
		$checks = [
			$check('os', 'Operating system', 'ok', PHP_OS_FAMILY . ' (' . php_uname('r') . ')'),
			$check('php', 'PHP ' . self::MIN_PHP . '+', version_compare(PHP_VERSION, self::MIN_PHP, '>=') ? 'ok' : 'fail', 'Detected PHP ' . PHP_VERSION),
		];
		foreach (self::EXTENSIONS as $extension => $without) {
			$checks[] = match (true) {
				extension_loaded($extension) => $check("ext_{$extension}", "PHP extension: {$extension}", 'ok', 'Loaded'),
				$without === null => $check("ext_{$extension}", "PHP extension: {$extension}", 'fail', 'Missing — required'),
				default => $check("ext_{$extension}", "PHP extension: {$extension}", 'warn', "Missing — without it {$without}"),
			};
		}
		foreach (['config' => 'config/ directory (stores config.local.php)', 'uploads' => 'uploads/ directory', 'data' => 'data/ directory'] as $folder => $label) {
			$writable = InstallerAccess::makeDirectory("{$this->root}/{$folder}") && is_writable("{$this->root}/{$folder}");
			$checks[] = $check("dir_{$folder}", $label, $writable ? 'ok' : 'fail', $writable ? 'Writable' : 'Not writable');
		}
		$mail = match (true) {
			PHP_OS_FAMILY === 'Windows' && function_exists('mail') => 'mail() is available',
			self::localMailServer() => 'A mail server answers on this machine',
			default => '',
		};
		$checks[] = $check(
			'mail',
			'E-mail (activation and password reset)',
			$mail !== '' ? 'ok' : 'warn',
			$mail ?: 'No mail server on this machine. After the installation set up SMTP in Settings > E-mail'
		);
		$checks[] = file_exists($this->access->config)
			? $check('config', 'Existing configuration', 'fail', 'config.local.php exists — the installer never overwrites it')
			: $check('config', 'Existing configuration', 'ok', 'Clean installation');
		return $checks;
	}

	/** @return array<string, mixed> */
	private static function uploadServer(): array
	{
		$health = UploadServer::get('/health', 2000, 2000);
		if ($health['status'] !== 200) {
			return ['running' => false, 'detail' => 'The upload server on port 8001 is not responding'];
		}
		return [
			'running' => true,
			'detail' => 'Running (v' . ($health['body']['version'] ?? '?') . ')',
			'db_connected' => (bool) ($health['body']['database_connected'] ?? false),
		];
	}

	private static function localMailServer(): bool
	{
		$configured = trim((string) (getenv('FILEHOST_LOCAL_MTA') ?: '127.0.0.1:25'));
		$port = '25';
		if (preg_match('/\A(.+):(\d{1,5})\z/D', $configured, $match) === 1) {
			[, $configured, $port] = $match;
		}
		$socket = @fsockopen(trim($configured, '[]'), (int) $port, $code, $message, 1.0);
		if ($socket === false) {
			return false;
		}
		fclose($socket);
		return true;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function testDatabase(array $input): array
	{
		$database = $this->typedDatabase($input);
		try {
			$pdo = self::connect($database, false);
			$problem = filehostDatabaseServerVersionProblem((string) $pdo->query('SELECT VERSION()')->fetchColumn());
			if ($problem !== null) {
				throw new InstallerRefusal($problem);
			}
			$exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` = ?');
			$exists->execute([$database['name']]);
			$tables = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ?');
			$tables->execute([$database['name'], $database['prefix'] . 'files']);
			$this->session['installer_db'] = $database;
			return [
				'message' => 'Connection successful!',
				'db_exists' => (int) $exists->fetchColumn() > 0,
				'tables_exist' => (int) $tables->fetchColumn() > 0,
			];
		} catch (PDOException $e) {
			throw new InstallerRefusal(self::databaseProblem($e));
		}
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{host: string, user: string, pass: string, name: string, prefix: string, uploadsPath: string, lockUploadsPath: bool}
	 */
	private function typedDatabase(array $input): array
	{
		$host = trim((string) ($input['host'] ?? 'localhost'));
		$user = trim((string) ($input['user'] ?? ''));
		$name = trim((string) ($input['name'] ?? ''));
		$prefix = trim((string) ($input['prefix'] ?? 'fh_'));
		if ($host === '' || $user === '' || $name === '') {
			throw new InstallerRefusal('Host, user and database name are required.');
		}
		if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
			throw new InstallerRefusal('The database name may contain only letters, numbers and underscores.');
		}
		if (!preg_match('/^[a-z0-9_]{0,16}$/D', $prefix)) {
			throw new InstallerRefusal('The prefix may contain only lowercase letters, numbers and "_" (maximum 16 characters).');
		}
		$uploadsPath = rtrim(str_replace('\\', '/', trim((string) ($input['uploads_path'] ?? ''))), '/');
		if ($uploadsPath !== '') {
			require_once __DIR__ . '/../StorageLocation.php';
			$problem = StorageLocation::problemWith($uploadsPath, $this->root, $this->root . '/data');
			if ($problem !== '') {
				$path = $this->folderOf($uploadsPath);
				throw new InstallerRefusal(match ($problem) {
					'characters' => 'The path of the uploads directory cannot contain quotation marks.',
					'overlap' => "The uploads directory cannot be inside public/ or data/, or contain them: {$path}",
					'mkdir' => "Cannot create the uploads directory: {$path}",
					default => "The uploads directory is not writable: {$path}",
				});
			}
		}
		return [
			'host' => $host,
			'user' => $user,
			'pass' => (string) ($input['pass'] ?? ''),
			'name' => $name,
			'prefix' => $prefix,
			'uploadsPath' => $uploadsPath,
			'lockUploadsPath' => !empty($input['lock_uploads_path']),
		];
	}

	private function folderOf(string $uploadsPath): string
	{
		return filehostResolveStoragePath($uploadsPath !== '' ? $uploadsPath : null, $this->root . '/uploads', $this->root);
	}

	/** @return array<string, mixed> */
	private function testedDatabase(): array
	{
		$database = $this->session['installer_db'] ?? null;
		if (!is_array($database) || empty($database['name'])) {
			throw new InstallerRefusal('Database configuration is missing. Test the connection first.');
		}
		defined('DB_PREFIX') || define('DB_PREFIX', (string) $database['prefix']);
		return $database;
	}

	/** @return array<string, mixed> */
	private function openDatabase(): array
	{
		$database = $this->testedDatabase();
		require_once __DIR__ . '/../Database.php';
		if (!Database::connectWith($database['host'], $database['user'], $database['pass'], $database['name'])) {
			throw new InstallerRefusal('Cannot connect to the database.', 500);
		}
		return $database;
	}

	/** @param array<string, mixed> $database */
	private static function connect(array $database, bool $withName = true): PDO
	{
		return new PDO(
			'mysql:host=' . $database['host'] . ($withName ? ';dbname=' . $database['name'] : '') . ';charset=utf8mb4',
			$database['user'],
			$database['pass'],
			[
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_EMULATE_PREPARES => false,
				PDO::ATTR_TIMEOUT => 5,
			]
		);
	}

	private static function databaseProblem(PDOException $e): string
	{
		$message = $e->getMessage();
		foreach ([
			'Access denied' => 'Access denied — check the user name and password.',
			'Unknown database' => 'The database does not exist and could not be created.',
			'Connection refused' => 'Cannot connect to MySQL — is the database server running?',
			'No such file' => 'Cannot connect to MySQL — is the database server running?',
			'target machine actively refused' => 'Cannot connect to MySQL — is the database server running?',
			'getaddrinfo' => 'Unknown database host.',
			'Name or service not known' => 'Unknown database host.',
		] as $sign => $explanation) {
			if (str_contains($message, $sign)) {
				return $explanation;
			}
		}
		return 'Database error: ' . $message;
	}

	/** @return array<string, mixed> */
	private function prepareDatabase(): array
	{
		$database = $this->testedDatabase();
		try {
			self::connect($database, false)->exec(
				"CREATE DATABASE IF NOT EXISTS `{$database['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
			);
		} catch (PDOException $e) {
			throw new InstallerRefusal(self::databaseProblem($e));
		}
		return ['message' => 'Database ready'];
	}

	/** @return array<string, mixed> */
	private function createTables(): array
	{
		@set_time_limit(0);
		$database = $this->openDatabase();
		$created = Database::createTables($database['prefix']);
		if (!$created['success']) {
			throw new InstallerRefusal($created['error'] ?? 'The database tables could not be created.', 500);
		}
		if (!Database::insertMissingSettings(['default_storage_limit_mb' => (string) self::ACCOUNT_QUOTA_MB], $database['prefix'])) {
			throw new InstallerRefusal('The default settings could not be saved.', 500);
		}
		Database::invalidateSettingsCache();
		Database::migrate(true);
		Database::invalidateSettingsCache();
		if (!Database::schemaPublished()) {
			throw new InstallerRefusal('The database schema could not be migrated to the current version.', 500);
		}
		return ['message' => 'Database schema created and migrated'];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function saveSettings(array $input): array
	{
		try {
			$address = filehostNormalizeCanonicalUrl((string) ($input['canonical_url'] ?? ''));
		} catch (InvalidArgumentException) {
			throw new InstallerRefusal('Enter a valid canonical HTTP(S) URL without query parameters or a fragment.');
		}
		$this->session['installer_canonical_url'] = $address;
		$database = $this->openDatabase();
		$defaults = $this->defaults($input, $address, $database['uploadsPath']);

		Database::invalidateSettingsCache();
		$kept = trim((string) Database::getSetting('app_name', '')) !== '';
		$saved = $kept
			? Database::insertMissingSettings($defaults, $database['prefix'])
			: Database::insertDefaultSettings($defaults, $database['prefix']);
		if (!$saved) {
			throw new InstallerRefusal('The default settings could not be saved.', 500);
		}
		$sender = (string) Database::getSetting('email_from', '');
		return [
			'message' => $kept ? 'Settings found in the database were kept' : 'Default settings saved',
			'kept' => $kept,
			'app_name' => (string) Database::getSetting('app_name', $defaults['app_name']),
			'account_quota_mb' => (int) (GroupRepository::getBySlug('user')['storage_quota_mb'] ?? 0),
			'email_method' => (string) Database::getSetting('email_method', 'php'),
			'email_sender' => $sender,
			'email_sender_valid' => InputLimits::validEmail($sender),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, string>
	 */
	private function defaults(array $input, string $address, string $uploadsPath): array
	{
		$appName = InputLimits::appName(is_string($input['app_name'] ?? null) ? $input['app_name'] : '') ?: PRODUCT_NAME;
		$host = trim((string) parse_url($address, PHP_URL_HOST), '[]');
		$emailHost = filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? $host : 'localhost';
		return [
			'app_name' => $appName,
			'app_timezone' => in_array($input['timezone'] ?? null, DateTimeZone::listIdentifiers(), true) ? $input['timezone'] : '',
			'maintenance_mode' => '0',
			'maintenance_message' => '',
			'registration_enabled' => '1',
			'user_activation_mode' => 'auto',
			'email_verification_lifetime' => '24',
			'email_resend_cooldown' => '30',
			'guest_max_file_size_mb' => '250',
			'user_max_file_size_mb' => '5120',
			'guest_max_files' => '5',
			'user_max_files' => '15',
			'system_max_file_size_mb' => '5120',
			'max_upload_folder_mb' => '0',
			'auto_delete_days' => '0',
			'min_free_disk_mb' => (string) filehostDefaultFreeDiskMb($this->folderOf($uploadsPath)),
			'guest_daily_upload_mb' => (string) FILEHOST_GUEST_DAILY_MB,
			'file_quarantine_days' => (string) FILEHOST_QUARANTINE_DAYS,
			'file_quarantine_max_mb' => (string) FILEHOST_QUARANTINE_MAX_MB,
			'cron_enabled' => '1',
			'cron_interval' => '15',
			'collection_counts_file_downloads' => '0',
			'upload_parallel' => '3',
			'upload_keep_results' => '1',
			'background_motion' => '1',
			'blocked_extensions' => implode(',', filehostInstallerDefaultBlockedExtensions()),
			'concurrent_downloads_guest' => '1',
			'concurrent_downloads_user' => '0',
			'recaptcha_enabled' => '0',
			'captcha_provider' => 'recaptcha_v2',
			'recaptcha_site_key' => '',
			'recaptcha_secret_key' => '',
			'recaptcha_v3_site_key' => '',
			'recaptcha_v3_secret_key' => '',
			'recaptcha_min_score' => '0.5',
			'turnstile_site_key' => '',
			'turnstile_secret_key' => '',
			'hcaptcha_site_key' => '',
			'hcaptcha_secret_key' => '',
			'recaptcha_token_lifetime' => '120',
			'recaptcha_login_attempt_threshold' => '3',
			'recaptcha_delete_token_threshold' => '3',
			'recaptcha_file_password_threshold' => '3',
			'recaptcha_download_threshold' => '-1',
			'embed_without_captcha' => '1',
			'recaptcha_register_always' => '1',
			'recaptcha_report_threshold_count' => '5',
			'recaptcha_security_window' => '60',
			'collection_protected_file_policy' => 'prompt_skip',
			'recovery_attempts_limit' => '5',
			'recovery_window_hours' => '48',
			'email_method' => PHP_OS_FAMILY !== 'Windows' && self::localMailServer() ? 'local' : 'php',
			'email_php_mail_guard' => 'fail',
			'smtp_encryption' => 'tls',
			'email_from' => 'noreply@' . $emailHost,
			'email_from_name' => $appName,
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function createAdministrator(array $input): array
	{
		$username = trim((string) ($input['username'] ?? ''));
		$email = trim((string) ($input['email'] ?? ''));
		$password = (string) ($input['password'] ?? '');
		if (!InputLimits::validUsername($username)) {
			throw new InstallerRefusal('The administrator user name must contain 3–32 letters, digits, dots, underscores or hyphens.');
		}
		if (!InputLimits::validEmail($email)) {
			throw new InstallerRefusal('Invalid e-mail address.');
		}
		$database = $this->openDatabase();
		if (!PasswordPolicy::isValid($password)) {
			throw new InstallerRefusal('Password: at least 8 characters, an uppercase letter, a number and a special character.');
		}
		try {
			$created = Database::createAdmin($username, $password, $email, $database['prefix']);
		} catch (AccountAlreadyExistsException) {
			$find = self::connect($database)->prepare("SELECT `role`, `password_hash` FROM `{$database['prefix']}users` WHERE `username` = ? AND `email` = ?");
			$find->execute([$username, $email]);
			$account = $find->fetch();
			if ($account && $account['role'] === 'admin' && password_verify($password, (string) $account['password_hash'])) {
				return ['message' => 'The account already exists — skipped', 'skipped' => true];
			}
			throw new InstallerRefusal(
				'An account with this name or e-mail address already exists, and it has another password or is not an administrator. Choose another name and address, or type the password of that administrator.',
				409,
				['step' => 3]
			);
		}
		if (!$created['success']) {
			throw new InstallerRefusal($created['error'] ?? 'The administrator account could not be created.', 500);
		}
		return ['message' => 'Administrator account created'];
	}

	/** @return array<string, mixed> */
	private function writeConfiguration(): array
	{
		$database = $this->testedDatabase();
		try {
			$address = filehostNormalizeCanonicalUrl((string) ($this->session['installer_canonical_url'] ?? ''));
		} catch (InvalidArgumentException) {
			throw new InstallerRefusal('Save a valid canonical application URL first.');
		}
		$folder = dirname($this->access->config);
		if (!InstallerAccess::makeDirectory($folder)) {
			throw new InstallerRefusal('The config/ directory could not be prepared.', 500);
		}
		$this->discardWaitingConfiguration();
		$path = $folder . '/.config.local.' . bin2hex(random_bytes(16)) . '.staged';
		$content = self::configuration($database, $address);
		$handle = @fopen($path, 'x+b');
		if ($handle === false) {
			throw new InstallerRefusal('The secure configuration file could not be prepared.', 500);
		}
		if (!InstallerAccess::writeAndClose($handle, $path, $content)) {
			@unlink($path);
			throw new InstallerRefusal('The staged configuration could not be persisted.', 500);
		}
		$this->session['installer_staged_config'] = $path;
		$this->session['installer_staged_config_sha256'] = hash('sha256', $content);
		return ['message' => 'Configuration staged for atomic publication'];
	}

	/** @param array<string, mixed> $database */
	private static function configuration(array $database, string $address): string
	{
		$define = static fn(string $name, string $value): string
			=> "define('{$name}', '" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "');\n";
		$uploads = $database['uploadsPath'] !== ''
			? $define('UPLOADS_PATH', $database['uploadsPath'])
			: "// define('UPLOADS_PATH', 'D:/filehost-uploads');   // Windows\n// define('UPLOADS_PATH', '/mnt/storage/uploads');  // Linux\n";
		$locked = !$database['lockUploadsPath'] ? '' : <<<'TEXT'

			// Locked during installation: the admin panel shows the upload path read-only.
			// Remove (or set to false) this line to allow changing it from the panel again.
			define('UPLOADS_PATH_LOCKED', true);

			TEXT;
		return "<?php\n/**\n * " . PRODUCT_NAME . " local configuration\n * Generated: " . date('Y-m-d H:i:s') . "\n */\n\n"
			. $define('DB_HOST', $database['host'])
			. $define('DB_USER', $database['user'])
			. $define('DB_PASS', $database['pass'])
			. $define('DB_NAME', $database['name'])
			. $define('DB_PREFIX', $database['prefix'])
			. $define('APP_CANONICAL_URL', $address)
			. <<<'TEXT'

			// Encrypts the secrets stored in the database, such as the SMTP password. A copy of the database
			// cannot open them without this key, and changing it makes the stored ones unreadable.

			TEXT
			. $define('APP_SECRET_KEY', bin2hex(random_bytes(32)))
			. <<<'TEXT'

			// Where the files are. An absolute path is used as it is, a relative one starts at the project folder.
			// Move the files yourself before changing it, and let the web user and the upload server write there.
			// Details: docs/STORAGE.md

			TEXT
			. $uploads
			. "// define('DATA_PATH', '/mnt/storage/data');        // banners, languages, thumbnails: copy the old folder first (optional)\n"
			. $locked;
	}

	private function waitingConfiguration(): ?string
	{
		$path = $this->session['installer_staged_config'] ?? null;
		return is_string($path)
			&& preg_match('/^\.config\.local\.[a-f0-9]{32}\.staged$/D', basename($path)) === 1
			&& realpath(dirname($path)) === realpath(dirname($this->access->config))
			&& !is_link($path)
			? $path : null;
	}

	private function discardWaitingConfiguration(): void
	{
		$path = $this->waitingConfiguration();
		if ($path !== null && is_file($path)) {
			@unlink($path);
		}
		unset($this->session['installer_staged_config'], $this->session['installer_staged_config_sha256']);
	}

	/** @return array<string, mixed> */
	private function finish(): array
	{
		$waiting = $this->waitingConfiguration();
		$expected = (string) ($this->session['installer_staged_config_sha256'] ?? '');
		if ($waiting === null || $expected === '' || !hash_equals($expected, (string) @hash_file('sha256', $waiting))) {
			throw new InstallerRefusal('The staged configuration is incomplete. Repeat the previous step.', 409);
		}
		if (!InstallerAccess::makeDirectory(dirname($this->access->lock))) {
			throw new InstallerRefusal('The installer state directory could not be prepared.', 500);
		}
		$handle = @fopen($this->access->lock, 'x+b');
		if ($handle === false) {
			InstallerAccess::notFound();
		}
		$note = PRODUCT_NAME . ' installed: ' . date(DATE_ATOM) . "\n"
			. "Fail-closed state. Reinstallation and recovery require offline maintenance.\n";
		if (!InstallerAccess::writeAndClose($handle, $this->access->lock, $note)) {
			throw new InstallerRefusal('The installation lock could not be persisted. The installer remains closed; offline recovery is required.', 500);
		}
		if (file_exists($this->access->config) || !@link($waiting, $this->access->config)) {
			throw new InstallerRefusal('The configuration could not be published atomically. The installer remains closed; offline recovery is required.', 500);
		}
		@chmod($this->access->config, 0600);
		$this->discardWaitingConfiguration();
		unset($this->session['installer_db'], $this->session['installer_canonical_url'], $this->session['installer_authorization']);
		return ['message' => 'Installation complete', 'python_reloaded' => UploadServer::reload()];
	}
}
