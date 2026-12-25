(function () {
	'use strict';

	const KEY = 'recentUploads';
	const MOST = 100;
	const DAY = 86400;
	const { msg, setText } = window.FHLang;
	const { node, button, confirmClick } = window.FHUi;
	const byId = id => document.getElementById(id);
	const now = () => Math.floor(Date.now() / 1000);
	const isEntry = file => file && [file.id, file.name, file.token].every(part => typeof part === 'string') && file.at > 0;

	function create({ days, results, describe, copy, onDelete }) {
		const box = byId('recentUploads');
		if (!box) return { keep() {}, forget() {}, draw() {} };
		const ask = byId('recentAsk');
		const states = new Map();
		const ofGuest = () => results().filter(file => !file.user && file.token);

		function read() {
			let kept = {};
			try { kept = JSON.parse(window.FHStorage.local.get(KEY)) || {}; } catch (error) { kept = {}; }
			const files = Array.isArray(kept.files) ? kept.files.filter(file => isEntry(file) && file.at > now() - days * DAY) : [];
			return { on: typeof kept.on === 'boolean' ? kept.on : null, files };
		}

		function write(on, files) {
			window.FHStorage.local.set(KEY, JSON.stringify({ on, files: files.slice(-MOST) }));
			draw();
		}

		function withFile(files, file) {
			const old = files.find(one => one.id === file.id);
			return files.filter(one => one !== old).concat([{
				id: file.id, name: file.name, token: file.token, at: old ? old.at : now(), hasPassword: Boolean(file.hasPassword),
				until: file.until || 0, limit: file.limit || 0, once: Boolean(file.once)
			}]);
		}

		function keep(file) {
			const { on, files } = read();
			if (on && !file.user && file.token) write(on, withFile(files, file));
			else draw();
		}

		function forget(id) {
			const { on, files } = read();
			write(on, files.filter(file => file.id !== id));
		}

		function decide(on) {
			write(on, on ? ofGuest().reduce(withFile, read().files) : []);
		}

		function row(file) {
			const url = window.FHUtil.shareUrl('file', file.id);
			const state = states.get(file.id) || {};
			const name = node('a', 'result-name', file.name);
			Object.assign(name, { href: url, target: '_blank', rel: 'noopener noreferrer', title: file.name });
			const info = node('div', 'result-info');
			info.append(name, node('div', 'result-url', msg('up.recent_sent', { date: window.FHUtil.formatDay(file.at) })));
			const chips = state.closed
				? [node('span', 'option-chip', msg('up.recent_closed'))]
				: describe({ password: file.hasPassword, until: state.until ?? file.until, limit: file.limit, once: file.once });
			if (chips.length) {
				const options = node('div', 'result-options');
				options.append(...chips);
				info.append(options);
			}
			const actions = node('div', 'result-actions');
			actions.append(
				button('result-btn', msg('common.copy'), 'fa-copy', target => copy(target, url)),
				button('result-btn danger', msg('up.remove_delete'), 'fa-trash', target => {
					confirmClick(target, { text: msg('up.remove_ask') }, async () => {
						target.disabled = true;
						if (!await onDelete(file)) target.disabled = false;
					});
				})
			);
			const line = node('div', 'recent-item');
			line.append(info, actions);
			return line;
		}

		function draw() {
			const { on, files } = read();
			const present = new Set(results().map(file => file.id));
			const older = files.filter(file => !present.has(file.id)).reverse();
			box.hidden = !older.length;
			setText(byId('recentCount'), String(older.length));
			byId('recentList').replaceChildren(...older.map(row));
			ask.hidden = !ofGuest().length;
			setText(byId('recentAskText'), msg({ true: 'up.recent_on', false: 'up.recent_off', null: 'up.recent_ask' }[on], { n: days }));
			byId('recentYes').hidden = on === true;
			byId('recentNo').hidden = on === false;
			setText(byId('recentNo'), msg(on ? 'up.recent_stop' : 'up.recent_no'));
		}

		async function check() {
			const asked = read().files.map(file => file.id);
			if (!asked.length) return;
			let answer;
			try {
				answer = await window.FHApi.get('files_state', { ids: asked.join(',') });
			} catch (error) { return; }
			if (!answer.success) return;
			Object.entries(answer.files).forEach(([id, state]) => states.set(id, state));
			const { on, files } = read();
			write(on, files.filter(file => !asked.includes(file.id) || states.has(file.id)));
		}

		byId('recentYes').addEventListener('click', () => decide(true));
		byId('recentNo').addEventListener('click', () => decide(false));
		byId('recentClear').addEventListener('click', event => {
			confirmClick(event.currentTarget, { icon: 'fa-broom', text: msg('home.clear_ask') }, () => write(read().on, []));
		});
		draw();
		check();
		return { keep, forget, draw };
	}

	window.FHRecentUploads = Object.freeze({ create });
}());
