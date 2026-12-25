'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, loadPanelModule, templateHtml, readFile, readScript, flush } = require('./support/page');

const BELL = templateHtml('src/includes/notification_bell.php');

async function press(page, action) {
	page.window.FHPanelNotifications.bindActions();
	const button = page.document.createElement('button');
	button.dataset.notificationAction = action;
	page.document.body.appendChild(button);
	button.click();
	await page.flush();
}

test('the notification history pager says which page of how many, and names its arrows', async () => {
	const { window, byId } = loadPanelModule('panel-notifications.js', {
		tab: 'notifications', html: '<div id="notifPageList"></div><div id="notifPagination"></div>', loose: false,
		api: { notifications: { success: true, unread: 0, total: 87, items: [{ id: 1 }] } },
		globals: { FHNotify: { itemElement: () => null, setBadge() {} } }
	});
	window.FHNotify.itemElement = () => window.document.createElement('div');
	await window.FHPanelNotifications.loadNotifications(2);
	const [previous, label, next] = byId('notifPagination').children;
	assert.equal(label.textContent, 'notif.pager_label {"page":2,"pages":5,"total":87}');
	assert.equal(previous.getAttribute('aria-label'), 'collection.previous_page');
	assert.equal(next.getAttribute('aria-label'), 'collection.next_page');
});

test('panel pagers print the count through the label, not before a bare noun', () => {
	const { window, document } = loadPanelModule('panel-files.js', {
		loose: false, globals: { t: key => ({ 'panel.files.pager_label': 'Plików: :n', 'panel.coll.pager_label': 'Kolekcji: :n' })[key] || key }
	});
	const pager = document.createElement('div');
	const label = () => pager.querySelector('.page-info').textContent;
	window.FHPanelLists.renderPager(pager, 1, 3, 1, 'goMyPage');
	assert.equal(label(), 'Plików: 3');
	window.FHPanelLists.renderPager(pager, 4, 70, 2, 'goCollectionsPage', 'Kolekcji: :n');
	assert.equal(label(), 'Kolekcji: 70');
	window.FHPanelLists.renderPager(pager, 1, 70, 1, 'goMyPage', 'items');
	assert.equal(label(), '70 items', 'a label without the placeholder (an older custom language file)');
});

test('the bell says "yesterday" and "3 days ago" in the page language', () => {
	const now = Math.floor(Date.now() / 1000);
	const run = lang => {
		const page = createPage({
			html: BELL, lang,
			globals: {
				LANG: lang, t: (key, params) => (params ? key + ':' + params.n : key),
				FHApi: { get: async () => ({ success: false }), post: async () => ({ success: false }) }
			}
		});
		page.run('notifications.js');
		return page.window.FHNotify.ago;
	};
	const pl = run('pl');
	assert.equal(pl(now - 30), 'notif.ago_now');
	assert.equal(pl(now - 25 * 3600), 'wczoraj');
	assert.equal(pl(now - 3 * 86400 - 60), '3 dni temu');
	assert.equal(pl(now - 2 * 3600 - 5), '2 godz. temu');
	assert.equal(run('en')(now - 25 * 3600), 'yesterday');
	assert.equal(run('xx-unknown')(now - 3 * 86400 - 60), 'notif.ago_day:3', 'a language the browser does not know falls back to the dictionary');
});

test('a guest page asks for no notifications until somebody signs in on it', async () => {
	const page = createPage({ html: BELL, api: { notification_count: { success: true, fresh: 3 } } });
	page.byId('notifWrap').hidden = true;
	page.run('bootstrap.js', 'api.js', 'notifications.js');
	page.document.dispatchEvent({ type: 'visibilitychange' });
	await page.timers.advance(5 * 60 * 1000);
	assert.equal(page.calls.length, 0);

	page.document.dispatchEvent({ type: 'fh:signedin' });
	page.document.dispatchEvent({ type: 'fh:signedin' });
	await flush();
	assert.equal(page.byId('notifWrap').hidden, false);
	assert.equal(page.byId('notifBadge').textContent, '3');
	assert.equal(page.sent('notification_count').length, 1);
	await page.timers.advance(60000);
	assert.equal(page.sent('notification_count').length, 2);
});

test('the bell says how many are new, and an unread line says so in words until it is read', async () => {
	const line = (id, unread) => ({ id, unread, message: 'File ' + id, title: 'Downloaded', at: 1000, count: 1, icon: 'fa-file' });
	const page = createPage({ html: BELL, globals: { t: (key, params) => (params ? key + ' ' + params.n : key) }, api: {
		notification_count: { success: true, fresh: 3 }, notification_seen: { success: true }, notification_read: { success: true },
		notifications: { success: true, fresh: 0, items: [line(1, true), line(2, false)] }
	} });
	page.run('bootstrap.js', 'util.js', 'api.js');
	page.window.t = (key, params) => (params ? key + ' ' + params.n : key);
	page.run('notifications.js');
	await flush();
	const bell = page.byId('notifBtn');
	assert.equal(bell.getAttribute('aria-label'), 'notif.title_new 3');
	assert.equal(page.byId('notifBadge').getAttribute('aria-hidden'), 'true', 'the number is not read twice');
	bell.setAttribute('aria-label', 'copied from the page in another language');
	page.document.dispatchEvent({ type: 'fh:languagechange' });
	assert.equal(bell.getAttribute('aria-label'), 'notif.title_new 3');

	bell.click();
	await flush();
	assert.equal(bell.getAttribute('aria-label'), 'notif.title');
	const [first, second] = page.$$('#notifList .notif-item');
	assert.equal(first.querySelector('.notif-unread').textContent, 'notif.filter_unread: ');
	assert.equal(second.querySelector('.notif-unread'), null);
	first.click();
	assert.deepEqual([first.querySelector('.notif-unread'), first.classList.contains('is-unread')], [null, false]);
});

test('an open bell is read again when the language changes', async () => {
	const page = createPage({ html: BELL, api: {
		notification_count: { success: true, fresh: 0 }, notification_seen: { success: true }, notifications: { success: true, items: [{ id: 1, message: 'x', title: 'y', at: 1, icon: 'fa-bell' }], fresh: 0 }
	} });
	page.run('bootstrap.js', 'util.js', 'api.js', 'notifications.js');
	page.document.dispatchEvent({ type: 'fh:languagechange' });
	await flush();
	assert.equal(page.sent('notifications').length, 0);
	page.byId('notifBtn').click();
	await flush();
	page.document.dispatchEvent({ type: 'fh:languagechange' });
	await flush();
	assert.equal(page.sent('notifications').length, 2);
});

test('the bell is on every page, hidden for a guest', () => {
	const bell = readFile('src/includes/notification_bell.php');
	assert.match(bell, /id="notifWrap"<\?= isset\(\$_SESSION\['user_id'\]\) \? '' : ' hidden' \?>/);
	assert.doesNotMatch(bell, /^\s*return;/m);
	assert.match(readScript('auth.js').match(/function adoptAccount\(data\) \{[\s\S]*?\n {4}\}/)[0], /dispatchEvent\(new CustomEvent\('fh:signedin'\)\)/);
});

const HISTORY = '<span id="notifUnreadBadge"></span><div id="notifPageList"></div><div id="notifPagination"></div>';
const notice = (id, extra = {}) => Object.assign({ id, icon: 'fa-bell', message: 'm' + id, title: 't', at: 1, count: 1, unread: true, link: '/panel.php?tab=premium' }, extra);
async function history(api = {}) {
	const page = loadPanelModule(['notifications.js', 'panel-notifications.js'], {
		tab: 'notifications', loose: false, html: BELL + HISTORY,
		api: Object.assign({
			notifications: { success: true, items: [notice(1), notice(2, { link: '' })], total: 2, unread: 2, fresh: 2 },
			notification_seen: { success: true }, notification_count: { success: true, fresh: 0 }, notification_delete: { success: true, deleted: 1 }
		}, api)
	});
	await page.window.FHPanelNotifications.loadNotifications(1);
	await page.flush();
	return page;
}

test('a row is a link with its delete button beside it, never inside', async () => {
	const page = await history();
	const rows = page.$$('#notifPageList .notif-item');
	assert.deepEqual(rows.map(row => [row.tagName, row.children.map(child => child.tagName + '.' + child.className)]), [
		['DIV', ['A.notif-open', 'BUTTON.notif-row-del']],
		['DIV', ['SPAN.notif-open', 'BUTTON.notif-row-del']]
	]);
	assert.equal(page.$$('#notifPageList a button').length, 0);
	assert.match(rows[0].querySelector('a').getAttribute('href') || rows[0].querySelector('a').href, /tab=premium$/);
	const touch = readFile('public/assets/css/notifications.css').match(/@media \(hover: none\), \(pointer: coarse\) \{\s*\.notif-row-del \{([^}]*)\}/);
	assert.match(touch[1], /opacity: 1/);
});

test('looking at the history puts the bell out, and only when something was new', async () => {
	const page = await history();
	assert.equal(page.sent('notification_seen').length, 1);
	assert.equal(page.byId('notifBadge').textContent, '0');
	assert.equal(page.byId('notifUnreadBadge').textContent, '2', 'they are still unread');
	const quiet = await history({ notifications: { success: true, items: [notice(1)], total: 1, unread: 1, fresh: 0 } });
	assert.equal(quiet.sent('notification_seen').length, 0);
});

test('a refused deletion says why, and clearing takes only what was read', async () => {
	const page = await history({ notification_delete: { success: false, error: 'too many requests' } });
	page.$('.notif-row-del').click();
	await page.flush();
	assert.deepEqual(page.notes.at(-1), ['too many requests', 'error']);
	assert.deepEqual(page.sent('notification_delete')[0].body, { ids: [1] });

	const clear = await history({ notification_delete: { success: true, deleted: 0 } });
	await press(clear, 'clear');
	await clear.confirms[0][2]();
	assert.deepEqual(clear.sent('notification_delete')[0].body, { all: true, read_only: true });
	assert.deepEqual(clear.notes.at(-1), ['notif.clear_none', 'info']);
});

const ANNOUNCEMENT = `<input id="notifBroadcastText" value="Tonight"><input id="notifBroadcastSubject" value="Maintenance"><textarea id="notifBroadcastEmailBody"></textarea>
	<select id="notifBroadcastChannel"><option value="app">a</option><option value="email">e</option><option value="both">b</option></select><select id="notifBroadcastFormat"><option value="standard" selected>s</option></select>`;
async function announce(channel, audience, answer) {
	const page = loadPanelModule('panel-notifications.js', {
		tab: 'settings', loose: false, html: ANNOUNCEMENT, api: { admin_notification_audience: Object.assign({ success: true }, audience), admin_notification_broadcast: answer }
	});
	page.byId('notifBroadcastEmailBody').value = 'We are back at noon.';
	page.byId('notifBroadcastChannel').value = channel;
	await press(page, 'broadcast');
	if (page.confirms.length) await page.confirms[0][2]();
	return page;
}
const left = page => ['notifBroadcastText', 'notifBroadcastSubject', 'notifBroadcastEmailBody'].map(id => page.byId(id).value !== '');

test('an announcement says who gets it, and keeps the text that went to nobody', async () => {
	const both = await announce('both', { app: 7, mail: 0 }, { success: true, appSent: 7, emailQueued: 0 });
	assert.deepEqual(Array.from(both.confirms[0][3].names), ['notif.broadcast_to_app {"n":7}', 'notif.broadcast_to_mail {"n":0}']);
	assert.deepEqual(left(both), [false, true, true]);
	const mail = await announce('email', { app: 7, mail: 3 }, { success: true, appSent: 0, emailQueued: 3 });
	assert.deepEqual(Array.from(mail.confirms[0][3].names), ['notif.broadcast_to_mail {"n":3}']);
	assert.deepEqual(left(mail), [true, false, false]);
	const nobody = await announce('email', { app: 7, mail: 0 }, { success: true });
	assert.deepEqual([nobody.confirms.length, nobody.sent('admin_notification_broadcast').length, nobody.notes.at(-1)], [0, 0, ['notif.broadcast_nobody', 'error']]);
	assert.deepEqual(left(nobody), [true, true, true]);
});

test('a list that did not load is never saved over the choices', async () => {
	const offline = () => { throw new TypeError('Failed to fetch'); };
	const row = { type: 'file.expiring', label: 'Expiring', icon: 'clock', enabled: true, app: true, mail: false, mailable: true };
	for (const [body, read, write, action, loading] of [
		['notifPrefsBody', 'notification_prefs', 'notification_prefs_save', 'savePrefs', 'loadNotificationPrefs'],
		['notifDefaultsBody', 'admin_notification_defaults', 'admin_notification_defaults_save', 'saveDefaults', 'loadNotificationDefaults']
	]) {
		const load = answer => loadPanelModule('panel-notifications.js', {
			tab: 'settings', loose: false, html: `<table><tbody id="${body}"></tbody></table>`, api: { [read]: answer, [write]: { success: true } }
		});
		const lost = load(offline);
		await lost.window.FHPanelNotifications[loading]();
		await press(lost, action);
		assert.equal(lost.sent(write).length, 0, action);
		assert.deepEqual(lost.notes.at(-1), ['notif.not_loaded', 'error']);

		const loaded = load({ success: true, types: [row] });
		await loaded.window.FHPanelNotifications[loading]();
		await press(loaded, action);
		assert.equal(loaded.sent(write).length, 1, action);
	}
});
