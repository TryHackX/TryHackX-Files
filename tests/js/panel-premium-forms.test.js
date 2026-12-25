'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile } = require('./support/page');

const checkout = { ready: true, test: false, currency: 'PLN', currencies: ['PLN', 'EUR'] };
const plan = (extra = {}) => Object.assign({ id: 3, name: 'Pro', group_id: 5, group_name: 'Pro', price: '19 zł', period: '/ month', duration_days: 30, checkout_type: 'builtin', enabled: 1, amount_minor: 1900, currency: 'PLN', kind: 'paid' }, extra);
const groups = [{ id: 1, name: 'Free', sellable: false }, { id: 5, name: 'Pro', sellable: true }];

function load(options = {}) {
	const page = loadPanelModule(['panel-premium.js', 'panel-plans.js'], Object.assign({ tab: 'settings' }, options, {
		html: `<table><tbody id="plansBody"></tbody><tbody id="premPaymentsBody"></tbody></table><div id="premTestMode" hidden></div><select id="planCurrency"></select><select id="planGroup"></select>${options.html || ''}`,
		api: Object.assign({ admin_plans: { success: true, plans: [plan()], groups, checkout: Object.assign({}, checkout, options.checkout) } }, options.api)
	}));
	page.window.FHPanelDocs = { renderMarkdown: text => text };
	page.premium = Object.assign({}, page.window.FHPanelMyPremium, page.window.FHPanelPremium, page.window.FHPanelPlans);
	return page;
}

async function form(id = 3, options = {}) {
	const page = load(options);
	await page.premium.loadPlans();
	page.premium.openPlanForm(id);
	return page;
}

test('the plan list says what the built-in checkout charges, not only the text on the card', async () => {
	const page = load({ api: { admin_plans: { success: true, groups, checkout, plans: [plan(), plan({ id: 4, checkout_type: 'link' }), plan({ id: 5, kind: 'free' })] } } });
	await page.premium.loadPlans();
	const cells = page.byId('plansBody').children.map(row => row.children[2].textContent);
	assert.match(cells[0], /panel\.prem\.charges \{"amount":"19\.00 PLN"\}/);
	assert.doesNotMatch(cells[1], /charges/);
	assert.doesNotMatch(cells[2], /charges/);
	assert.equal(page.byId('premTestMode').hidden, true);

	const testing = load({ checkout: { test: true } });
	await testing.premium.loadPlans();
	assert.equal(testing.byId('premTestMode').hidden, false, 'a checkout that takes no real money says so');
});

test('an amount is typed as money and sent in the smallest unit', async () => {
	const page = await form();
	assert.equal(page.byId('planAmount').value, '19.00');
	for (const [typed, minor] of [['19,99', 1999], ['20', 2000], ['1 250.5', 125050], ['', 0], ['0.29', 29]]) {
		page.byId('planAmount').value = typed;
		page.premium.onPlanAmountInput();
		await page.premium.savePlan();
		assert.equal(page.sent('admin_plan_save').pop().body.amount_minor, minor, typed);
	}
	const before = page.sent('admin_plan_save').length;
	for (const wrong of ['19.999', 'nineteen', '-5', '1,2,3']) {
		page.byId('planAmount').value = wrong;
		page.premium.onPlanAmountInput();
		assert.equal(page.byId('planAmountPreview').textContent, 'panel.prem.amount_bad');
		await page.premium.savePlan();
		assert.deepEqual(page.notes.pop(), ['panel.prem.amount_bad', 'error'], wrong);
	}
	assert.equal(page.sent('admin_plan_save').length, before);
});

test('a plan in another currency than the checkout is pointed out', async () => {
	const page = await form();
	const warning = page.byId('planCurrencyWarning');
	assert.deepEqual(page.byId('planCurrency').options.map(option => option.value), ['PLN', 'EUR']);
	assert.equal(warning.hidden, true);
	page.byId('planCurrency').value = 'EUR';
	page.premium.onPlanAmountInput();
	assert.equal(warning.hidden, false);
	page.byId('planCheckoutType').value = 'link';
	page.premium.onPlanAmountInput();
	assert.equal(warning.hidden, true, 'a link leads to another shop with its own currency');

	const old = await form(3, { api: { admin_plans: { success: true, groups, checkout, plans: [plan({ currency: 'HUF' })] } } });
	assert.equal(old.byId('planCurrency').value, 'HUF', 'a saved currency outside the list is kept');
});

test('a paid plan offers only groups that can be sold', async () => {
	const page = await form();
	const names = () => page.byId('planGroup').options.map(option => option.textContent);
	assert.deepEqual(names(), ['panel.prem.no_group', 'Pro']);
	page.byId('planKind').value = 'free';
	page.premium.onPlanKindChange();
	assert.deepEqual(names(), ['panel.prem.no_group', 'Free', 'Pro']);

	const old = await form(3, { api: { admin_plans: { success: true, groups, checkout, plans: [plan({ group_id: 1 })] } } });
	assert.deepEqual(old.byId('planGroup').options.map(option => option.textContent), ['panel.prem.no_group', 'Free', 'Pro'], 'the group a plan already uses stays visible');
});

test('a switched on plan the server refuses goes back, with the reason', async () => {
	const page = load({ api: { admin_plan_save: { success: false, error: 'Needs an amount' }, admin_plan_delete: { success: true, result: 'disabled', message: 'Only switched off' } } });
	await page.premium.loadPlans();
	await page.premium.togglePlanEnabled(3, true);
	assert.deepEqual(page.notes, [['Needs an amount', 'error']]);
	assert.equal(page.sent('admin_plans').length, 2);

	page.premium.askDeletePlan(3, 'Pro');
	await page.confirms[0][2]();
	assert.deepEqual(page.notes.pop(), ['Only switched off', 'info']);
});

const plugin = (extra = {}) => Object.assign({
	id: 'p24', name: 'Przelewy24', icon: 'fa-credit-card', methods: 'BLIK', notes: '', docs: '', testable: true, serverSide: true, active: true, testMode: true,
	fields: [
		{ key: 'merchant_id', label: 'Merchant', type: 'text', value: '123', saved: true },
		{ key: 'crc', label: 'CRC', type: 'secret', value: '', saved: true },
		{ key: 'environment', label: 'Environment', type: 'select', options: ['sandbox', 'production'], value: 'sandbox', saved: true }
	]
}, extra);

test('a saved key is never sent to the browser, an empty field keeps it, and it can be removed', async () => {
	const page = load({ html: '<div id="pluginGrid"></div><div id="pluginFields"></div>', api: { admin_payment_plugins: { success: true, plugins: [plugin()] }, admin_payment_plugin_save: { success: true } } });
	await page.premium.loadPaymentPlugins();
	assert.match(page.byId('pluginGrid').textContent, /panel\.plug\.ready/);
	assert.match(page.byId('pluginGrid').textContent, /panel\.plug\.env_sandbox/);
	page.premium.openPlugin('p24');
	const secret = page.$('.plugin-secret input');
	assert.equal(secret.value, '');
	assert.equal(secret.type, 'password');
	assert.match(page.byId('pluginFields').textContent, /panel\.plug\.secret_saved/);
	assert.deepEqual(page.$$('#pluginFields select option').map(option => option.textContent), ['panel.plug.env_sandbox', 'panel.plug.env_production']);

	page.$('[data-field="environment"]').value = 'production';
	await page.premium.savePlugin(false);
	assert.deepEqual(page.sent('admin_payment_plugin_save')[0].body.values, { merchant_id: '123', crc: '', environment: 'production' });

	page.premium.clearPluginSecret('crc');
	assert.match(page.confirms[0][1], /"name":"CRC"/);
	await page.confirms[0][2]();
	const sent = page.sent('admin_payment_plugin_save')[1].body;
	assert.deepEqual([sent.values, sent.clear], [{}, ['crc']]);

	const empty = load({ html: '<div id="pluginGrid"></div>', api: { admin_payment_plugins: { success: true, plugins: [plugin({ active: false, fields: plugin().fields.map(field => Object.assign({}, field, { saved: false })) })] } } });
	await empty.premium.loadPaymentPlugins();
	assert.match(empty.byId('pluginGrid').textContent, /panel\.plug\.todo \{"n":3\}/);
	assert.doesNotMatch(empty.byId('pluginGrid').textContent, /env_sandbox/, 'the test mode of an unused provider is nobody\'s business');
});

const order = (extra = {}) => Object.assign({ id: 1, username: 'ania', email: 'a@example.org', plan_name: 'Pro', kind: 'purchase', status: 'COMPLETED', amount_minor: 1900, currency: 'PLN', provider: 'p24', ext_order_id: 'fh-1', provider_order_id: '', created_at: 1700000000, refundable: true, stuck: false, stuck_text: '', is_test: 0 }, extra);

async function payments(list, options = {}) {
	const page = load(Object.assign({ tab: 'moderate', perms: ['premium.refunds'] }, options, { api: Object.assign({ premium_payments: { success: true, payments: list, total: list.length } }, options.api) }));
	await page.premium.loadPremiumPayments();
	page.rows = page.byId('premPaymentsBody').children;
	return page;
}

test('an order that needs attention says why and can be tried again', async () => {
	const page = await payments([
		order({ status: 'COMPLETED', stuck: true, stuck_text: 'The plan is gone', refundable: true }),
		order({ ext_order_id: 'fh-2', status: 'REFUNDED', refundable: false, is_test: 1 }),
		order({ ext_order_id: 'fh-3', kind: 'ad_purchase', plan_name: 'Month', ad_name: 'Shop', username: null })
	], { api: { admin_premium_retry: { success: true, message: 'Delivered' } } });
	const [stuck, refunded, ad] = page.rows;
	assert.match(stuck.textContent, /The plan is gone/);
	assert.match(stuck.innerHTML, /retryPremiumOrder\('fh-1'\)/);
	assert.match(stuck.innerHTML, /askPremiumRefund\('fh-1'\)/);
	assert.doesNotMatch(refunded.innerHTML, /retryPremiumOrder|askPremiumRefund/);
	assert.match(refunded.textContent, /panel\.prem\.test_order/);
	assert.match(ad.textContent, /panel\.prem\.kind_ad/);
	assert.match(ad.textContent, /Shop/);
	assert.match(ad.textContent, /panel\.coll\.owner_deleted/);
	await page.premium.retryPremiumOrder('fh-1');
	assert.deepEqual(page.notes, [['Delivered', 'success']]);

	const reader = await payments([order({ stuck: true })], { perms: [] });
	assert.doesNotMatch(reader.rows[0].innerHTML, /retryPremiumOrder|askPremiumRefund/);
});

test('a refund says what the buyer loses before anything is sent', async () => {
	const answers = [
		[{ success: true }, 'panel.ads.refund_ok', 'success'],
		[{ success: true, pending: true }, 'panel.ads.refund_pending', 'success'],
		[{ success: true, unanswered: true }, 'panel.ads.refund_unanswered', 'info'],
		[{ success: false, error: 'Refused' }, 'Refused', 'error']
	];
	const page = await payments([order()], { api: {
		premium_refund_preview: { success: true, amount: '19,00 PLN', provider: 'Przelewy24', effect: 'The plan ends today.' },
		admin_premium_refund: answers.map(([answer]) => answer)
	} });
	for (const [, text, tone] of answers) {
		await page.premium.askPremiumRefund('fh-1');
		const question = page.confirms.pop();
		assert.match(question[1], /"amount":"19,00 PLN","provider":"Przelewy24"\} The plan ends today\./);
		assert.deepEqual(Array.from(question[3].names), ['ania, a@example.org', 'Pro']);
		await question[2]();
		assert.deepEqual(page.notes.pop(), [text, tone]);
	}
	const gone = await payments([order()], { api: { premium_refund_preview: { success: false, error: 'Already refunded' } } });
	await gone.premium.askPremiumRefund('fh-1');
	assert.deepEqual(gone.confirms, []);
	assert.deepEqual(gone.notes, [['Already refunded', 'error']]);
});

test('a bulk grant counts the people who would lose another plan', async () => {
	const page = load({ tab: 'moderate', api: { premium_bulk_preview: { success: true, nonce: 'n', count: 4, plan: 'Pro', days: 30, others: 2 } } });
	await page.premium.previewBulkPlanGrant();
	assert.match(page.byId('bulkPreview').textContent, /bulk_others_skipped \{"n":2\}/);
	assert.equal(page.sent('premium_bulk_preview')[0].body.include_others, false);
	page.byId('bulkOthers').checked = true;
	await page.premium.previewBulkPlanGrant();
	assert.match(page.byId('bulkPreview').textContent, /bulk_others_lose \{"n":2\}/);
	assert.equal(page.sent('premium_bulk_preview')[1].body.include_others, true);
});

test('granting a plan starts from an empty choice and offers only plans that can be granted', async () => {
	const html = '<div id="planGrantModal"></div><b id="pgUserName"></b><div id="planGrantMessage"></div><select id="pgPlan"></select><input id="pgDays"><small id="pgDaysHint"></small><input type="checkbox" id="pgNotify">';
	const grantable = [{ id: 3, name: 'Pro', duration_days: 30 }, { id: 8, name: 'Free', duration_days: 0 }];
	const page = load({ html, tab: 'users', api: { admin_plans: { success: true, plans: [plan({ kind: 'guest' })], grantable, groups, checkout }, admin_plan_grant: { success: true } } });
	page.window.FHPanelUsers = { refreshCurrentPage() {} };
	await page.premium.openPlanGrant(9, 'ania');
	assert.deepEqual(page.byId('pgPlan').children.map(option => option.textContent), ['panel.prem.grant_choose', 'Pro', 'Free']);
	assert.equal(page.byId('pgDaysHint').textContent, '');
	await page.premium.grantPlan();
	assert.deepEqual(page.sent('admin_plan_grant'), []);
	assert.deepEqual(page.notes.pop(), ['panel.prem.grant_pick', 'error']);
	page.byId('pgPlan').value = '3';
	page.premium.onGrantPlanChange();
	assert.match(page.byId('pgDaysHint').textContent, /time\.days_many.*30/);
	await page.premium.grantPlan();
	assert.equal(page.sent('admin_plan_grant')[0].body.plan_id, 3);

	const none = load({ html, tab: 'users', api: { admin_plans: new TypeError('Failed to fetch') } });
	await none.premium.openPlanGrant(9, 'ania');
	assert.deepEqual([none.opened, none.notes], [[], [['panel.prem.no_plans', 'error']]]);
});

const GRANT = '<div id="planGrantModal"></div><b id="pgUserName"></b><div id="planGrantMessage"></div><select id="pgPlan"></select><input id="pgDays"><small id="pgDaysHint"></small><input type="checkbox" id="pgNotify"><button id="pgRevoke"></button>';

test('taking a plan away asks first, with the name, the plan and its end, and goes out once', async () => {
	const until = Math.floor(Date.now() / 1000) + 10 * 86400;
	const page = load({ html: GRANT, tab: 'users', api: { admin_plans: { success: true, plans: [plan()], grantable: [{ id: 3, name: 'Pro', duration_days: 30 }], groups, checkout }, admin_plan_grant: { success: true } } });
	page.window.FHPanelUsers = { refreshCurrentPage() {} };
	page.window.FHPanelState = { getUsers: () => [{ id: 9, group_name: 'Premium', group_expires_at: until }, { id: 10, group_name: null }] };
	await page.premium.openPlanGrant(9, 'ania');
	assert.equal(page.byId('pgRevoke').hidden, false);
	page.byId('pgNotify').checked = false;
	page.premium.revokePlan();
	const [, question, run, options] = page.confirms.at(-1);
	assert.match(question, /panel\.prem\.revoke_q \{"name":"ania"\}/);
	assert.equal(options.names[0], 'Premium');
	assert.match(options.names[1], /panel\.prem\.active_until .*"n":10/);
	assert.deepEqual(page.sent('admin_plan_grant'), []);
	await Promise.all([run(), run()]);
	assert.deepEqual(page.sent('admin_plan_grant').map(call => call.body), [{ user_id: 9, revoke: true, notify: false }]);

	await page.premium.openPlanGrant(10, 'zwykly');
	assert.equal(page.byId('pgRevoke').hidden, true, 'nothing to take away');
});

test('a preview is worth something only until the first change or a failed attempt', async () => {
	const template = readFile('src/includes/panel/modals_premium.php');
	for (const id of ['bulkSource', 'bulkGroup', 'bulkBoughtPlan', 'bulkFrom', 'bulkTo', 'bulkTargetPlan', 'bulkDays', 'bulkOthers', 'bulkNotify']) {
		assert.match(template, new RegExp(`id="${id}"[^>]*data-fh-(?:change|input)="updateBulkSourceFields\\(\\)"`), id);
	}
	const page = load({ tab: 'moderate', api: {
		premium_bulk_preview: { success: true, nonce: 'n', count: 4, plan: 'Pro', days: 30 },
		premium_bulk_execute: [{ success: false, error: 'The preview has expired.' }, new TypeError('Failed to fetch')]
	} });
	const ready = () => !page.byId('bulkExecuteBtn').hidden && !page.byId('bulkPreview').hidden;
	await page.premium.previewBulkPlanGrant();
	assert.equal(ready(), true);
	page.premium.updateBulkSourceFields();
	assert.equal(ready(), false);
	await page.premium.executeBulkPlanGrant();
	assert.deepEqual(page.sent('premium_bulk_execute'), []);
	for (const reason of ['The preview has expired.', 'common.connection_error']) {
		await page.premium.previewBulkPlanGrant();
		await page.premium.executeBulkPlanGrant();
		assert.equal(ready(), false);
		assert.deepEqual(page.notes.pop(), [reason + ' panel.prem.bulk_again', 'error']);
	}
	assert.equal(page.sent('premium_bulk_execute').length, 2);
});
