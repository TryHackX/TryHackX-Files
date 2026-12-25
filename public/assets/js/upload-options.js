(function () {
	'use strict';

	const KEPT = 'uploadOptions';
	const PASSWORD_MIN = 8;
	const DAY = 86400;
	const { msg, setText } = window.FHLang;
	const byId = id => document.getElementById(id);
	const NOTHING = Object.freeze({ password: '', days: 0, limit: 0, once: false });
	const tooShort = password => password.length > 0 && password.length < PASSWORD_MIN;
	const passwordKeys = new Map();

	function describe({ password, until, days, limit, once }) {
		const parts = [];
		if (password) parts.push(['fa-lock', msg('up.opt_has_password')]);
		if (until) parts.push(['fa-clock', msg('up.opt_until', { date: window.FHUtil.formatDay(until) })]);
		else if (days) parts.push(['fa-clock', msg('up.opt_days', { n: days })]);
		if (once) parts.push(['fa-fire', msg('up.opt_once_short')]);
		else if (limit) parts.push(['fa-download', msg('up.opt_limit_short', { n: limit })]);
		return parts.map(([icon, text]) => {
			const chip = window.FHUi.node('span', 'option-chip');
			chip.append(window.FHUi.icon(icon), window.FHUi.node('span', '', text));
			return chip;
		});
	}

	function passwordKey(password, proof) {
		if (!passwordKeys.has(password)) {
			passwordKeys.set(password, window.FHApi.post('upload_password', Object.assign({ password }, proof)).then(answer => {
				if (!answer.success) throw Object.assign(new Error(answer.error || ''), { session: answer.code === 'session' });
				setTimeout(() => passwordKeys.delete(password), (Number(answer.expires_in) || 3600) * 500);
				return answer.key;
			}).catch(error => {
				passwordKeys.delete(password);
				throw error;
			}));
		}
		return passwordKeys.get(password);
	}

	async function headers(chosen, proof) {
		const lines = {};
		if (chosen.days) lines['X-Expiry-Days'] = String(chosen.days);
		if (chosen.limit) lines['X-Max-Downloads'] = String(chosen.limit);
		if (chosen.once) lines['X-One-Time'] = '1';
		if (chosen.password) lines['X-Upload-Password'] = await passwordKey(chosen.password, proof);
		return lines;
	}

	const result = chosen => ({
		hasPassword: chosen.password !== '',
		until: chosen.days ? Math.floor(Date.now() / 1000) + chosen.days * DAY : 0,
		limit: chosen.limit,
		once: chosen.once
	});

	function panel() {
		const box = byId('uploadOptions');
		if (!box) return () => ({ chosen: NOTHING });
		const fields = { password: byId('uoPassword'), days: byId('uoDays'), limit: byId('uoLimit'), once: byId('uoOnce') };
		const note = byId('uoPasswordNote');

		const read = () => ({
			password: fields.password.value,
			days: Number(fields.days.value) || 0,
			limit: fields.once.checked ? 0 : Math.max(0, Math.floor(Number(fields.limit.value) || 0)),
			once: fields.once.checked
		});

		function draw() {
			const now = read();
			const bad = tooShort(now.password);
			fields.limit.disabled = now.once;
			byId('uploadOptionsSet').replaceChildren(...describe(now));
			fields.password.setAttribute('aria-invalid', String(bad));
			setText(note, msg(bad ? 'up.pw_too_short' : 'up.opt_password_hint'));
			note.classList.toggle('error', bad);
		}

		function keep() {
			const { days, limit, once } = read();
			if (days || limit || once) window.FHStorage.local.set(KEPT, JSON.stringify({ days, limit, once }));
			else window.FHStorage.local.remove(KEPT);
		}

		function restore() {
			let kept = {};
			try { kept = JSON.parse(window.FHStorage.local.get(KEPT)) || {}; } catch (error) { kept = {}; }
			const days = String(Number(kept.days) || 0);
			if (Array.from(fields.days.querySelectorAll('option')).some(option => option.value === days)) fields.days.value = days;
			fields.limit.value = Number(kept.limit) > 0 ? String(Math.floor(kept.limit)) : '';
			fields.once.checked = kept.once === true;
		}

		['input', 'change'].forEach(type => box.addEventListener(type, () => { draw(); keep(); }));
		byId('uoReveal').addEventListener('click', event => {
			const shown = fields.password.type === 'password';
			fields.password.type = shown ? 'text' : 'password';
			window.FHUi.press(event.currentTarget, shown);
		});
		restore();
		draw();

		return () => {
			const chosen = read();
			if (!tooShort(chosen.password)) return { chosen: Object.freeze(chosen) };
			box.open = true;
			fields.password.focus();
			return { problem: 'up.pw_too_short' };
		};
	}

	window.FHUploadOptions = Object.freeze({
		create: () => Object.freeze({ take: panel(), headers, describe, result, forgetPasswords: () => passwordKeys.clear() })
	});
}());
