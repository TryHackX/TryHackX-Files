<?php

final class ReportRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('reports', 'files', 'security_events');
	}

	private function reportData(string $email = 'r@e.pl'): array
	{
		return ['name' => 'Reporter', 'email' => $email, 'entity' => 'Holder', 'org' => 'Org', 'title' => 'Copyright', 'info' => 'details'];
	}

	public function testAddRequiresExistingFile(): void
	{
		$this->assertFalse(Database::addReport('ghost_file', $this->reportData())['success']);

		$this->insertFile('rep_file');
		$this->assertTrue(Database::addReport('rep_file', $this->reportData())['success']);

		$this->assertSame(1, ReportRepository::page(true)['total']);
	}

	/** @return array<string, array{0: callable(int): mixed}> */
	public static function waysToGo(): array
	{
		return [
			'the owner deletes it' => [static fn(int $user) => FileDeletion::deleteOwned('rep_file', $user)],
			'its time is up' => [static fn(int $user) => FileDeletion::deleteFileIds(['rep_file'], null, 'retention', 'system')],
			'an administrator deletes it' => [static fn(int $user) => FileDeletion::deleteFileAdmin('rep_file')],
			'the account goes' => [static fn(int $user) => Database::deleteUser($user)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('waysToGo')]
	public function testAReportStaysWithTheNameWhenItsFileGoes(callable $remove): void
	{
		$this->truncate('users');
		self::makeUser(['role' => 'admin']);
		$user = self::makeUser();
		$this->insertFile('rep_file', $user, ['original_name' => 'reported.txt']);
		$id = (int) Database::addReport('rep_file', $this->reportData())['report_id'];
		$this->assertNotFalse($remove($user));

		$report = ReportRepository::details($id);
		$this->assertSame(
			['open', null, 'reported.txt', $user],
			[$report['status'], $report['file_id'], $report['original_name'], (int) $report['file_owner_id']]
		);
		$this->assertSame(1, ReportRepository::page(true)['total']);

		Database::setSetting('schema_contract_checked_at', '0');
		Database::migrate();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'), 'the check of the database accepts it');
		$this->assertNotNull(ReportRepository::details($id));
	}

	public function testADecisionIsMadeOnce(): void
	{
		$this->insertFile('rep_file');
		$id = (int) Database::addReport('rep_file', $this->reportData())['report_id'];
		$this->assertCount(1, ReportRepository::openFor('rep_file'));
		$this->assertTrue(ReportRepository::resolve($id, ReportRepository::REJECTED, 7, 'judge', 'fine'));
		$this->assertFalse(ReportRepository::resolve($id, ReportRepository::REMOVED, 8, 'late'));
		$report = ReportRepository::details($id);
		$this->assertSame(['rejected', 'judge', 'fine'], [$report['status'], $report['resolved_name'], $report['resolution_note']]);
		$this->assertSame([], ReportRepository::openFor('rep_file'));
		$this->assertSame([0, 1], [ReportRepository::page(true)['total'], ReportRepository::page(false)['total']]);
	}

	public function testReportersOfOldDecisionsAreForgottenAndTheDecisionStays(): void
	{
		$this->insertFile('rep_file', null, ['original_name' => 'reported.txt']);
		$ids = [];
		foreach (['old' => '-13 months', 'young' => '-11 months', 'open' => null] as $name => $closed) {
			$ids[$name] = (int) Database::addReport('rep_file', $this->reportData($name . '@example.test'))['report_id'];
			if ($closed !== null) {
				ReportRepository::resolve($ids[$name], ReportRepository::REJECTED, 7, 'judge', 'fine');
				Database::getInstance()->prepare('UPDATE `' . Database::table('reports') . '` SET `resolved_at` = ?, `created_at` = 1 WHERE `id` = ?')
					->execute([strtotime($closed), $ids[$name]]);
			}
		}
		$this->assertSame(0, ReportRepository::forgetReporters(0), 'zero keeps them for good');
		$this->assertSame(1, ReportRepository::forgetReporters(12));
		$old = ReportRepository::details($ids['old']);
		$this->assertSame(
			['', '', '', '', null, '', 'rejected', 'judge', 'fine', 'reported.txt'],
			[$old['reporter_name'], $old['reporter_email'], $old['reporter_entity'], $old['reporter_org'], $old['additional_info'],
				$old['ip_address'], $old['status'], $old['resolved_name'], $old['resolution_note'], $old['original_name']]
		);
		foreach (['young', 'open'] as $name) {
			$this->assertSame($name . '@example.test', ReportRepository::details($ids[$name])['reporter_email']);
		}
		$this->assertSame(0, ReportRepository::forgetReporters(12));
	}

	public function testReportCountResetsAfterVerification(): void
	{
		$this->insertFile('rep_file');
		$ip = getClientIP();
		Database::addReport('rep_file', $this->reportData());
		Database::addReport('rep_file', $this->reportData());
		$this->assertSame(2, Database::getReportCount($ip));

		Database::markReportVerified($ip);
		$this->assertSame(0, Database::getReportCount($ip));
	}

	public function testNetworkCountsSurviveACaptchaAndRememberTheFiles(): void
	{
		$this->insertFile('rep_file');
		$this->insertFile('rep_other');
		$ip = getClientIP();
		Database::addReport('rep_file', $this->reportData());
		$this->assertTrue(ReportRepository::alreadyReported($ip, 'rep_file'));
		$this->assertFalse(ReportRepository::alreadyReported($ip, 'rep_other'));
		$this->assertSame(1, ReportRepository::sentFromNetwork($ip));

		Database::markReportVerified($ip);
		$this->assertSame(0, Database::getReportCount($ip));
		$this->assertSame(1, ReportRepository::sentFromNetwork($ip), 'a CAPTCHA does not lift the hard cap');
	}
}
