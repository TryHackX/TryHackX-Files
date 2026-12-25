(function () {
	'use strict';

	var btn = document.getElementById('notifBtn');
	var pop = document.getElementById('notifPop');
	var badge = document.getElementById('notifBadge');
	var list = document.getElementById('notifList');
	var wrap = document.getElementById('notifWrap');
	if (!btn || !pop || !list || !wrap) return;

	var POLL_MS = 60000;
	var pollTimer = null;
	var loading = false;

	var fresh = 0;

	function setBadge(n) {
		fresh = Number(n) || 0;
		btn.setAttribute('aria-label', fresh ? t('notif.title_new', { n: fresh }) : t('notif.title'));
		if (!badge) return;
		badge.textContent = n > 99 ? '99+' : String(n);
		badge.hidden = !n;
		btn.classList.toggle('has-unread', !!n);
	}

	var relativeFormats = {};
	function relativeFormat() {
		var lang = window.LANG || document.documentElement.getAttribute('lang') || '';
		if (!lang || typeof Intl === 'undefined' || typeof Intl.RelativeTimeFormat !== 'function') return null;
		if (!Object.prototype.hasOwnProperty.call(relativeFormats, lang)) {
			try {
				relativeFormats[lang] = Intl.RelativeTimeFormat.supportedLocalesOf([lang]).length
					? new Intl.RelativeTimeFormat(lang, { numeric: 'auto', style: 'short' })
					: null;
			} catch (error) {
				relativeFormats[lang] = null;
			}
		}
		return relativeFormats[lang];
	}

	function ago(ts) {
		var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
		if (s < 60) return t('notif.ago_now');
		var relative = relativeFormat();
		if (s < 3600) {
			return relative ? relative.format(-Math.floor(s / 60), 'minute') : t('notif.ago_min', { n: Math.floor(s / 60) });
		}
		if (s < 86400) {
			return relative ? relative.format(-Math.floor(s / 3600), 'hour') : t('notif.ago_hour', { n: Math.floor(s / 3600) });
		}
		if (s < 7 * 86400) {
			return relative ? relative.format(-Math.floor(s / 86400), 'day') : t('notif.ago_day', { n: Math.floor(s / 86400) });
		}
		return window.FHUtil.formatDay(ts);
	}

	function makeNode(tag, className, text) {
		var node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = String(text);
		return node;
	}

	function markUnread(row, unread) {
		row.classList.toggle('is-unread', unread);
		var note = row.querySelector('.notif-unread');
		if (note && !unread) note.remove();
		if (!note && unread) row.querySelector('.notif-text').prepend(makeNode('span', 'notif-unread visually-hidden', t('notif.filter_unread') + ': '));
	}

	function safeLink(value) {
		if (!value) return '';
		try {
			var url = new URL(String(value), window.location.origin);
			return url.origin === window.location.origin
				&& (url.protocol === 'http:' || url.protocol === 'https:')
				? url.href
				: '';
		} catch (error) {
			return '';
		}
	}

	function itemElement(n) {
		var link = safeLink(n.link);
		var row = makeNode('div', 'notif-item');
		var body = makeNode(link ? 'a' : 'span', 'notif-open');
		if (link) body.href = link;
		row.dataset.id = String(Number(n.id) || 0);

		var iconName = /^fa-[a-z0-9-]+$/i.test(String(n.icon || ''))
			? String(n.icon)
			: 'fa-circle-info';
		var icon = makeNode('i', 'fa-solid ' + iconName + ' notif-icon');
		icon.setAttribute('aria-hidden', 'true');
		var text = makeNode('span', 'notif-text');
		var message = makeNode('span', 'notif-msg', n.message);
		if (Number(n.count) > 1) {
			message.appendChild(makeNode('span', 'notif-count', '×' + Number(n.count)));
		}
		text.append(
			message,
			makeNode('span', 'notif-meta', String(n.title || '') + ' · ' + ago(Number(n.at) || 0))
		);
		body.append(icon, text);
		row.append(body);
		markUnread(row, Boolean(n.unread));
		return row;
	}

	async function refreshCount() {
		try {
			var d = await FHApi.get('notification_count');
			if (d && d.success) setBadge(d.fresh != null ? d.fresh : (d.unread || 0));
		} catch (e) { }
	}

	async function loadList() {
		if (loading) return;
		loading = true;
		try {
			var d = await FHApi.get('notifications', { scope: 'bell' });
			if (!d || !d.success) throw new Error('bad response');
			setBadge(d.fresh != null ? d.fresh : (d.unread || 0));
			list.replaceChildren(...(
				d.items.length
					? d.items.map(itemElement)
					: [makeNode('div', 'notif-empty', t('notif.empty'))]
			));
		} catch (e) {
			list.replaceChildren(
				makeNode('div', 'notif-empty', t('common.connection_error'))
			);
		} finally {
			loading = false;
		}
	}

	function open() {
		pop.hidden = false;
		btn.setAttribute('aria-expanded', 'true');
		loadList();
		FHApi.post('notification_seen', {})
			.then(function (d) { if (d && d.success) setBadge(0); })
			.catch(function () { });
	}

	function close() {
		pop.hidden = true;
		btn.setAttribute('aria-expanded', 'false');
	}

	btn.addEventListener('click', function (e) {
		e.preventDefault();
		if (pop.hidden) open(); else close();
	});

	list.addEventListener('click', function (e) {
		var row = e.target.closest('[data-id]');
		if (!row || !row.classList.contains('is-unread')) return;
		markUnread(row, false);
		FHApi.post('notification_read', { ids: [Number(row.dataset.id)] })
			.then(function () { refreshCount(); })
			.catch(function () { });
	});

	var readAll = document.getElementById('notifReadAll');
	if (readAll) {
		readAll.addEventListener('click', async function () {
			try {
				var d = await FHApi.post('notification_read', { all: true });
				if (d && d.success) {
					setBadge(0);
					list.querySelectorAll('.is-unread').forEach(function (row) { markUnread(row, false); });
				}
			} catch (e) { }
		});
	}

	document.addEventListener('click', function (e) {
		if (!pop.hidden && !e.target.closest('#notifWrap')) close();
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && !pop.hidden) { close(); btn.focus(); }
	});

	function startPolling() {
		stopPolling();
		pollTimer = setInterval(refreshCount, POLL_MS);
	}
	function stopPolling() {
		if (pollTimer) clearInterval(pollTimer);
		pollTimer = null;
	}
	var started = false;
	function start() {
		wrap.hidden = false;
		if (started) return;
		started = true;
		refreshCount();
		startPolling();
	}
	document.addEventListener('visibilitychange', function () {
		if (!started) return;
		if (document.hidden) {
			stopPolling();
		} else {
			refreshCount();
			startPolling();
		}
	});

	document.addEventListener('fh:languagechange', function () {
		setBadge(fresh);
		if (!pop.hidden) loadList();
	});
	if (wrap.hidden) document.addEventListener('fh:signedin', start);
	else start();

	window.FHNotify = {
		itemElement: itemElement,
		ago: ago,
		refreshCount: refreshCount,
		setBadge: setBadge,
		markUnread: markUnread
	};
})();
