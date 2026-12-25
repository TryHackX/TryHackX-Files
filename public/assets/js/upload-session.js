(function () {
	'use strict';

	const RENEW_BEFORE_MS = 15 * 60 * 1000;
	const CLOSED_CODES = ['banned', 'maintenance', 'drop_box'];
	const { node: makeNode } = window.FHUi;
	const isClosed = answer => CLOSED_CODES.includes(answer.code);

	function create({ own = null, maxSize, onMaxSize }) {
		const storage = window.FHStorage.session;
		const captcha = !own && window.FHCaptcha.settings.enabled;
		const [tokenKey, expiryKey] = own ? [own.key, own.key + ':until'] : ['uploadToken', 'uploadTokenExpiry'];
		const lifetimeMs = window.FHCaptcha.settings.lifetime * 60 * 1000;
		let largest = maxSize;
		let session = null;
		let ready = Promise.resolve();

		function open(token, expires, info = {}) {
			session = token ? { token, expires, limit: Number(info.files_limit) || 0, before: Number(info.files_uploaded) || 0, own: 0 } : null;
			show();
		}

		const left = () => (session.limit > 0 ? Math.max(0, session.limit - session.before - session.own) : Infinity);
		const usable = () => Boolean(session) && session.expires > Date.now() && left() > 0;

		function store(answer) {
			const expires = Date.now() + lifetimeMs;
			storage.set(tokenKey, answer.token);
			storage.set(expiryKey, String(expires));
			open(answer.token, expires, answer);
		}

		function drop() {
			session = null;
			storage.remove(tokenKey);
			storage.remove(expiryKey);
			show();
		}

		function show() {
			const line = document.getElementById('sessionInfo');
			if (!line) return;
			if (!captcha || !session) {
				line.replaceChildren();
				return;
			}
			const minutes = Math.max(0, Math.floor((session.expires - Date.now()) / 60000));
			const parts = [window.t('up.session') + ' ', makeNode('span', '', minutes + ' ' + window.t('up.minutes'))];
			if (session.limit > 0) parts.push(' | ' + window.t('up.files_left') + ' ', makeNode('span', '', left() + '/' + session.limit));
			line.replaceChildren(...parts);
		}

		const info = (token, params = {}) => window.FHApi.get('token_info', params, token ? { headers: { 'X-Upload-Token': token } } : {});

		function takeLimit(answer) {
			const bytes = Number(answer && answer.max_size) || 0;
			if (bytes <= 0 || bytes === largest) return;
			largest = bytes;
			onMaxSize(bytes);
		}

		async function read() {
			const token = session ? session.token : '';
			try {
				const answer = await info(token);
				takeLimit(answer);
				if (!session || session.token !== token) return;
				if (answer.success && answer.valid) open(token, session.expires, answer);
				else if (answer.valid === false) drop();
			} catch (error) { return; }
		}

		async function request() {
			try {
				const answer = await (own ? own.open() : window.FHApi.post('verify_captcha', {}));
				if (!answer) return { given: false };
				if (answer.success && answer.token) {
					store(answer);
					return { ready: true };
				}
				return { wait: Number(answer.retry_after) || 0, closed: isClosed(answer) ? answer.error : '' };
			} catch (error) {
				return { lost: true };
			}
		}

		function dropIfEnding() {
			if (captcha && session && session.expires - Date.now() < Math.min(RENEW_BEFORE_MS, lifetimeMs / 4)) drop();
		}

		document.addEventListener('fh:languagechange', show);
		if (!own) {
			window.FHUploadSession.subscribe((token, expires) => {
				open(token, Number(expires) || 0);
				ready = read();
			});
		}
		const kept = storage.get(tokenKey);
		const keptUntil = Number(storage.get(expiryKey)) || 0;
		if (kept && keptUntil > Date.now()) {
			open(kept, keptUntil);
			ready = read();
		} else if (kept) {
			drop();
		}

		return {
			captcha, drop, dropIfEnding, info, isClosed, request, show, store, takeLimit, usable,
			current: () => session,
			largest: () => largest,
			ready: () => ready,
			setLargest(bytes) {
				largest = bytes;
				read();
			}
		};
	}

	window.FHUploadTokens = { create };
}());
