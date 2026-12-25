'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

function load(file, elements = {}) {
	const waiting = [];
	const page = loadPanelModule(['ui.js', file], {
		elements,
		api: new Proxy({}, { has: () => true, getOwnPropertyDescriptor: () => ({ configurable: true, enumerable: true, value: null }), get: () => () => new Promise(resolve => waiting.push(resolve)) })
	});
	const posts = () => page.calls.filter(call => call.method === 'POST');
	return Object.assign(page, { posts, settle: answer => waiting.splice(0).forEach(resolve => resolve(answer)) });
}

for (const [file, module, action, fields, expected] of [
	['panel-premium.js', 'FHPanelPremium', 'grantPlan', { pgPlan: '3', pgDays: '' }, 'admin_plan_grant'],
	['panel-plans.js', 'FHPanelPlans', 'savePlan', {}, 'admin_plan_save'],
	['panel-plans.js', 'FHPanelPlans', 'savePromoForm', { promoFormScope: 'all', promoFormPercent: '10' }, 'admin_promo_code_save'],
	['panel-ads.js', 'FHPanelAds', 'saveAdForm', {}, 'admin_ad_save'],
	['panel-ads.js', 'FHPanelAds', 'savePackageForm', { packageFormPrice: '10', packageFormDays: '30' }, 'admin_ad_package_save'],
	['panel-myads.js', 'FHPanelMyAds', 'saveMyAdForm', { myAdFormId: '5', myAdFormName: 'Spring sale' }, 'my_ad_save'],
	['panel-groups.js', 'FHPanelGroups', 'saveGroup', { grpName: 'Premium' }, 'admin_group_save'],
	['panel-moderation.js', 'FHPanelModeration', 'executeAddBan', { banTypeInput: 'ip', banValueInput: '203.0.113.7' }, 'admin_ban_ip']
]) {
	test(`${module}.${action}: a double click sends one request`, async () => {
		const { window, posts, settle, flush } = load(file, fields);
		window[module][action]();
		window[module][action]();
		await flush();
		assert.deepEqual(posts().map(call => call.action), [expected]);

		settle({ success: false, error: 'nope' });
		await flush();
		window[module][action]();
		await flush();
		assert.equal(posts().length, 2, 'once the first request settled the action works again');
	});
}

test('an IP ban takes IPv4, IPv6 and an IPv6 /64 network, and nothing else', async () => {
	const tries = {
		'203.0.113.7': true, '2001:db8::1': true, '2001:db8:1:2::/64': true, '::ffff:203.0.113.7': true,
		'2001:db8::zz': false, '999.1.1.1': false, '2001:db8::/48': false, '1.2.3.4/64': false, 'not an address': false
	};
	for (const [value, accepted] of Object.entries(tries)) {
		const { window, posts, flush } = load('panel-moderation.js', { banTypeInput: 'ip', banValueInput: value });
		window.FHPanelModeration.executeAddBan();
		await flush();
		assert.equal(posts().length, accepted ? 1 : 0, value);
		if (accepted) assert.equal(posts()[0].body.value, value);
	}
});
