'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');
const { decodeEntities, parseTags, shapeOf, runHandler } = require('./support/html-attrs');

const HOSTILE = [
	'x" data-fh-click="evil()',
	"x' data-fh-click='evil()",
	'x" style="position:fixed;inset:0" data-fh-load="evil(1)',
	"a'b",
	'back\\slash',
	'trailing\\',
	"\\'); evil(1); (\\'",
	'line\nbreak',
	'<img src=x onerror=evil()>',
	'a.<svg onload=evil()>',
	'&amp; &quot; &#39;'
];

const day = 1700000000;
const file = name => ({ id: 'f1', name, original_name: name, size: 10, downloads: 1, uploadedAt: day, mime: name, mimeType: name, owner: name, userId: 5, uploadedIP: name });
const collection = name => ({
	id: 'abc123', name, fileCount: 2, totalSize: 1024, downloads: 3, createdAt: day, userId: 5, owner: name, ownerState: 'ok', url: 'https://files.example/collection.php?id=abc123',
	fileNames: [name], fileHits: [name]
});
const report = name => ({
	id: 4, file_id: 'f1', original_name: name, report_title: name, reporter_name: name, reporter_email: name, reporter_entity: name, reporter_org: name, additional_info: name,
	report_link: 'https://example.org/?q=' + name.replace(/[\u0000-\u001f\u007f]/g, ''), ip_address: name, mime_type: name, size: 5, created_at: day, file_uploaded_at: day
});
const ad = name => ({
	id: 77, name, zone: 'home_top', zoneLabel: name, status: 'pending', type: 'image', imageUrl: 'https://cdn.example/banner.png', targetUrl: 'https://example.org/?q=' + name.replace(/\n/g, ''), altText: name,
	ownerId: 5, ownerName: name, packageName: name, package: name, orderId: name, createdAt: day, weight: 1, waitingSince: day, approvable: true, orderTotal: name, orders: [{ id: name, amount: name }],
	children: [{ id: 78, zone: 'dl_top', zoneLabel: name, imageUrl: '', status: 'rejected', rejectReason: name }]
});
const user = name => ({ id: 7, username: name, email: name, role: 'user', is_active: 1, files_count: 2, storage_used: 10, created_at: day, group_id: 2, group_name: name, last_ip: name });
const payment = name => ({ id: 1, username: name, email: name, plan_name: name, planName: name, kind: 'purchase', status: 'COMPLETED', amount_minor: 100, currency: name, provider: 'payu', provider_order_id: name, ext_order_id: name, created_at: day, refundable: true, stuck: true, stuck_text: name, ad_name: name });
const transfer = name => ({ id: 3, filename: name, original_name: name, file_id: 'f1', username: name, ip_address: name, size: 100, received: 10, started_at: day });

const VIEWS = [
	['all files', 'panel-files.js', 'FHPanelFiles', 'loadFiles', 'list', name => ({ files: [file(name)], total: 1 }), 'filesBody', { reaches: 'deleteFile' }],
	['my files', 'panel-files.js', 'FHPanelMyFiles', 'loadMyFiles', 'user_files', name => ({ files: [file(name)] }), 'myFilesBody', { tab: 'myfiles', reaches: 'deleteMyFile' }],
	['all collections', 'panel-files.js', 'FHPanelFiles', 'loadAdminCollections', 'admin_collections', name => ({ collections: [collection(name)], total: 1 }), 'adminCollectionsBody', { reaches: 'deleteCollection' }],
	['own collections', 'panel-files.js', 'FHPanelMyFiles', 'loadCollections', 'user_collections', name => ({ collections: [collection(name)] }), 'collectionsBody', { tab: 'myfiles', reaches: 'deleteCollection' }],
	['trash', 'panel-trash.js', 'FHPanelTrash', 'loadTrash', 'admin_trash', name => ({ rows: [{ id: 'f1', name, size: 1, deletedAt: day, until: day, owner: name, ownerState: 'ok', why: name, by: name, problem: name }], total: 1, bytes: 1 }), 'trashBody', { tab: 'moderate', reaches: 'purgeTrash', elements: { trashCount: {}, trashSize: {} } }],
	['blocked files', 'panel-moderation.js', 'FHPanelModeration', 'loadBlockedFiles', 'admin_blocked_files', name => ({ rows: [{ sum: name, name, size: 1, blockedAt: day, blockedBy: name, attempts: 1, lastAt: day, lastBy: name, lastIp: name, copies: 1 }], total: 1 }), 'blockedBody', { tab: 'moderate', reaches: 'unblockFile' }],
	['users', 'panel-users.js', 'FHPanelUsers', 'loadUsers', 'admin_users', name => ({ users: [user(name)], total: 1, rootId: 1 }), 'usersBody', { tab: 'users', reaches: 'userAction' }],
	['reports', 'panel-moderation.js', 'FHPanelModeration', 'loadReports', 'get_reported_files', name => ({ reports: [report(name)], total: 1 }), 'reportsBody', { tab: 'moderate' }],
	['one report', 'panel-moderation.js', 'FHPanelModeration', 'showReportDetails', 'get_report_details', name => ({ report: report(name) }), 'reportDetailsContent', { tab: 'moderate', args: [4] }],
	['bans', 'panel-moderation.js', 'FHPanelModeration', 'loadIPBans', 'admin_ip_bans', name => ({ bans: [{ id: 2, type: 'username', value: name, reason: name, expires_at: 0 }] }), 'ipBansBody', { tab: 'users', reaches: 'unbanIP' }],
	['audit log', 'panel-moderation.js', 'FHPanelModeration', 'loadAuditLog', 'admin_audit_log', name => ({ entries: [{ created_at: day, username: name, action: name, details: name, ip_address: name }], total: 1 }), 'auditBody', { tab: 'moderate' }],
	['most downloaded', 'panel-dashboard.js', 'FHPanelDashboard', 'loadTopFiles', 'admin_top_files', name => ({ top_files: [file(name)] }), 'topFiles', { tab: 'dashboard' }],
	['running downloads', 'panel-dashboard.js', 'FHPanelDashboard', 'loadActiveDownloads', 'admin_active_downloads', name => ({ downloads: [transfer(name)], uploads: [], now: day }), 'activeDownloadsBody', { tab: 'dashboard' }],
	['running uploads', 'panel-dashboard.js', 'FHPanelDashboard', 'loadActiveDownloads', 'admin_active_downloads', name => ({ downloads: [], uploads: [transfer(name)], now: day }), 'activeUploadsBody', { tab: 'dashboard' }],
	['payments', 'panel-premium.js', 'FHPanelPremium', 'loadPremiumPayments', 'premium_payments', name => ({ payments: [payment(name)], total: 1, invoicesEnabled: true }), 'premPaymentsBody', { tab: 'moderate', reaches: 'askPremiumRefund' }],
	['subscribers', 'panel-premium.js', 'FHPanelPremium', 'loadPremiumSubscribers', 'premium_subscribers', name => ({ subscribers: [Object.assign(user(name), { group_expires_at: 0, purchases: 1, last_paid: day })] }), 'premSubsBody', { tab: 'moderate', reaches: 'openPlanGrant' }],
	['promo codes', 'panel-plans.js', 'FHPanelPlans', 'loadPromoCodes', 'admin_promo_codes', name => ({ codes: [{ id: 1, code: name, scope: 'plan', planName: name, percentOff: 10, usedCount: 0, maxUses: 5, expiresAt: day, enabled: 1 }] }), 'promoBody', { tab: 'settings' }],
	['plans', 'panel-plans.js', 'FHPanelPlans', 'loadPlans', 'admin_plans', name => ({ plans: [{ id: 1, name, group_name: name, price: name, period: name, enabled: 1 }], groups: [] }), 'plansBody', { tab: 'settings', reaches: 'askDeletePlan' }],
	['own ads', 'panel-myads.js', 'FHPanelMyAds', 'loadMyAds', 'my_ads', name => ({ ads: [Object.assign(ad(name), { status: 'rejected', rejectReason: name })] }), 'myAdsList', { tab: 'myads' }],
	['ad offers', 'panel-myads.js', 'FHPanelMyAds', 'loadMyAds', 'ad_packages', name => ({ packages: [{ id: 1, name, zoneLabel: name, zoneDims: name, description: name, durationDays: 7, amountMinor: 100, currency: 'PLN' }] }), 'myAdsPackages', { tab: 'myads' }],
	['ad statistics', 'panel-ads.js', 'FHPanelAds', 'loadAdsStats', 'admin_ads_stats', name => ({ totals: {}, series: [], perAd: [{ name, zoneLabel: name, status: 'active', impressions: 1, clicks: 0, ctr: 0 }] }), 'adsPerAdBody', { tab: 'moderate' }],
	['collection picker', 'panel-files.js', 'FHPanelCollections', 'openAddToCollection', 'user_collections', name => ({ collections: [Object.assign(collection(name), { hasPassword: true })] }), 'atcList', { args: ['f1', 'a.txt', false] }],
	['protected files of a new collection', 'panel-files.js', 'FHPanelCollections', 'openCollectionFromAll', 'check_files_protected', name => ({ protected: [{ id: 'f1', name }] }), 'clLockedList', {
		scripts: ['file-passwords.js'], elements: { clLockedMessage: {}, clSkipBtn: {} },
		extra: { list: { success: true, files: [file('a.txt'), Object.assign(file('b.txt'), { id: 'f2' })], total: 2 } },
		before: async page => { await page.window.FHPanelFiles.loadFiles(); page.tick('f1', 'f2'); }
	}],
	['files of a collection', 'panel-files.js', 'FHPanelCollections', 'openCollectionSettings', 'user_collection_files', name => ({ files: [{ id: 'f1', name, size: 5 }] }), 'csFilesList', {
		args: ['abc123', true], extra: { admin_collections: { success: true, collections: [collection('x')], total: 1 } }, before: page => page.window.FHPanelFiles.loadAdminCollections()
	}],
	['filter choices', 'panel-files.js', 'FHPanelFiles', 'openFiltersModal', 'file_facets', name => ({ facets: { users: [{ id: 5, name, count: 1 }], ips: [{ ip: name, count: 1 }], extensions: [{ ext: name, count: 1 }] }, allowed: [] }), 'fltUserList', {}],
	['ads', 'panel-ads.js', 'FHPanelAds', 'loadAdsManager', 'admin_ads', name => ({ ads: [ad(name)], zones: [] }), 'adsListBody', { tab: 'moderate' }],
	['ad approval queue', 'panel-ads.js', 'FHPanelAds', 'loadAdsQueue', 'admin_ad_queue', name => ({ queue: [ad(name)] }), 'adsQueueList', { tab: 'moderate', contains: 'img[src,alt]' }]
];

async function render([, script, module, loader, action, answer, target, options], name) {
	const api = Object.assign({ [action]: Object.assign({ success: true }, answer(name)) }, options.extra);
	const page = loadPanelModule(['file-icons.js', ...(options.scripts || []), script], { api, elements: options.elements, tab: options.tab || 'files', perms: ['premium.refunds', 'moderation.reports.resolve', 'moderation.files.delete'] });
	if (options.before) await options.before(page);
	await page.window[module][loader](...(options.args || []));
	await page.flush();
	assert.deepEqual(page.errors, []);
	return page.byId(target);
}

function handlersOf(html) {
	return parseTags(html).flatMap(tag => tag.attrs.filter(attr => /^data-fh-(?!i18n)/.test(attr.name)).map(attr => ({ attr, ...runHandler(attr.name, attr.value) })));
}

const elementsOf = node => node.querySelectorAll('*').map(element => element.tagName + '[' + element.getAttributeNames().join(',') + ']');

for (const view of VIEWS) {
	const [label, , , , , , , options] = view;
	test(`${label}: a stored text stays text, whatever it contains`, async () => {
		const calm = await render(view, 'Holiday');
		const shape = shapeOf(calm.assignedHtml ?? calm.innerHTML);
		const tree = elementsOf(calm);
		assert.ok(shape.length > 1, 'rendering produced no markup');
		assert.ok(calm.textContent.includes('Holiday'), 'the text is on the page');
		if (options.contains) assert.ok(shape.includes(options.contains), shape.join(' '));
		for (const hostile of HOSTILE) {
			const node = await render(view, hostile);
			const html = node.assignedHtml ?? node.innerHTML;
			const about = JSON.stringify(hostile);
			assert.deepEqual(shapeOf(html), shape, 'tags or attributes changed: ' + about);
			assert.deepEqual(elementsOf(node), tree, 'the page got other elements: ' + about);
			assert.ok(node.textContent.includes(hostile), 'the text is not shown as it is: ' + about);
			const handlers = handlersOf(html);
			for (const handler of handlers) {
				assert.deepEqual(handler.rejected, [], 'handler refused: ' + about + ' :: ' + handler.attr.value);
				assert.ok(!handler.calls.some(call => call.name === 'evil'), 'injected call ran: ' + about);
			}
			if (options.reaches) {
				const hits = handlers.flatMap(handler => handler.calls).filter(call => call.name === options.reaches);
				assert.ok(hits.some(call => call.args.includes(hostile)), options.reaches + ' did not receive ' + about + ': ' + JSON.stringify(hits));
			}
		}
	});
}

test('esc() escapes quotes so a value cannot leave an attribute', () => {
	const { esc } = loadPanelModule('panel-files.js').window.FHUtil;
	assert.equal(esc('a"b\'c<d>&'), 'a&quot;b&#39;c&lt;d&gt;&amp;');
	assert.equal(esc(null), '');
	assert.equal(esc(0), '0');
});

test('jsArg() produces a literal the declarative dispatcher reads back unchanged', () => {
	const { jsArg } = loadPanelModule('panel-files.js').window.FHUtil;
	for (const value of HOSTILE.concat(['', 'plain', 'ünïcödé 日本語'])) {
		const { calls, rejected } = runHandler('data-fh-click', 'pick(' + decodeEntities(jsArg(value)) + ')');
		assert.deepEqual(rejected, [], JSON.stringify(value));
		assert.deepEqual(calls, [{ name: 'pick', args: [value] }], JSON.stringify(value));
	}
});

test('no panel module builds handler arguments by hand any more', () => {
	for (const name of fs.readdirSync(path.join(__dirname, '../../public/assets/js')).filter(script => /^panel.*\.js$/.test(script))) {
		const source = readScript(name);
		assert.doesNotMatch(source, /replace\(\/'\/g, "\\\\'"\)/, name + ' escapes quotes by hand');
		assert.doesNotMatch(source, /data-fh-[a-z]+="[^"\n]*'\$\{(?!(?:f|c|u|g|p|b|d|a|r)\.id\b|scope\b)[^}\n]*\}'/, name + ' interpolates a value inside quotes in a handler');
	}
});
