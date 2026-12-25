(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

	let stack = [];

	const isOpen = modal => modal.classList.contains('show');
	const visible = element => element.offsetWidth > 0 || element.offsetHeight > 0;
	const focusable = modal => Array.from(modal.querySelectorAll(FOCUSABLE)).filter(visible);
	const entryOf = modal => stack.find(entry => entry.modal === modal);

	function top() {
		const known = stack.filter(entry => isOpen(entry.modal)).pop();
		if (known) return known.modal;
		const shown = document.querySelectorAll('.modal-bg.show, .auth-modal.show');
		return shown.length ? shown[shown.length - 1] : null;
	}

	function enter(modal) {
		const fields = focusable(modal);
		const first = fields.find(element => /^(INPUT|SELECT|TEXTAREA)$/.test(element.tagName)) || fields[0];
		if (first) setTimeout(() => { if (top() === modal) first.focus(); }, 50);
	}

	function open(id) {
		const modal = byId(id);
		if (!modal) return;
		const known = entryOf(modal);
		stack = stack.filter(entry => entry !== known);
		stack.push({ modal, back: known ? known.back : document.activeElement, changed: false });
		modal.classList.add('show');
		modal.style.zIndex = String(1000 + stack.length * 10);
		document.body.style.overflow = 'hidden';
		enter(modal);
	}

	function dismiss(modal) {
		if (!modal || !isOpen(modal)) return;
		modal.classList.remove('show');
		modal.style.zIndex = '';
		modal.querySelectorAll('.auth-message.show').forEach(clearMessage);
		const at = stack.findIndex(entry => entry.modal === modal);
		const [closed] = at >= 0 ? stack.splice(at, 1) : [];
		document.body.style.overflow = stack.length ? 'hidden' : '';
		if (closed && stack[at]) {
			if (modal.contains(stack[at].back)) stack[at].back = closed.back;
		} else if (closed) {
			giveBack(closed.back);
		}
		modal.dispatchEvent(new CustomEvent('fh:modal-dismissed'));
	}

	function giveBack(element) {
		if (element && element.isConnected && visible(element)) element.focus();
		else if (top()) enter(top());
	}

	const close = id => dismiss(byId(id));

	function leave(modal, how) {
		const entry = entryOf(modal);
		const secret = Array.from(modal.querySelectorAll('[data-guard="secret"]')).some(visible);
		if (secret && how !== 'cross') {
			window.FHUi.toast(t('panel.modal.only_once'), { type: 'info', key: 'only-once' });
		} else if (secret || !entry || !entry.changed) {
			dismiss(modal);
		} else if (how !== 'beside') {
			confirm(t('panel.modal.leave_title'), t('panel.modal.leave_q'), () => dismiss(modal), {
				icon: 'fa-pen', confirmLabel: t('panel.modal.leave')
			});
		}
	}

	const leaveModal = element => leave(element.closest('.modal-bg, .auth-modal'), 'cross');

	function clearMessage(box) {
		clearTimeout(box._timer);
		box.classList.remove('show');
		box.textContent = '';
	}

	function say(id, text, type, timeout = 3000) {
		const box = byId(id);
		if (!box) return;
		clearTimeout(box._timer);
		box.setAttribute('role', type === 'error' ? 'alert' : 'status');
		box.textContent = String(text ?? '');
		box.className = 'auth-message' + (box.textContent ? ' show ' + (type || '') : '');
		if (box.textContent && type !== 'error' && timeout) box._timer = setTimeout(() => clearMessage(box), timeout);
	}

	let agreed = null;

	function confirm(title, message, callback, opts = {}) {
		byId('confirmTitle').textContent = title;
		byId('confirmMessage').textContent = message;
		const lines = (opts.names || []).concat(opts.more ? [t('panel.pick.more_names', { n: opts.more })] : []);
		byId('confirmNames').replaceChildren(...lines.map(line => window.FHUi.node('li', '', line)));
		byId('confirmNames').hidden = !lines.length;

		const danger = opts.danger !== false;
		const button = byId('confirmBtn');
		button.textContent = opts.confirmLabel || t('panel.modal.confirm');
		button.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
		byId('confirmIcon').className = 'fa-solid ' + (opts.icon || (danger ? 'fa-triangle-exclamation' : 'fa-circle-question'));

		agreed = callback;
		open('confirmModal');
	}

	function confirmAction() {
		const run = agreed;
		agreed = null;
		close('confirmModal');
		if (run) run();
	}

	document.addEventListener('keydown', event => {
		const modal = top();
		if (!modal) return;
		if (event.key === 'Tab') {
			const fields = focusable(modal);
			if (!fields.length) return;
			const edge = event.shiftKey ? fields[0] : fields[fields.length - 1];
			if (document.activeElement !== edge && modal.contains(document.activeElement)) return;
			event.preventDefault();
			(event.shiftKey ? fields[fields.length - 1] : fields[0]).focus();
		}
		if (event.key === 'Enter' && event.target.matches?.('input[type="search"]') && event.target.form) event.preventDefault();
		if (event.key === 'Escape' && !event.repeat && !event.defaultPrevented) {
			event.preventDefault();
			leave(modal, 'escape');
		}
	});

	let pressed = null;
	document.addEventListener('mousedown', event => { pressed = event.target; });
	document.addEventListener('mouseup', event => {
		if (event.target === pressed && pressed.matches('.modal-bg.show, .auth-modal.show')) leave(pressed, 'beside');
	});

	['input', 'change'].forEach(type => document.addEventListener(type, event => {
		const modal = event.target.closest('[data-guard="form"]');
		const entry = modal && entryOf(modal);
		if (entry) entry.changed = true;
	}));

	function forgetErrors(event) {
		const attempt = event.type === 'keydown' ? event.key === 'Enter' : event.type === 'submit' || event.target.closest('button');
		const place = attempt && event.target.closest('.modal-bg, .auth-modal, .settings-section');
		if (place) place.querySelectorAll('.auth-message.error.show').forEach(clearMessage);
	}
	['click', 'submit', 'keydown'].forEach(type => document.addEventListener(type, forgetErrors, true));

	window.FHPanelDialogs = Object.freeze({ open, close, leaveModal, say, confirm, confirmAction });
}());
