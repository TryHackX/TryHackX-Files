<?php

final class MailOutboxTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('mail_outbox');
		Database::setSetting('email_from', 'noreply@example.test');
		Database::setSetting('email_from_name', 'Frozen Sender');
		Database::setSetting('email_method', 'php');
	}

	public function testEnqueueFreezesContentAndRejectsIdempotencyCollision(): void
	{
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Subject',
			'Body <b>literal</b>',
			'stable-key'
		));
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Subject',
			'Body <b>literal</b>',
			'stable-key'
		));
		$this->assertFalse(MailService::send(
			'user@example.test',
			'Different subject',
			'Body <b>literal</b>',
			'stable-key'
		));

		$pdo = Database::getInstance();
		$table = Database::table('mail_outbox');
		$this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn());
		$row = $pdo->query("SELECT * FROM `{$table}`")->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('pending', $row['status']);
		$this->assertSame('noreply@example.test', $row['from_email']);
		$this->assertStringContainsString('Frozen Sender', base64_decode(
			preg_replace('/^.*From: =\\?UTF-8\\?B\\?([^?]+).*$/s', '$1', $row['headers'])
		) ?: '');
		$this->assertStringContainsString('Body &lt;b&gt;literal&lt;/b&gt;', $row['html_body']);

		Database::setSetting('email_from', 'changed@example.test');
		$storedFrom = $pdo->query("SELECT `from_email` FROM `{$table}`")->fetchColumn();
		$this->assertSame('noreply@example.test', $storedFrom);
	}

	public function testTheSenderNeverComesFromTheHostHeader(): void
	{
		$host = $_SERVER['HTTP_HOST'] ?? null;
		$sender = (string) Database::getSetting('email_from', '');
		Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` = 'email_from'");
		Database::invalidateSettingsCache();
		$_SERVER['HTTP_HOST'] = 'evil.example';
		try {
			MailService::send('person@example.test', 'Subject', 'Body');
			$rows = Database::getInstance()->query('SELECT * FROM `' . Database::table('mail_outbox') . '`')->fetchAll(PDO::FETCH_ASSOC);
			$this->assertStringNotContainsString('evil.example', (string) json_encode($rows));
		} finally {
			if ($host === null) {
				unset($_SERVER['HTTP_HOST']);
			} else {
				$_SERVER['HTTP_HOST'] = $host;
			}
			Database::setSetting('email_from', $sender);
		}
	}

	public function testAnAnnouncementInHtmlKeepsOnlySafeMarkup(): void
	{
		$html = '<h2 onclick="alert(1)" style="color:red">Hello</h2>'
			. '<script>alert(2)</script><img src="https://tracker.example/pixel">'
			. '<a href="javascript:alert(3)">bad</a>'
			. '<a href="https://example.test/path" title="Safe">good</a>';
		$body = MailService::sanitizeHtmlFragment($html);
		$this->assertStringContainsString('<h2>Hello</h2>', $body);
		$this->assertStringContainsString('href="https://example.test/path"', $body);
		$this->assertStringNotContainsStringIgnoringCase('<script', $body);
		$this->assertStringNotContainsStringIgnoringCase('<img', $body);
		$this->assertStringNotContainsStringIgnoringCase('javascript:', $body);
		$this->assertStringNotContainsStringIgnoringCase('onclick=', $body);
		$this->assertStringNotContainsStringIgnoringCase('color:red', $body);
	}

	public function testSuccessfulDeliveryIsClaimedAndFinalizedOnce(): void
	{
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Success',
			'Queued body',
			'success-key'
		));
		$seen = [];
		$result = MailService::processBatch(
			'worker-a',
			10,
			120,
			static function (array $row) use (&$seen): bool {
				$seen[] = (int) $row['id'];
				return true;
			}
		);
		$this->assertSame(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'dead' => 0], $result);
		$this->assertCount(1, $seen);
		$this->assertSame(
			['claimed' => 0, 'sent' => 0, 'retried' => 0, 'dead' => 0],
			MailService::processBatch('worker-b', 10, 120, static fn(): bool => true)
		);

		$row = Database::getInstance()->query(
			"SELECT `status`,`attempts`,`lease_owner`,`lease_until`,`sent_at`
			 FROM `" . Database::table('mail_outbox') . "`"
		)->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('sent', $row['status']);
		$this->assertSame(1, (int) $row['attempts']);
		$this->assertNull($row['lease_owner']);
		$this->assertNull($row['lease_until']);
		$this->assertGreaterThan(0, (int) $row['sent_at']);
	}

	public function testASentMessageKeepsNoBodyAndIsStillNotSentTwice(): void
	{
		$again = static fn(): bool => MailService::send('person@example.test', 'Reset', 'a link with a token', 'reset:1');
		$this->assertTrue($again());
		MailService::processBatch('worker-a', 10, 120, static fn(): bool => true);
		$this->assertTrue($again());
		$rows = Database::getInstance()->query('SELECT * FROM `' . Database::table('mail_outbox') . '`')->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $rows);
		$this->assertSame(['sent', '', ''], [$rows[0]['status'], $rows[0]['html_body'], $rows[0]['headers']]);
	}

	public function testTheJournalLineOfAFailureNamesNoAddress(): void
	{
		$this->assertTrue(MailService::send('jan.kowalski@example.test', 'Subject', 'Body'));
		$id = (int) Database::getInstance()->query('SELECT `id` FROM `' . Database::table('mail_outbox') . '`')->fetchColumn();
		$result = MailService::processBatch('worker-a', 1, 120, static function (): bool {
			throw new RuntimeException('550 5.1.1 <jan.kowalski@example.test>: Recipient address rejected');
		});
		$this->assertStringStartsWith('#' . $id . ': ', $result['error']);
		$this->assertStringContainsString('<***>: Recipient address rejected', $result['error']);
		$this->assertStringNotContainsString('@', $result['error']);
	}

	public function testFailureBacksOffThenBecomesDeadLetter(): void
	{
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Retry',
			'Retry body',
			'retry-key'
		));
		$pdo = Database::getInstance();
		$table = Database::table('mail_outbox');
		$pdo->exec("UPDATE `{$table}` SET `max_attempts` = 2");

		$first = MailService::processBatch('worker-a', 1, 120, static fn(): bool => false);
		$this->assertSame(1, $first['retried']);
		$row = $pdo->query(
			"SELECT `status`,`attempts`,`next_attempt_at`,`last_error` FROM `{$table}`"
		)->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('pending', $row['status']);
		$this->assertSame(1, (int) $row['attempts']);
		$this->assertGreaterThan(time(), (int) $row['next_attempt_at']);
		$this->assertNotSame('', (string) $row['last_error']);

		$pdo->exec("UPDATE `{$table}` SET `next_attempt_at` = 0, `created_at` = `created_at` - 7200");
		$this->assertEqualsWithDelta(7200, MailService::stats()['oldest_pending_age'], 5);
		$second = MailService::processBatch('worker-b', 1, 120, static fn(): bool => false);
		$this->assertSame(1, $second['dead']);
		$row = $pdo->query("SELECT `status`,`attempts` FROM `{$table}`")->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('dead', $row['status']);
		$this->assertSame(2, (int) $row['attempts']);
		$this->assertSame(['pending' => 0, 'sending' => 0, 'sent' => 0, 'dead' => 1, 'oldest_pending_age' => 0], MailService::stats());
	}

	private static function table(): string
	{
		return '`' . Database::table('mail_outbox') . '`';
	}

	/** @return list<array<string, mixed>> */
	private static function rows(): array
	{
		return Database::getInstance()->query('SELECT * FROM ' . self::table() . ' ORDER BY `id`')->fetchAll(PDO::FETCH_ASSOC);
	}

	private static function queue(int $count, ?int $expiresAt = null): void
	{
		for ($i = 1; $i <= $count; $i++) {
			self::assertTrue(MailService::send("u{$i}@example.test", 'Subject', 'Body', "queue-{$i}", null, $expiresAt));
		}
	}

	public function testABrokenServerIsWaitedOutForTwoDays(): void
	{
		self::queue(1);
		$pdo = Database::getInstance();
		$waited = 0;
		for ($attempt = 1; $attempt <= 100; $attempt++) {
			$result = MailService::processBatch('worker-a', 1, 120, static fn(): bool => false);
			$row = self::rows()[0];
			if ($result['dead'] === 1) {
				break;
			}
			$this->assertSame(['pending', $attempt], [$row['status'], (int) $row['attempts']]);
			$delay = (int) $row['next_attempt_at'] - (int) $row['updated_at'];
			$this->assertLessThanOrEqual(4 * 3600, $delay);
			$waited += $delay;
			$pdo->exec('UPDATE ' . self::table() . ' SET `next_attempt_at` = 0');
		}
		$this->assertGreaterThan(8, $attempt);
		$this->assertGreaterThanOrEqual(48 * 3600, $waited);
		$this->assertLessThan(53 * 3600, $waited);
		$this->assertSame([8, 21], [MailService::attemptsWithin(1), MailService::attemptsWithin(48)]);
	}

	public function testALinkThatHasExpiredIsNotSent(): void
	{
		self::queue(1, time() - 1);
		$this->assertTrue(MailService::send('later@example.test', 'Subject', 'Body', 'later', null, time() + 600));
		$seen = [];
		MailService::processBatch('worker-a', 10, 120, static function (array $row) use (&$seen): bool {
			$seen[] = $row['to_email'];
			return true;
		});
		$this->assertSame(['later@example.test'], $seen);
		$this->assertSame(['expired', '', 0], [self::rows()[0]['status'], self::rows()[0]['html_body'], (int) self::rows()[0]['attempts']]);
	}

	public function testWhatWasGivenUpOnGoesOutOnceAfterItIsSentAgain(): void
	{
		self::queue(2);
		$this->assertTrue(MailService::send('reset@example.test', 'Subject', 'a link', 'reset', null, time() + 600));
		$pdo = Database::getInstance();
		$pdo->exec('UPDATE ' . self::table() . " SET `max_attempts` = 1");
		$this->assertSame(3, MailService::processBatch('worker-a', 10, 120, static fn(): bool => false)['dead']);
		$this->assertSame(3, MailService::overview()['dead']);
		$pdo->exec('UPDATE ' . self::table() . " SET `expires_at` = 1 WHERE `expires_at` IS NOT NULL");

		$this->assertSame(2, MailService::requeueDead());
		$this->assertSame(0, MailService::requeueDead());
		$seen = [];
		for ($i = 0; $i < 2; $i++) {
			MailService::processBatch('worker-b', 10, 120, static function (array $row) use (&$seen): bool {
				$seen[] = $row['to_email'];
				return true;
			});
		}
		$this->assertSame(['u1@example.test', 'u2@example.test'], $seen);
		$this->assertSame(['sent', 'sent', 'expired'], array_column(self::rows(), 'status'));
		$this->assertSame(0, MailService::overview()['dead']);
	}

	public function testAnotherWorkerTakesOverTheRestAndNobodyGetsItTwice(): void
	{
		self::queue(3);
		$seen = [];
		$note = static function (string $worker) use (&$seen): callable {
			return static function (array $row) use ($worker, &$seen): bool {
				$seen[] = $worker . ':' . $row['to_email'];
				return true;
			};
		};
		MailService::processBatch('worker-a', 10, 120, static function (array $row) use ($note): bool {
			$note('a')($row);
			Database::getInstance()->prepare('UPDATE ' . self::table() . ' SET `lease_until` = 1 WHERE `id` <> ?')->execute([$row['id']]);
			MailService::processBatch('worker-b', 10, 120, $note('b'));
			return true;
		});
		$this->assertSame(['a:u1@example.test', 'b:u2@example.test', 'b:u3@example.test'], $seen);
		$this->assertSame(['sent', 'sent', 'sent'], array_column(self::rows(), 'status'));
		$this->assertSame(['1', '1', '1'], array_map('strval', array_column(self::rows(), 'attempts')));
	}

	public function testAMessageThatKillsTheWorkerIsGivenUpOnAndTheNextOneGoes(): void
	{
		self::queue(2);
		Database::getInstance()->exec(
			'UPDATE ' . self::table() . " SET `status` = 'sending', `lease_owner` = 'gone', `lease_until` = 1, `attempts` = `max_attempts` WHERE `to_email` = 'u1@example.test'"
		);
		$result = MailService::processBatch('worker-a', 1, 120, static fn(): bool => true);
		$this->assertSame([1, 1], [$result['dead'], $result['sent']]);
		$this->assertSame(['dead', 'sent'], array_column(self::rows(), 'status'));
		$this->assertStringContainsString('died', self::rows()[0]['last_error']);
	}

	public function testAStopLetsTheMessageOnItsWayFinishAndGivesTheRestBack(): void
	{
		self::queue(3);
		$result = MailService::processBatch('worker-a', 10, 120, static fn(): bool => true, static fn(): bool => false);
		$this->assertSame(1, $result['sent']);
		foreach ([['sent', 1], ['pending', 0], ['pending', 0]] as $i => $expected) {
			$row = self::rows()[$i];
			$this->assertSame([...$expected, null], [$row['status'], (int) $row['attempts'], $row['lease_owner']]);
		}
		$this->assertSame(2, MailService::processBatch('worker-b', 10, 120, static fn(): bool => true)['sent']);
	}

	public function testALongSubjectIsCutIntoWordsEveryProgramReads(): void
	{
		$subjects = [str_repeat('漢', 180), 'Zażółć gęślą jaźń, ' . str_repeat('ósemka ', 20) . 'koniec', 'Short'];
		foreach ($subjects as $i => $subject) {
			$this->assertTrue(MailService::send('reader@example.test', $subject, 'Body', 'subject-' . $i));
			$header = (string) self::rows()[$i]['subject_header'];
			foreach (explode("\r\n ", $header) as $word) {
				$this->assertMatchesRegularExpression('/\A=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=\z/', $word);
				$this->assertLessThanOrEqual(75, strlen($word));
			}
			$this->assertSame($subject, iconv_mime_decode($header, 0, 'UTF-8'));
		}
	}

	public function testOldMessagesGoAndWaitingOnesStay(): void
	{
		self::queue(6);
		$old = time() - 31 * 86400;
		foreach (['sent', 'dead', 'expired', 'pending', 'sent', 'dead'] as $i => $status) {
			$at = $i < 4 ? $old : time();
			Database::getInstance()->prepare('UPDATE ' . self::table() . ' SET `status` = ?, `sent_at` = ?, `created_at` = ?, `updated_at` = ? WHERE `to_email` = ?')
				->execute([$status, $status === 'sent' ? $at : null, $at, $at, 'u' . ($i + 1) . '@example.test']);
		}
		$this->assertSame(3, MailService::prune());
		$this->assertSame(['u4@example.test', 'u5@example.test', 'u6@example.test'], array_column(self::rows(), 'to_email'));
		$overview = MailService::overview();
		$this->assertSame([1, $old, 1, 1], [$overview['waiting'], $overview['oldest'], $overview['sent_today'], $overview['dead']]);
	}

	public function testOnlyExpiredLeaseCanBeRecovered(): void
	{
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Lease',
			'Lease body',
			'lease-key'
		));
		$pdo = Database::getInstance();
		$table = Database::table('mail_outbox');
		$pdo->prepare(
			"UPDATE `{$table}` SET `status` = 'sending', `attempts` = 1,
			 `lease_owner` = 'abandoned', `lease_until` = ?"
		)->execute([time() + 300]);
		$this->assertSame(
			0,
			MailService::processBatch('worker-a', 1, 120, static fn(): bool => true)['claimed']
		);

		$pdo->exec("UPDATE `{$table}` SET `lease_until` = 0");
		$result = MailService::processBatch('worker-b', 1, 120, static fn(): bool => true);
		$this->assertSame(1, $result['sent']);
		$row = $pdo->query("SELECT `status`,`attempts` FROM `{$table}`")->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('sent', $row['status']);
		$this->assertSame(2, (int) $row['attempts']);
	}

	public function testTwoWorkersCannotDeliverTheSameRow(): void
	{
		$this->assertTrue(MailService::send(
			'user@example.test',
			'Concurrent',
			'Concurrent body',
			'concurrent-key'
		));
		$tag = bin2hex(random_bytes(8));
		$go = DATA_DIR . '/mail-go-' . $tag;
		$ready = [
			DATA_DIR . '/mail-ready-a-' . $tag,
			DATA_DIR . '/mail-ready-b-' . $tag,
		];
		$output = [
			DATA_DIR . '/mail-result-a-' . $tag,
			DATA_DIR . '/mail-result-b-' . $tag,
		];
		$fixture = PROJECT_ROOT . '/tests/php/fixtures/mail_outbox_worker.php';
		$env = array_merge(is_array(getenv()) ? getenv() : [], [
			'TEST_DB_HOST' => DB_HOST,
			'TEST_DB_USER' => DB_USER,
			'TEST_DB_PASS' => DB_PASS,
			'TEST_DB_NAME' => DB_NAME,
			'PROJECT_ROOT' => PROJECT_ROOT,
		]);
		$processes = [];
		try {
			foreach ([0, 1] as $index) {
				$process = proc_open(
					[
						PHP_BINARY,
						$fixture,
						$ready[$index],
						$go,
						$output[$index],
						'worker-' . $index,
					],
					[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
					$pipes,
					PROJECT_ROOT,
					$env,
					['bypass_shell' => true]
				);
				$this->assertIsResource($process);
				fclose($pipes[0]);
				$processes[] = [$process, $pipes];
			}
			$deadline = microtime(true) + 10;
			while ((!is_file($ready[0]) || !is_file($ready[1])) && microtime(true) < $deadline) {
				usleep(1000);
			}
			$this->assertFileExists($ready[0]);
			$this->assertFileExists($ready[1]);
			$this->assertNotFalse(file_put_contents($go, 'go', LOCK_EX));

			foreach ($processes as [$process, $pipes]) {
				$stdout = stream_get_contents($pipes[1]);
				$stderr = stream_get_contents($pipes[2]);
				fclose($pipes[1]);
				fclose($pipes[2]);
				$this->assertSame(0, proc_close($process), "mail worker failed: {$stdout}\n{$stderr}");
			}
			$processes = [];
			$results = array_map(
				static fn(string $path): array => json_decode(
					(string) file_get_contents($path),
					true,
					512,
					JSON_THROW_ON_ERROR
				),
				$output
			);
			$this->assertSame(1, array_sum(array_column($results, 'claimed')));
			$this->assertSame(1, array_sum(array_column($results, 'sent')));
			$row = Database::getInstance()->query(
				"SELECT `status`,`attempts` FROM `" . Database::table('mail_outbox') . "`"
			)->fetch(PDO::FETCH_ASSOC);
			$this->assertSame('sent', $row['status']);
			$this->assertSame(1, (int) $row['attempts']);
		} finally {
			foreach ($processes as [$process, $pipes]) {
				foreach ($pipes as $pipe) {
					if (is_resource($pipe)) {
						fclose($pipe);
					}
				}
				if (is_resource($process)) {
					proc_terminate($process);
					proc_close($process);
				}
			}
			foreach (array_merge([$go], $ready, $output) as $path) {
				if (is_file($path)) {
					unlink($path);
				}
			}
		}
	}
}
