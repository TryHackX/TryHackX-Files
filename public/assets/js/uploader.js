(function () {
	'use strict';

	const { formatSize, formatDuration } = window.FHUtil;
	const { msg, setText, textOf } = window.FHLang;
	const { node: makeNode, button: makeButton, confirmClick } = window.FHUi;
	const byId = id => document.getElementById(id);

	const BIG_UPLOAD = 20 * 1024 * 1024;
	const ASK_BEFORE = 8 * 1024 * 1024;
	const LONG_UPLOAD_MS = 10000;
	const SPEED_WINDOW_MS = 5000;
	const AUTO_RETRIES = 3;
	const BACK_ONLINE_MS = 10000;
	const STATUS_POLL_MS = 4000;
	const STATUS_POLL_MAX_MS = 30000;
	const LONG_LIST = 8;

	function describeFailure(status, body, maxSize) {
		let detail = '';
		let code = '';
		try {
			const parsed = JSON.parse(body || '') || {};
			detail = String(parsed.detail || parsed.error || '');
			code = String(parsed.code || '');
		} catch (error) { detail = ''; }

		if (code === 'password') return { password: true };
		if (code === 'drop_box') return { main: msg('up.refused'), sub: msg(/closed/.test(detail) ? 'up.box_closed' : /files/.test(detail) ? 'up.box_files' : 'up.box_full') };
		if (code === 'maintenance') return { main: msg('up.refused'), sub: detail };
		if (code === 'blocked_file') return { main: msg('up.refused'), sub: msg('up.against_rules') };
		if (status === 413) {
			const max = detail.match(/max\s+(\d+(?:\.\d+)?)\s*MiB/i);
			return { main: msg('up.too_big'), sub: msg('up.max_size', { size: formatSize(max ? Number(max[1]) * 1024 * 1024 : maxSize) }) };
		}
		if (status === 400 && /empty/i.test(detail)) return { main: msg('up.empty_file'), sub: msg('up.empty_file_sub') };
		if (status === 507 && /daily/i.test(detail)) return { main: msg('up.refused'), sub: msg('up.guest_daily') };
		if (status === 507) return { main: msg('up.no_space'), sub: msg(/quota/i.test(detail) ? 'up.quota_full' : 'up.storage_full') };
		if (status === 429 && /session/i.test(detail)) return { session: 'up.session_limit' };
		if (status === 429) return { main: msg('up.error'), sub: msg('up.too_many'), retry: true };
		if (status === 403) {
			if (/inactive/i.test(detail)) return { main: msg('up.refused'), sub: msg('up.account_inactive') };
			if (/banned/i.test(detail)) return { main: msg('up.refused'), sub: msg('up.banned') };
			if (detail === '' || /token|captcha/i.test(detail)) return { session: 'up.verify_expired' };
			return { main: msg('up.refused'), sub: '' };
		}
		if (status >= 500 || status === 0) return { main: msg('up.error'), sub: msg('up.try_again'), retry: true };
		return { main: msg('up.refused'), sub: '' };
	}

	function create(config) {
		const session = window.FHUploadTokens.create({ own: config.session, maxSize: config.maxSize, onMaxSize: config.onMaxSize });
		const parts = window.FHUploadParts.create({
			url: config.uploadUrl,
			partSize: config.partSize,
			owner: () => (config.session ? config.session.key : currentUser()),
			refusal: (status, text) => describeFailure(status, text, session.largest()),
			headers: optionHeaders,
			forgotten: passwordForgotten,
			onProgress: showProgress,
			onWait: (entry, wait, received) => show(entry, 'uploading', msg('up.waiting_net'), msg('up.retry_in', { time: formatDuration(wait / 1000) }), Math.round((received / entry.size) * 100))
		});
		const parallel = Math.max(1, Number(config.parallel) || 1);
		const blocked = new Set(config.blocked || []);
		const options = config.options;
		const entries = new Map();
		const polled = new Set();
		const folders = new Set();
		const list = byId('fileList');
		const bar = byId('queueBar');

		let pumping = false;
		let pumpAgain = false;
		let heldUntil = 0;
		let backOnlineAt = -Infinity;
		let pollDelay = STATUS_POLL_MS;
		let pollTimer = null;
		let asking = false;

		const all = () => Array.from(entries.values());
		const withStatus = status => all().filter(entry => entry.status === status);
		const announce = text => { const box = byId('uploadStatus'); if (box) setText(box, text); };

		function hold(seconds) {
			heldUntil = Date.now() + seconds * 1000;
			countDown();
		}

		function countDown() {
			const left = Math.ceil((heldUntil - Date.now()) / 1000);
			withStatus('pending').forEach(entry => setText(entry.sub, left > 0 ? msg('up.retry_in', { time: formatDuration(left) }) : ''));
			if (left > 0) {
				setTimeout(countDown, 1000);
				return;
			}
			heldUntil = 0;
			pump();
		}

		async function pump() {
			if (pumping) {
				pumpAgain = true;
				return;
			}
			pumping = true;
			try {
				await session.ready();
				do {
					pumpAgain = false;
					while (await startNext());
				} while (pumpAgain);
			} finally {
				pumping = false;
				showBar();
			}
		}

		async function startNext() {
			const next = withStatus('pending')[0];
			const running = withStatus('uploading').length;
			if (!next || running >= parallel || heldUntil) return false;
			const key = parts.keyOf(next);
			if (key) {
				sendInParts(next, key);
				return true;
			}
			if (session.usable()) {
				if (next.size >= ASK_BEFORE && !next.asked) await askBefore(next);
				else if (parts.suits(next)) sendInParts(next, '');
				else send(next);
				return true;
			}
			if (session.captcha) {
				if (running === 0) askForCaptcha();
				return false;
			}
			const opened = await session.request();
			if (opened.wait) hold(opened.wait);
			else if (!opened.ready) {
				const reason = opened.closed
					? { main: msg('up.refused'), sub: opened.closed }
					: { main: msg(opened.given === false ? 'up.verify_needed' : 'up.session_failed'), retry: true, lost: opened.lost };
				withStatus('pending').forEach(entry => fail(entry, reason));
			}
			return Boolean(opened.ready);
		}

		async function askBefore(entry) {
			const { token } = session.current();
			entry.asked = true;
			let answer;
			try {
				answer = await session.info(token, { size: entry.size });
			} catch (error) { return; }
			if (entries.get(entry.id) !== entry || !session.current() || session.current().token !== token) return;
			session.takeLimit(answer);
			if (answer.valid === false) {
				renew(entry, token, 'up.verify_expired');
			} else if (session.isClosed(answer)) {
				fail(entry, { main: msg('up.refused'), sub: answer.error });
			} else if (answer.refused) {
				const failure = describeFailure(answer.refused.status, JSON.stringify(answer.refused), session.largest());
				if (failure.session) renew(entry, token, failure.session);
				else fail(entry, failure);
			}
		}

		function takeOptions(entry) {
			if (entry.options) return true;
			const { chosen, problem } = options.take();
			if (problem) {
				fail(entry, { main: msg('up.refused'), sub: msg(problem), retry: true });
				return false;
			}
			entry.options = chosen;
			return true;
		}

		function queue(entry) {
			if (!takeOptions(entry)) return;
			entry.asked = false;
			entry.status = 'pending';
			entry.lost = false;
			show(entry, 'pending', msg('up.pending'), '');
		}

		function fail(entry, reason) {
			entry.status = 'error';
			entry.retry = Boolean(reason.retry);
			entry.lost = Boolean(reason.lost);
			const waits = entry.lost && entry.tries < AUTO_RETRIES && window.navigator.onLine === false;
			show(entry, entry.retry ? 'error-network' : 'error', reason.main, waits ? msg('up.net_wait') : (reason.sub ?? msg('up.click_retry')));
			announce(msg('up.said_failed', { name: entry.name, reason: textOf(reason.main) }));
			showBar();
			if (entry.lost && Date.now() - backOnlineAt < BACK_ONLINE_MS) setTimeout(resumeLost, 1000);
		}

		function retry(entry) {
			queue(entry);
			pump();
		}

		function resumeLost() {
			const lost = withStatus('error').filter(entry => entry.lost && entry.tries < AUTO_RETRIES);
			lost.forEach(entry => {
				entry.tries += 1;
				queue(entry);
			});
			if (lost.length) pump();
		}

		function renew(entry, usedToken, reason) {
			if (session.current() && session.current().token === usedToken) session.drop();
			if (entry.renewed && !session.captcha) {
				fail(entry, { main: msg('up.session_failed'), retry: true });
				return;
			}
			entry.renewed = true;
			queue(entry);
			if (session.captcha) show(entry, 'pending', msg(reason), msg('up.verify_resume'));
		}

		const currentUser = () => (window.FHSession ? window.FHSession.userId() : 0);
		const cutByAdmin = () => ({ main: msg('up.cancelled_admin'), sub: msg('up.cancelled_admin_sub') });

		function begin(entry, used) {
			const random = window.crypto.getRandomValues(new Uint8Array(16));
			let ended = false;
			entry.status = 'uploading';
			entry.startedAt = Date.now();
			entry.clientId = Array.from(random, byte => byte.toString(16).padStart(2, '0')).join('');
			entry.user = currentUser();
			entry.cutByAdmin = false;
			entry.stopped = false;
			entry.samples = [];
			if (used) used.own += 1;
			show(entry, 'uploading', msg('up.uploading'), '0%', 0);
			announce(msg('up.said_started', { name: entry.name }));
			session.show();
			polled.add(entry);
			schedulePoll();
			return (success, then) => {
				if (ended) return;
				ended = true;
				polled.delete(entry);
				entry.abort = null;
				if (used && !success) used.own -= 1;
				if (entries.has(entry.id)) then();
				session.show();
				showBar();
				pump();
			};
		}

		function showProgress(entry, sent) {
			const now = Date.now();
			entry.samples.push([now, sent]);
			entry.samples = entry.samples.filter((sample, index) => now - sample[0] <= SPEED_WINDOW_MS || index === entry.samples.length - 1);
			const percent = Math.round((sent / entry.size) * 100);
			const [since, before] = entry.samples[0];
			const speed = now - since > 300 ? Math.max(0, sent - before) / ((now - since) / 1000) : 0;
			const left = speed > 0 ? (entry.size - sent) / speed : 0;
			const parts = [percent + '%'];
			if (speed > 0) parts.push(formatSize(speed) + '/s');
			if (left > 1) parts.push(formatDuration(left));
			show(entry, 'uploading', msg('up.uploading'), parts.join(' · '), percent);
		}

		const tryAgain = sub => ({ main: msg('up.error'), sub: sub || msg('up.try_again'), retry: true });

		async function optionHeaders(entry, proof) {
			try {
				return { headers: await options.headers(entry.options, proof) };
			} catch (error) {
				return { failure: error.session && !proof.part_key ? { session: 'up.verify_expired' } : tryAgain(error.message) };
			}
		}

		function passwordForgotten(entry) {
			options.forgetPasswords();
			const again = !entry.passwordAgain;
			entry.passwordAgain = true;
			return again;
		}

		function settle(entry, failure, usedToken) {
			if (failure.password && passwordForgotten(entry)) queue(entry);
			else if (failure.session) renew(entry, usedToken, failure.session);
			else fail(entry, failure.password ? tryAgain() : failure);
		}

		async function send(entry) {
			const used = session.current();
			const end = begin(entry, used);
			const extra = await optionHeaders(entry, { upload_token: used.token });
			if (entry.stopped || extra.failure) {
				end(false, () => settle(entry, entry.stopped ? cutByAdmin() : extra.failure, used.token));
				return;
			}
			const xhr = new XMLHttpRequest();
			entry.abort = () => xhr.abort();
			xhr.upload.onprogress = event => {
				if (event.lengthComputable) showProgress(entry, entry.size * (event.loaded / event.total));
			};
			xhr.onload = () => {
				if (xhr.status >= 200 && xhr.status < 300) {
					const [serverId, token = ''] = xhr.responseText.split(':');
					end(true, () => succeed(entry, serverId, token));
				} else if (xhr.status === 409 && xhr.responseText.includes('"cancelled"')) {
					end(false, () => fail(entry, cutByAdmin()));
				} else {
					const failure = describeFailure(xhr.status, xhr.responseText, session.largest());
					end(false, () => settle(entry, failure, used.token));
				}
			};
			xhr.onerror = () => end(false, () => fail(entry, entry.cutByAdmin ? cutByAdmin() : { main: msg('up.net_error'), retry: true, lost: true }));
			xhr.onabort = () => end(false, () => fail(entry, entry.cutByAdmin ? cutByAdmin() : { main: msg('up.cancelled'), sub: '' }));

			xhr.open('POST', config.uploadUrl, true);
			xhr.setRequestHeader('X-Filename', encodeURIComponent(entry.name));
			xhr.setRequestHeader('Content-Type', 'application/octet-stream');
			xhr.setRequestHeader('X-Upload-ID', entry.clientId);
			xhr.setRequestHeader('X-Upload-Token', used.token);
			Object.entries(extra.headers).forEach(([name, value]) => xhr.setRequestHeader(name, value));
			xhr.send(entry.file);
		}

		async function sendInParts(entry, key) {
			const used = key ? null : session.current();
			const end = begin(entry, used);
			let outcome;
			try {
				outcome = await parts.send(entry, key, used ? used.token : '');
			} catch (error) {
				outcome = { failure: tryAgain() };
			}
			if (outcome.id) {
				end(true, () => succeed(entry, outcome.id, outcome.token));
			} else if (outcome.whole) {
				entry.whole = true;
				end(false, () => queue(entry));
			} else if (outcome.cut || entry.cutByAdmin) {
				end(false, () => fail(entry, cutByAdmin()));
			} else {
				end(false, () => settle(entry, outcome.failure, used ? used.token : ''));
			}
		}

		function succeed(entry, serverId, token) {
			entry.status = 'success';
			entry.renewed = false;
			entry.tries = 0;
			entry.passwordAgain = false;
			entry.result = Object.assign({ id: serverId, name: entry.name, size: entry.size, token, user: entry.user }, options.result(entry.options));
			show(entry, 'success', msg('up.done'), msg('up.uploaded'), 100);
			announce(msg('up.said_done', { name: entry.name }));
			config.onResult(entry.result);
		}

		function schedulePoll() {
			if (pollTimer === null && polled.size > 0) pollTimer = setTimeout(poll, pollDelay);
		}

		async function poll() {
			try {
				for (const entry of Array.from(polled)) {
					if (entry.status !== 'uploading') continue;
					const answer = await window.FHApi.get('upload_status', { id: entry.clientId });
					if (answer && answer.retry_after) {
						pollDelay = Math.min(STATUS_POLL_MAX_MS, Math.max(pollDelay * 2, Number(answer.retry_after) * 1000 || 0));
						break;
					}
					pollDelay = STATUS_POLL_MS;
					if (answer && answer.success && answer.status === 'cancelled' && entry.status === 'uploading') {
						entry.cutByAdmin = true;
						entry.stopped = true;
						if (entry.abort) entry.abort();
					}
				}
			} catch (error) {
				pollDelay = Math.min(STATUS_POLL_MAX_MS, pollDelay * 2);
			}
			pollTimer = null;
			schedulePoll();
		}

		function addRow(entry) {
			const row = makeNode('div', 'file-item');
			row.id = entry.id;
			entry.row = row;
			entry.progress = makeNode('div', 'file-progress');
			entry.progress.setAttribute('role', 'progressbar');
			entry.progress.setAttribute('aria-valuemin', '0');
			entry.progress.setAttribute('aria-valuemax', '100');
			entry.progress.setAttribute('aria-label', entry.name);
			const icon = makeNode('div', 'file-icon');
			icon.appendChild(window.fileIconElement(entry.name));
			const info = makeNode('div', 'file-info');
			const meta = makeNode('div', 'file-meta');
			meta.append(makeNode('span', '', formatSize(entry.size)), ...options.describe(entry.options || {}));
			const name = makeNode('div', 'file-name', entry.name);
			name.title = entry.path || entry.name;
			info.append(name, meta);
			const status = makeNode('div', 'file-status');
			entry.main = makeNode('span', 'file-status-main');
			entry.sub = makeNode('span', 'file-status-sub');
			status.append(entry.main, entry.sub);
			entry.actions = makeNode('div', 'file-actions');
			row.append(entry.progress, icon, info, status, entry.actions);
			list.appendChild(row);
		}

		function show(entry, look, main, sub, percent = 0) {
			entry.row.className = 'file-item ' + look;
			setText(entry.main, main);
			const again = look === 'error-network';
			const button = entry.sub.querySelector('button');
			if (again) {
				const link = makeNode('button', 'file-retry', sub);
				link.type = 'button';
				link.addEventListener('click', () => retry(entry));
				setText(entry.sub, '');
				entry.sub.replaceChildren(link);
			} else {
				if (button) button.remove();
				setText(entry.sub, sub);
			}
			entry.progress.style.width = percent + '%';
			entry.progress.setAttribute('aria-valuenow', String(percent));
			if (entry.look === look) return;
			entry.look = look;
			const remove = makeButton('file-btn remove', msg(entry.status === 'success' ? 'up.remove_delete' : 'up.remove'), 'fa-xmark', target => removeClicked(entry, target));
			entry.actions.replaceChildren(...(again
				? [makeButton('file-btn retry', msg('up.retry'), 'fa-arrow-rotate-right', () => retry(entry)), remove]
				: [remove]));
		}

		function showBar() {
			list.classList.toggle('is-long', entries.size > LONG_LIST);
			const failed = withStatus('error');
			const again = failed.filter(entry => entry.retry).length;
			bar.hidden = entries.size < 2;
			const params = { done: withStatus('success').length, all: entries.size, failed: failed.length };
			setText(byId('queueText'), msg(failed.length ? 'up.progress_failed' : 'up.progress', params));
			byId('queueRetry').hidden = again < 2;
			byId('queueClear').hidden = failed.length < 2;
			folders.forEach(tellFolder);
		}

		function tellFolder(folder) {
			const own = all().filter(entry => entry.folder === folder);
			if (own.some(entry => ['pending', 'uploading'].includes(entry.status))) return;
			config.onFolder(folder, own.filter(entry => entry.status === 'success').map(entry => entry.result.id));
			if (!own.length) folders.delete(folder);
		}

		function removeClicked(entry, button) {
			if (entry.status === 'success') {
				confirmClick(button, { icon: 'fa-trash', text: msg('up.remove_ask') }, async () => {
					button.disabled = true;
					if (await config.onDelete(entry.result)) drop(entry);
					else button.disabled = false;
				});
				return;
			}
			if (entry.status === 'uploading' && (entry.size > BIG_UPLOAD || Date.now() - entry.startedAt > LONG_UPLOAD_MS)) {
				confirmClick(button, { icon: 'fa-stop', text: msg('up.cancel_ask') }, () => cancel(entry));
				return;
			}
			cancel(entry);
		}

		function cancel(entry) {
			drop(entry);
			entry.stopped = true;
			if (entry.abort) entry.abort();
			parts.giveUp(entry);
			pump();
		}

		function drop(entry) {
			entries.delete(entry.id);
			entry.row.classList.add('removing');
			setTimeout(() => entry.row.remove(), 300);
			showBar();
		}

		function forget(serverId) {
			all().filter(entry => entry.result && entry.result.id === serverId).forEach(drop);
		}

		function refusal(file) {
			if (blocked.has(file.name.split('.').pop().toLowerCase())) return { main: msg('up.blocked'), sub: msg('up.blocked_sub') };
			if (file.size === 0) return { main: msg('up.empty_file'), sub: msg('up.empty_file_sub') };
			if (file.size > session.largest()) return { main: msg('up.too_big'), sub: msg('up.max_size', { size: formatSize(session.largest()) }) };
			return null;
		}

		function add(files, folder = null) {
			if (!withStatus('uploading').length) session.dropIfEnding();
			const repeated = [];
			if (folder) folders.add(folder);
			Array.from(files).forEach(file => {
				const path = (folder && folder.paths.get(file)) || '';
				const same = all().find(entry => entry.name === file.name && entry.size === file.size && entry.modified === file.lastModified && entry.path === path);
				if (same && same.status !== 'error') {
					repeated.push(file.name);
					return;
				}
				if (same) drop(same);
				const entry = {
					id: 'f-' + Math.random().toString(36).slice(2, 11), file, name: file.name, size: file.size, modified: file.lastModified, tries: 0, path, folder
				};
				const refused = refusal(file);
				const taken = refused ? {} : options.take();
				entry.options = taken.chosen;
				entries.set(entry.id, entry);
				addRow(entry);
				if (refused) fail(entry, refused);
				else queue(entry);
			});
			if (repeated.length) {
				window.FHUi.toast(repeated.length === 1
					? window.t('up.duplicate', { name: repeated[0] })
					: window.t('up.duplicates', { n: repeated.length, names: repeated.slice(0, 3).join(', ') + (repeated.length > 3 ? '…' : '') }));
			}
			showBar();
			pump();
		}

		async function askForCaptcha() {
			if (asking) return;
			asking = true;
			session.drop();
			const answer = await window.FHCaptcha.ask({ text: msg('captcha.subtitle') });
			asking = false;
			if (answer) {
				session.store(answer);
				pump();
			} else {
				withStatus('pending').forEach(entry => fail(entry, { main: msg('up.verify_needed'), retry: true }));
			}
		}

		byId('queueRetry').addEventListener('click', () => {
			withStatus('error').filter(entry => entry.retry).forEach(queue);
			pump();
		});
		byId('queueClear').addEventListener('click', () => withStatus('error').forEach(drop));

		window.addEventListener('beforeunload', event => {
			if (withStatus('uploading').length + withStatus('pending').length === 0) return undefined;
			event.preventDefault();
			event.returnValue = '';
			return '';
		});
		window.addEventListener('online', () => {
			backOnlineAt = Date.now();
			resumeLost();
		});
		return {
			add,
			forget,
			setMaxSize: session.setLargest
		};
	}

	window.FHUploader = { create };
}());
