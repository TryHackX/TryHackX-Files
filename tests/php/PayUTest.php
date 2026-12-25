<?php

final class PayUTest extends RepoTestCase
{
	private const KEY = 'b6ca15b0d1020e8094d9b5f8d163db54';
	private const BODY = '{"order":{"extOrderId":"fh-1","status":"COMPLETED","totalAmount":"1900"}}';

	protected function setUp(): void
	{
		PaymentPlugins::save('payu', [
			'pos_id' => '300746',
			'client_id' => '300746',
			'client_secret' => 'secret',
			'md5' => self::KEY,
			'currency' => 'PLN',
			'environment' => 'sandbox',
		]);
		Database::invalidateSettingsCache();
	}

	private function header(string $signature, string $algorithm = 'MD5'): string
	{
		return "sender=checkout;signature={$signature};algorithm={$algorithm};content=DOCUMENT";
	}

	public function testAcceptsCorrectlySignedNotification(): void
	{
		$sig = md5(self::BODY . self::KEY);
		$this->assertTrue(PayU::verifyNotification(self::BODY, $this->header($sig)));
	}

	public function testRejectsWrongSignature(): void
	{
		$this->assertFalse(PayU::verifyNotification(self::BODY, $this->header(md5('nonsense'))));
	}

	public function testRejectsTamperedBody(): void
	{
		$sig = md5(self::BODY . self::KEY);
		$tampered = str_replace('1900', '1', self::BODY);
		$this->assertFalse(PayU::verifyNotification($tampered, $this->header($sig)));
	}

	public function testRejectsMissingSignature(): void
	{
		$this->assertFalse(PayU::verifyNotification(self::BODY, ''));
		$this->assertFalse(PayU::verifyNotification(self::BODY, 'sender=checkout;algorithm=MD5'));
		$this->assertFalse(PayU::verifyNotification('', $this->header(md5(self::KEY))));
	}

	public function testHonoursTheDeclaredAlgorithm(): void
	{
		$sig = hash('sha256', self::BODY . self::KEY);
		$this->assertTrue(PayU::verifyNotification(self::BODY, $this->header($sig, 'SHA-256')));
		$this->assertFalse(PayU::verifyNotification(self::BODY, $this->header($sig, 'MD5')));
	}

	public function testRejectsUnknownAlgorithm(): void
	{
		$sig = md5(self::BODY . self::KEY);
		$this->assertFalse(PayU::verifyNotification(self::BODY, $this->header($sig, 'ROT13')));
	}
}
