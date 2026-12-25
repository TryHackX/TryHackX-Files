'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile, readScript } = require('./support/page');

const source = readScript('panel-premium.js') + readScript('panel-plans.js') + readScript('panel-my-premium.js');
const cssSource = readFile('public/assets/css/panel-premium.css');
const load = (options = {}) => loadPanelModule(['panel-premium.js', 'panel-plans.js'], Object.assign({ tab: 'settings', loose: false }, options));

const LOADERS = {
	FHPanelPlans: ['loadPlans', 'loadPaymentPlugins', 'loadPromoCodes'],
	FHPanelPremium: ['loadPremiumOverview', 'loadPremiumPayments', 'loadPremiumSubscribers'],
	FHPanelMyPremium: ['loadMyPremium']
};

test('each premium module exposes a frozen API of its own screens', () => {
	const { window } = load();
	for (const [module, loaders] of Object.entries(LOADERS)) {
		assert.equal(Object.isFrozen(window[module]), true, module);
		for (const loader of loaders) assert.equal(typeof window[module][loader], 'function', loader);
	}
	assert.equal(typeof window.FHPanelPremium.openPlanGrant, 'function');
	assert.equal(window.FHPanelPremium.savePlan, undefined);
});

test('buttons drawn by the premium and advertising screens find their functions', () => {
	const { window } = loadPanelModule(['panel-premium.js', 'panel-plans.js', 'panel-ads.js', 'panel-myads.js', 'panel.js'], { tab: 'user' });
	for (const module of ['FHPanelPlans', 'FHPanelPremium', 'FHPanelAds', 'FHPanelMyAds']) {
		for (const [name, action] of Object.entries(window[module])) assert.equal(window.FHPanelActions[name], action, name);
	}
	for (const name of ['adCropApply', 'adCropCancel', 'adCropCenter', 'adCropClear', 'adUploaderRecrop']) {
		assert.equal(typeof window.FHPanelActions[name], 'function', name);
	}
});

test('premium loaders are no-ops when their server-rendered panels are absent', async () => {
	const { window, calls } = load();
	for (const [module, loaders] of Object.entries(LOADERS)) for (const loader of loaders) await window[module][loader]();
	assert.deepEqual(calls, []);
});

test('premium templates use declarative event attributes', () => {
	assert.match(source, /data-fh-click="openPlanForm\(/);
	assert.match(source, /data-fh-change="togglePlanEnabled\(/);
	assert.doesNotMatch(source, /\son(?:click|change|input|submit|load)\s*=/i);
});

test('payment provider flags share a wrapping header and are not absolutely stacked', () => {
	assert.match(source, /class="plugin-card-top"/);
	assert.match(source, /class="plugin-flags"/);
	const flagRule = cssSource.match(/\.plugin-flag\s*\{([^}]*)\}/);
	assert.ok(flagRule);
	assert.match(flagRule[1], /display:\s*inline-flex/);
	assert.doesNotMatch(flagRule[1], /position:\s*absolute/);
});

test('refreshing the plans leaves an unsaved introduction alone', async () => {
	const { window, byId, calls } = load({
		html: '<div id="premiumSettings"><textarea id="premIntro">stored</textarea></div><table><tbody id="plansBody"></tbody></table>',
		api: { admin_plans: { success: true, plans: [], groups: [], settings: { premium_intro: 'stored' } } }
	});
	byId('premIntro').value = 'being written';
	await window.FHPanelPlans.loadPlans();
	assert.equal(calls.length, 1);
	assert.equal(byId('premIntro').value, 'being written');
});
