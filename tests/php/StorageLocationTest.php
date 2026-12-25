<?php

require_once PROJECT_ROOT . '/src/includes/StorageLocation.php';
require_once PROJECT_ROOT . '/src/includes/UploadServer.php';

final class StorageLocationTest extends RepoTestCase
{
	private string $project = '';

	protected function setUp(): void
	{
		self::truncate('files');
		$this->project = str_replace('\\', '/', DATA_DIR) . '/project-' . bin2hex(random_bytes(4));
		foreach (['public', 'data', 'config', 'uploads'] as $folder) {
			mkdir($this->project . '/' . $folder, 0700, true);
		}
	}

	protected function tearDown(): void
	{
		self::removeTree($this->project);
		@unlink(UPLOADS_DIR . '/' . StorageLocation::MARKER);
		foreach (glob(UPLOADS_DIR . '/loc*') ?: [] as $folder) {
			self::removeTree($folder);
		}
	}

	private function problem(string $path): string
	{
		return StorageLocation::problemWith($path, $this->project, $this->project . '/data');
	}

	public function testAFolderVisitorsCanReachIsRefusedAndNotCreated(): void
	{
		$p = $this->project;
		foreach ([
			"{$p}/public/files", 'public/files', "{$p}/public", 'public', "{$p}/data/files", $p, dirname($p), '.',
			"{$p}/uploads/../public/files", 'nowhere/../public/files', '/',
		] as $path) {
			$expected = $path === '/' ? '' : 'overlap';
			$this->assertSame($expected, $this->problem($path), $path);
		}
		$this->assertSame(['.', '..'], scandir("{$p}/public"));
		$this->assertSame(['.', '..'], scandir("{$p}/data"));
		$this->assertDirectoryDoesNotExist("{$p}/nowhere");
		$this->assertSame('characters', $this->problem("{$p}/it's"));
	}

	public function testARelativeFolderIsMadeInTheProject(): void
	{
		$here = getcwd();
		$this->assertSame('', $this->problem('my files/new'));
		$this->assertDirectoryExists($this->project . '/my files/new');
		$this->assertDirectoryDoesNotExist($here . '/my files');
		$this->assertSame('', $this->problem($this->project . '/public-files'), 'a name that only begins alike');
		file_put_contents($this->project . '/file', 'x');
		$this->assertSame('mkdir', $this->problem($this->project . '/file/sub'));
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function configFiles(): array
	{
		$others = "define('DB_NAME', 'files');\n";
		return [
			'plain' => ["<?php\n{$others}define('UPLOADS_PATH', '/old');\n", true],
			'not there yet' => ["<?php\n{$others}// define('UPLOADS_PATH', '/example');\n", true],
			'over three lines' => ["<?php\n{$others}define(\n\t'UPLOADS_PATH',\n\t'/old'\n);\n", false],
			'three lines, name first' => ["<?php\n{$others}define('UPLOADS_PATH',\n\t'/old'\n);\n", false],
			'two in one line' => ["<?php\ndefine('UPLOADS_PATH', '/old'); define('DATA_PATH', '/data');\n{$others}", false],
			'a closing tag' => ["<?php\n{$others}?>\n", false],
			'inside an if' => ["<?php\n{$others}if (!defined('UPLOADS_PATH')) {\n\tdefine('UPLOADS_PATH', '/old');\n}\n", false],
			'after an if' => ["<?php\n{$others}if (!defined('UPLOADS_PATH')) define('UPLOADS_PATH', '/old');\n", false],
			'if and endif' => ["<?php\n{$others}if (true):\ndefine('X', 1);\ndefine('UPLOADS_PATH', '/old');\nendif;\n", false],
			'in a comment' => ["<?php\n/*\ndefine('UPLOADS_PATH', '/old');\n*/\n{$others}", false],
			'twice' => ["<?php\n{$others}define('UPLOADS_PATH', '/old');\ndefine('UPLOADS_PATH', '/older');\n", false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('configFiles')]
	public function testTheConfigurationIsChangedCorrectlyOrNotAtAll(string $source, bool $changed): void
	{
		$file = $this->project . '/config/config.local.php';
		file_put_contents($file, $source);

		$this->assertSame($changed, filehostWriteLocalConstant('UPLOADS_PATH', '/mnt/my disk', $file, $problem));

		$after = (string) file_get_contents($file);
		if (!$changed) {
			$this->assertSame($source, $after);
			$this->assertSame('unusual', $problem);
		}
		exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
			"require '{$file}'; echo DB_NAME, '|', defined('UPLOADS_PATH') ? UPLOADS_PATH : '';"
		), $output, $status);
		$this->assertSame(0, $status);
		$this->assertStringContainsString($changed ? 'files|/mnt/my disk' : 'files|', implode("\n", $output));
		$this->assertSame(['.', '..', 'config.local.php'], scandir(dirname($file)));
	}

	public function testAnEmptyPlaceOfADiskIsNoticed(): void
	{
		$marker = UPLOADS_DIR . '/' . StorageLocation::MARKER;
		@unlink($marker);
		$this->assertTrue(StorageLocation::present(), 'nothing is stored yet');
		$this->assertFileExists($marker);

		unlink($marker);
		foreach (range(1, 6) as $i) {
			$this->insertFile('loc' . $i, null, ['uploaded_at' => 1000 + $i]);
		}
		mkdir(UPLOADS_DIR . '/loc1');
		$this->assertFalse(StorageLocation::present(), 'the five newest are not there');
		$this->assertFileDoesNotExist($marker);

		mkdir(UPLOADS_DIR . '/loc4');
		$this->assertTrue(StorageLocation::present());
		$this->assertFileExists($marker);
		rmdir(UPLOADS_DIR . '/loc4');
		$this->assertTrue(StorageLocation::present(), 'files deleted by hand do not close anything');
	}

	public function testThePanelSaysWhyTheUploadServerCannotWrite(): void
	{
		$answer = static fn(int $status, array $body = []): string => UploadServer::storageProblem(['status' => $status, 'body' => $body]);
		$this->assertSame('', $answer(200, ['uploads_dir' => UPLOADS_DIR]));
		$this->assertSame(__('panel.set.server_silent'), $answer(0));
		$this->assertSame(__('panel.set.server_elsewhere', ['path' => '/old']), $answer(200, ['uploads_dir' => '/old']));
		$this->assertSame('/mnt/x Read-only file system. Re-render the unit', $answer(503, ['storage' => [
			'path' => '/mnt/x', 'reason' => 'Read-only file system', 'hint' => 'Re-render the unit',
		]]));
		$this->assertSame('Database unavailable.', $answer(503, ['detail' => 'Database unavailable']));
	}
}
