<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class HttpReportsTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('reports', 'audit_log', 'mail_outbox');
	}

	private static function report(string $file, string $email = 'reporter@example.test'): int
	{
		self::freshAddress();
		self::freshSession();
		$sent = self::postJson('/api.php?action=report_file', [
			'file_id' => $file, 'name' => 'Reporter', 'email' => $email, 'entity' => 'Owner of rights', 'org' => 'Company',
			'title' => 'Copyright', 'info' => 'Private details',
		]);
		self::assertTrue($sent['success'] ?? false, json_encode($sent));
		return (int) Database::getInstance()->query('SELECT MAX(`id`) FROM `' . Database::table('reports') . '`')->fetchColumn();
	}

	/** @param list<string> $permissions */
	private static function signInModerator(string $name, array $permissions): int
	{
		$group = (int) GroupRepository::getBySlug('moderator')['id'];
		Database::getInstance()->prepare('UPDATE `' . Database::table('groups') . '` SET `permissions` = ? WHERE `id` = ?')
			->execute([implode(',', $permissions), $group]);
		return self::signInFresh($name, ['role' => 'moderator', 'staff_group_id' => $group]);
	}

	/** @return array<string, mixed> */
	private static function stored(int $id): array
	{
		$stmt = Database::getInstance()->prepare('SELECT * FROM `' . Database::table('reports') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
	}

	/** @return list<string> */
	private static function audited(string $action): array
	{
		$stmt = Database::getInstance()->prepare('SELECT `details` FROM `' . Database::table('audit_log') . '` WHERE `action` = ? ORDER BY `id`');
		$stmt->execute([$action]);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	public function testEverybodyWhoReportedAFileIsAnsweredWhenItIsDeleted(): void
	{
		$file = self::storeFile('leaked.txt', 'content');
		$other = self::storeFile('innocent.txt', 'content');
		$reports = array_map(static fn(int $i): int => self::report($file, "reporter{$i}@example.test"), [1, 2, 3]);
		$untouched = self::report($other, 'someone@example.test');

		$moderator = self::signInModerator('httpremover', ['moderation.reports.view', 'moderation.reports.resolve', 'moderation.files.delete']);
		$mismatch = self::postJson('/api.php?action=delete_reported_file', ['file_id' => $other, 'report_id' => $reports[0]]);
		$this->assertSame(409, $mismatch['status']);
		$done = self::postJson('/api.php?action=delete_reported_file', ['file_id' => $file, 'report_id' => $reports[1]]);
		$this->assertSame([true, 3], [$done['success'] ?? false, $done['answered'] ?? null]);

		foreach ($reports as $i => $id) {
			$row = self::stored($id);
			$this->assertSame(
				['removed', 'leaked.txt', null, $moderator, 'httpremover'],
				[$row['status'], $row['file_name'], $row['file_id'], (int) $row['resolved_by'], $row['resolved_name']]
			);
			$this->assertEqualsWithDelta(time(), (int) $row['resolved_at'], 60);
			$this->assertSame(1, self::mailCount('reporter' . ($i + 1) . '@example.test'));
		}
		$this->assertStringContainsString('leaked.txt', self::lastMail('reporter1@example.test')['html_body']);
		$this->assertSame('open', self::stored($untouched)['status']);
		$this->assertSame(0, self::mailCount('someone@example.test'));
		$this->assertCount(1, self::audited('report_file_deleted'));
		$this->assertSame([false, false], [isset($done['blocked']), BlockedFiles::has(hash('sha256', 'content'))], 'nobody asked for that');
		$this->assertCount(3, self::audited('report_removed'));
		$again = self::postJson('/api.php?action=delete_reported_file', ['file_id' => $file, 'report_id' => $reports[1]]);
		$this->assertSame(409, $again['status'], 'somebody else was faster');
	}

	public function testAFileCanBeRefusedForGoodAndItsCopiesDeleted(): void
	{
		self::emptyTables('blocked_hashes');
		$sum = hash('sha256', 'the same content');
		$file = self::storeFile('leaked.txt', 'the same content');
		$copies = array_map(static fn(string $name): string => self::storeFile($name, 'the same content', ['sha256' => $sum]), ['renamed.txt', 'again.txt']);
		$other = self::storeFile('other.txt', 'something else!!');
		$report = self::report($file);
		$ofCopy = self::report($copies[1], 'second@example.test');
		self::signInModerator('httpblocker', ['moderation.reports.view', 'moderation.reports.resolve', 'moderation.files.delete']);
		$this->assertSame(2, self::getJson('/api.php?action=get_report_details&id=' . $report)['report']['copies'] ?? null);

		$done = self::postJson('/api.php?action=delete_reported_file', ['file_id' => $file, 'report_id' => $report, 'block' => true, 'copies' => true]);
		$this->assertSame([true, 1, true, 2], [$done['success'] ?? false, $done['answered'] ?? null, $done['blocked'] ?? null, $done['copies'] ?? null]);
		$left = Database::getInstance()->query('SELECT `id` FROM `' . Database::table('files') . '`')->fetchAll(PDO::FETCH_COLUMN);
		$this->assertContains($other, $left);
		$this->assertSame([], array_intersect([$file, ...$copies], $left));
		$this->assertSame('removed', self::stored($ofCopy)['status'], 'whoever reported a copy is answered too');

		$list = self::getJson('/api.php?action=admin_blocked_files&search=leaked');
		$this->assertSame([$sum, 'leaked.txt', 'httpblocker', 0, 0], [
			$list['rows'][0]['sum'], $list['rows'][0]['name'], $list['rows'][0]['blockedBy'], $list['rows'][0]['copies'], $list['rows'][0]['attempts'],
		]);
		$back = self::storeFile('back.txt', 'the same content', ['sha256' => $sum]);
		$this->assertSame(['deleted' => 1, 'left' => 0], array_intersect_key(self::postJson('/api.php?action=admin_delete_blocked_copies', ['sum' => $sum]), ['deleted' => 0, 'left' => 0]));
		$this->assertSame(404, self::request('GET', '/download.php?id=' . $back)['status']);
		$this->assertTrue(self::postJson('/api.php?action=admin_unblock_file', ['sum' => $sum])['success'] ?? false);
		$this->assertSame([404, 404], [
			self::postJson('/api.php?action=admin_unblock_file', ['sum' => $sum])['status'], self::postJson('/api.php?action=admin_delete_blocked_copies', ['sum' => 'x'])['status'],
		]);
		$this->assertStringContainsString('id="blockedBody"', self::request('GET', '/panel.php?tab=moderate&mstab=blocked')['body']);
		self::signInModerator('httpwatcher', ['moderation.reports.view']);
		$this->assertSame(403, self::getJson('/api.php?action=admin_blocked_files')['status']);
		$this->assertStringNotContainsString('id="blockedBody"', self::request('GET', '/panel.php?tab=moderate&mstab=blocked')['body']);
	}

	public function testAModeratorDeletesOnlyWhatSomebodyReported(): void
	{
		$file = self::storeFile('private.txt', 'content');
		$rejected = self::storeFile('rejected.txt', 'content');
		$report = self::report($rejected);
		$rights = ['moderation.reports.view', 'moderation.reports.resolve', 'moderation.files.delete'];
		self::signInModerator('httphelper', $rights);
		$this->assertTrue(self::postJson('/api.php?action=reject_report', ['report_id' => $report, 'reason' => 'Not justified'])['success'] ?? false);
		foreach ([$file, $rejected] as $id) {
			$refused = self::postJson('/api.php?action=delete_reported_file&lang=en', ['file_id' => $id]);
			$this->assertSame(409, $refused['status']);
			$this->assertStringContainsString('no open report', $refused['error']);
		}
		self::signInAdmin();
		$this->assertTrue(self::postJson('/api.php?action=delete_reported_file', ['file_id' => $file])['success'] ?? false, 'an administrator may');
	}

	public function testARejectionStaysWithItsReason(): void
	{
		$report = self::report(self::storeFile('fine.txt', 'content'));
		$moderator = self::signInModerator('httpjudge', ['moderation.reports.view', 'moderation.reports.resolve']);
		$reject = static fn(): array => self::postJson('/api.php?action=reject_report', ['report_id' => $report, 'reason' => 'Not justified']);
		$this->assertTrue($reject()['success'] ?? false);
		$row = self::stored($report);
		$this->assertSame(['rejected', 'Not justified', $moderator], [$row['status'], $row['resolution_note'], (int) $row['resolved_by']]);
		$this->assertSame(["#{$report}, file: fine.txt, reason: Not justified"], self::audited('report_rejected'));
		$this->assertStringContainsString('Not justified', self::lastMail('reporter@example.test')['html_body']);
		$this->assertSame(409, $reject()['status']);
		$this->assertSame(1, self::mailCount('reporter@example.test'));

		$list = static fn(string $state): array => self::getJson('/api.php?action=get_reported_files&state=' . $state)['reports'];
		$this->assertSame([], $list('open'));
		$this->assertSame([$report], array_map('intval', array_column($list('closed'), 'id')));
	}

	public function testAReportWhoseFileIsGoneCanBeAnswered(): void
	{
		$user = self::freshUser('httpdeleter');
		$file = self::storeFile('quick.txt', 'content', ['user_id' => $user]);
		$report = self::report($file);
		$here = self::report(self::storeFile('still.txt', 'content'), 'second@example.test');
		FileDeletion::deleteOwned($file, $user);

		self::signInModerator('httpcloser', ['moderation.reports.view', 'moderation.reports.resolve']);
		$open = array_column(self::getJson('/api.php?action=get_reported_files')['reports'], null, 'id');
		$this->assertSame([null, 'quick.txt'], [$open[$report]['file_id'], $open[$report]['original_name']]);
		$close = static fn(int $id): array => self::postJson('/api.php?action=close_report', ['report_id' => $id]);
		$this->assertSame(409, $close($here)['status'], 'the file is still there');
		$this->assertTrue($close($report)['success'] ?? false);
		$this->assertSame('gone', self::stored($report)['status']);
		$this->assertSame(1, self::mailCount('reporter@example.test'));
		$this->assertSame(["#{$report}, file: quick.txt"], self::audited('report_gone'));
	}

	/** @return array<string, array{0: bool}> */
	public static function addressRights(): array
	{
		return ['may see addresses' => [true], 'may not' => [false]];
	}

	#[DataProvider('addressRights')]
	public function testTheAddressOfTheReporterNeedsItsOwnRight(bool $allowed): void
	{
		$report = self::report(self::storeFile('seen.txt', 'content'));
		self::signInModerator('httpaddress' . (int) $allowed, array_merge(
			['moderation.reports.view'],
			$allowed ? ['files.view_all', 'files.see_ip'] : []
		));
		$row = self::getJson('/api.php?action=get_reported_files')['reports'][0];
		foreach (['ip_address', 'additional_info', 'reporter_org'] as $field) {
			$this->assertArrayNotHasKey($field, $row, 'the list carries only what it shows');
		}
		$details = self::getJson('/api.php?action=get_report_details&id=' . $report)['report'];
		$this->assertSame($allowed, isset($details['ip_address']));
		$this->assertSame('Private details', $details['additional_info']);
	}

	public function testTheFormAsksForExactlyWhatTheServerNeeds(): void
	{
		$file = self::storeFile('form.txt', 'content');
		$page = new DOMDocument();
		@$page->loadHTML('<?xml encoding="UTF-8">' . self::request('GET', '/download.php?id=' . $file)['body']);
		$find = new DOMXPath($page);
		$keys = [
			'reporter_name' => 'name', 'reporter_email' => 'email', 'reporter_entity' => 'entity', 'reporter_org' => 'org',
			'report_title' => 'title', 'report_link' => 'link', 'additional_info' => 'info',
		];
		$filled = array_fill_keys(array_values($keys), 'x');
		$filled = ['email' => 'r@example.test', 'link' => 'https://example.test/', 'file_id' => $file] + $filled;
		$fields = $find->query('//form[@id="reportForm"]//*[@name]');
		$this->assertSame(array_keys($keys), array_map(static fn(DOMElement $field): string => $field->getAttribute('name'), iterator_to_array($fields)));
		foreach ($fields as $field) {
			$this->assertInstanceOf(DOMElement::class, $field);
			$label = $find->query('//form[@id="reportForm"]//label[@for="' . $field->getAttribute('id') . '"]');
			$this->assertSame(1, $label->length, $field->getAttribute('name') . ' has a label');
			$required = $field->hasAttribute('required');
			$this->assertSame($required, str_contains($label->item(0)->textContent, '*'), $field->getAttribute('name'));
			self::freshAddress();
			self::freshSession();
			$answer = self::postJson('/api.php?action=report_file', array_diff_key($filled, [$keys[$field->getAttribute('name')] => 0]));
			$this->assertSame([!$required, $required ? 'validation' : null], [$answer['success'], $answer['error_kind'] ?? null], $field->getAttribute('name'));
		}

		$room = (int) $find->query('//textarea[@name="additional_info"]')->item(0)->getAttribute('maxlength');
		self::freshAddress();
		self::freshSession();
		$this->assertTrue(self::postJson('/api.php?action=report_file', ['info' => str_repeat('ż', $room)] + $filled)['success'] ?? false);
		$this->assertSame($room, mb_strlen((string) self::stored((int) Database::getInstance()->query('SELECT MAX(`id`) FROM `' . Database::table('reports') . '`')->fetchColumn())['additional_info']));
	}

	public function testMoreReportsFromOneNetworkPassWhileThereIsNoCaptcha(): void
	{
		self::setting('recaptcha_report_threshold_count', '1');
		self::freshSession();
		for ($i = 0; $i < 6; $i++) {
			$sent = self::postJson('/api.php?action=report_file', [
				'file_id' => self::storeFile("many{$i}.txt", 'content'), 'name' => 'R', 'email' => 'r@example.test', 'entity' => 'E', 'org' => 'O', 'title' => 'T', 'info' => 'I',
			]);
			$this->assertTrue($sent['success'] ?? false, json_encode($sent));
		}
	}

	public function testARefusedPictureAnswersInPlainText(): void
	{
		$file = self::storeFile('gone.png', 'x', ['mime_type' => 'image/png', 'expires_at' => time() - 10]);
		$answer = self::request('GET', '/api.php?action=embed&id=' . $file);
		$this->assertSame(410, $answer['status']);
		$this->assertStringStartsWith('text/plain', $answer['fields']['content-type'] ?? '');
	}
}
