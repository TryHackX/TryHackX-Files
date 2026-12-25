<?php

final class HttpGroupsTest extends HttpSalesTestCase
{
	private int $groupId = 0;
	private int $planId = 0;

	protected function setUp(): void
	{
		parent::setUp();
		$this->groupId = (int) GroupRepository::save(null, ['name' => 'Paid ' . bin2hex(random_bytes(3)), 'permissions' => ['ads.exempt']])['id'];
		$saved = PlanRepository::save(null, [
			'name' => 'Pro', 'group_id' => $this->groupId, 'amount_minor' => 1900, 'currency' => 'PLN', 'duration_days' => 30, 'checkout_type' => 'builtin', 'enabled' => 1,
		]);
		$this->assertTrue($saved['success'], $saved['error'] ?? '');
		$this->planId = (int) $saved['id'];
		self::signInAdmin();
	}

	private function holder(?int $until, ?int $group = null, array $fields = []): int
	{
		$id = self::freshUser('grp' . bin2hex(random_bytes(4)), fields: $fields);
		Database::getInstance()->prepare('UPDATE `' . Database::table('users') . '` SET `group_id` = ?, `group_expires_at` = ? WHERE `id` = ?')
			->execute([$group ?? $this->groupId, $until, $id]);
		return $id;
	}

	private static function hold(int $userId): array
	{
		$account = Database::getUserById($userId);
		return [$account['group_id'] === null ? null : (int) $account['group_id'], $account['group_expires_at'] === null ? null : (int) $account['group_expires_at']];
	}

	private function enable(bool $on): void
	{
		Database::getInstance()->prepare('UPDATE `' . Database::table('plans') . '` SET `enabled` = ? WHERE `id` = ?')->execute([(int) $on, $this->planId]);
	}

	public function testAGroupThatAPlanSellsStays(): void
	{
		$member = $this->holder(time() + 86400);
		$answer = self::postJson('/api.php?action=admin_group_delete&lang=en', ['id' => $this->groupId, 'confirmed' => true]);
		$this->assertFalse($answer['success']);
		$this->assertSame(str_replace(':plans', 'Pro', self::english('api.group_sold')), $answer['error']);
		$this->assertSame($this->groupId, self::hold($member)[0]);
	}

	public function testPaidMembersAreCountedFirstAndToldAfterwards(): void
	{
		$this->enable(false);
		$until = time() + 20 * 86400;
		$paid = [$this->holder($until), $this->holder($until)];
		$others = [$this->holder(null), $this->holder(time() - 60)];
		$asked = self::postJson('/api.php?action=admin_group_delete&lang=en', ['id' => $this->groupId]);
		$this->assertFalse($asked['success']);
		$this->assertStringContainsString('paid access in this group: 2.', $asked['confirm']['text'] ?? json_encode($asked));
		$this->assertSame([$this->groupId, $until], self::hold($paid[0]), 'nothing happens before the answer');

		$this->assertSame(['success' => true], array_diff_key(self::postJson('/api.php?action=admin_group_delete', ['id' => $this->groupId, 'confirmed' => true]), ['status' => 1]));
		foreach ([...$paid, ...$others] as $user) {
			$this->assertSame([null, null], self::hold($user));
			$this->assertSame(in_array($user, $paid, true) ? 1 : 0, (int) Database::getInstance()->query(
				'SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `type` = 'plan.revoked' AND `user_id` = {$user}"
			)->fetchColumn());
		}
	}

	public function testAnEmptyGroupGoesAtOnce(): void
	{
		$empty = (int) GroupRepository::save(null, ['name' => 'Empty ' . bin2hex(random_bytes(3))])['id'];
		$this->assertTrue(self::postJson('/api.php?action=admin_group_delete', ['id' => $empty])['success']);
		$this->assertNull(Database::getGroupById($empty));
	}

	public function testSavingTheSameGroupKeepsThePaidTime(): void
	{
		$until = time() + 30 * 86400;
		$member = $this->holder($until);
		$save = static fn(array $fields): array => self::postJson('/api.php?action=admin_set_user_group', ['user_id' => $member] + $fields);
		$this->assertTrue($save(['group_id' => $this->groupId])['unchanged'] ?? false);
		$this->assertSame([$this->groupId, $until], self::hold($member));
		$this->assertTrue($save(['group_id' => $this->groupId, 'forever' => true])['success']);
		$this->assertSame([$this->groupId, null], self::hold($member));

		$over = $this->holder(time() - 60);
		$this->assertTrue(self::postJson('/api.php?action=admin_set_user_group', ['user_id' => $over, 'group_id' => $this->groupId])['success']);
		$this->assertSame([$this->groupId, null], self::hold($over), 'a term that ran out does not count as the same group');
		$this->assertTrue(self::postJson('/api.php?action=admin_set_user_group', ['user_id' => $over, 'group_id' => 0])['success']);
		$this->assertSame([null, null], self::hold($over));
	}

	public function testPlansOfferedForGrantingAreTheOnesThatWork(): void
	{
		$default = (int) GroupRepository::getDefault()['id'];
		$this->assertTrue(PlanRepository::save(null, ['name' => 'Free card', 'kind' => 'free', 'group_id' => $default, 'enabled' => 1, 'sort_order' => -5])['success']);
		$orphan = (int) PlanRepository::save(null, ['name' => 'Left over', 'group_id' => $this->groupId, 'checkout_type' => 'contact', 'enabled' => 0])['id'];
		Database::getInstance()->exec('UPDATE `' . Database::table('plans') . "` SET `group_id` = NULL WHERE `id` = {$orphan}");
		$names = array_column(self::getJson('/api.php?action=admin_plans')['grantable'], 'name');
		$this->assertSame('Pro', $names[0]);
		$this->assertNotContains('Left over', $names);
		$kinds = array_column(PlanRepository::all(), 'kind', 'name');
		$this->assertNotContains('guest', array_map(static fn(string $name): string => $kinds[$name], $names));
		$this->assertSame('free', $kinds[(string) end($names)]);
		$this->assertSame($names, array_column(self::getJson('/api.php?action=premium_subscribers')['plans'], 'name'), 'both windows offer the same');
		$refused = self::postJson('/api.php?action=premium_bulk_preview', ['source' => 'group', 'group_id' => $this->groupId, 'plan_id' => $orphan, 'duration_days' => 30]);
		$this->assertFalse($refused['success']);
	}

	public function testABulkGrantForTheDefaultGroupFindsOrdinaryAccounts(): void
	{
		$default = (int) GroupRepository::getDefault()['id'];
		self::emptyTables('payments');
		Database::getInstance()->exec('DELETE FROM `' . Database::table('users') . "` WHERE `role` != 'admin'");
		$ordinary = [$this->plain(), $this->plain(), $this->plain(), $this->holder(time() - 60)];
		$this->holder(time() + 86400);
		self::freshUser('grpoff' . bin2hex(random_bytes(3)), fields: ['is_active' => 0]);
		$found = PaymentStats::bulkGrantCandidates(['source' => 'group', 'group_id' => $default]);
		$this->assertEqualsCanonicalizing($ordinary, $found);
		$this->assertCount(1, PaymentStats::bulkGrantCandidates(['source' => 'group', 'group_id' => $this->groupId]));
	}

	private function plain(): int
	{
		return self::freshUser('grpplain' . bin2hex(random_bytes(4)));
	}
}
