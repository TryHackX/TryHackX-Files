'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const js = name => read('public/assets/js/' + name);

function functionBody(source, name) {
	const at = source.search(new RegExp('(?:async\\s+)?function\\s+' + name + '\\s*\\('));
	assert.ok(at >= 0, name + ' not found');
	const open = source.indexOf('{', at);
	let depth = 0;
	for (let i = open; i < source.length; i += 1) {
		if (source[i] === '{') depth += 1;
		else if (source[i] === '}' && --depth === 0) return source.slice(open, i + 1);
	}
	throw new Error('unbalanced ' + name);
}

test('create/submit handlers run through FHUi.singleFlight so a double click cannot repeat them', () => {
	for (const [file, fn] of [
		['panel-collections.js', 'submitCreateCollection'],
		['panel-users.js', 'createUser'],
		['panel-account-tools.js', 'submitCreateApiKey'],
		['panel-account-tools.js', 'submitCreateWebhook'],
		['download.js', 'doDownload'],
		['download.js', 'submitReport'],
		['upload-collection.js', 'submitCollection'],
		['upload-password.js', 'submitPassword'],
		['panel-premium.js', 'grantPlan'],
		['panel-plans.js', 'savePlan'],
		['panel-plans.js', 'savePromoForm'],
		['panel-ads.js', 'saveAdForm'],
		['panel-ads.js', 'savePackageForm'],
		['panel-myads.js', 'saveMyAdForm'],
		['panel-groups.js', 'saveGroup'],
		['panel-moderation.js', 'executeAddBan']
	]) {
		assert.match(functionBody(js(file), fn), /singleFlight\(/, file + ' ' + fn);
	}
});

test('clipboard writes report their real outcome', () => {
	for (const file of fs.readdirSync(path.join(root, 'public/assets/js')).filter(name => /^(panel|index|upload|download)/.test(name))) {
		assert.doesNotMatch(
			js(file),
			/navigator\.clipboard\.writeText\(/,
			file + ' calls the clipboard directly; use FHUtil.copyText and look at its result'
		);
	}
	assert.match(functionBody(js('upload-collection.js'), 'showCreated'), /copyText\(url\)\.then\(copied =>/);
	assert.match(functionBody(js('panel-collections.js'), 'showCreatedCollection'), /copyText\(url\)\.then\(copied =>/);
});

test('the public pages load captcha.js once, before the scripts that use it', () => {
	const download = read('public/download.php');
	const own = download.indexOf('/assets/js/download.js');
	assert.ok(download.indexOf('/assets/js/util.js') > 0 && download.indexOf('/assets/js/util.js') < own, 'util.js (the copy helper) comes first');
	assert.ok(download.indexOf('auth_scripts.php') > 0 && download.indexOf('auth_scripts.php') < own, 'auth_scripts.php brings captcha.js before download.js');
	for (const page of ['public/download.php', 'public/index.php']) {
		assert.doesNotMatch(read(page), /assets\/js\/captcha\.js/, page + ' loads captcha.js a second time');
	}
	assert.match(read('src/includes/auth_scripts.php'), /assets\/js\/captcha\.js/);
});

test('the banner crop frees its object URLs and says so when an image cannot be read', () => {
	const source = js('panel-ads-common.js');
	assert.match(source, /probe\.onerror\s*=/);
	assert.match(source, /t\('panel\.ads\.crop_bad'\)/);
	assert.ok((source.match(/revokeObjectURL/g) || []).length >= 3, 'object URLs must be revoked on apply, cancel, error and clear');
});

test('sortable table headers can be reached and operated from the keyboard', () => {
	const source = js('panel-table-sort.js');
	assert.match(source, /setAttribute\('tabindex', '0'\)/);
	assert.match(source, /event\.key !== 'Enter' && event\.key !== ' '/);
});

test('user-visible strings in the scripts come from the dictionary, not from literals', () => {
	assert.doesNotMatch(js('auth.js'), /[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/, 'auth.js still carries a Polish literal');
	for (const file of ['index.js', 'upload-results.js', 'download.js', 'panel-account-tools.js']) {
		assert.doesNotMatch(js(file), /\.alt\s*=\s*'[^']/, file + ' hard-codes an alt text');
	}
});

test('colours come from the theme tokens, so the light palette applies to them too', () => {
	const hardCoded = /#(?:f59e0b|ff6b6b|ff4444|22c55e|8b5cf6)\b/i;
	for (const file of fs.readdirSync(path.join(root, 'public/assets/js')).filter(name => name.endsWith('.js'))) {
		assert.doesNotMatch(js(file), hardCoded, file);
	}
	assert.doesNotMatch(read('public/download.php'), /\scolor="#|!important/);
	assert.doesNotMatch(read('src/includes/panel/views_dashboard.php'), hardCoded);
	assert.match(read('public/assets/css/base.css'), /--accent-2: #8b5cf6;/);
});

test('the captcha widget follows the page theme', () => {
	assert.match(js('captcha.js'), /classList\.contains\('light'\)/);
	assert.doesNotMatch(js('captcha.js'), /theme:\s*options\.theme\s*\|\|\s*'dark'/);
});
