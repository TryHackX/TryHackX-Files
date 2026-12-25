<?php

foreach (['CanonicalUrl', 'DatabaseServerVersion', 'UploadServer', 'installer/InstallerAccess', 'installer/InstallerSteps'] as $file) {
	require_once PROJECT_ROOT . "/src/includes/{$file}.php";
}

final class InstallerStepsTest extends RepoTestCase
{
	private string $root = '';
	/** @var array<string, mixed> */
	private array $session = [];

	protected function setUp(): void
	{
		$this->root = str_replace('\\', '/', DATA_DIR) . '/steps-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/public', 0700, true);
		$this->session = [];
	}

	protected function tearDown(): void
	{
		self::removeTree($this->root);
	}

	/** @param array<string, mixed> $input */
	private function step(string $step, array $input = []): array
	{
		return (new InstallerSteps($this->root, new InstallerAccess($this->root), $this->session))->run($step, $input);
	}

	/** @param array<string, mixed> $input */
	private function refusal(string $step, array $input = []): array
	{
		try {
			$this->step($step, $input);
		} catch (InstallerRefusal $e) {
			return [$e->status, $e->getMessage()];
		}
		$this->fail("{$step} was done");
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public static function badConnections(): array
	{
		return [
			'no host' => [['host' => ' '], 'are required'],
			'no user' => [['user' => ''], 'are required'],
			'a name with a quote' => [['name' => 'files`x'], 'database name may contain only'],
			'a name with a line break' => [['name' => "files\n"], ''],
			'upper-case prefix' => [['prefix' => 'FH_'], 'The prefix may contain only'],
			'long prefix' => [['prefix' => 'abcdefghijklmnopq'], 'The prefix may contain only'],
			'folder in the web root' => [['uploads_path' => 'public/files'], 'cannot be inside public/'],
			'quote in the folder' => [['uploads_path' => "/mnt/x'y"], 'cannot contain quotation marks'],
			'wrong password' => [['user' => 'nobody_here', 'pass' => 'x'], ''],
		];
	}

	/** @param array<string, mixed> $change */
	#[\PHPUnit\Framework\Attributes\DataProvider('badConnections')]
	public function testAConnectionThatCannotWorkIsNotKept(array $change, string $explanation): void
	{
		$input = $change + ['host' => DB_HOST, 'user' => DB_USER, 'pass' => DB_PASS, 'name' => DB_NAME, 'prefix' => 'fh_'];
		if ($change === ['name' => "files\n"]) {
			$this->assertFalse($this->step('test_db', $input)['db_exists'], 'spaces around a name are cut off');
			$this->assertSame('files', $this->session['installer_db']['name']);
			return;
		}
		[$status, $message] = $this->refusal('test_db', $input);
		$this->assertSame(400, $status);
		$this->assertStringContainsString($explanation, $message);
		$this->assertSame([], $this->session);
	}

	public function testStepsOutOfOrderSayWhatIsMissing(): void
	{
		foreach (['db_prepare', 'create_tables', 'create_admin', 'write_config'] as $step) {
			$input = $step === 'create_admin' ? ['username' => 'owner', 'email' => 'owner@example.test', 'password' => 'Wizard#2026'] : [];
			$this->assertSame([400, 'Database configuration is missing. Test the connection first.'], $this->refusal($step, $input), $step);
		}
		$this->assertSame(409, $this->refusal('finalize')[0]);
		$this->assertSame([400, 'Unknown action.'], $this->refusal('drop_tables'));
	}

	public function testAnAdministratorNeedsAProperNameAddressAndPassword(): void
	{
		$this->step('test_db', ['host' => DB_HOST, 'user' => DB_USER, 'pass' => DB_PASS, 'name' => DB_NAME, 'prefix' => DB_PREFIX]);
		$owner = ['username' => 'owner', 'email' => 'owner@example.test', 'password' => 'Wizard#2026'];
		foreach ([
			['username' => 'a b'], ['email' => 'owner'], ['password' => 'wizard#2026'], ['password' => 'Wizard#wizard'], ['password' => 'Wizard2026'], ['password' => 'Wz#2'],
		] as $wrong) {
			$this->assertSame(400, $this->refusal('create_admin', $wrong + $owner)[0], (string) json_encode($wrong));
		}
	}

	public function testAChangedConfigurationIsNotPublished(): void
	{
		$this->session = [
			'installer_db' => ['host' => 'db', 'user' => "o'neil\\", 'pass' => "a'b\\c", 'name' => 'files', 'prefix' => 'fh_', 'uploadsPath' => '/mnt/disk', 'lockUploadsPath' => false],
			'installer_canonical_url' => 'https://files.example.com',
		];
		$this->step('write_config');
		$waiting = $this->session['installer_staged_config'];
		$read = $this->root . '/read.php';
		file_put_contents($read, '<?php require $argv[1]; echo json_encode([DB_USER, DB_PASS, UPLOADS_PATH, strlen(APP_SECRET_KEY), defined("UPLOADS_PATH_LOCKED")]);');
		$process = proc_open([PHP_BINARY, $read, $waiting], [1 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
		$defined = (string) stream_get_contents($pipes[1]);
		proc_close($process);
		$this->assertSame(["o'neil\\", "a'b\\c", '/mnt/disk', 64, false], json_decode($defined, true));

		file_put_contents($waiting, '<?php // changed');
		$this->assertSame(409, $this->refusal('finalize')[0]);
		$this->assertFileDoesNotExist($this->root . '/config/config.local.php');
		$this->assertFileDoesNotExist($this->root . '/data/install.lock');

		$this->step('write_config');
		$this->assertFileDoesNotExist($waiting, 'the former one is removed');
	}
}
