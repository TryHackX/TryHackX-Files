<?php

final class PlanRepositoryTest extends RepoTestCase
{
	private int $groupId;

	protected function setUp(): void
	{
		// Payments too: plan ids start again after the truncate.
		$this->truncate('payments', 'plans', 'users');
		$res = Database::saveGroup(null, ['name' => 'Pro ' . bin2hex(random_bytes(3))]);
		$this->groupId = (int) $res['id'];
	}

	protected function tearDown(): void
	{
		Database::deleteGroup($this->groupId);
	}

	private function makePlan(array $overrides = []): array
	{
		$res = PlanRepository::save(null, array_merge([
			'name' => 'Pro',
			'group_id' => $this->groupId,
			'duration_days' => 30,
			'enabled' => 1,
		], $overrides));
		$this->assertTrue($res['success'], $res['error'] ?? '');
		return PlanRepository::get((int) $res['id']);
	}

	public function testPlanNeedsANameAndAGroupBeforeGoingLive(): void
	{
		$this->assertFalse(PlanRepository::save(null, ['name' => ''])['success']);
		$this->assertFalse(PlanRepository::save(null, ['name' => 'Ghost', 'enabled' => 1])['success']);
		$this->assertTrue(PlanRepository::save(null, ['name' => 'Draft', 'enabled' => 0])['success']);
	}

	public function testModeratorPermissionGroupCannotBecomeAPlan(): void
	{
		$moderator = GroupRepository::getBySlug('moderator');
		$this->assertNotNull($moderator);
		$this->assertFalse(PlanRepository::save(null, [
			'name' => 'Invalid moderator plan',
			'group_id' => (int) $moderator['id'],
			'enabled' => 1,
		])['success']);
	}

	public function testOnlyEnabledPlansArePublic(): void
	{
		$this->makePlan(['name' => 'Live']);
		$this->makePlan(['name' => 'Draft', 'enabled' => 0]);

		$this->assertCount(2, PlanRepository::all());
		$enabled = PlanRepository::enabled();
		$this->assertCount(1, $enabled);
		$this->assertSame('Live', $enabled[0]['name']);
	}

	public function testPlanStoresOnlyKnownLimitCardFields(): void
	{
		$plan = $this->makePlan([
			'limit_fields' => ['transfer', 'quota', 'made_up'],
		]);
		$this->assertSame('quota,transfer', $plan['limit_fields']);
	}

	public function testGrantPutsTheUserInTheGroupWithAnExpiry(): void
	{
		$plan = $this->makePlan();
		$userId = $this->makeUser();

		$res = PlanRepository::grant($userId, $plan);
		$this->assertTrue($res['success']);
		$this->assertGreaterThan(time() + (29 * 86400), $res['expires_at']);

		$group = Database::getUserGroup($userId);
		$this->assertSame($this->groupId, (int) $group['id']);
	}

	public function testRebuyingTheSamePlanExtendsIt(): void
	{
		$plan = $this->makePlan();
		$userId = $this->makeUser();

		$first = PlanRepository::grant($userId, $plan)['expires_at'];
		$second = PlanRepository::grant($userId, $plan)['expires_at'];

		$this->assertGreaterThan($first, $second);
		$this->assertEqualsWithDelta($first + (30 * 86400), $second, 5);
	}

	public function testTwoConcurrentGrantsPreserveBothPaidPeriods(): void
	{
		$userId = $this->makeUser();
		$tag = bin2hex(random_bytes(8));
		$go = DATA_DIR . '/grant-go-' . $tag;
		$ready = [DATA_DIR . '/grant-ready-a-' . $tag, DATA_DIR . '/grant-ready-b-' . $tag];
		$worker = PROJECT_ROOT . '/tests/php/fixtures/grant_plan_worker.php';
		$env = array_merge(is_array(getenv()) ? getenv() : [], [
			'TEST_DB_HOST' => DB_HOST,
			'TEST_DB_USER' => DB_USER,
			'TEST_DB_PASS' => DB_PASS,
			'TEST_DB_NAME' => DB_NAME,
			'PROJECT_ROOT' => PROJECT_ROOT,
		]);
		$processes = [];

		try {
			foreach ($ready as $readyPath) {
				$process = proc_open(
					[PHP_BINARY, $worker, (string) $userId, (string) $this->groupId, $readyPath, $go],
					[
						0 => ['pipe', 'r'],
						1 => ['pipe', 'w'],
						2 => ['pipe', 'w'],
					],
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
				$code = proc_close($process);
				$this->assertSame(0, $code, "grant worker failed: {$stdout}\n{$stderr}");
			}
			$processes = [];

			$user = Database::getUserById($userId);
			$expected = time() + (60 * 86400);
			$this->assertSame($this->groupId, (int) $user['group_id']);
			$this->assertEqualsWithDelta($expected, (int) $user['group_expires_at'], 10);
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
			foreach (array_merge([$go], $ready) as $path) {
				if (is_file($path)) {
					unlink($path);
				}
			}
		}
	}

	public function testDurationZeroMeansNoExpiry(): void
	{
		$plan = $this->makePlan(['duration_days' => 0]);
		$userId = $this->makeUser();

		$this->assertNull(PlanRepository::grant($userId, $plan)['expires_at']);
		$this->assertSame($this->groupId, (int) Database::getUserGroup($userId)['id']);
	}

	public function testALifetimeMemberStaysLifetimeWhenDaysAreGranted(): void
	{
		$lifetime = $this->makePlan(['name' => 'Lifetime', 'duration_days' => 0]);
		$monthly = $this->makePlan(['name' => 'Monthly', 'duration_days' => 30]);
		$userId = $this->makeUser();
		$this->assertTrue(PlanRepository::grant($userId, $lifetime, null, 'fh-lifetime')['success']);

		$week = PlanRepository::grant($userId, $monthly, 7, 'fh-monthly');
		$this->assertTrue($week['success']);
		$this->assertNull($week['expires_at']);
		$user = Database::getUserById($userId);
		$this->assertNull($user['group_expires_at']);
		$this->assertSame($this->groupId, (int) $user['group_id']);
		$this->assertSame('fh-lifetime', $user['group_payment_ext_order_id']);

		$other = $this->makeUser();
		$first = PlanRepository::grant($other, $monthly)['expires_at'];
		$this->assertSame($first + 7 * 86400, PlanRepository::grant($other, $monthly, 7)['expires_at']);
	}

	public function testSubscribersAreHoldersOfAPaidPlanAndTheBulkSourceStaysInThePlan(): void
	{
		$paid = $this->makePlan(['name' => 'Paid']);
		$other = Database::saveGroup(null, ['name' => 'Other ' . bin2hex(random_bytes(3))]);
		$otherPlan = PlanRepository::save(null, ['name' => 'Other', 'group_id' => (int) $other['id'], 'duration_days' => 30, 'enabled' => 1]);
		$free = GroupRepository::getBySlug('user');
		$this->assertNotNull($free);
		try {
			$subscriber = $this->makeUser();
			PlanRepository::grant($subscriber, $paid);
			$otherSubscriber = $this->makeUser();
			PlanRepository::grant($otherSubscriber, PlanRepository::get((int) $otherPlan['id']));
			$freeUser = $this->makeUser();
			Database::getInstance()->prepare('UPDATE `' . Database::table('users') . '` SET `group_id` = ? WHERE `id` = ?')
				->execute([(int) $free['id'], $freeUser]);
			PlanRepository::save(null, ['name' => 'Free card', 'kind' => 'free', 'group_id' => (int) $free['id'], 'enabled' => 1]);

			$listed = array_map(static fn(array $row): int => (int) $row['id'], PaymentStats::subscribers()['subscribers']);
			sort($listed);
			$expected = [$subscriber, $otherSubscriber];
			sort($expected);
			$this->assertSame($expected, $listed, 'the free tier is nobody\'s subscription');
			$this->assertSame(2, PaymentStats::totals(30)['active']);
			$pages = [PaymentStats::subscribers(1, 1), PaymentStats::subscribers(2, 1)];
			$this->assertSame([2, 2], array_column($pages, 'total'));
			$this->assertEqualsCanonicalizing($expected, array_map('intval', array_merge(...array_map(static fn(array $page): array => array_column($page['subscribers'], 'id'), $pages))));
			$name = (string) Database::getUserById($subscriber)['username'];
			$this->assertSame([$subscriber], array_map('intval', array_column(PaymentStats::subscribers(1, 20, $name)['subscribers'], 'id')));
			$this->assertSame(0, PaymentStats::subscribers(1, 20, '%%')['total']);

			$this->assertSame([$subscriber], PaymentStats::bulkGrantCandidates([
				'source' => 'active_subscribers',
				'plan_group_id' => $this->groupId,
			]));
		} finally {
			Database::getInstance()->prepare('UPDATE `' . Database::table('users') . '` SET `group_id` = NULL WHERE `group_id` = ?')
				->execute([(int) $other['id']]);
			$this->truncate('plans');
			Database::deleteGroup((int) $other['id']);
		}
	}

	public function testGrantRefusesAGroupDeletedAfterCheckoutConfiguration(): void
	{
		$plan = $this->makePlan();
		$userId = $this->makeUser();
		$this->assertFalse(Database::deleteGroup($this->groupId)['success'], 'the plan is still on sale');
		Database::getInstance()->exec('UPDATE `' . Database::table('plans') . '` SET `enabled` = 0');
		$this->assertTrue(Database::deleteGroup($this->groupId)['success']);

		$result = PlanRepository::grant($userId, $plan);
		$this->assertFalse($result['success']);
		$this->assertNotSame($this->groupId, (int) (Database::getUserById($userId)['group_id'] ?? 0));
	}

	public function testLapsedAssignmentFallsBackToTheDefaultGroup(): void
	{
		$plan = $this->makePlan();
		$userId = $this->makeUser();
		PlanRepository::grant($userId, $plan);

		$pdo = Database::getInstance();
		$pdo->prepare('UPDATE `' . Database::table('users') . '` SET `group_expires_at` = ? WHERE `id` = ?')
			->execute([time() - 60, $userId]);

		$group = Database::getUserGroup($userId);
		$this->assertNotSame($this->groupId, (int) ($group['id'] ?? 0));

		$stmt = $pdo->prepare('SELECT `group_id` FROM `' . Database::table('users') . '` WHERE `id` = ?');
		$stmt->execute([$userId]);
		$this->assertNull($stmt->fetchColumn() ?: null);
	}

	public function testRevokeReturnsTheUserToTheDefaultGroup(): void
	{
		$plan = $this->makePlan();
		$userId = $this->makeUser();
		PlanRepository::grant($userId, $plan);

		$this->assertTrue(PlanRepository::revoke($userId));
		$this->assertNotSame($this->groupId, (int) (Database::getUserGroup($userId)['id'] ?? 0));
	}

	public function testShowcaseKindsCannotCarryACheckout(): void
	{
		$plan = $this->makePlan([
			'kind' => 'free',
			'checkout_type' => 'builtin',
			'amount_minor' => 1900,
			'duration_days' => 30,
		]);

		$this->assertSame('free', $plan['kind']);
		$this->assertSame('none', $plan['checkout_type']);
		$this->assertSame(0, (int) $plan['amount_minor']);
		$this->assertSame(0, (int) $plan['duration_days']);
	}

	public function testAutomaticContentIsOnlyForShowcaseKinds(): void
	{
		$paid = $this->makePlan(['kind' => 'paid', 'auto_content' => 1]);
		$this->assertSame(0, (int) $paid['auto_content'], 'a paid plan has nothing to derive');

		$free = $this->makePlan(['kind' => 'free', 'auto_content' => 1]);
		$this->assertSame(1, (int) $free['auto_content']);
		$this->assertSame(1, (int) $free['show_limits'], 'the generated card is the limits');
	}

	public function testAutomaticContentFollowsTheGroupPermissions(): void
	{
		Database::saveGroup($this->groupId, ['name' => 'Pro auto ' . bin2hex(random_bytes(2)), 'permissions' => '']);
		$plan = $this->makePlan(['kind' => 'free', 'auto_content' => 1]);

		$before = PlanRepository::autoContent($plan)['features'];
		$this->assertNotContains(__('premium.auto_feat_collections'), $before);

		Database::saveGroup($this->groupId, [
			'name' => 'Pro auto ' . bin2hex(random_bytes(2)),
			'permissions' => 'myfiles.collections,myfiles.coll_create',
		]);
		$after = PlanRepository::autoContent($plan)['features'];
		$this->assertContains(__('premium.auto_feat_collections'), $after);
	}

	public function testSystemPlansRefuseToBeDeleted(): void
	{
		$plan = $this->makePlan(['kind' => 'guest']);
		$pdo = Database::getInstance();
		$pdo->prepare('UPDATE `' . Database::table('plans') . '` SET `is_system` = 1 WHERE `id` = ?')
			->execute([(int) $plan['id']]);

		$this->assertSame('blocked', PlanRepository::delete((int) $plan['id']));
		$this->assertNotNull(PlanRepository::get((int) $plan['id']));
	}

	public function testHtmlCheckoutBlockRefusesScriptsFormsAndFrames(): void
	{
		foreach (['<script>x()</script>', '<form action="https://pay.example"><button>Pay</button></form>', '<iframe src="https://pay.example"></iframe>', '<a href="javascript:alert(1)">pay</a>', '<p onclick="x()">pay</p>'] as $html) {
			$res = PlanRepository::save(null, [
				'name' => 'Html plan', 'group_id' => $this->groupId, 'checkout_type' => 'html', 'checkout_html' => $html,
			]);
			$this->assertFalse($res['success'], $html);
		}
		$ok = PlanRepository::save(null, [
			'name' => 'Html plan', 'group_id' => $this->groupId, 'checkout_type' => 'html',
			'checkout_html' => '<p><strong>Bank transfer</strong><br>PL00 0000 0000 0000<br><a href="https://pay.example/">Pay online</a></p>',
		]);
		$this->assertTrue($ok['success'], (string) ($ok['error'] ?? ''));
		$link = PlanRepository::save(null, [
			'name' => 'Link plan', 'group_id' => $this->groupId, 'checkout_type' => 'link',
			'checkout_url' => 'https://pay.example/', 'checkout_html' => '<script>ignored</script>',
		]);
		$this->assertTrue($link['success']);
	}
}
