(function () {
	'use strict';

	var api = window.FHApi;
	if (!api) {
		return;
	}
	var tr = function (key, params) {
		return typeof window.t === 'function' ? window.t(key, params) : key;
	};
	var original = { get: api.get, poll: api.poll, post: api.post, postForm: api.postForm };
	var pending = null;
	var declined = false;
	var MARGIN = 30000;
	var left = readLeft();
	var recentUntil = Date.now() + left.recent;
	var panelUntil = Date.now() + left.panel;

	function readLeft() {
		var config = window.FHUtil.readConfig('panelBootstrap');
		var span = function (value) { return typeof value === 'number' ? value * 1000 : Infinity; };
		return { recent: span(config.recentAuthLeft), panel: span(config.panelAuthLeft) };
	}

	function ensure(needsRecentPassword) {
		var until = needsRecentPassword ? Math.min(recentUntil, panelUntil) : panelUntil;
		return Date.now() < until - MARGIN ? Promise.resolve(true) : confirm();
	}

	function el(tag, attrs, text) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (name) {
			node.setAttribute(name, attrs[name]);
		});
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function buildDialog() {
		var bg = el('div', {
			class: 'modal-bg',
			id: 'reauthModal',
			role: 'dialog',
			'aria-modal': 'true',
			'aria-labelledby': 'reauthModalTitle',
			'data-fh-runtime': ''
		});
		var modal = el('div', { class: 'modal' });
		var header = el('div', { class: 'modal-header' });
		header.appendChild(el('h3', { id: 'reauthModalTitle' }, tr('panel.reauth.title')));
		var body = el('div', { class: 'modal-body' });
		var intro = el('p', {}, tr('panel.reauth.action_msg'));
		var message = el('div', { class: 'auth-message', id: 'reauthModalMessage', role: 'alert' });
		var form = el('form', { id: 'reauthModalForm', autocomplete: 'off' });
		var group = el('div', { class: 'form-group' });
		var label = el('label', { for: 'reauthModalPassword' }, tr('panel.modal.password'));
		var input = el('input', {
			type: 'password',
			id: 'reauthModalPassword',
			class: 'auth-input',
			required: 'required',
			maxlength: '1024',
			autocomplete: 'current-password',
			'aria-describedby': 'reauthModalMessage'
		});
		group.appendChild(label);
		group.appendChild(input);
		var buttons = el('div', { class: 'modal-btns' });
		var cancel = el('button', { type: 'button', class: 'btn' }, tr('common.cancel'));
		var submit = el('button', { type: 'submit', class: 'btn btn-primary' }, tr('panel.modal.confirm'));
		buttons.appendChild(cancel);
		buttons.appendChild(submit);
		form.appendChild(group);
		form.appendChild(buttons);
		body.appendChild(intro);
		body.appendChild(message);
		body.appendChild(form);
		modal.appendChild(header);
		modal.appendChild(body);
		bg.appendChild(modal);
		document.body.appendChild(bg);
		window.FHUi.addEyes(bg);
		return { bg: bg, form: form, input: input, cancel: cancel, submit: submit, message: message };
	}

	function open(dialog) {
		if (typeof window.openModal === 'function') {
			window.openModal('reauthModal');
		} else {
			dialog.bg.classList.add('show');
		}
		setTimeout(function () { dialog.input.focus(); }, 60);
	}

	function close(dialog) {
		if (typeof window.closeModal === 'function') {
			window.closeModal('reauthModal');
		} else {
			dialog.bg.classList.remove('show');
		}
		dialog.bg.remove();
	}

	function askForPassword() {
		if (pending) {
			return pending;
		}
		pending = new Promise(function (resolve) {
			var dialog = buildDialog();
			var done = false;
			var finish = function (ok) {
				if (done) {
					return;
				}
				done = true;
				close(dialog);
				pending = null;
				resolve(ok);
			};
			dialog.cancel.addEventListener('click', function () { finish(false); });
			dialog.bg.addEventListener('keydown', function (event) {
				if (event.key === 'Escape') {
					if (typeof event.preventDefault === 'function') event.preventDefault();
					if (typeof event.stopPropagation === 'function') event.stopPropagation();
					finish(false);
				}
			});
			dialog.bg.addEventListener('click', function (event) {
				if (event.target === dialog.bg) {
					finish(false);
				}
			});
			dialog.bg.addEventListener('fh:modal-dismissed', function () { finish(false); });
			dialog.form.addEventListener('submit', function (event) {
				event.preventDefault();
				var password = dialog.input.value;
				if (!password) {
					return;
				}
				dialog.submit.disabled = true;
				original.post('user_reauth', { password: password }).then(function (data) {
					if (data && data.success) {
						finish(true);
						return;
					}
					dialog.message.textContent = (data && data.error) || tr('api.bad_password');
					dialog.message.className = 'auth-message error show';
					dialog.input.value = '';
					dialog.input.focus();
				}).catch(function () {
					dialog.message.textContent = tr('common.connection_error');
					dialog.message.className = 'auth-message error show';
				}).finally(function () {
					dialog.submit.disabled = false;
				});
			});
			open(dialog);
		});
		return pending;
	}

	function confirm(options) {
		if (declined && options && options.quiet) {
			return Promise.resolve(false);
		}
		return askForPassword().then(function (confirmed) {
			declined = !confirmed;
			if (confirmed) {
				recentUntil = Date.now() + 600000;
				panelUntil = Date.now() + left.panel;
			}
			return confirmed;
		});
	}

	function repeatAfterPassword(send, options) {
		return send().then(function (data) {
			if (!data || data.code !== 'recent_auth_required') {
				return data;
			}
			return confirm(options).then(function (confirmed) {
				return confirmed ? send() : data;
			});
		});
	}

	function guard(call, options) {
		return function () {
			var args = arguments;
			return repeatAfterPassword(function () { return call.apply(api, args); }, options);
		};
	}

	api.get = guard(original.get);
	api.poll = guard(original.poll, { quiet: true });
	api.post = guard(original.post);
	api.postForm = guard(original.postForm);
	window.FHReauth = Object.freeze({ confirm: confirm, ensure: ensure });
}());
