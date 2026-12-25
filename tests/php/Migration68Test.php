<?php

final class Migration68Test extends AdTestCase
{
	public function testPlacesWithoutAnEndGetTheDateOfTheirAd(): void
	{
		$live = $this->liveAd(['download_top', 'premium_top']);
		$ends = (int) AdRepository::get($live)['ends_at'];
		$endless = $this->childIn($live, 'download_top');
		$dated = $this->childIn($live, 'premium_top');
		$this->change($endless, ['ends_at' => null]);
		$this->change($dated, ['ends_at' => $ends - 100]);
		$stopped = $this->liveAd(['download_top']);
		$early = $this->childIn($stopped, 'download_top');
		$this->change($stopped, ['status' => 'rejected']);
		$this->change($early, ['ends_at' => null]);
		$house = (int) AdRepository::save(null, ['name' => 'House', 'zone' => 'home_top', 'status' => 'active', 'image_url' => 'https://cdn.example/a.png'])['id'];

		Database::getInstance()->exec('DELETE FROM `' . Database::table('migration_journal') . '` WHERE `version` >= 68');
		Database::setSetting('schema_version', '67');
		Database::setSetting('schema_ready', '0');
		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame(['68', '1'], [(string) Database::getSetting('schema_version'), (string) Database::getSetting('schema_ready')]);
		$this->assertSame(['active', $ends], [AdRepository::get($endless)['status'], (int) AdRepository::get($endless)['ends_at']]);
		$this->assertSame($ends - 100, (int) AdRepository::get($dated)['ends_at']);
		$this->assertSame('pending', AdRepository::get($early)['status'], 'a place cannot run while its ad does not');
		$this->assertSame(['active', null], [AdRepository::get($house)['status'], AdRepository::get($house)['ends_at']]);
	}
}
