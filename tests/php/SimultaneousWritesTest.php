<?php

final class SimultaneousWritesTest extends RepoTestCase
{
	private const PROCESSES = 3;
	private const ROUNDS = 10;

	protected function setUp(): void
	{
		self::truncate('users', 'transfer_quota_usage', 'files', 'file_deletion_queue', 'file_quarantine', 'collection_files', 'reports');
	}

	/** @return array<string, array{0: bool}> */
	public static function servers(): array
	{
		return ['as the server is set up' => [false], 'snapshots checked, as on MariaDB 11.8' => [true]];
	}

	/** @param list<string> $arguments */
	private function race(string $operation, array $arguments, bool $strict): void
	{
		if ($strict && !Database::getInstance()->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch()) {
			$this->markTestSkipped('this server has no snapshot isolation switch');
		}
		$tag = DATA_DIR . '/race-' . bin2hex(random_bytes(6));
		$running = [];
		foreach ($arguments as $number => $argument) {
			$process = proc_open(
				[PHP_BINARY, __DIR__ . '/fixtures/race_worker.php', $operation, $argument, "{$tag}-{$number}", "{$tag}-go"],
				[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
				$pipes,
				PROJECT_ROOT,
				[
					'TEST_DB_HOST' => DB_HOST, 'TEST_DB_USER' => DB_USER, 'TEST_DB_PASS' => DB_PASS, 'TEST_DB_NAME' => DB_NAME,
					'PROJECT_ROOT' => PROJECT_ROOT, 'RACE_UPLOADS' => UPLOADS_DIR, 'RACE_STRICT' => $strict ? '1' : '0',
				] + getenv(),
				['bypass_shell' => true]
			);
			$running[] = [$process, $pipes[1]];
		}
		$deadline = microtime(true) + 20;
		while (count(glob("{$tag}-[0-9]") ?: []) < count($arguments) && microtime(true) < $deadline) {
			usleep(2000);
		}
		file_put_contents("{$tag}-go", 'go');
		foreach ($running as [$process, $output]) {
			$said = (string) stream_get_contents($output);
			$this->assertSame(0, proc_close($process), $said);
		}
		array_map('unlink', glob("{$tag}-*") ?: []);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('servers')]
	public function testEveryPaidPeriodIsAdded(bool $strict): void
	{
		$group = (int) Database::saveGroup(null, ['name' => 'Race ' . bin2hex(random_bytes(3))])['id'];
		$user = self::makeUser();
		try {
			$this->race('grant', array_fill(0, self::PROCESSES, "{$user}:{$group}"), $strict);
			$this->assertEqualsWithDelta(
				time() + self::PROCESSES * self::ROUNDS * 30 * 86400,
				(int) Database::getUserById($user)['group_expires_at'],
				60
			);
		} finally {
			Database::deleteGroup($group);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('servers')]
	public function testEveryTransferIsCharged(bool $strict): void
	{
		$this->race('quota', array_fill(0, self::PROCESSES, 'x'), $strict);
		$this->assertSame(
			[(string) (self::PROCESSES * self::ROUNDS * 70), '0'],
			array_map('strval', Database::getInstance()->query(
				'SELECT `used_bytes`, `reserved_bytes` FROM `' . Database::table('transfer_quota_usage') . '`'
			)->fetch(PDO::FETCH_NUM))
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('servers')]
	public function testEveryDeletedFileGoes(bool $strict): void
	{
		foreach (range(0, self::PROCESSES - 1) as $process) {
			foreach (range(1, self::ROUNDS) as $round) {
				$this->insertFile("race{$process}x{$round}");
				mkdir(UPLOADS_DIR . "/race{$process}x{$round}");
				file_put_contents(UPLOADS_DIR . "/race{$process}x{$round}/test.bin", 'x');
			}
		}
		$this->race('delete', array_map('strval', range(0, self::PROCESSES - 1)), $strict);
		FileDeletion::processDeletionQueue(100);
		$left = static fn(string $table): int => (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table($table) . '`')->fetchColumn();
		$this->assertSame([0, 0], [$left('files'), $left('file_deletion_queue')]);
		$this->assertSame([], glob(UPLOADS_DIR . '/race*'));
	}
}
