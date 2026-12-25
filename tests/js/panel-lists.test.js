'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, panelScripts, templateHtml, readFile, flush } = require('./support/page');

const button = id => `<button class="collect-slide" id="${id}"><span class="collect-slide-label"></span><span class="collect-count">0</span></button>`;
const view = name => {
	const source = readFile(`src/includes/panel/${name}.php`).replace(/<\?=(?:(?!\?>)[\s\S])*?\$selectionButton\('([^']+)'(?:(?!\?>)[\s\S])*\?>/g, (_all, id) => button(id));
	return source.replace(/<\?(?:php|=)[\s\S]*?(?:\?>|$)/g, '');
};
const CONFIRM = '<div class="modal-bg" id="confirmModal"><i id="confirmIcon"></i><h3 id="confirmTitle"></h3><p id="confirmMessage"></p><ul id="confirmNames" hidden></ul><button id="confirmBtn"></button></div>';
const OFFLINE = new TypeError('Failed to fetch');
const file = (id, extra = {}) => Object.assign({ id, name: id + '.txt', size: 10, downloads: 0, uploadedAt: 1000, mime: 'text/plain' }, extra);
const several = (n, from = 1) => Array.from({ length: n }, (_, i) => file('f' + (from + i)));

async function open(tab, api, { html = '', search = '', href, seed, config } = {}) {
	const defaults = { user_files: { success: true, files: [] }, user_collections: { success: true, collections: [] }, list: { success: true, files: [], total: 0 }, admin_collections: { success: true, collections: [], total: 0 } };
	const page = loadPanelModule(['panel-files.js', 'panel.js'], {
		tab, loose: false, seed, href, config, html: view({ files: 'views_files', myfiles: 'views_myfiles' }[tab]) + CONFIRM + html, api: Object.assign(defaults, api),
		elements: search ? { search } : {}
	});
	page.$$('.collect-slide').forEach(item => { item.querySelector('.collect-slide-label').textContent = item.id; });
	page.toasts = [];
	page.offers = [];
	page.window.FHUi.toast = (text, options) => { page.toasts.push([text, options && options.type]); page.offers.push(options && options.action); };
	await page.flush();
	page.actions = page.window.FHPanelActions;
	page.rows = body => page.byId(body).querySelectorAll('[data-pick]').map(box => box.dataset.pick);
	page.count = id => (page.byId(id).classList.contains('is-shown') ? Number(page.byId(id).querySelector('.collect-count').textContent) : 0);
	page.label = id => page.byId(id).querySelector('.collect-slide-label').textContent;
	page.confirm = async () => { page.actions.confirmAction(); await page.flush(); };
	page.press = selector => page.$(selector).click();
	page.search = (id, text) => { page.type(id, text); return page.timers.advance(400); };
	return page;
}

const allGone = call => ({ success: true, deleted: call.body.ids, refused: [] });

test('the box in the heading ticks the page on screen; everything that matches is a separate button', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(70) } });
	page.press('#myFilesSelectAll');
	assert.equal(page.count('deleteMyFilesBtn'), 20);
	assert.deepEqual([page.count('pickAllMyFiles'), page.label('pickAllMyFiles')], [70, 'panel.pick.all']);

	page.press('#pickAllMyFiles');
	await page.flush();
	assert.equal(page.count('deleteMyFilesBtn'), 70);
	assert.deepEqual([page.count('pickAllMyFiles'), page.label('pickAllMyFiles')], [70, 'panel.pick.none']);
	page.press('#pickAllMyFiles');
	assert.equal(page.count('deleteMyFilesBtn'), 0);
	assert.equal(page.count('pickAllMyFiles'), 0);
	assert.equal(page.byId('myFilesSelectAll').checked, false);
});

test('some of the page ticked shows as "some" in the heading, and pages keep what was ticked on them', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(25) } });
	page.tick('f1');
	assert.deepEqual([page.byId('myFilesSelectAll').checked, page.byId('myFilesSelectAll').indeterminate], [false, true]);
	page.actions.goMyPage(2);
	assert.equal(page.count('deleteMyFilesBtn'), 1);
	page.press('#myFilesSelectAll');
	assert.equal(page.count('deleteMyFilesBtn'), 6);
	page.actions.goMyPage(1);
	assert.equal(page.$('[data-pick="f1"]').checked, true);
});

test('what search takes off the list is not ticked any more', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(30) } });
	page.press('#myFilesSelectAll');
	page.type('mySearch', 'nothing like that');
	assert.equal(page.count('deleteMyFilesBtn'), 0);
	assert.match(page.byId('myFilesBody').textContent, /panel\.files\.no_match/);
	page.actions.showAllMyFiles();
	await page.flush();
	assert.equal(page.rows('myFilesBody').length, 20);
	assert.equal(page.byId('mySearch').value, '');
});

test('in the list of all files another page keeps the ticks, another search or filter drops them', async () => {
	const page = await open('files', { list: call => ({ success: true, total: 40, files: several(20, (call.params.search ? 100 : 0) + (Number(call.params.page) - 1) * 20 + 1) }) });
	page.tick('f1', 'f2');
	await page.actions.goPage(2);
	assert.equal(page.count('bulkDeleteBtn'), 2);
	assert.equal(page.label('pickAllFiles'), 'panel.pick.none');
	await page.search('search', 'report');
	assert.equal(page.sent('list').at(-1).params.search, 'report');
	assert.equal(page.rows('filesBody')[0], 'f101');
	assert.deepEqual([page.count('bulkDeleteBtn'), page.count('pickAllFiles')], [0, 0]);
});

test('one list at a time: ticking a collection clears the ticked files, whose buttons read the same', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(3) }, user_collections: { success: true, collections: [{ id: 'c1', name: 'c1', fileCount: 1, totalSize: 1, downloads: 0 }] } });
	page.tick('f1', 'f2');
	page.tick('c1');
	assert.deepEqual([page.count('deleteMyFilesBtn'), page.count('deleteMyCollectionsBtn')], [0, 1]);
	assert.equal(page.$('[data-pick="f1"]').checked, false);
});

test('all pages of a server list are ticked with one question to the server', async () => {
	const page = await open('files', { list: call => (call.params.ids
		? { success: true, rows: several(45).map(({ id, name }) => ({ id, name })) }
		: { success: true, total: 45, files: several(20) }) });
	page.press('#selectAllFiles');
	page.press('#pickAllFiles');
	await page.flush();
	assert.equal(page.count('bulkDeleteBtn'), 45);
	page.actions.bulkDeleteFiles();
	assert.deepEqual(page.$$('#confirmNames li').map(line => line.textContent), ['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt', 'panel.pick.more_names {"n":40}']);
});

test('130 files go in one request, 450 in three with the progress on the button', async () => {
	const seen = [];
	const page = await open('myfiles', {
		user_files: [{ success: true, files: several(450) }, { success: true, files: [] }],
		delete_my_files: call => { seen.push(page.label('deleteMyFilesBtn')); return allGone(call); }
	});
	page.press('#myFilesSelectAll');
	page.press('#pickAllMyFiles');
	await page.flush();
	page.actions.bulkDeleteMyFiles();
	await page.confirm();
	await page.flush();
	assert.deepEqual(page.sent('delete_my_files').map(call => call.body.ids.length), [200, 200, 50]);
	assert.deepEqual(seen, [0, 200, 400].map(n => `panel.pick.progress {"n":${n},"total":450}`));
	assert.deepEqual(page.toasts, [['panel.files.bulk_deleted {"n":450}', 'success']]);
	assert.equal(page.label('deleteMyFilesBtn'), 'deleteMyFilesBtn', 'the button says again what it does');
	assert.equal(page.count('deleteMyFilesBtn'), 0);
});

test('with the trash on, the question says so and the message takes the files back', async () => {
	for (const [tab, days, name, restore] of [['myfiles', 7, 'delete_my_files', 'trash_restore'], ['files', 7, 'admin_delete_files', 'admin_trash_restore'], ['myfiles', 0, 'delete_my_files', '']]) {
		const lists = tab === 'files' ? 'list' : 'user_files';
		const page = await open(tab, {
			[lists]: { success: true, files: several(3), total: 3 }, [name]: allGone,
			[restore]: call => ({ success: true, restored: call.body.ids, refused: [], later: 0 })
		}, { config: { trashDays: days } });
		page.tick('f1', 'f3');
		page.actions[tab === 'files' ? 'bulkDeleteFiles' : 'bulkDeleteMyFiles']();
		assert.equal(page.byId('confirmMessage').textContent, 'panel.files.bulk_confirm {"n":2} ' + (days ? 'panel.pick.fate_trash {"n":7}' : 'panel.pick.fate_never'));
		await page.confirm();
		await page.flush();
		assert.deepEqual(page.toasts, [['panel.files.bulk_deleted {"n":2}', 'success']]);
		assert.equal(Boolean(page.offers[0]), days > 0);
		if (!days) continue;
		const before = page.sent(lists).length;
		page.offers[0].run();
		await page.flush();
		assert.deepEqual(page.sent(restore).map(call => call.body.ids), [['f1', 'f3']]);
		assert.deepEqual(page.toasts[1], ['panel.pick.restored {"n":2}', 'success']);
		assert.ok(page.sent(lists).length > before, 'the list is read again');
	}
});

test('a batch the server cut short goes on, and a second click meanwhile starts nothing', async () => {
	let release;
	const page = await open('myfiles', {
		user_files: { success: true, files: several(10) },
		delete_my_files: [() => new Promise(resolve => { release = () => resolve({ success: true, deleted: ['f1', 'f2'], refused: [] }); }), allGone]
	});
	page.press('#myFilesSelectAll');
	page.actions.bulkDeleteMyFiles();
	await page.confirm();
	page.actions.bulkDeleteMyFiles();
	await page.confirm();
	assert.equal(page.sent('delete_my_files').length, 1);
	assert.equal(page.byId('deleteMyFilesBtn').disabled, true);
	release();
	await page.flush();
	assert.deepEqual(page.sent('delete_my_files').map(call => call.body.ids.length), [10, 8]);
	assert.equal(page.byId('deleteMyFilesBtn').disabled, false);
});

test('a refusal names the file and the reason; a lost connection leaves the rest ticked', async () => {
	const page = await open('myfiles', {
		user_files: { success: true, files: several(5) },
		delete_my_files: [{ success: true, deleted: ['f1'], refused: [{ id: 'f2', error: 'No such file' }] }, OFFLINE]
	});
	page.tick('f1', 'f2', 'f3', 'f4');
	page.actions.bulkDeleteMyFiles();
	await page.confirm();
	await page.flush();
	assert.deepEqual(page.sent('delete_my_files').map(call => call.body.ids), [['f1', 'f2', 'f3', 'f4'], ['f3', 'f4']]);
	assert.deepEqual(page.toasts, [['panel.pick.partly {"n":1,"total":4} f2.txt: No such file common.connection_error', 'error']]);
	assert.equal(page.count('deleteMyFilesBtn'), 2);
});

test('a file deleted with its own button leaves the selection, and the page being read stays', async () => {
	let files = several(45);
	const page = await open('myfiles', { user_files: () => ({ success: true, files }), delete_my_files: call => { files = files.filter(item => !call.body.ids.includes(item.id)); return allGone(call); } });
	page.actions.goMyPage(3);
	page.tick('f41', 'f42');
	page.actions.bulkDeleteMyFiles();
	assert.equal(page.byId('confirmNames').hidden, false);
	page.actions.deleteMyFile('f41', 'f41.txt');
	assert.match(page.byId('confirmMessage').textContent, /f41\.txt/);
	assert.equal(page.byId('confirmNames').hidden, true);
	await page.confirm();
	await page.flush();
	assert.equal(page.count('deleteMyFilesBtn'), 1);
	assert.deepEqual(page.rows('myFilesBody'), ['f42', 'f43', 'f44', 'f45']);
	assert.equal(page.byId('confirmModal').classList.contains('show'), false);
	assert.deepEqual(page.timers.delays.filter(delay => delay > 500 && delay < 2000), [], 'no clock is left that could close another window');
});

test('emptying the last page shows the one before it, not "nothing here"', async () => {
	let total = 21;
	const page = await open('files', {
		list: call => { const from = (Number(call.params.page) - 1) * 20; return { success: true, total, files: several(total).slice(from, from + 20) }; },
		admin_delete_files: call => { total -= 1; return allGone(call); }
	});
	await page.actions.goPage(2);
	page.tick('f21');
	page.actions.bulkDeleteFiles();
	await page.confirm();
	await page.flush();
	assert.deepEqual(page.sent('list').map(call => call.params.page), ['1', '2', '2', '1']);
	assert.equal(page.rows('filesBody').length, 20);
});

test('a server that keeps answering with an empty page is asked again only once', async () => {
	const page = await open('files', { list: { success: true, total: 50, files: [] } });
	await page.actions.goPage(9);
	assert.deepEqual(page.sent('list').map(call => call.params.page), ['1', '9', '3']);
});

test('an unchanged list is not drawn again; after a failed refresh the rows come back by themselves', async () => {
	const answer = Object.assign({ success: true, files: several(3), total: 3 }, { __headers: { etag: '"v1"' } });
	const page = await open('files', { list: [answer, { __status: 304 }, OFFLINE, answer] });
	const row = page.$('#filesBody tr');
	page.window.FHPanelFiles.refreshAdmin();
	await page.flush();
	assert.equal(page.sent('list')[1].headers.get('If-None-Match'), '"v1"');
	assert.equal(page.$('#filesBody tr'), row);

	await page.actions.loadFiles(1);
	assert.match(page.byId('filesBody').textContent, /common\.connection_error.*common\.retry/);
	page.window.FHPanelFiles.refreshAdmin();
	await page.flush();
	assert.equal(page.sent('list')[3].headers.get('If-None-Match'), null, 'the tag of a list no longer on screen is forgotten');
	assert.equal(page.rows('filesBody').length, 3);
});

test('the tag of a refusal is not kept: the next refresh asks in full', async () => {
	const page = await open('files', { list: [Object.assign({ success: false, error: 'no' }, { __headers: { etag: '"refused"' } }), { success: true, files: several(2), total: 2 }] });
	page.window.FHPanelFiles.refreshAdmin();
	await page.flush();
	assert.equal(page.sent('list')[1].headers.get('If-None-Match'), null);
	assert.equal(page.rows('filesBody').length, 2);
});

test('a file behind a password shows its icon, not a picture the server would refuse', async () => {
	const picture = { mime: 'image/png', mimeType: 'image/png' };
	const files = [file('f1', picture), file('f2', Object.assign({ hasPassword: true }, picture))];
	const mine = await open('myfiles', { user_files: { success: true, files } });
	const all = await open('files', { list: { success: true, files, total: 2 } });
	assert.deepEqual([mine.$$('#myFilesBody img').length, all.$$('#filesBody img').length], [1, 1]);
});

test('a refresh in the background that fails leaves the rows and the ticks alone', async () => {
	const page = await open('files', { list: [{ success: true, files: several(3), total: 3 }, OFFLINE, { __status: 503, success: false, error: 'Maintenance' }], admin_collections: [{ success: true, total: 1, collections: [{ id: 'c1', name: 'Holiday', fileCount: 2, totalSize: 5, downloads: 0 }] }, OFFLINE, { success: false, error: 'no' }] });
	page.tick('f2');
	for (let i = 0; i < 2; i += 1) {
		page.window.FHPanelFiles.refreshAdmin();
		await page.flush();
	}
	assert.equal(page.rows('filesBody').length, 3);
	assert.equal(page.count('bulkDeleteBtn'), 1);
	assert.match(page.byId('adminCollectionsBody').textContent, /Holiday/);
});

test('"try again" loads the page that failed', async () => {
	const page = await open('files', { list: [{ success: true, files: several(20), total: 60 }, { success: false, error: 'Too many requests' }, { success: true, files: several(20, 41), total: 60 }] });
	await page.actions.goPage(3);
	const cell = page.$('#filesBody td');
	assert.equal(cell.getAttribute('role'), 'alert');
	assert.match(cell.textContent, /Too many requests/);
	cell.querySelector('button').click();
	await page.flush();
	assert.equal(page.sent('list').at(-1).params.page, '3');
	assert.deepEqual(page.rows('filesBody').slice(0, 2), ['f41', 'f42']);
});

test('a late answer never replaces a newer one, and nothing is asked quietly while somebody waits', async () => {
	const waiting = [];
	const page = await open('files', { list: [{ success: true, files: several(20), total: 60 }, call => new Promise(resolve => waiting.push([call.params.page, resolve]))] });
	page.window.FHPanelFiles.refreshAdmin();
	page.actions.goPage(3);
	await page.flush();
	page.window.FHPanelFiles.refreshAdmin();
	await page.flush();
	assert.deepEqual(waiting.map(([asked]) => asked), ['1', '3']);
	waiting[1][1]({ success: true, files: several(20, 41), total: 60 });
	await page.flush();
	waiting[0][1]({ success: true, files: several(20), total: 60 });
	await page.flush();
	assert.equal(page.rows('filesBody')[0], 'f41');
	assert.equal(page.$('#filesPagination [aria-current="page"]').textContent, '3');
});

test('the keyboard stays on the same button when changed rows are drawn', async () => {
	const page = await open('files', { list: [{ success: true, files: several(3), total: 3 }, { success: true, files: several(3).map(item => Object.assign(item, { downloads: 5 })), total: 3 }] });
	const wanted = `deleteFile('f2', '${'f2.txt'}')`;
	const find = () => page.$$('#filesBody button').find(item => item.getAttribute('data-fh-click') === wanted);
	const before = find();
	before.focus();
	page.window.FHPanelFiles.refreshAdmin();
	await page.flush();
	assert.notEqual(find(), before);
	assert.equal(page.document.activeElement, find());
});

test('names are sorted like in a dictionary, numbers in them by value', async () => {
	const names = ['zebra', 'Żaba', 'plik10', 'lampa', 'plik2', 'Łódź'];
	const page = await open('myfiles', { user_files: { success: true, files: names.map((name, i) => file('n' + i, { name })) } });
	page.window.LANG = 'pl';
	page.actions.sortMyFiles('name');
	page.actions.sortMyFiles('name');
	assert.deepEqual(page.$$('#myFilesBody strong').map(cell => cell.textContent), ['lampa', 'Łódź', 'plik2', 'plik10', 'zebra', 'Żaba']);
	assert.equal(page.$('th[data-sort="name"]').getAttribute('aria-sort'), 'ascending');
});

test('own collections sort as a whole, all collections on the server', async () => {
	const some = Array.from({ length: 25 }, (_, i) => ({ id: 'c' + i, name: 'c' + i, fileCount: i, totalSize: 25 - i, downloads: 0 }));
	const mine = await open('myfiles', { user_collections: { success: true, collections: some } });
	mine.actions.sortMyCollections('fileCount');
	assert.equal(mine.rows('collectionsBody')[0], 'c24');

	const all = await open('files', { admin_collections: { success: true, collections: some.slice(0, 20), total: 25 } });
	assert.equal(all.sent('admin_collections')[0].params.sort, undefined);
	all.actions.sortAdminCollections('files');
	await all.flush();
	assert.deepEqual([all.sent('admin_collections').at(-1).params.sort, all.sent('admin_collections').at(-1).params.order], ['files', 'desc']);
});

test('a list cut at its limit says so, with what to do', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(30), total: 6120, truncated: 5000 } });
	assert.equal(page.$('#myFilesPagination .page-note').textContent, 'panel.my.truncated {"n":5000,"total":6120}');
	const dead = await open('files', { list: { success: true, files: [], total: 0, truncated: 5000 } }, { seed: { 'fh.fileFilters': '{"dead":1}' } });
	assert.equal(dead.$('#filesPagination .page-note').textContent, 'panel.files.dead_note {"n":5000}');
	assert.match(dead.byId('filesBody').textContent, /panel\.files\.no_match/);
});

test('a filter kept from before names its people, and the box filled by "back" narrows the list', async () => {
	const page = await open('files', {}, { search: 'raport', seed: { 'fh.fileFilters': JSON.stringify({ users: [12, 0], user_names: { 12: 'ania', 0: '' } }) } });
	assert.match(page.byId('activeFilters').textContent, /ania, panel\.coll\.owner_guest/);
	assert.equal(page.sent('list')[0].params.search, 'raport');
	assert.equal(page.sent('admin_collections')[0].params.search, 'raport');
	page.byId('search').value = 'inny';
	page.window.dispatchEvent({ type: 'pageshow' });
	await page.flush();
	assert.equal(page.sent('list').at(-1).params.search, 'inny');
});

test('a filter that hides every collection does not advise to make the first one', async () => {
	const page = await open('myfiles', { user_collections: { success: true, collections: [{ id: 'c1', name: 'Holiday', fileCount: 2, totalSize: 5, downloads: 0, createdAt: 5 }] } }, { seed: { 'fh.myCollFilters': '{"files_min":"5"}' } });
	assert.match(page.byId('collectionsBody').textContent, /panel\.coll\.no_match.*panel\.flt\.show_all/);
	const none = await open('files', {});
	assert.match(none.byId('adminCollectionsBody').textContent, /panel\.coll\.none_all/);
});

test('"My files" asks for the collections once', async () => {
	const page = await open('myfiles', { user_files: { success: true, files: several(1) } });
	assert.equal(page.sent('user_collections').length, 1);
});

const LISTS = [
	['panel-ads.js', 'FHPanelAds', 'loadAdsManager', 'admin_ads', ['adsListBody']],
	['panel-ads.js', 'FHPanelAds', 'loadAdsManager', 'admin_ads', ['adsZonesNote']],
	['panel-ads.js', 'FHPanelAds', 'loadAdsStats', 'admin_ads_stats', ['adsChart', 'adsPerAdBody']],
	['panel-ads.js', 'FHPanelAds', 'loadAdsQueue', 'admin_ad_queue', ['adsQueueList']],
	['panel-ads.js', 'FHPanelAds', 'loadAdsPackages', 'admin_ad_packages', ['adsPackagesBody']],
	['panel-myads.js', 'FHPanelMyAds', 'loadMyAds', 'my_ads', ['myAdsList']],
	['panel-premium.js', 'FHPanelPremium', 'loadPremiumOverview', 'premium_overview', ['premChart', 'premPlansBody']],
	['panel-premium.js', 'FHPanelPremium', 'loadPremiumPayments', 'premium_payments', ['premPaymentsBody']],
	['panel-premium.js', 'FHPanelPremium', 'loadPremiumSubscribers', 'premium_subscribers', ['premSubsBody']],
	['panel-plans.js', 'FHPanelPlans', 'loadPromoCodes', 'admin_promo_codes', ['promoBody']],
	['panel-plans.js', 'FHPanelPlans', 'loadPlans', 'admin_plans', ['plansBody']],
	['panel-plans.js', 'FHPanelPlans', 'loadPaymentPlugins', 'admin_payment_plugins', ['pluginGrid']],
	['panel-my-premium.js', 'FHPanelMyPremium', 'loadMyPremium', 'my_premium', ['myPremiumCard', 'premHistoryBody']],
	['panel-account-tools.js', 'FHPanelAccountTools', 'loadApiKeys', 'user_api_keys', ['apiKeysBody']],
	['panel-account-tools.js', 'FHPanelAccountTools', 'loadWebhooks', 'user_webhooks', ['webhooksBody']],
	['panel-moderation.js', 'FHPanelModeration', 'loadIPBans', 'admin_ip_bans', ['ipBansBody']],
	['panel-moderation.js', 'FHPanelModeration', 'loadReports', 'get_reported_files', ['reportsBody']],
	['panel-moderation.js', 'FHPanelModeration', 'loadAuditLog', 'admin_audit_log', ['auditBody']],
	['panel-notifications.js', 'FHPanelNotifications', 'loadNotifications', 'notifications', ['notifPageList']]
];

for (const [script, module, loader, action, places] of LISTS) {
	test(`${loader}: a refusal and a lost connection are shown in ${places.join(' and ')}, each with a retry`, async () => {
		for (const [answer, text] of [[{ __status: 429, success: false, error: 'Wait a minute' }, 'Wait a minute'], [OFFLINE, 'common.connection_error']]) {
			const page = loadPanelModule(script, {
				tab: 'moderate', loose: false, api: { [action]: answer, ad_packages: { success: true, packages: [] } },
				html: places.map(id => `<div class="table-wrap"><div id="${id}">common.loading</div></div>`).join('')
			});
			await page.window[module][loader]();
			await flush();
			for (const id of places) {
				assert.equal(page.byId(id).querySelector('.empty').textContent, text + ' common.retry', id);
				assert.equal(page.byId(id).querySelectorAll('button').length, 1, id);
			}
			page.byId(places[0]).querySelector('button').click();
			await flush();
			assert.equal(page.sent(action).length, 2);
		}
	});
}

test('the panel ships the list module before the modules that use it', () => {
	const order = panelScripts();
	const at = order.indexOf('panel-lists');
	assert.ok(at > order.indexOf('ui') && at > 0);
	for (const user of ['panel-notifications', 'panel-account-tools', 'panel-files', 'panel-users', 'panel-moderation', 'panel-my-premium', 'panel-premium', 'panel-plans', 'panel-ads-common', 'panel-ads', 'panel-myads', 'panel-table-sort']) {
		assert.ok(order.indexOf(user) > at, user);
	}
});
