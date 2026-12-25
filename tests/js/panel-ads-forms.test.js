'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

const DAY = 86400;
const now = () => Math.floor(Date.now() / 1000);
const picture = (name, type = 'image/png', size = 1000) => ({ name, type, size });
const uploader = prefix => `<div id="${prefix}Drop"><input type="file" id="${prefix}File"><div id="${prefix}DropIdle"></div>
	<div id="${prefix}DropDone"><img id="${prefix}DropThumb"><button id="${prefix}Again" type="button"><i id="${prefix}AgainIcon"></i></button></div><span id="${prefix}DropDims"></span></div>`;
const CROP = `<div id="adCropModal"><span id="adCropModalDims"></span><div><div id="adCropFrame"><img id="adCropImg"></div></div><input type="range" id="adCropZoom"></div>`;

function load(options) {
	const page = loadPanelModule(['panel-ads.js', 'panel-myads.js'], Object.assign({ tab: 'myads' }, options, {
		config: Object.assign({ adsMaxBytes: 5000, adsMaxLabel: '5 KiB' }, options.config),
		globals: {
			File: class { constructor(parts, name, settings) { Object.assign(this, { name, type: settings.type, size: 900 }); } },
			URL: { createObjectURL: () => 'blob:picked', revokeObjectURL() {} },
			Image: class { set src(_value) { this.naturalWidth = 1920; this.naturalHeight = 480; this.onload(); } },
			requestAnimationFrame: callback => callback()
		}
	}));
	const { document, window } = page;
	const create = document.createElement.bind(document);
	document.createElement = name => Object.assign(create(name), name === 'canvas' ? {
		getContext: () => ({ drawImage() {} }), toBlob: (done, type) => done({ size: 900, type }), toDataURL: () => 'data:image/png;base64,'
	} : {});
	page.forms = [];
	window.FHApi.navigatePost = (action, params) => {
		if (page.forms.length) return false;
		page.forms.push([action, JSON.parse(JSON.stringify(params))]);
		return true;
	};
	page.uploads = () => page.sent('admin_ad_upload').map(call => [call.body.get('id'), call.body.get('file').name, call.body.get('activate')]);
	page.pick = (id, file) => {
		const input = page.byId(id);
		input.files = [file];
		input.dispatchEvent({ type: 'change' });
	};
	return page;
}

const offer = (zone, extra = {}) => Object.assign({ zone, label: 'Top', pageLabel: 'Download', dims: '728×90', w: 728, h: 90, amountMinor: 500, days: 30, until: null }, extra);
const pkg = (extra = {}) => Object.assign({
	id: 3, name: 'Month', zone: 'home_top', zoneLabel: 'Home · Top', zoneDims: '960×120', zoneW: 960, zoneH: 120, durationDays: 30, amountMinor: 10000, currency: 'PLN', addonZones: [offer('dl_top')], full: false
}, extra);
const ownAd = (extra = {}) => Object.assign({
	id: 9, name: 'Spring', packageId: 3, package: 'Month', zone: 'home_top', zoneLabel: 'Home · Top', zoneDims: '960×120', zoneW: 960, zoneH: 120, status: 'draft', currency: 'PLN', amountMinor: 10000,
	targetUrl: 'https://example.org/', altText: '', imageUrl: 'https://cdn.example/a.png', endsAt: null, children: [], addonOffers: [], topUp: null, resumeUrl: '', deletable: false, rebuyable: false,
	boostWeight: 0, boostUntil: null, selfPaused: false
}, extra);

async function buyer(ads, options = {}) {
	const page = load({
		html: `<div id="myAdsPackages"></div><div id="myAdsList"></div>
			<div id="myAdFormModal">${uploader('myAdForm')}<div id="myAdFormAddonsBox"><div id="myAdFormAddons"></div></div>
			<button type="button" id="pay"><span id="myAdFormSubmitLabel"></span></button></div>${CROP}`,
		api: Object.assign({
			my_ads: { success: true, selling: options.selling !== false, ads },
			ad_packages: { success: true, packages: options.packages || [pkg()], boosts: options.boosts || [] }
		}, options.api)
	});
	page.window.FHPanelAdsCommon.initAdUploader('myAdForm', () => ({ w: 960, h: 120 }));
	await page.window.FHPanelMyAds.loadMyAds();
	page.ads = Object.assign({}, page.window.FHPanelAdsCommon, page.window.FHPanelAds, page.window.FHPanelMyAds);
	page.calledBy = () => page.byId('myAdsList').querySelectorAll('[data-fh-click]').map(node => node.getAttribute('data-fh-click'));
	return page;
}

test('what a buyer can do with an ad follows its state', async () => {
	const draft = await buyer([ownAd({ deletable: true })]);
	assert.deepEqual(draft.calledBy(), ['payMyAd(9, this)', 'editMyAd(9)', 'askDeleteMyAd(9)']);

	const paying = await buyer([ownAd({ resumeUrl: 'https://pay.example/order/1' })]);
	assert.deepEqual(paying.calledBy(), ['editMyAd(9)'], 'a started payment is resumed, not doubled');
	assert.equal(paying.$('#myAdsList a').getAttribute('href'), 'https://pay.example/order/1');

	const closed = await buyer([ownAd({ deletable: true, resumeUrl: 'https://pay.example/order/1' })], { selling: false });
	assert.deepEqual(closed.calledBy(), ['editMyAd(9)', 'askDeleteMyAd(9)'], 'no payment while selling is off');
	assert.equal(closed.$('#myAdsList a'), null);

	const refunded = await buyer([ownAd({ status: 'rejected', rejectReason: 'Blurry', rebuyable: true, deletable: true })]);
	assert.deepEqual(refunded.calledBy(), ['rebuyMyAd(9)', 'askDeleteMyAd(9)']);

	const running = await buyer([ownAd({ status: 'active', endsAt: now() + 10 * DAY, topUp: { amount: '1.67 PLN', free: false }, children: [
		{ id: 21, zone: 'dl_top', zoneLabel: 'Download · Top', zoneDims: '728×90', status: 'draft', removable: true }
	] })], { boosts: [{ id: 5, name: 'Boost', weightBonus: 2, durationDays: 7, amountMinor: 100, currency: 'PLN' }] });
	assert.deepEqual(running.calledBy(), ['removeMyAdZone(21)', 'payMyAdZones(9, this)', 'openMyAdRenew(9)', 'editMyAd(9)', 'openMyAdBoost(9)', 'toggleMyAdPause(9, true)', 'toggleMyAdMetrics(9)']);
	assert.match(running.byId('myAdsList').textContent, /panel\.myads\.pay_zones \{"price":"1\.67 PLN"\}/);
	assert.match(running.byId('myAdsList').textContent, /panel\.myads\.zone_unpaid/);

	const stopped = await buyer([ownAd({ status: 'paused', endsAt: now() + DAY })]);
	assert.match(stopped.byId('myAdsList').textContent, /panel\.myads\.paused_by_admin/);
	assert.deepEqual(stopped.calledBy(), []);
});

test('a full place cannot be bought', async () => {
	const { $ } = await buyer([], { packages: [pkg({ full: true })] });
	assert.equal($('#myAdsPackages button'), null);
	assert.match($('#myAdsPackages').textContent, /panel\.myads\.zone_full/);
});

test('deleting a draft, dropping a place and buying again ask the server and refresh the list', async () => {
	const page = await buyer([ownAd({ status: 'rejected', rebuyable: true, deletable: true })], {
		api: { my_ad_delete: { success: false, error: 'Paid already' }, my_ad_remove_zone: { success: true }, my_ad_rebuy: { success: true } }
	});
	page.ads.askDeleteMyAd(9);
	assert.match(page.confirms[0][1], /"name":"Spring"/);
	await page.confirms[0][2]();
	assert.deepEqual(page.sent('my_ad_delete')[0].body.id, 9);
	assert.deepEqual(page.notes.pop(), ['Paid already', 'error']);

	page.ads.removeMyAdZone(21);
	await page.confirms[1][2]();
	assert.equal(page.sent('my_ad_remove_zone')[0].body.id, 21);
	assert.equal(page.sent('my_ads').length, 3, 'the list is read again after each');

	await page.ads.rebuyMyAd(9);
	assert.equal(page.sent('my_ad_rebuy')[0].body.id, 9);
	assert.deepEqual(page.opened, ['myAdFormModal'], 'the form opens with the old ad, ready to be corrected');
	assert.equal(page.byId('myAdFormName').value, 'Spring');
});

async function filledForm(options = {}) {
	const page = await buyer([], options);
	page.ads.buyPackage(3);
	page.byId('myAdFormName').value = 'New shop';
	page.pick('myAdFormFile', picture('main.webp', 'image/webp'));
	page.ads.adCropApply();
	const box = page.$('.myad-addon-check');
	box.checked = true;
	page.ads.myAdAddonToggled(box);
	const own = page.$('.myad-addon-file input');
	own.files = [options.own || picture('own.gif', 'image/gif')];
	page.ads.myAdAddonFilePicked(own, 'dl_top');
	return page;
}

test('a rejected banner stops the purchase, and the next try finishes the same draft', async () => {
	const page = await filledForm({ api: {
		my_ad_save: [{ success: true, id: 40, children: [{ zone: 'dl_top', id: 41 }] }, { success: true, id: 40, children: [], newChildren: [] }],
		admin_ad_upload: [{ success: false, error: 'Not an image' }, { success: true }]
	} });
	await page.ads.saveMyAdForm();
	assert.deepEqual(page.notes.pop(), ['Not an image', 'error']);
	assert.deepEqual(page.forms, [], 'nobody pays for an ad without its picture');
	assert.deepEqual(page.closed.filter(id => id === 'myAdFormModal'), []);
	assert.equal(page.byId('myAdFormId').value, '40', 'the draft is remembered');

	await page.ads.saveMyAdForm();
	assert.deepEqual(page.sent('my_ad_save').map(call => call.body.id), [0, 40], 'no second draft');
	assert.deepEqual(page.uploads(), [[40, 'banner.png', null], [40, 'banner.png', null], [41, 'own.gif', null]]);
	assert.deepEqual(page.forms, [['ad_checkout', { ad: 40 }]]);
});

test('a place whose own banner was refused is named, and the payment waits', async () => {
	const page = await filledForm({ api: {
		my_ad_save: { success: true, id: 40, children: [{ zone: 'dl_top', id: 41 }] },
		admin_ad_upload: [{ success: true }, { success: false, error: 'Too big' }]
	} });
	await page.ads.saveMyAdForm();
	assert.match(page.notes.pop()[0], /zone_file_failed \{"zone":"Download · Top","error":"Too big"\}/);
	assert.deepEqual(page.forms, []);
});

test('a file over the limit is refused before anything is saved', async () => {
	const page = await filledForm({ own: picture('huge.gif', 'image/gif', 6000) });
	await page.ads.saveMyAdForm();
	assert.match(page.notes.pop()[0], /panel\.ads\.err_file_big \{"max":"5 KiB"\}/);
	assert.deepEqual(page.sent('my_ad_save'), []);
});

test('changing an ad with an open payment is confirmed first', async () => {
	const page = await buyer([ownAd()], { api: { my_ad_save: [{ success: false, openOrder: true, error: 'A payment is running' }, { success: true, id: 9 }] } });
	page.ads.editMyAd(9);
	await page.ads.saveMyAdForm();
	assert.equal(page.confirms[0][1], 'A payment is running');
	assert.equal(page.sent('my_ad_save')[0].body.confirm_open_order, false);
	await page.confirms[0][2]();
	assert.equal(page.sent('my_ad_save')[1].body.confirm_open_order, true);
	assert.deepEqual(page.forms, [], 'saving a draft does not start a payment');
});

test('the way to the payment shows, once, and is undone when the buyer comes back', async () => {
	const page = await buyer([ownAd()]);
	const button = page.$('#myAdsList button');
	page.ads.payMyAd(9, button);
	page.ads.payMyAd(9, button);
	assert.deepEqual(page.forms, [['ad_checkout', { ad: 9 }]]);
	assert.equal(button.disabled, true);
	assert.match(button.textContent, /panel\.myads\.leaving/);
	page.window.dispatchEvent({ type: 'pageshow' });
	assert.equal(button.disabled, false);
	assert.match(button.textContent, /panel\.myads\.pay/);
});

test('extra places of a running ad are priced for the days left, and paid for as a top-up', async () => {
	const until = now() + 10 * DAY;
	const page = await buyer([ownAd({ status: 'pending', endsAt: until, addonOffers: [offer('dl_top', { amountMinor: 167, days: 10, until })] })], {
		packages: [], api: { my_ad_save: { success: true, id: 9, newChildren: [{ zone: 'dl_top', id: 50 }], needPay: true } }
	});
	page.ads.editMyAd(9);
	const row = page.$('.myad-addon-row');
	assert.match(row.textContent, /\+1\.67 PLN/);
	assert.match(row.textContent, /panel\.myads\.runs_until \{"date":"[^"]+","n":10\}/);
	const box = page.$('.myad-addon-check');
	box.checked = true;
	page.ads.myAdAddonToggled(box);
	assert.match(page.byId('myAdFormTotal').textContent, /total_extra \{"price":"1\.67 PLN"\}/);
	await page.ads.saveMyAdForm();
	assert.deepEqual(page.forms, [['ad_checkout', { ad: 9, extra: 1 }]]);
});

test('a weaker boost is off while a stronger one runs; a stronger one counts the rest in', async () => {
	const page = await buyer([ownAd({ status: 'active', endsAt: now() + 5 * DAY, selfPaused: true, boostWeight: 2, boostUntil: now() + 4 * DAY })], { boosts: [
		{ id: 1, name: 'Small', weightBonus: 1, durationDays: 7, amountMinor: 100, currency: 'PLN' },
		{ id: 2, name: 'Big', weightBonus: 4, durationDays: 7, amountMinor: 300, currency: 'PLN' }
	] });
	page.ads.openMyAdBoost(9);
	const [small, big] = page.byId('myAdBoostList').children;
	assert.equal(small.querySelector('button').disabled, true);
	assert.match(small.textContent, /boost_weaker/);
	assert.equal(big.querySelector('button').disabled, false);
	assert.match(big.textContent, /runs_until \{"date":"[^"]+","n":9\}/, '4 days at +2 are worth 2 days at +4');
	assert.match(big.textContent, /boost_ends_first/);
	assert.equal(page.byId('myAdBoostWarning').hidden, false, 'a paused ad gains nothing from a boost');
	page.ads.buyMyAdBoost(9, 2, big.querySelector('button'));
	assert.deepEqual(page.forms, [['ad_checkout', { ad: 9, pkg: 2 }]]);
});

test('the renewal says until when an unticked place still runs', async () => {
	const running = await buyer([ownAd({ status: 'active', endsAt: now() + DAY })]);
	running.ads.openMyAdRenew(9);
	assert.match(running.byId('myAdRenewNote').textContent, /renew_dropped \{"date"/);
	const ended = await buyer([ownAd({ status: 'expired', endsAt: now() - DAY, graceUntil: now() + DAY })]);
	ended.ads.openMyAdRenew(9);
	assert.equal(ended.byId('myAdRenewNote').textContent, 'panel.myads.renew_dropped_now');
});

test('the buttons on the picked banner do their own job and do not reopen the file picker', () => {
	const page = load({ html: uploader('adForm') + CROP, loose: false });
	let opened = 0;
	page.byId('adFormFile').click = () => { opened += 1; };
	page.window.FHPanelAdsCommon.initAdUploader('adForm', () => ({ w: 960, h: 120 }));
	const drop = page.byId('adFormDrop');
	for (const target of ['adFormAgainIcon', 'adFormAgain']) {
		page.byId(target).dispatchEvent({ type: 'click', bubbles: true });
		page.press('Enter', page.byId(target), { bubbles: true });
	}
	assert.equal(opened, 0);
	drop.dispatchEvent({ type: 'click' });
	page.press('Enter', drop);
	assert.equal(opened, 2);
	page.pick('adFormFile', picture('clip.mp4', 'video/mp4'));
	assert.deepEqual(page.notes.pop(), ['panel.ads.crop_bad', 'error']);
});

const house = (extra = {}) => Object.assign({ id: 1, name: 'House', type: 'image', zone: 'home_top', zoneLabel: 'Home · Top', status: 'active', weight: 1, ownerId: null, ownerName: '', formerOwner: '', targetUrl: 'https://example.org/', imageUrl: '', endsAt: null }, extra);

async function manager(ads, options = {}) {
	const page = load(Object.assign({
		tab: 'moderate',
		html: `<table><tbody id="adsListBody"></tbody></table><div id="zoneAssignList"></div>
			<div id="adFormModal">${uploader('adForm')}<input type="radio" name="adFormType" value="image" checked></div>${CROP}`,
		api: Object.assign({ admin_ads: { success: true, ads, zones: [{ id: 'home_top', label: 'Home · Top', w: 960, h: 120 }, { id: 'dl_top', label: 'Download · Top', w: 728, h: 90 }] } }, options.api)
	}, options.page));
	page.ads = Object.assign({}, page.window.FHPanelAdsCommon, page.window.FHPanelAds, page.window.FHPanelMyAds);
	await page.ads.loadAdsManager();
	page.calledBy = () => page.byId('adsListBody').querySelectorAll('[data-fh-click]').map(node => node.getAttribute('data-fh-click'));
	return page;
}

test('pausing a bought ad asks for a reason, pausing an own ad does not', async () => {
	const page = await manager([house(), house({ id: 2, name: 'Shop', ownerId: 5, ownerName: 'ania' })], { api: { admin_ad_action: { success: true } } });
	page.ads.pauseAd(1);
	await page.flush();
	assert.deepEqual(page.sent('admin_ad_action').map(call => [call.body.id, call.body.do, call.body.reason]), [[1, 'pause', '']]);
	page.ads.pauseAd(2);
	assert.deepEqual(page.opened, ['adPauseModal']);
	page.byId('adPauseReason').value = ' Broken link ';
	page.ads.confirmAdPause();
	await page.flush();
	assert.deepEqual(page.sent('admin_ad_action').map(call => [call.body.id, call.body.reason]).pop(), [2, 'Broken link']);
});

test('an own ad that ended says so and can be started again; a buyer\'s ad cannot', async () => {
	const page = await manager([house({ status: 'expired' }), house({ id: 2, status: 'expired', formerOwner: 'ania' })]);
	const [own, bought] = page.byId('adsListBody').children;
	assert.match(own.textContent, /panel\.ads\.status_ended/);
	assert.match(own.innerHTML, /restartAd\(1\)/);
	assert.match(bought.textContent, /panel\.coll\.owner_deleted/);
	assert.match(bought.textContent, /panel\.ads\.status_expired/);
	assert.doesNotMatch(bought.innerHTML, /restartAd/);
	page.ads.restartAd(1);
	assert.equal(page.byId('adFormStatus').value, 'active');
	assert.equal(page.byId('adFormEnds').value, '');
});

test('a moderator gets no editing of code ads', async () => {
	const page = await manager([house({ type: 'html' }), house({ id: 2, zone: 'dl_top' }), house({ id: 3, type: 'adsense', zone: 'dl_top' })], { page: { isAdmin: false } });
	assert.deepEqual(page.calledBy().filter(call => call.startsWith('openAdForm')), ['openAdForm(2)']);
	page.ads.openZoneAssign('home_top');
	assert.doesNotMatch(page.byId('zoneAssignList').innerHTML, /assignAdToZone\(3/);
	assert.match(page.byId('zoneAssignList').innerHTML, /assignAdToZone\(2/);
});

test('a new active ad starts together with its picture, and a failed upload does not make a second ad', async () => {
	const page = await manager([], { api: { admin_ad_save: { success: true, id: 70, waitsForImage: true, message: 'Waits for a picture' }, admin_ad_upload: [{ success: false, error: 'No room' }, { success: true, activated: true }] } });
	page.ads.initAdUploader('adForm', () => ({ w: 960, h: 120 }));
	page.ads.openAdForm();
	page.byId('adFormName').value = 'House';
	page.byId('adFormStatus').value = 'active';
	page.byId('adFormTargetUrl').value = 'https://example.org/';
	page.pick('adFormFile', picture('a.jpg', 'image/jpeg'));
	page.ads.adCropApply();
	await page.ads.saveAdForm();
	assert.deepEqual(page.notes.pop(), ['No room', 'error']);
	await page.ads.saveAdForm();
	assert.deepEqual(page.sent('admin_ad_save').map(call => Number(call.body.id)), [0, 70]);
	assert.deepEqual(page.uploads(), [[70, 'banner.jpg', '1'], [70, 'banner.jpg', '1']]);
	assert.deepEqual(page.closed.filter(id => id === 'adFormModal'), ['adFormModal']);

	page.ads.openAdForm();
	page.byId('adFormName').value = 'Later';
	page.byId('adFormTargetUrl').value = 'https://example.org/';
	await page.ads.saveAdForm();
	assert.deepEqual(page.notes.pop(), ['Waits for a picture', 'info']);
});

test('the review queue shows every order, since when it waits, and what blocks it', async () => {
	const queue = [
		{ id: 5, name: 'Shop', ownerId: 3, ownerName: 'ania', zone: 'home_top', zoneLabel: 'Home · Top', targetUrl: '', imageUrl: '', edited: true, waitingSince: 1700000000, approvable: true, canRefund: true, orderTotal: '15.00 PLN',
			orders: [{ id: 'A1', amount: '10.00 PLN' }, { id: 'A2', amount: '5.00 PLN' }], children: [{ zoneLabel: 'File · Side', imageUrl: '' }] },
		{ id: 6, name: 'Extra', ownerId: null, formerOwner: 'x', zoneLabel: 'Home · Top', targetUrl: '', imageUrl: '', addonOnly: true, waitingSince: 1700000000, approvable: false, orders: [], children: [] }
	];
	const page = load({ tab: 'moderate', html: '<div id="adsQueueList"></div>', api: { admin_ad_queue: { success: true, queue }, admin_ad_action: { success: true, refunds: [
		{ orderId: 'A1', amount: '10.00 PLN', state: 'ok', text: 'Refunded' }, { orderId: 'A2', amount: '5.00 PLN', state: 'failed', text: 'Refused' }
	] } } });
	await page.window.FHPanelAds.loadAdsQueue();
	const [first, second] = page.byId('adsQueueList').children;
	assert.match(first.textContent, /panel\.ads\.queue_edited/);
	assert.match(first.textContent, /10\.00 PLN · A1/);
	assert.match(first.textContent, /5\.00 PLN · A2/);
	assert.doesNotMatch(first.innerHTML, /approveAd\(5\)" disabled/);
	assert.match(second.textContent, /panel\.ads\.queue_addon/);
	assert.match(second.textContent, /panel\.ads\.queue_blocked/);
	assert.match(second.innerHTML, /approveAd\(6\)" disabled/);

	page.window.FHPanelAds.approveAd(5);
	assert.deepEqual(Array.from(page.confirms.pop()[3].names), ['Shop', 'home_top, File · Side']);

	page.window.FHPanelAds.openAdReject(5);
	assert.match(page.byId('adRejectRefundLabel').textContent, /reject_refund \{"amount":"15\.00 PLN","n":2\}/);
	page.byId('adRejectReason').value = 'Blurry';
	page.byId('adRejectRefund').checked = true;
	await page.window.FHPanelAds.confirmAdReject();
	await page.flush();
	assert.deepEqual(page.notes, [['10.00 PLN: Refunded', 'success'], ['5.00 PLN: Refused', 'error']]);
});

async function packageForm(fields = {}) {
	const page = load({
		tab: 'moderate',
		html: `<table><tbody id="adsPackagesBody"></tbody></table><select id="packageFormZone"></select><select id="packageFormCurrency"></select><div id="packageFormAddons"></div><div id="packageFormPriorityRow"><div class="form-group"></div></div><input type="checkbox" id="packageFormEnabled">`,
		api: {
			admin_ad_packages: { success: true, packages: [], zones: [{ id: 'home_top', label: 'Home', w: 960, h: 120 }, { id: 'dl_top', label: 'Download', w: 728, h: 90 }], checkout: { ready: true, currency: 'EUR', currencies: ['PLN', 'EUR', 'CZK'] } },
			admin_ad_package_save: { success: true }, admin_ad_package_delete: { success: true, result: 'disabled', message: 'Only switched off' }
		}
	});
	await page.window.FHPanelAds.loadAdsPackages();
	page.window.FHPanelAds.openPackageForm();
	Object.assign(page.byId('packageFormName'), { value: 'Month' });
	Object.assign(page.byId('packageFormPrice'), { value: '19,99' });
	Object.assign(page.byId('packageFormDays'), { value: '30' });
	page.byId('packageFormEnabled').checked = true;
	Object.entries(fields).forEach(([id, value]) => { page.byId(id).value = value; });
	return page;
}

test('a package is checked before it is sent, and the wrong field gets the focus', async () => {
	for (const [fields, message, focus] of [
		[{ packageFormPrice: 'ten' }, 'ads.err_price', 'packageFormPrice'],
		[{ packageFormPrice: '' }, 'ads.err_price', 'packageFormPrice'],
		[{ packageFormDays: '0' }, 'ads.err_days', 'packageFormDays'],
		[{ packageFormDays: '' }, 'ads.err_days', 'packageFormDays'],
		[{ packageFormDays: '1.5' }, 'ads.err_days', 'packageFormDays']
	]) {
		const page = await packageForm(fields);
		await page.window.FHPanelAds.savePackageForm();
		assert.deepEqual(page.notes.pop(), [message, 'error'], JSON.stringify(fields));
		assert.equal(page.document.activeElement.id, focus);
		assert.deepEqual(page.sent('admin_ad_package_save'), []);
	}
	const page = await packageForm();
	assert.deepEqual(page.byId('packageFormCurrency').options.map(option => option.value), ['PLN', 'EUR', 'CZK']);
	assert.equal(page.byId('packageFormCurrency').value, 'EUR', 'the currency of the checkout comes first');
	await page.window.FHPanelAds.savePackageForm();
	const sent = page.sent('admin_ad_package_save')[0].body;
	assert.deepEqual([sent.amount_minor, sent.duration_days, sent.currency], [1999, 30, 'EUR']);
});

test('a ticked place without a surcharge is not saved as free', async () => {
	const page = await packageForm();
	const box = page.$('.pkg-addon-check');
	box.checked = true;
	const price = box.closest('.myad-addon-row').querySelector('.pkg-addon-price');
	await page.window.FHPanelAds.savePackageForm();
	assert.deepEqual(page.notes.pop(), ['ads.err_surcharge', 'error']);
	price.value = '0';
	await page.window.FHPanelAds.savePackageForm();
	assert.deepEqual(page.sent('admin_ad_package_save')[0].body.addon_zones, { dl_top: 0 });
});

test('settings: a single changed dimension keeps the other one, an empty limit is refused', async () => {
	const row = (zone, w, h) => `<div class="ads-zone-row"><input type="checkbox" class="ads-zone-check" value="${zone}" checked>
		<input class="ads-zone-w" data-zone="${zone}" placeholder="960" value="${w}"><input class="ads-zone-h" data-zone="${zone}" placeholder="120" value="${h}"></div>`;
	const page = load({
		tab: 'settings',
		html: `<div id="adsZonesList">${row('home_top', '', '200')}${row('dl_top', '', '')}</div>`,
		api: { admin_ads_settings: { success: true, settings: {} } }
	});
	page.byId('adsMaxBannerUnit').value = 'MB';
	page.byId('adsMaxBanner').value = '';
	await page.window.FHPanelAds.saveAdsSettings();
	assert.deepEqual(page.notes.pop(), ['panel.ads.err_banner_cap', 'error']);
	assert.equal(page.document.activeElement.id, 'adsMaxBanner');
	assert.deepEqual(page.calls, []);

	page.byId('adsMaxBanner').value = '1,5';
	page.byId('adsMaxDrafts').value = '3';
	page.byId('adsDraftDays').value = '30';
	await page.window.FHPanelAds.saveAdsSettings();
	const sent = page.calls.find(call => call.method === 'POST').body;
	assert.equal(sent.ads_zone_dims, '{"home_top":[960,200]}');
	assert.equal(sent.ads_max_banner_kb, '1536');
	assert.deepEqual([sent.ads_max_drafts, sent.ads_draft_days], ['3', '30']);
});

