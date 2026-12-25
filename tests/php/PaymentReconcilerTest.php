<?php

final class PaymentReconcilerTest extends SalesTestCase
{
	private function aged(string $ext, int $seconds): void
	{
		$this->change($ext, ['created_at' => time() - $seconds]);
	}

	private function reconcile(string $ext, bool &$silent = false): string
	{
		return PaymentReconciler::reconcile($this->row($ext), $silent);
	}

	private function reason(string $ext): string
	{
		return (string) $this->row($ext)['fulfillment_last_error'];
	}

	/** @param array<string, mixed> $fields */
	private function payu(string $status, array $fields = []): array
	{
		return [200, ['orders' => [$fields + ['status' => $status, 'totalAmount' => '1900', 'currencyCode' => 'PLN']]]];
	}

	/** @param array<string, mixed> $fields */
	private function p24(int $status, array $fields = []): array
	{
		return [200, ['data' => $fields + ['status' => $status, 'orderId' => 700, 'amount' => 1900, 'currency' => 'PLN'], 'responseCode' => 0]];
	}

	public function testEveryPayUStateLeadsWhereItShould(): void
	{
		foreach (['PENDING' => PaymentRepository::PENDING, 'NEW' => PaymentRepository::PENDING, 'CANCELED' => PaymentRepository::CANCELED, 'REJECTED' => PaymentRepository::CANCELED, 'COMPLETED' => PaymentRepository::COMPLETED] as $state => $expected) {
			$ext = $this->order();
			new FakeProvider(['GET */orders/*' => $this->payu($state)]);
			$this->assertSame($expected, $this->reconcile($ext), $state);
			$this->assertSame($expected, $this->row($ext)['status'], $state);
			$this->assertSame($expected === PaymentRepository::COMPLETED ? (int) $this->plan['group_id'] : null, $this->holds()[0], $state);
		}
	}

	public function testHeldMoneyIsCollectedBeforeThePlanIsGiven(): void
	{
		$ext = $this->order();
		$provider = new FakeProvider(['GET */orders/*' => $this->payu('WAITING_FOR_CONFIRMATION'), 'PUT */status' => [400, ['status' => ['statusCode' => 'ERROR']]]]);
		$this->assertSame(PaymentRepository::NEW, $this->reconcile($ext));
		$this->assertNull($this->holds()[0]);
		$provider->answers['PUT */status'] = [200, ['status' => ['statusCode' => 'SUCCESS']]];
		$this->assertSame(PaymentRepository::COMPLETED, $this->reconcile($ext));
		$this->assertSame('COMPLETED', $provider->bodiesOf('PUT', '*/status')[1]['orderStatus']);

		$never = $this->order();
		$provider->answers['PUT */status'] = [400, ['status' => ['statusCode' => 'ERROR']]];
		$this->aged($never, 6 * self::DAY);
		$this->reconcile($never);
		$this->assertSame('', $this->reason($never));
		$this->aged($never, 8 * self::DAY);
		$this->reconcile($never);
		$this->assertSame(PaymentReconciler::PERMANENT . 'capture_failed', $this->reason($never), 'the buyer paid, so somebody has to look at it');
		$this->assertContains('payment.stuck', $this->notices($this->adminId));
		$this->assertSame(['payment_held'], $this->audited('payment_held'));
	}

	public function testEveryPrzelewy24StateLeadsWhereItShould(): void
	{
		foreach ([
			0 => [PaymentRepository::PENDING, 0],
			1 => [PaymentRepository::COMPLETED, 1],
			2 => [PaymentRepository::COMPLETED, 0],
			3 => [PaymentRepository::CANCELED, 0],
		] as $state => [$expected, $confirmations]) {
			$ext = $this->order('przelewy24', null, '700');
			$provider = new FakeProvider(['GET */by/sessionId/*' => $this->p24($state), 'PUT */verify' => [200, ['data' => ['status' => 'success'], 'responseCode' => 0]]]);
			$this->assertSame($expected, $this->reconcile($ext), 'state ' . $state);
			$this->assertCount($confirmations, $provider->bodiesOf('PUT', '*/verify'), 'state ' . $state);
			$this->truncate('payments');
		}
	}

	public function testAnUnconfirmedPrzelewy24PaymentGivesNothing(): void
	{
		$ext = $this->order('przelewy24', null, '700');
		new FakeProvider(['GET */by/sessionId/*' => $this->p24(1), 'PUT */verify' => [400, ['error' => 'no']]]);
		$this->assertSame(PaymentRepository::NEW, $this->reconcile($ext));
		$this->assertNull($this->holds()[0]);
	}

	public function testAPaymentThatDoesNotMatchTheOrderIsParked(): void
	{
		foreach ([
			'p24_poll_mismatch' => ['amount' => 1899],
			'p24_poll_mismatch ' => ['currency' => 'EUR'],
			'p24_order_id_mismatch' => ['orderId' => 701],
		] as $reason => $fields) {
			$ext = $this->order('przelewy24', null, '700');
			new FakeProvider(['GET */by/sessionId/*' => $this->p24(2, $fields)]);
			$this->reconcile($ext);
			$this->assertSame(PaymentReconciler::PERMANENT . trim($reason), $this->reason($ext));
			$this->assertNull($this->holds()[0]);
		}
		foreach ([['totalAmount' => '1899'], ['currencyCode' => 'EUR']] as $fields) {
			$ext = $this->order();
			new FakeProvider(['GET */orders/*' => $this->payu('COMPLETED', $fields)]);
			$this->reconcile($ext);
			$this->assertSame(PaymentReconciler::PERMANENT . 'amount_or_currency_mismatch', $this->reason($ext));
		}
		$this->assertSame(0, PaymentReconciler::sweepPending()['checked']);
	}

	public function testHowLongAnOrderIsKeptOpen(): void
	{
		foreach ([
			['payu', $this->payu('PENDING'), 71, PaymentRepository::PENDING],
			['payu', $this->payu('PENDING'), 73, PaymentRepository::CANCELED],
			['payu', [500, []], 73, PaymentRepository::NEW],
			['payu', [500, []], 6 * 24, PaymentRepository::NEW],
			['payu', [500, []], 8 * 24, PaymentRepository::CANCELED],
			['przelewy24', $this->p24(0), 71, PaymentRepository::PENDING],
			['przelewy24', $this->p24(0), 73, PaymentRepository::CANCELED],
			['przelewy24', [404, []], 71, PaymentRepository::NEW],
			['przelewy24', [404, []], 73, PaymentRepository::CANCELED],
		] as [$name, $answer, $hours, $expected]) {
			$ext = $this->order($name);
			$this->aged($ext, $hours * 3600);
			new FakeProvider(['GET *' => $answer]);
			$silent = false;
			$this->assertSame($expected, $this->reconcile($ext, $silent), "{$name} {$answer[0]} after {$hours} h");
			$this->assertSame($answer[0] !== 200, $silent);
		}
		$ext = $this->order();
		$this->change($ext, ['provider_order_id' => null]);
		$provider = new FakeProvider();
		$this->assertSame(PaymentRepository::NEW, $this->reconcile($ext));
		$this->aged($ext, 73 * 3600);
		$this->assertSame(PaymentRepository::CANCELED, $this->reconcile($ext), 'an order the provider never got');
		$this->assertSame([], $provider->calls);
	}

	public function testASilentProviderDoesNotHoldUpTheOther(): void
	{
		$payu = [];
		for ($i = 0; $i < 5; $i++) {
			$payu[] = $this->order();
		}
		$other = $this->order('przelewy24', null, '700');
		foreach ([...$payu, $other] as $i => $ext) {
			$this->change($ext, ['updated_at' => time() - 1000 + $i]);
		}
		$provider = new FakeProvider(['GET */by/sessionId/*' => $this->p24(2)]);
		$sweep = PaymentReconciler::sweepPending();
		$this->assertSame(['checked' => 4, 'completed' => 1, 'canceled' => 0, 'refunds' => 0, 'skipped' => 2], $sweep);
		$this->assertCount(3, $provider->bodiesOf('GET', '*/orders/*'), 'three silences are enough');
		$asked = array_column(array_filter($provider->calls, static fn(array $call): bool => str_contains($call['path'], '/orders/')), 'path');
		$this->assertStringEndsWith((string) $this->row($payu[0])['provider_order_id'], $asked[0], 'the one not asked about the longest goes first');

		$provider = new FakeProvider(['GET */orders/*' => $this->payu('PENDING')]);
		$this->assertSame(5, PaymentReconciler::sweepPending()['checked']);
		$first = array_column($provider->calls, 'path')[0];
		$this->assertStringEndsWith((string) $this->row($payu[3])['provider_order_id'], $first, 'those left out last time come first now');
	}

	public function testTheSweepStopsWhenItsTimeIsUp(): void
	{
		for ($i = 0; $i < 3; $i++) {
			$this->order();
		}
		new FakeProvider(['GET */orders/*' => function (): array {
			usleep(1_100_000);
			return $this->payu('PENDING');
		}]);
		$sweep = PaymentReconciler::sweepPending(1);
		$this->assertSame([1, 2], [$sweep['checked'], $sweep['skipped']]);
	}

	public function testTheSweepAlsoFinishesRefunds(): void
	{
		$ext = $this->bought();
		new FakeProvider([
			'POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '3', 'status' => 'PENDING']]],
			'GET */refunds' => [200, ['refunds' => [['refundId' => '3', 'amount' => '1900', 'status' => 'FINALIZED']]]],
		]);
		PaymentRefunds::request($this->row($ext), $this->adminId);
		$this->assertSame(0, PaymentReconciler::sweepPending()['refunds'], 'the provider gets a quarter of an hour first');
		$this->change($ext, ['processing_expires_at' => time() - 1]);
		$this->assertSame(1, PaymentReconciler::sweepPending()['refunds']);
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($ext)['status']);
	}

	public function testAnAdministratorCanTryAParkedOrderAgain(): void
	{
		$ext = $this->order();
		$group = GroupRepository::getById((int) $this->plan['group_id']);
		$groups = '`' . Database::table('groups') . '`';
		Database::getInstance()->exec("SET FOREIGN_KEY_CHECKS=0; DELETE FROM {$groups} WHERE `id` = " . (int) $group['id'] . '; SET FOREIGN_KEY_CHECKS=1');
		new FakeProvider(['GET */orders/*' => $this->payu('COMPLETED')]);
		$this->reconcile($ext);
		$this->assertSame(PaymentReconciler::PERMANENT . 'plan_group_missing', $this->reason($ext));
		PaymentReconciler::retry($this->row($ext));
		$this->assertSame(PaymentReconciler::PERMANENT . 'plan_group_missing', $this->reason($ext), 'nothing changed, nothing delivered');
		$this->assertSame(['payment.stuck'], $this->notices($this->adminId), 'and nobody is told twice');

		self::insertRow('groups', $group);
		$this->assertSame(PaymentRepository::COMPLETED, PaymentReconciler::retry($this->row($ext)));
		$this->assertSame((int) $group['id'], $this->holds()[0]);
		$this->assertSame('', $this->reason($ext));
	}
}
