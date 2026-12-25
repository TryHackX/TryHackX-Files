<?php

final class HttpAdSalesTest extends HttpSalesTestCase
{
	private const DAY = 86400;

	/** @var array<string, mixed> */
	private array $package = [];

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['ads_enabled', 'ads_selling_enabled'] as $key) {
			self::setting($key, '1');
		}
		self::setting('default_language', 'en');
		$this->package = $this->package(['addon_zones' => ['download_top' => 600]]);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function package(array $fields = []): array
	{
		$saved = AdPackageRepository::save(null, $fields + ['name' => 'Month', 'zone' => 'home_top', 'amount_minor' => 3000, 'currency' => 'PLN', 'duration_days' => 30, 'enabled' => 1]);
		$this->assertTrue($saved['success'], $saved['error'] ?? '');
		return AdPackageRepository::get((int) $saved['id']) ?? [];
	}

	private function buyer(string $name): int
	{
		$group = Database::saveGroup(null, ['name' => 'Advertisers ' . bin2hex(random_bytes(3)), 'permissions' => ['ads.buy']]);
		return self::signInFresh($name . random_int(1000, 9999), ['group_id' => (int) $group['id']]);
	}

	private function png(int $width = 960, int $height = 120, int $shade = 40): string
	{
		$image = imagecreatetruecolor($width, $height);
		imagefill($image, 0, 0, (int) imagecolorallocate($image, $shade, 90, 160));
		ob_start();
		imagepng($image);
		return (string) ob_get_clean();
	}

	/** @param array<string, string> $fields */
	private function upload(int $adId, string $bytes, array $fields = []): array
	{
		$boundary = 'x' . bin2hex(random_bytes(12));
		$body = '';
		foreach (['id' => (string) $adId, '_csrf' => self::$csrf] + $fields as $name => $value) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
		}
		$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
		$answer = self::request('POST', '/api.php?action=admin_ad_upload', $body, ['Content-Type: multipart/form-data; boundary=' . $boundary, 'X-CSRF-Token: ' . self::$csrf]);
		return ['status' => $answer['status']] + (json_decode($answer['body'], true) ?: []);
	}

	/** @param array<string, mixed> $fields */
	private function save(array $fields = []): array
	{
		return self::postJson('/api.php?action=my_ad_save', $fields + ['package_id' => (int) $this->package['id'], 'name' => 'My shop', 'target_url' => 'https://shop.example/', 'alt_text' => 'Shop']);
	}

	private function draft(array $addons = []): int
	{
		$saved = $this->save(['addons' => $addons]);
		$this->assertTrue($saved['success'] ?? false, (string) json_encode($saved));
		$this->assertTrue($this->upload((int) $saved['id'], $this->png())['success'] ?? false);
		return (int) $saved['id'];
	}

	private function checkout(int $adId, string $extra = ''): array
	{
		return self::request('POST', '/api.php?action=ad_checkout&ad=' . $adId . $extra, http_build_query(['_csrf' => self::$csrf, '_idempotency_key' => bin2hex(random_bytes(16))]), ['Content-Type: application/x-www-form-urlencoded'], false);
	}

	private function refusal(array $answer): string
	{
		return preg_match('/[?&]aderr=([a-z_]+)/', $answer['fields']['location'] ?? '', $match) ? $match[1] : 'HTTP ' . $answer['status'];
	}

	private function mine(int $adId): array
	{
		$list = self::getJson('/api.php?action=my_ads');
		foreach ($list['ads'] ?? [] as $ad) {
			if ($ad['id'] === $adId) {
				return $ad;
			}
		}
		$this->fail('the ad is not on the list: ' . json_encode($list));
	}

	private function act(int $adId, string $do, array $fields = []): array
	{
		if ($do === 'approve' && !array_key_exists('version', $fields)) {
			$queue = self::getJson('/api.php?action=admin_ad_queue')['queue'] ?? [];
			$fields['version'] = array_column($queue, 'version', 'id')[$adId] ?? '';
		}
		return self::postJson('/api.php?action=admin_ad_action', $fields + ['id' => $adId, 'do' => $do]);
	}

	private function asAdmin(callable $work): mixed
	{
		[$cookies, $csrf] = [self::$cookies, self::$csrf];
		self::signInAdmin();
		$result = $work();
		[self::$cookies, self::$csrf] = [$cookies, $csrf];
		return $result;
	}

	private function live(array $addons = []): int
	{
		$adId = $this->draft($addons);
		$this->assertSame(200, $this->checkout($adId)['status']);
		$this->assertSame(200, $this->payuNotify($this->paid($this->lastOrder())));
		$this->assertTrue($this->asAdmin(fn(): array => $this->act($adId, 'approve'))['success'] ?? false);
		return $adId;
	}

	public function testFromADraftToAnAdOnTheHomePage(): void
	{
		$this->buyer('advertiser');
		$offer = self::getJson('/api.php?action=ad_packages')['packages'][0];
		$this->assertSame([3000, false], [$offer['amountMinor'], $offer['full']]);
		$saved = $this->save(['addons' => ['download_top', 'premium_top']]);
		$adId = (int) $saved['id'];
		$this->assertSame(['download_top'], array_column($saved['children'], 'zone'), 'only the places this package sells');
		$this->assertSame('creative', $this->refusal($this->checkout($adId)));
		$this->assertTrue($this->upload($adId, $this->png(1920, 240))['success'] ?? false);
		$ad = $this->mine($adId);
		$this->assertSame(['draft', true, false, ''], [$ad['status'], $ad['deletable'], $ad['children'][0]['hasOwnBanner'], $ad['resumeUrl']]);

		$this->assertSame(200, $this->checkout($adId)['status']);
		$order = $this->lastOrder();
		$this->assertSame(3600, (int) $order['amount_minor']);
		$this->assertStringContainsString('/pay?orderId=', $this->mine($adId)['resumeUrl'], 'a closed window is not the end of the purchase');
		$this->assertSame('open_order', $this->refusal($this->checkout($adId)));
		$this->assertSame(self::english('ads.err_open_order'), self::postJson('/api.php?action=my_ad_delete', ['id' => $adId])['error'] ?? '');
		$this->assertSame(200, $this->payuNotify($this->paid($order)));
		$this->assertSame('pending', $this->mine($adId)['status']);
		$old = $this->asAdmin(static fn(): string => self::getJson('/api.php?action=admin_ad_queue')['queue'][0]['version']);
		$this->assertTrue($this->upload($adId, $this->png(960, 200, 200))['success'] ?? false);
		$late = $this->asAdmin(fn(): array => $this->act($adId, 'approve', ['version' => $old]));
		$this->assertSame([false, true, self::english('ads.err_changed')], [$late['success'], $late['changed'] ?? null, $late['error'] ?? ''], 'the picture was swapped after the reviewer looked');

		$card = $this->asAdmin(function () use ($adId): array {
			$card = self::getJson('/api.php?action=admin_ad_queue')['queue'][0];
			$this->assertSame(200, self::request('GET', '/api.php?action=ad_banner&id=' . $adId)['status'], 'the reviewer sees the picture');
			$this->assertTrue($this->act($adId, 'approve')['success'] ?? false);
			$this->assertFalse($this->act($adId, 'approve')['success'] ?? true);
			return $card;
		});
		$this->assertSame([[$order['ext_order_id']], '36,00 PLN', false, true], [array_column($card['orders'], 'id'), $card['orderTotal'], $card['edited'], $card['approvable']]);
		$ad = $this->mine($adId);
		$this->assertSame(['active', 'active'], [$ad['status'], $ad['children'][0]['status']]);
		$this->assertEqualsWithDelta(time() + 30 * self::DAY, $ad['endsAt'], 10);

		self::freshSession();
		$page = self::request('GET', '/index.php')['body'];
		$this->assertSame(1, preg_match('/api\.php\?action=ad_banner&amp;id=' . $adId . '&amp;v=[0-9a-f]{12}&amp;sig=[^"]+/', $page, $match), 'the visitor gets the ad');
		$banner = self::request('GET', '/' . html_entity_decode($match[0]));
		$this->assertSame([200, 'image/png'], [$banner['status'], $banner['fields']['content-type'] ?? '']);
		$this->assertSame([960, 120], array_slice((array) getimagesizefromstring($banner['body']), 0, 2));
		$this->assertSame(404, self::request('GET', '/api.php?action=ad_banner&id=' . $adId)['status'], 'a guessed address shows nothing');
		$click = self::request('GET', '/api.php?action=ad_click&id=' . $adId, null, [], false);
		$this->assertSame([302, 'https://shop.example/'], [$click['status'], $click['fields']['location'] ?? ''], 'an old link still leads to the shop');
	}

	public function testExtraPlacesForAnAdThatRuns(): void
	{
		$this->buyer('extra');
		$adId = $this->live();
		Database::getInstance()->prepare('UPDATE `' . Database::table('ads') . '` SET `ends_at` = ? WHERE `id` = ?')->execute([time() + 10 * self::DAY - 60, $adId]);
		$offer = $this->mine($adId)['addonOffers'][0];
		$this->assertSame(['download_top', 200, 10], [$offer['zone'], $offer['amountMinor'], $offer['days']]);
		$this->assertSame('ad', $this->refusal($this->checkout($adId, '&extra=1')), 'nothing was added yet');

		Database::getInstance()->prepare('UPDATE `' . Database::table('ads') . "` SET `status` = 'pending' WHERE `id` = ?")->execute([$adId]);
		$saved = $this->save(['id' => $adId, 'addons' => ['download_top', 'premium_top']]);
		$this->assertSame([true, ['download_top']], [$saved['needPay'] ?? null, array_column($saved['newChildren'] ?? [], 'zone')]);
		$ad = $this->mine($adId);
		$this->assertSame(['2,00 PLN', false, 10], [$ad['topUp']['amount'], $ad['topUp']['free'], $ad['topUp']['days']]);
		$this->assertTrue($this->asAdmin(fn(): array => $this->act($adId, 'approve'))['success'] ?? false);
		$this->assertSame('draft', $this->mine($adId)['children'][0]['status'], 'not paid, not shown');

		$this->assertSame(200, $this->checkout($adId, '&extra=1')['status']);
		$this->assertSame(200, $this->payuNotify($this->paid($this->lastOrder())));
		$this->asAdmin(function () use ($adId): void {
			$card = self::getJson('/api.php?action=admin_ad_queue')['queue'][0];
			$this->assertSame([true, true, '2,00 PLN'], [$card['addonOnly'], $card['approvable'], $card['orderTotal']]);
			$this->assertTrue($this->act($adId, 'pause')['success'] ?? false);
			$this->assertFalse(self::getJson('/api.php?action=admin_ad_queue')['queue'][0]['approvable']);
			$this->assertSame(self::english('ads.err_parent_not_active'), $this->act($adId, 'approve')['error'] ?? '');
			$this->assertTrue($this->act($adId, 'resume')['success'] ?? false);
			$this->assertTrue($this->act($adId, 'approve')['success'] ?? false);
		});
		$ad = $this->mine($adId);
		$this->assertSame(['active', $ad['endsAt']], [$ad['children'][0]['status'], $ad['children'][0]['endsAt']]);
	}

	public function testAFreeExtraPlaceNeedsNoPayment(): void
	{
		$this->package = $this->package(['addon_zones' => ['download_top' => 0]]);
		$this->buyer('free');
		$adId = $this->live();
		$this->assertTrue($this->save(['id' => $adId, 'addons' => ['download_top']])['success'] ?? false);
		$this->assertTrue($this->mine($adId)['topUp']['free']);
		$answer = $this->checkout($adId, '&extra=1');
		$this->assertStringEndsWith('&adok=submitted', $answer['fields']['location'] ?? '');
		$this->assertSame(['free', PaymentRepository::COMPLETED, 0], [$this->lastOrder()['provider'], $this->lastOrder()['status'], (int) $this->lastOrder()['amount_minor']]);
		$this->assertTrue($this->asAdmin(fn(): array => $this->act($adId, 'approve'))['success'] ?? false);
		$this->assertSame('active', $this->mine($adId)['children'][0]['status']);
	}

	public function testARejectedAdIsRefundedAndBoughtAgain(): void
	{
		$this->buyer('rejected');
		$adId = $this->draft(['download_top']);
		$this->checkout($adId);
		$order = $this->lastOrder();
		$this->payuNotify($this->paid($order));
		$this->answers(['POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '9', 'status' => 'PENDING']]]]);
		$rejected = $this->asAdmin(fn(): array => $this->act($adId, 'reject', ['reason' => 'Blurry', 'refund' => true]));
		$this->assertSame([[$order['ext_order_id'], '36,00 PLN', 'pending']], array_map(static fn(array $refund): array => [$refund['orderId'], $refund['amount'], $refund['state']], $rejected['refunds'] ?? []));
		$ad = $this->mine($adId);
		$this->assertSame(['rejected', 'Blurry', true], [$ad['status'], $ad['rejectReason'], $ad['rebuyable']]);
		$this->assertSame(200, $this->payuNotify(['orderId' => $order['provider_order_id'], 'refund' => ['refundId' => '9', 'amount' => '3600', 'status' => 'FINALIZED']]));
		$this->assertTrue(self::postJson('/api.php?action=my_ad_rebuy', ['id' => $adId])['success'] ?? false);
		$this->assertSame('draft', $this->mine($adId)['status']);

		$place = (int) $this->mine($adId)['children'][0]['id'];
		$this->assertTrue(self::postJson('/api.php?action=my_ad_remove_zone', ['id' => $place])['success'] ?? false);
		$this->assertSame(self::english('ads.err_zone_not_removable'), self::postJson('/api.php?action=my_ad_remove_zone', ['id' => $place])['error'] ?? '');
		[$cookies, $csrf] = [self::$cookies, self::$csrf];
		$this->buyer('stranger');
		foreach (['my_ad_delete', 'my_ad_rebuy', 'my_ad_remove_zone'] as $action) {
			$this->assertFalse(self::postJson('/api.php?action=' . $action, ['id' => $adId])['success'] ?? true, $action . ' on somebody else\'s ad');
		}
		$this->assertSame(403, $this->upload($adId, $this->png())['status']);
		[self::$cookies, self::$csrf] = [$cookies, $csrf];
		$this->assertTrue(self::postJson('/api.php?action=my_ad_delete', ['id' => $adId])['success'] ?? false);
		$this->assertSame([], self::getJson('/api.php?action=my_ads')['ads']);
	}

	public function testWhatCannotBePaidFor(): void
	{
		$this->buyer('refused');
		$adId = $this->draft(['download_top']);
		self::setting('ads_zones_disabled', 'download_top');
		$this->assertSame('zone_off', $this->refusal($this->checkout($adId)), 'nobody pays for a place that is switched off');
		self::setting('ads_zones_disabled', '');
		self::setting('ads_zone_max', '1');
		AdRepository::save(null, ['name' => 'House', 'zone' => 'home_top', 'status' => 'active', 'image_url' => 'https://cdn.example/a.png']);
		$this->assertTrue(self::getJson('/api.php?action=ad_packages')['packages'][0]['full']);
		$this->assertSame('zone_full', $this->refusal($this->checkout($adId)));
		self::setting('ads_zone_max', '0');
		$this->provider('payu', 'sandbox');
		$this->assertSame('unconfigured', $this->refusal($this->checkout($adId)));
		$this->provider('payu');
		Database::getInstance()->exec('UPDATE `' . Database::table('ad_packages') . "` SET `currency` = 'EUR'");
		$this->assertSame('currency', $this->refusal($this->checkout($adId)));
		Database::getInstance()->exec('UPDATE `' . Database::table('ad_packages') . "` SET `currency` = 'PLN'");
		self::setting('ads_selling_enabled', '0');
		$this->assertSame('disabled', $this->refusal($this->checkout($adId)));
		$this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('payments') . '`')->fetchColumn());

		$list = self::getJson('/api.php?action=my_ads');
		$this->assertSame([false, 1], [$list['selling'], count($list['ads'])], 'the buyer still sees what they have');
		$this->assertSame(self::english('ads.err_disabled'), $this->save()['error'] ?? '');
		$this->assertStringContainsString('tab=myads', self::request('GET', '/panel.php?tab=user')['body']);
		foreach (['zone_off', 'zone_full', 'ended', 'boost_weaker', 'currency', 'email_long', 'open_order'] as $code) {
			$this->assertStringContainsString('alert alert-error', self::request('GET', '/panel.php?tab=myads&aderr=' . $code)['body'], $code . ' is explained');
		}
	}

	public function testAWeakerBoostWaitsForTheStrongerOne(): void
	{
		$small = $this->package(['name' => 'Small', 'kind' => 'boost', 'weight_bonus' => 5, 'duration_days' => 7, 'amount_minor' => 100]);
		$big = $this->package(['name' => 'Big', 'kind' => 'boost', 'weight_bonus' => 50, 'duration_days' => 7, 'amount_minor' => 900]);
		$this->buyer('boost');
		$adId = $this->live();
		$this->assertSame(200, $this->checkout($adId, '&pkg=' . $big['id'])['status']);
		$order = $this->lastOrder();
		$this->assertSame(200, $this->payuNotify($this->paid($order)));
		$notice = self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id']);
		$this->assertSame(['boosted', 'success'], [$notice['state'] ?? '', $notice['kind'] ?? '']);
		$this->assertSame(50, $this->mine($adId)['boostWeight']);
		$this->assertSame('boost_weaker', $this->refusal($this->checkout($adId, '&pkg=' . $small['id'])));
	}

	public function testARenewalIsAnnouncedAsOne(): void
	{
		$this->buyer('renewal');
		$adId = $this->live(['download_top']);
		$ends = $this->mine($adId)['endsAt'];
		$child = $this->mine($adId)['children'][0];
		Database::getInstance()->prepare('UPDATE `' . Database::table('ads') . '` SET `approved_at` = `approved_at` - 100 WHERE `id` = ?')->execute([$adId]);
		$this->assertSame(200, $this->checkout($adId, '&drop=' . $child['id'])['status']);
		$order = $this->lastOrder();
		$this->assertSame(3000, (int) $order['amount_minor']);
		$this->payuNotify($this->paid($order));
		$this->assertSame('renewed', self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id'])['state'] ?? '');
		$ad = $this->mine($adId);
		$this->assertSame([$ends + 30 * self::DAY, $child['endsAt']], [$ad['endsAt'], $ad['children'][0]['endsAt']]);
	}

	public function testAPauseReachesTheBuyerWithItsReason(): void
	{
		$userId = $this->buyer('paused');
		$adId = $this->live();
		$this->assertTrue($this->asAdmin(fn(): array => $this->act($adId, 'pause', ['reason' => 'The link is dead']))['success'] ?? false);
		$notices = self::getJson('/api.php?action=notifications');
		$this->assertStringContainsString('The link is dead', (string) json_encode($notices));
		$this->assertSame(self::english('ads.err_paused'), $this->save(['id' => $adId])['error'] ?? '');
		$this->assertSame('paused', $this->mine($adId)['status']);
		$this->assertSame(404, self::request('GET', '/api.php?action=ad_click&id=' . $adId, null, [], false)['status']);
		$this->assertTrue($this->asAdmin(fn(): array => $this->act($adId, 'resume'))['success'] ?? false);
		$this->assertSame(1, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `type` = 'ad.resumed' AND `user_id` = " . $userId)->fetchColumn());
	}

	public function testChangingAnAdWithAnOpenPaymentIsConfirmed(): void
	{
		$this->buyer('confirm');
		$adId = $this->live();
		$this->checkout($adId);
		$first = $this->save(['id' => $adId, 'name' => 'Changed']);
		$this->assertSame([false, true], [$first['success'], $first['openOrder'] ?? null]);
		$this->assertSame('active', $this->mine($adId)['status']);
		$this->assertTrue($this->save(['id' => $adId, 'name' => 'Changed', 'confirm_open_order' => true])['success'] ?? false);
		$this->assertSame('pending', $this->mine($adId)['status']);
	}

	public function testAHouseAdStartsWithItsPicture(): void
	{
		self::signInAdmin();
		$save = static fn(array $fields): array => self::postJson('/api.php?action=admin_ad_save', $fields + ['name' => 'House', 'type' => 'image', 'zone' => 'home_top', 'status' => 'active', 'target_url' => 'https://example.org/', 'weight' => 1]);
		$saved = $save([]);
		$this->assertSame([true, true], [$saved['success'], $saved['waitsForImage'] ?? null]);
		$adId = (int) $saved['id'];
		$this->assertSame('paused', AdRepository::get($adId)['status']);
		$this->assertSame(self::english('ads.err_no_image'), $this->act($adId, 'resume')['error'] ?? '');
		$this->assertSame([true, true], array_slice(array_values($this->upload($adId, $this->png(), ['activate' => '1'])), 1, 2));
		$this->assertSame('active', AdRepository::get($adId)['status']);
		$this->assertTrue($save(['id' => $adId, 'image_url' => 'https://cdn.example/new.png'])['success'] ?? false);
		$this->assertSame([null, 'https://cdn.example/new.png'], [AdRepository::get($adId)['image_path'], AdRepository::get($adId)['image_url']], 'an address replaces the file');
		$end = strtotime('+3 days 00:00');
		$this->assertTrue($save(['id' => $adId, 'ends_at' => date('Y-m-d', $end)])['success'] ?? false);
		$this->assertSame($end + self::DAY - 1, (int) AdRepository::get($adId)['ends_at'], 'the last day counts whole');
		$this->assertSame(self::english('ads.err_dates'), $save(['id' => $adId, 'starts_at' => date('Y-m-d', $end), 'ends_at' => date('Y-m-d', $end - self::DAY)])['error'] ?? '');
		self::setting('ads_max_banner_kb', '64');
		$this->assertSame(str_replace(':max', '64 KiB', self::english('ads.err_upload_too_large')), $this->upload($adId, str_repeat('a', 70000))['error'] ?? '');
	}

	public function testCodeAdsBelongToTheAdministrator(): void
	{
		$code = (int) AdRepository::save(null, ['name' => 'Code', 'type' => 'html', 'html' => '<b>x</b>', 'zone' => 'home_top', 'status' => 'active'])['id'];
		Database::getInstance()->exec('UPDATE `' . Database::table('groups') . "` SET `permissions` = CONCAT(`permissions`, ',ads.manage') WHERE `slug` = 'moderator'");
		$name = 'manager' . random_int(1000, 9999);
		$this->assertTrue(Database::adminUpdateUser(self::freshUser($name), ['role' => 'moderator'])['success'] ?? false);
		$this->assertTrue(self::signIn($name)['success'] ?? false);
		$body = ['name' => 'Taken over', 'type' => 'image', 'zone' => 'home_top', 'status' => 'paused', 'target_url' => 'https://example.org/', 'image_url' => 'https://cdn.example/a.png'];
		foreach ([['id' => $code] + $body, ['type' => 'html', 'html' => '<script>1</script>'] + $body] as $input) {
			$answer = self::postJson('/api.php?action=admin_ad_save', $input);
			$this->assertSame([403, self::english('ads.err_type_admin')], [$answer['status'], $answer['error'] ?? '']);
		}
		$this->assertSame('html', AdRepository::get($code)['type']);
	}
}
