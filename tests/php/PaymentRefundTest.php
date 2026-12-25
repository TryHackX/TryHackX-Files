<?php

final class PaymentRefundTest extends SalesTestCase
{
	private function refund(string $ext): array
	{
		return PaymentRefunds::request($this->row($ext), $this->adminId);
	}

	private function settled(string $ext): string
	{
		$preview = RefundLedger::preview($this->row($ext));
		$token = RefundLedger::claim($ext);
		$this->assertNotNull($token);
		$done = RefundLedger::finalize($ext, (string) $token);
		$this->assertTrue($done['success']);
		$this->assertSame($preview['action'], $done['action']);
		$this->assertSame($preview['expires_at'] === null, $done['expires_at'] === null);
		$this->assertEqualsWithDelta((int) $preview['expires_at'], (int) $done['expires_at'], 60, 'the time left is counted at each of the two moments');
		$this->assertSame(!in_array($done['action'], ['none', 'shortened'], true), $done['revoked']);
		return $done['action'];
	}

	public function testPayURefundIsFinishedByTheProvidersWord(): void
	{
		$ext = $this->bought();
		$orderId = (string) $this->row($ext)['provider_order_id'];
		$state = 'PENDING';
		$provider = new FakeProvider([
			'POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '77', 'status' => 'PENDING']]],
			'GET */refunds' => static function () use (&$state): array {
				return [200, ['refunds' => [['refundId' => '77', 'amount' => '1900', 'status' => $state]]]];
			},
		]);
		$this->assertSame('pending', $this->refund($ext)['state']);
		$this->assertSame(PaymentRepository::REFUNDING, $this->row($ext)['status']);
		$this->assertSame((int) $this->plan['group_id'], $this->holds()[0], 'the plan stays until the money is back');
		$sent = $provider->bodiesOf('POST', '*/orders/' . $orderId . '/refunds')[0]['refund'];
		$this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $sent['extRefundId']);
		$this->assertArrayNotHasKey('amount', $sent, 'without an amount PayU gives back everything');
		$this->assertSame(['state' => 'failed', 'error' => 'refund_in_progress', 'action' => 'none', 'expires_at' => null], $this->refund($ext));

		$this->assertSame('pending', PaymentRefunds::check($this->row($ext)));
		$state = 'FINALIZED';
		$this->assertSame('done', PaymentRefunds::check($this->row($ext)));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($ext)['status']);
		$this->assertSame([null, null], $this->holds());
		$this->assertSame(['payment.completed', 'plan.revoked', 'payment.refunded'], $this->notices($this->userId));
		$this->assertCount(1, $provider->bodiesOf('POST', '*/refunds'));
		$this->assertSame(1, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('payments') . "` WHERE `kind` = 'admin_revoke'")->fetchColumn());
	}

	public function testPrzelewy24RefundIsFinishedByTheProvidersWord(): void
	{
		$ext = $this->bought('przelewy24');
		$status = 3;
		$provider = new FakeProvider([
			'POST */transaction/refund' => [201, ['data' => [['status' => true]], 'responseCode' => 0]],
			'GET */refund/by/orderId/*' => function () use (&$status, $ext): array {
				$context = RefundLedger::context($this->row($ext));
				return [200, ['data' => ['refunds' => [['requestId' => $context['requestId'], 'amount' => 1900, 'status' => $status]]], 'responseCode' => 0]];
			},
		]);
		$this->assertSame('pending', $this->refund($ext)['state']);
		$sent = $provider->bodiesOf('POST', '*/refund')[0];
		$this->assertSame([1900, $ext], [$sent['refunds'][0]['amount'], $sent['refunds'][0]['sessionId']]);
		foreach ([3, 2] as $status) {
			$this->assertSame('pending', PaymentRefunds::check($this->row($ext)));
		}
		$status = 1;
		$this->assertSame('done', PaymentRefunds::check($this->row($ext)));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($ext)['status']);
	}

	public function testARefundFinishedAtOnceIsDone(): void
	{
		$ext = $this->bought();
		new FakeProvider(['POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '1', 'status' => 'FINALIZED']]]]);
		$this->assertSame(['state' => 'ok', 'error' => '', 'action' => 'revoked', 'expires_at' => null], $this->refund($ext));
	}

	public function testAPlainRefusalChangesNothing(): void
	{
		$ext = $this->bought();
		$holds = $this->holds();
		new FakeProvider(['POST */refunds' => [400, ['status' => ['statusCode' => 'BUSINESS_ERROR', 'codeLiteral' => 'NOT_ENOUGH_FUNDS']]]]);
		$this->assertSame(['failed', 'NOT_ENOUGH_FUNDS'], array_slice(array_values($this->refund($ext)), 0, 2));
		$this->assertSame(PaymentRepository::COMPLETED, $this->row($ext)['status']);
		$this->assertSame($holds, $this->holds());
		$this->assertSame(['payment_refund_failed'], $this->audited('payment_refund'));
	}

	public function testAnUnansweredRefundIsCheckedInsteadOfSentAgain(): void
	{
		foreach ([['payu', [0, null]], ['payu', [503, null]], ['payu', [400, ['status' => ['code' => '9108', 'statusCode' => 'ERROR']]]], ['przelewy24', [0, null]], ['przelewy24', [500, null]]] as [$name, $answer]) {
			$ext = $this->bought($name);
			$list = [404, []];
			$provider = new FakeProvider([
				'POST *' => $answer,
				'GET *' => static function () use (&$list): array { return $list; },
			]);
			$result = $this->refund($ext);
			$this->assertSame(['pending', 'refund_unanswered'], [$result['state'], $result['error']], $name . ' ' . $answer[0]);
			$this->assertSame('pending', PaymentRefunds::check($this->row($ext)), 'too early to say it was lost');
			$this->assertCount(1, $provider->bodiesOf('POST', '*'));

			$context = RefundLedger::context($this->row($ext));
			RefundLedger::setContext($ext, (string) $this->row($ext)['processing_token'], ['requestedAt' => time() - 1000] + $context);
			$list = [0, null];
			$this->assertSame('unknown', PaymentRefunds::check($this->row($ext)), 'silence decides nothing, however long it takes');
			$list = [404, []];
			$this->assertSame('refused', PaymentRefunds::check($this->row($ext)));
			$this->assertSame(PaymentRepository::COMPLETED, $this->row($ext)['status'], 'the order can be refunded again');
			$this->truncate('payments');
		}
		$this->assertSame(array_fill(0, 5, 'payment.refund_failed'), $this->notices($this->adminId));
	}

	public function testARefundRefusedLaterComesBackToTheAdministrators(): void
	{
		$ext = $this->bought();
		new FakeProvider([
			'POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '5', 'status' => 'PENDING']]],
			'GET */refunds' => [200, ['refunds' => [['refundId' => '5', 'amount' => '1900', 'status' => 'CANCELED']]]],
		]);
		$this->refund($ext);
		$before = $this->row($ext);
		$this->assertSame('refused', PaymentRefunds::check($before));
		$this->assertSame(PaymentRepository::COMPLETED, $this->row($ext)['status']);
		PaymentRefunds::refused($before, (string) $before['processing_token'], 'again');
		$this->assertSame(['payment.refund_failed'], $this->notices($this->adminId), 'told once');
		$this->assertSame((int) $this->plan['group_id'], $this->holds()[0]);
	}

	public function testARefundMadeAtTheProviderIsFound(): void
	{
		$payu = $this->bought();
		new FakeProvider(['GET */refunds' => [200, ['refunds' => [['refundId' => '9', 'amount' => '500', 'status' => 'FINALIZED'], ['refundId' => '10', 'amount' => '1900', 'status' => 'FINALIZED']]]]]);
		$this->assertSame(['state' => 'done', 'refundId' => '10'], PayU::refundStatus((string) $this->row($payu)['provider_order_id'], 'other', '', 1900));
		$this->assertSame('none', PayU::refundStatus((string) $this->row($payu)['provider_order_id'], 'other', '', 700)['state'], 'a part of the money is not a refund');
		new FakeProvider(['GET */refund/by/orderId/*' => [200, ['data' => ['refunds' => [['requestId' => 'x', 'amount' => 1900, 'status' => 1]]], 'responseCode' => 0]]]);
		$this->assertSame('done', P24::refundStatus(5, 'other', 1900)['state']);
		$this->assertSame('none', P24::refundStatus(5, 'other', 700)['state']);
	}

	public function testASingleRefundTakesThePlan(): void
	{
		$this->assertSame('revoked', $this->settled($this->bought()));
		$this->assertSame([null, null], $this->holds());
	}

	public function testRefundingOneOfTwoPeriodsLeavesTheOther(): void
	{
		$start = time();
		$first = $this->bought();
		$second = $this->bought();
		$this->assertEqualsWithDelta($start + 60 * self::DAY, $this->holds()[1], 60);
		$this->assertSame('shortened', $this->settled($second));
		$this->assertEqualsWithDelta($start + 30 * self::DAY, $this->holds()[1], 60);
		$this->assertSame('revoked', $this->settled($first));

		$first = $this->bought();
		$this->bought();
		$this->assertSame('shortened', $this->settled($first), 'the earlier one works the same way');
		$this->assertEqualsWithDelta(time() + 30 * self::DAY, $this->holds()[1], 60);
	}

	public function testOnlyTheUnusedPartIsTakenBack(): void
	{
		$ext = $this->bought();
		$grant = PaymentRepository::meta($this->row($ext))['_grant'];
		$back = 10 * self::DAY;
		PaymentRepository::mergeMeta($ext, ['_grant' => ['from' => $grant['from'] - $back, 'to' => $grant['to'] - $back] + $grant]);
		$this->changeBuyer(['group_expires_at' => $grant['to'] - $back + 5 * self::DAY]);
		$this->assertSame('shortened', $this->settled($ext), 'an administrator added five days');
		$this->assertEqualsWithDelta(time() + 5 * self::DAY, $this->holds()[1], 60);
	}

	public function testRefundingAnUpgradeBringsThePreviousPlanBack(): void
	{
		$old = $this->bought();
		$until = $this->holds()[1];
		$better = $this->makePlan(['name' => 'Max', 'amount_minor' => 4900]);
		$this->assertSame('restored', $this->settled($this->bought('payu', $better)));
		$this->assertSame([(int) $this->plan['group_id'], $until], $this->holds());
		$this->assertSame($old, Database::getUserById($this->userId)['group_payment_ext_order_id'], 'a later refund of the old plan still works');
		$this->assertSame('revoked', $this->settled($old));
	}

	public function testAPlanThatWasRefundedOrRanOutDoesNotComeBack(): void
	{
		$old = $this->bought();
		$better = $this->makePlan(['name' => 'Max']);
		$new = $this->bought('payu', $better);
		$this->assertSame('none', $this->settled($old), 'the old plan is not the one in use');
		$this->assertSame((int) $better['group_id'], $this->holds()[0]);
		$this->assertSame('revoked', $this->settled($new));

		$this->bought();
		$new = $this->bought('payu', $better);
		$grant = PaymentRepository::meta($this->row($new))['_grant'];
		PaymentRepository::mergeMeta($new, ['_grant' => ['prev_expires' => time() - 5] + $grant]);
		$this->assertSame('revoked', $this->settled($new));
	}

	public function testARefundLeavesAGroupChangedByHandAlone(): void
	{
		$ext = $this->bought();
		$other = $this->makePlan();
		$this->changeBuyer(['group_id' => (int) $other['group_id'], 'group_expires_at' => null]);
		$this->assertSame('none', $this->settled($ext));
		$this->assertSame([(int) $other['group_id'], null], $this->holds());
	}

	public function testRefundingAPlanWithoutAnEndTakesIt(): void
	{
		$forever = $this->makePlan(['duration_days' => 0]);
		$this->assertSame('revoked', $this->settled($this->bought('payu', $forever)));

		$days = $this->bought('payu', $forever);
		$this->changeBuyer(['group_payment_ext_order_id' => null]);
		$this->assertSame('none', $this->settled($days), 'an administrator gave the same group since');
	}

	public function testAnOldOrderIsCountedFromItsDelivery(): void
	{
		$ext = $this->bought();
		$this->change($ext, ['meta' => null, 'granted_at' => time() - 10 * self::DAY]);
		$this->changeBuyer(['group_expires_at' => time() + 50 * self::DAY]);
		$this->assertSame('shortened', $this->settled($ext));
		$this->assertEqualsWithDelta(time() + 30 * self::DAY, $this->holds()[1], 60);
	}

	public function testMoneyForSomethingNeverDeliveredCanGoBack(): void
	{
		$ext = $this->order();
		$this->assertFalse(PaymentRefunds::isRefundable($this->row($ext)), 'nobody knows yet whether it was paid');
		$this->assertFalse(PaymentReconciler::fulfil($this->row($ext), 5, 'PLN', 'notify'));
		$this->assertTrue(PaymentRefunds::isRefundable($this->row($ext)));
		$this->assertSame('none', $this->settled($ext));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($ext)['status']);

		$parked = $this->order();
		PaymentReconciler::fulfil($this->row($parked), 5, 'PLN', 'notify');
		new FakeProvider(['POST */refunds' => [400, ['status' => ['statusCode' => 'ERROR', 'codeLiteral' => 'NO']]]]);
		$this->assertSame('failed', $this->refund($parked)['state']);
		$row = $this->row($parked);
		$this->assertSame(PaymentRepository::PENDING, $row['status']);
		$this->assertTrue(PaymentReconciler::isPermanentError($row['fulfillment_last_error']), 'it waits for an administrator as before');
	}

	public function testWhatCannotBeRefunded(): void
	{
		$ext = $this->bought();
		$row = $this->row($ext);
		$this->assertTrue(PaymentRefunds::isRefundable($row));
		$provider = new FakeProvider([]);
		foreach ([
			['status' => PaymentRepository::REFUNDED], ['status' => PaymentRepository::REFUNDING], ['status' => PaymentRepository::PENDING, 'granted_at' => null],
			['provider_order_id' => null], ['provider' => 'admin'], ['kind' => PaymentRepository::KIND_ADMIN_GRANT], ['kind' => PaymentRepository::KIND_EXTERNAL_GRANT]
		] as $change) {
			$this->assertFalse(PaymentRefunds::isRefundable($change + $row), json_encode($change));
			$this->assertSame('failed', PaymentRefunds::request($change + $row, $this->adminId)['state'], json_encode($change));
		}
		$this->assertSame([], $provider->bodiesOf('POST', '*'), 'the provider was never asked');
		$this->assertSame(PaymentRepository::COMPLETED, $this->row($ext)['status']);
	}
}
