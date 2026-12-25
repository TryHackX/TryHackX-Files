'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-ads.js') + readScript('panel-myads.js');
const load = (options = {}) => loadPanelModule(['panel-ads.js', 'panel-myads.js'], Object.assign({ tab: 'moderate', loose: false }, options));

test('each advertising module exposes a frozen API of its own screens', () => {
	const { window } = load();
	for (const [module, actions] of Object.entries({
		FHPanelAds: ['loadAdsManager', 'loadAdsQueue', 'loadAdsPackages', 'loadAdsStats', 'openAdForm', 'openPackageForm'],
		FHPanelMyAds: ['loadMyAds', 'openMyAdRenew', 'payMyAd'],
		FHPanelAdsCommon: ['initAdUploader', 'adCropApply']
	})) {
		assert.equal(Object.isFrozen(window[module]), true, module);
		for (const action of actions) assert.equal(typeof window[module][action], 'function', action);
	}
	assert.equal(window.FHPanelMyAds.openAdForm, undefined);
});

test('advertising loaders are harmless when their tab markup is absent', async () => {
	const { window, calls } = load();
	for (const loader of ['loadAdsManager', 'loadAdsQueue', 'loadAdsPackages', 'loadAdsStats']) await window.FHPanelAds[loader]();
	await window.FHPanelMyAds.loadMyAds();
	window.FHPanelAdsCommon.initAdUploader('missing', () => ({ w: 1, h: 1 }));
	assert.deepEqual(calls, []);
});

test('a dismissed banner crop lets go of its image, and the same file can be picked again', () => {
	const revoked = [];
	const { window, byId, opened, closed } = load({
		html: `<div id="adFormDrop"><input type="file" id="adFormFile"><div id="adFormDropIdle"></div><div id="adFormDropDone"><img id="adFormDropThumb"></div></div>
			<div id="adCropModal"><span id="adCropModalDims"></span><div><div id="adCropFrame"><img id="adCropImg"></div></div><input type="range" id="adCropZoom"></div>`,
		globals: {
			URL: { createObjectURL: () => 'blob:banner-1', revokeObjectURL: url => revoked.push(url) },
			Image: class { set src(value) { this._src = value; this.naturalWidth = 1200; this.naturalHeight = 300; this.onload(); } },
			requestAnimationFrame: callback => callback()
		}
	});

	window.FHPanelAdsCommon.initAdUploader('adForm', () => ({ w: 960, h: 120 }));
	const input = byId('adFormFile');
	input.files = [{ name: 'banner.png', type: 'image/png' }];
	input.value = 'C:\\fakepath\\banner.png';
	input.dispatchEvent({ type: 'change' });
	assert.equal(input.value, '', 'the input is cleared, so picking the same file again fires change');
	assert.deepEqual(opened, ['adCropModal']);

	byId('adCropModal').dispatchEvent({ type: 'fh:modal-dismissed' });
	assert.deepEqual(revoked, ['blob:banner-1'], 'the object URL is released');
	window.FHPanelAdsCommon.adCropApply();
	assert.equal(byId('adFormDropThumb').src, '', 'a crop that was dismissed cannot be applied afterwards');
	assert.deepEqual(closed, ['adCropModal']);
});

test('a banner is placed in its frame with the arrow keys, never past its edge, and the slider keeps up', () => {
	const { window, byId, press } = load({
		html: `<div id="adCropModal"><span id="adCropModalDims"></span><div><div id="adCropFrame" tabindex="0"><img id="adCropImg"></div></div><input type="range" id="adCropZoom"></div>`,
		globals: {
			URL: { createObjectURL: () => 'blob:banner', revokeObjectURL() {} },
			Image: class { set src(_value) { this.naturalWidth = 1040; this.naturalHeight = 260; this.onload(); } },
			requestAnimationFrame: callback => callback()
		}
	});
	const frame = byId('adCropFrame');
	frame.parentElement.clientWidth = 520;
	const at = () => byId('adCropImg').style.transform.match(/-?[\d.]+/g).map(Number);
	assert.ok(!press('ArrowLeft', frame).defaultPrevented, 'nothing to move yet');
	window.FHPanelAdsCommon.openAdCrop({ type: 'image/png' }, { w: 520, h: 65 }, () => {});
	assert.deepEqual(at(), [0, -32.5]);
	assert.equal(press('ArrowDown', frame).defaultPrevented, true, 'the page behind does not scroll');
	assert.deepEqual(at(), [0, -22.5]);
	press('ArrowDown', frame, { shiftKey: true });
	assert.deepEqual(at(), [0, -21.5]);
	for (let i = 0; i < 9; i += 1) press('ArrowUp', frame);
	press('ArrowLeft', frame);
	assert.deepEqual(at(), [0, -65], 'the edge of the picture is the end');
	press('+', frame);
	assert.equal(Number(byId('adCropZoom').value), 110);
	press('ArrowRight', frame);
	assert.deepEqual(at().map(Math.round), [-16, -75]);
	assert.ok(!press('a', frame).defaultPrevented);
});

test('the renewal total counts only the placements the server renews', async () => {
	const ad = {
		id: 9, name: 'Spring', packageId: 1, zone: 'home_top', zoneLabel: 'Home · Top', currency: 'PLN', amountMinor: 10000,
		addonPrices: { dl_top: 500, coll_top: 700, home_bottom: 900 },
		children: [
			{ id: 21, zone: 'dl_top', zoneLabel: 'Download · Top', status: 'active', renewable: true },
			{ id: 22, zone: 'coll_top', zoneLabel: 'Collection · Top', status: 'draft', renewable: false },
			{ id: 23, zone: 'home_bottom', zoneLabel: 'Home · Bottom', status: 'rejected', renewable: false }
		]
	};
	const { window, byId } = load({ loose: true, tab: 'myads', api: { my_ads: { success: true, ads: [ad] }, ad_packages: { success: true, packages: [] } } });

	await window.FHPanelMyAds.loadMyAds();
	window.FHPanelMyAds.openMyAdRenew(9);
	const holder = byId('myAdRenewList');
	const total = () => byId('myAdRenewTotal').textContent;
	assert.match(total(), /"price":"105\.00 PLN"/, 'base 100.00 + the one renewable add-on 5.00');
	assert.deepEqual(holder.querySelectorAll('.myad-renew-check').map(box => box.value), ['21'], 'no box for a placement that is not renewed');
	assert.match(holder.textContent, /panel\.myads\.renew_topup/);
	assert.match(holder.textContent, /panel\.myads\.renew_rejected/);
	assert.doesNotMatch(holder.textContent, /7\.00|9\.00/, 'and no price for it either');

	const box = holder.querySelector('.myad-renew-check');
	box.checked = false;
	holder.onchange({ target: box });
	assert.match(total(), /"price":"100\.00 PLN"/, 'dropping the add-on leaves the base');
});

test('advertising templates use declarative event attributes', () => {
	assert.doesNotMatch(source, /(?<!\.)\bon(?:click|submit|change|input|error|load)\s*=/i);
	assert.match(source, /data-fh-click=/);
	assert.match(source, /data-fh-change=/);
	assert.match(source, /safeHttpUrl\(a\.targetUrl\)/);
	assert.match(source, /safeHttpUrl\(a\.imageUrl\)/);
	assert.match(source, /class="admin-ad-thumb"/);
	assert.match(source, /action=invoice&order=/);
});

test('saved ad settings show what the server made of them', async () => {
	const { window, byId, sent, notes } = load({
		tab: 'settings',
		html: '<div id="adsSettings"><input id="adsMaxBanner" value="5"><select id="adsMaxBannerUnit"><option value="MB">MiB</option></select><input id="adsWarnDays" value="99"></div>',
		api: { admin_ads_settings: { success: true, notes: ' moved', settings: { ads_warn_days: '30', ads_max_banner_kb: '5120' } } },
		globals: { FHPanelSettings: { saved: [], markSaved(id) { this.saved.push(id); } } }
	});
	await window.FHPanelAds.saveAdsSettings();
	assert.equal(sent('admin_ads_settings')[0].body.ads_warn_days, '99');
	assert.equal(byId('adsWarnDays').value, '30');
	assert.deepEqual(window.FHPanelSettings.saved, ['adsSettings']);
	assert.deepEqual(notes, [['panel.ctl.saved moved', 'success']]);
});
