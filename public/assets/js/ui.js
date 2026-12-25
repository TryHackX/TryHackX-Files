(function () {
	'use strict';

	var MAX_VISIBLE = 4;
	var TYPES = {
		success: 'fa-circle-check',
		error: 'fa-circle-xmark',
		copy: 'fa-copy',
		info: 'fa-circle-info'
	};
	var stack = null;
	var activeItems = [];

	function icon(name) {
		var glyph = document.createElement('i');
		glyph.className = 'fa-solid ' + name;
		glyph.setAttribute('aria-hidden', 'true');
		return glyph;
	}

	function node(tag, className, text) {
		var element = document.createElement(tag);
		if (className) element.className = className;
		if (text !== undefined) window.FHLang.setText(element, text);
		return element;
	}

	function button(className, title, iconName, handler) {
		var element = node('button', className);
		element.type = 'button';
		window.FHLang.setTitle(element, title);
		element.appendChild(icon(iconName));
		element.addEventListener('click', function (event) { handler(element, event); });
		return element;
	}

	function ensureStack() {
		if (stack && stack.isConnected) return stack;
		stack = document.createElement('div');
		stack.className = 'toast-stack';
		stack.setAttribute('data-fh-runtime', '');
		document.body.appendChild(stack);
		return stack;
	}

	function removeItem(item, immediate) {
		if (!item) return;
		if (item._fhToastTimer) {
			clearTimeout(item._fhToastTimer);
			item._fhToastTimer = null;
		}
		if (item._fhToastCleanup) {
			item._fhToastCleanup();
			item._fhToastCleanup = null;
		}
		item.classList.remove('show');
		var index = activeItems.indexOf(item);
		if (index !== -1) activeItems.splice(index, 1);
		var detach = function () {
			if (item.parentNode) item.parentNode.removeChild(item);
		};
		if (immediate) detach();
		else setTimeout(detach, 350);
	}

	function buildItem() {
		var item = node('div', 'toast-item');
		item.setAttribute('data-fh-runtime', '');
		item.setAttribute('aria-atomic', 'true');
		item.setAttribute('tabindex', '0');
		item.append(node('span', 'toast-icon'), node('span', 'toast-text'));
		return item;
	}

	function fill(item, type, message) {
		Object.keys(TYPES).forEach(function (name) { item.classList.toggle(name, name === type); });
		item.setAttribute('role', type === 'error' ? 'alert' : 'status');
		item.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
		item.querySelector('.toast-icon').replaceChildren(icon(TYPES[type]));
		item.querySelector('.toast-text').textContent = message;
	}

	function offer(item, action) {
		var old = item.querySelector('.toast-action');
		if (old) old.remove();
		if (!action) return;
		var button = node('button', 'btn btn-sm toast-action', action.label);
		button.type = 'button';
		button.addEventListener('click', function () {
			removeItem(item);
			action.run();
		});
		item.append(button);
	}

	function lifetime(type, message, wanted, action) {
		if (action) return 15000;
		var base = Number(wanted) > 0 ? Number(wanted) : (type === 'error' ? 6000 : 2600);
		return Math.min(12000, Math.max(base, 1500 + 60 * message.length));
	}

	function anchoredPosition(item, target) {
		if (!target || !target.isConnected) {
			removeItem(item);
			return;
		}
		var bounds = target.getBoundingClientRect();
		if (bounds.bottom < 0 || bounds.top > window.innerHeight
			|| bounds.right < 0 || bounds.left > window.innerWidth) {
			removeItem(item);
			return;
		}
		var left = bounds.left + bounds.width / 2 - item.offsetWidth / 2;
		var top = bounds.top - item.offsetHeight - 8;
		left = Math.max(5, Math.min(left, window.innerWidth - item.offsetWidth - 5));
		var below = top < 5;
		if (below) top = bounds.bottom + 8;
		item.classList.toggle('is-below', below);
		item.style.setProperty('--arrow', bounds.left + bounds.width / 2 - left + 'px');
		item.style.left = left + 'px';
		item.style.top = top + 'px';
	}

	function scheduleRemoval(item, duration) {
		if (item._fhToastTimer) clearTimeout(item._fhToastTimer);
		item._fhToastTimer = setTimeout(function () {
			removeItem(item);
		}, duration);
	}

	function toast(message, opts) {
		if (typeof opts === 'string') opts = { type: opts };
		opts = opts || {};

		var type = Object.prototype.hasOwnProperty.call(TYPES, opts.type) ? opts.type : 'info';
		var text = String(message);
		var key = typeof opts.key === 'string' ? opts.key.slice(0, 80) : '';
		var duration = lifetime(type, text, opts.duration, opts.action);
		var anchor = opts.target && typeof opts.target.getBoundingClientRect === 'function' ? opts.target : null;

		if (key) {
			for (var existingIndex = 0; existingIndex < activeItems.length; existingIndex++) {
				var existing = activeItems[existingIndex];
				if (existing.getAttribute('data-toast-key') === key && existing.parentNode) {
					fill(existing, type, text);
					offer(existing, opts.action);
					if (existing._fhToastPlace) existing._fhToastPlace();
					scheduleRemoval(existing, duration);
					return existing;
				}
			}
		}

		var item = buildItem();
		fill(item, type, text);
		offer(item, opts.action);
		if (key) item.setAttribute('data-toast-key', key);
		['mouseenter', 'focusin'].forEach(function (name) {
			item.addEventListener(name, function () { clearTimeout(item._fhToastTimer); });
		});
		['mouseleave', 'focusout'].forEach(function (name) {
			item.addEventListener(name, function () {
				if (activeItems.indexOf(item) !== -1) scheduleRemoval(item, duration);
			});
		});

		var host = anchor ? document.body : ensureStack();
		host.appendChild(item);
		activeItems.push(item);

		if (anchor) {
			item.classList.add('is-anchored');
			item.style.left = '-9999px';
			item.style.top = '-9999px';
			item.classList.add('show');
			anchoredPosition(item, anchor);
			var followTarget = function () {
				if (item.parentNode) anchoredPosition(item, anchor);
			};
			item._fhToastPlace = followTarget;
			window.addEventListener('scroll', followTarget, { passive: true, capture: true });
			window.addEventListener('resize', followTarget, { passive: true });
			item._fhToastCleanup = function () {
				window.removeEventListener('scroll', followTarget, { capture: true });
				window.removeEventListener('resize', followTarget);
			};
		} else {
			while (host.children.length > MAX_VISIBLE) removeItem(host.firstChild, true);
			requestAnimationFrame(function () {
				item.classList.add('show');
			});
		}

		scheduleRemoval(item, duration);
		return item;
	}

	function dismissLast() {
		removeItem(activeItems[activeItems.length - 1]);
	}

	document.addEventListener('keydown', function (event) {
		if (event.key !== 'Escape' || !activeItems.length) return;
		var focused = event.target && event.target.closest ? event.target.closest('.toast-item') : null;
		if (focused && activeItems.indexOf(focused) !== -1) removeItem(focused);
		else dismissLast();
	});

	function confirmClick(control, ask, run) {
		if (control._fhDisarm) {
			control._fhDisarm();
			run(control);
			return;
		}
		var before = Array.prototype.slice.call(control.childNodes);
		control.classList.add('is-armed');
		control.replaceChildren(icon(ask.icon || 'fa-trash'), node('span', '', ask.text));
		var timer = setTimeout(function () { control._fhDisarm(); }, 4000);
		control._fhDisarm = function () {
			clearTimeout(timer);
			control._fhDisarm = null;
			control.classList.remove('is-armed');
			control.replaceChildren.apply(control, before);
		};
	}

	function toggleTheme(button) {
		var theme = window.FHTheme.next();
		var name = window.t('theme.' + theme);
		Array.prototype.forEach.call(document.querySelectorAll('[data-fh-action="toggle-theme"]'), function (button) {
			button.title = window.t('nav.theme', { theme: name });
		});
		toast(window.t('nav.theme', { theme: name }), { key: 'theme', target: button });
		return theme;
	}
	var inFlight = Object.create(null);
	function singleFlight(key, task, control) {
		if (inFlight[key]) return Promise.resolve(undefined);
		inFlight[key] = true;
		var target = control && control.nodeType === 1 ? control : null;
		if (!target && typeof document !== 'undefined') {
			var active = document.activeElement;
			if (active && active.tagName === 'BUTTON') target = active;
		}
		var wasDisabled = target ? target.disabled : false;
		if (target) {
			target.disabled = true;
			target.setAttribute('aria-busy', 'true');
		}
		var release = function () {
			delete inFlight[key];
			if (target) {
				target.disabled = wasDisabled;
				target.removeAttribute('aria-busy');
			}
		};
		var result;
		try {
			result = Promise.resolve(task());
		} catch (error) {
			release();
			return Promise.reject(error);
		}
		return result.then(
			function (value) { release(); return value; },
			function (error) { release(); throw error; }
		);
	}

	document.addEventListener('click', function (event) {
		var trigger = event.target.closest ? event.target.closest('[data-fh-action]') : null;
		if (!trigger) return;
		if (trigger.getAttribute('data-fh-action') === 'toggle-theme') {
			toggleTheme(trigger);
		} else if (trigger.getAttribute('data-fh-action') === 'open-auth'
			&& typeof window.showAuthModal === 'function') {
			window.showAuthModal();
		}
	});

	/** A password whose window was closed is hidden again. */
	var closed = window.IntersectionObserver ? new IntersectionObserver(function (seen) {
		seen.forEach(function (entry) {
			if (!entry.isIntersecting && !entry.target.offsetParent) entry.target._fhShow(false);
		});
	}) : null;

	/** An eye inside the field that shows what was typed. */
	function addEye(input) {
		if (input._fhShow) return;
		var focused = document.activeElement === input;
		var look = window.getComputedStyle(input);
		var holder = node('span', 'pw-field');
		holder.style.margin = [look.marginTop, look.marginRight, look.marginBottom, look.marginLeft].join(' ');
		if (look.maxWidth !== 'none') holder.style.maxWidth = look.maxWidth;
		var control = button('pw-eye', window.FHLang.msg('common.show_password'), 'fa-eye', function () {
			show(input.type === 'password');
			input.focus({ preventScroll: true });
		});
		function show(on) {
			if (on === (input.type === 'text')) return;
			input.type = on ? 'text' : 'password';
			press(control, on);
			control.replaceChildren(icon(on ? 'fa-eye-slash' : 'fa-eye'));
		}
		press(control, false);
		input.style.margin = '0';
		input.replaceWith(holder);
		holder.append(input, control);
		if (focused) input.focus({ preventScroll: true });
		input._fhShow = show;
		if (input.form) {
			['submit', 'reset'].forEach(function (name) { input.form.addEventListener(name, function () { show(false); }); });
		}
		if (closed) closed.observe(input);
	}

	function addEyes(root) {
		Array.prototype.forEach.call((root || document).querySelectorAll('input[type="password"]'), addEye);
	}
	document.addEventListener('DOMContentLoaded', function () { addEyes(); });

	function passwordMeter(prefix, passId, confirmId) {
		var at = function (id) { return document.getElementById(id); };
		var pass = at(passId);
		var confirm = at(confirmId);
		if (!pass) return function () {};
		var bar = at(prefix + 'PwdBar');
		var note = at(prefix + 'PassMatch');
		var rules = [
			['Len', function (value) { return value.length >= (pass.minLength > 0 ? pass.minLength : 8); }],
			['Upper', function (value) { return /[A-Z]/.test(value); }],
			['Digit', function (value) { return /\d/.test(value); }],
			['Spec', function (value) { return /[^a-zA-Z0-9]/.test(value); }]
		];

		function say(state) {
			if (!confirm) return;
			confirm.classList.toggle('success', state === 'ok');
			confirm.classList.toggle('error', state === 'bad');
			if (!note) return;
			note.textContent = state === '' ? '' : state === 'ok' ? window.t('pwd.match_ok') : window.t('pwd.match_bad');
			note.className = 'field-status' + (state === '' ? '' : ' show status-' + state);
		}
		function compare(finished) {
			if (!confirm || !confirm.value) say('');
			else if (confirm.value === pass.value) say('ok');
			else say(finished || pass.value.indexOf(confirm.value) !== 0 ? 'bad' : '');
		}
		function rate() {
			var met = rules.filter(function (rule) {
				var ok = rule[1](pass.value);
				var item = at(prefix + 'Req' + rule[0]);
				if (item) item.classList.toggle('valid', ok);
				return ok;
			}).length;
			if (bar) {
				bar.style.width = (met / rules.length) * 100 + '%';
				bar.style.backgroundColor = met <= 1 ? 'var(--danger)' : met === 2 ? 'var(--warning)' : 'var(--success)';
			}
			compare(true);
		}

		pass.addEventListener('input', rate);
		if (at(prefix + 'Reqs')) pass.setAttribute('aria-describedby', prefix + 'Reqs');
		if (confirm) {
			confirm.addEventListener('input', function () { compare(false); });
			confirm.addEventListener('change', function () { compare(true); });
			if (note) {
				note.setAttribute('role', 'status');
				confirm.setAttribute('aria-describedby', note.id);
			}
		}
		return function () {
			if (bar) bar.style.width = '0%';
			rules.forEach(function (rule) {
				var item = at(prefix + 'Req' + rule[0]);
				if (item) item.classList.remove('valid');
			});
			pass.classList.remove('error', 'success');
			say('');
		};
	}

	function press(control, on) {
		control.classList.toggle('active', on);
		control.setAttribute('aria-pressed', String(Boolean(on)));
	}

	function dismissable(overlay) {
		var pressed = null;
		var hide = function () { overlay.classList.remove('show'); };
		overlay.addEventListener('mousedown', function (event) { pressed = event.target; });
		overlay.addEventListener('mouseup', function (event) {
			if (event.target === overlay && pressed === overlay) hide();
			pressed = null;
		});
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && overlay.classList.contains('show')) hide();
		});
		return hide;
	}

	window.FHUi = window.FHUi || {};
	window.FHUi.toast = toast;
	window.FHUi.press = press;
	window.FHUi.addEyes = addEyes;
	window.FHUi.passwordMeter = passwordMeter;
	window.FHUi.toggleTheme = toggleTheme;
	window.FHUi.singleFlight = singleFlight;
	window.FHUi.confirmClick = confirmClick;
	window.FHUi.dismissable = dismissable;
	window.FHUi.icon = icon;
	window.FHUi.node = node;
	window.FHUi.button = button;
	window.toggleTheme = toggleTheme;
})();

(function () {
	'use strict';

	var TEXT_ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];
	var SKIP_TAGS = { SCRIPT: 1, STYLE: 1 };
	var VALUE_TAGS = { TEXTAREA: 1 };
	var IGNORED_TAGS = { SCRIPT: 1, STYLE: 1, LINK: 1, NOSCRIPT: 1, TEMPLATE: 1, IFRAME: 1, INS: 1 };

	function comparable(node) {
		if (node.nodeType === 3) return /\S/.test(node.nodeValue || '');
		if (node.nodeType !== 1 || IGNORED_TAGS[node.nodeName]) return false;
		return !node.hasAttribute('data-fh-runtime');
	}

	function identity(node) {
		if (node.nodeType === 3) return '#text';
		var leading = String(node.getAttribute('class') || '').trim().split(/\s+/)[0];
		var id = node.hasAttribute('data-fh-runtime-id') ? '' : (node.getAttribute('id') || '');
		return node.nodeName + '#' + id + '.' + leading;
	}

	/** A password field stands here in a holder with its eye, and the page from the server has only the field. */
	function field(node) {
		return node.nodeType === 1 && node.classList.contains('pw-field') ? node.firstElementChild : node;
	}

	function align(live, fresh) {
		var liveKids = Array.prototype.filter.call(live.childNodes, comparable).map(field);
		var freshKids = Array.prototype.filter.call(fresh.childNodes, comparable);
		var pairs = [];
		var i;
		if (liveKids.length === freshKids.length) {
			for (i = 0; i < liveKids.length; i++) {
				if (identity(liveKids[i]) === identity(freshKids[i])) pairs.push([liveKids[i], freshKids[i]]);
			}
			return pairs;
		}
		var liveLonger = liveKids.length > freshKids.length;
		var shorter = liveLonger ? freshKids : liveKids;
		var longer = liveLonger ? liveKids : freshKids;
		var at = 0;
		for (i = 0; i < shorter.length; i++) {
			var wanted = identity(shorter[i]);
			while (at < longer.length && identity(longer[at]) !== wanted) at++;
			if (at === longer.length) return null;
			pairs.push(liveLonger ? [longer[at], shorter[i]] : [shorter[i], longer[at]]);
			at++;
		}
		return pairs;
	}

	function isPlaceholder(text) {
		var loading = window.I18N && window.I18N['common.loading'];
		return Boolean(loading) && String(text).trim() === loading;
	}

	function sync(live, fresh) {
		if (live.nodeType === 3 && fresh.nodeType === 3) {
			if (live.nodeValue !== fresh.nodeValue && /\p{L}/u.test(fresh.nodeValue) && !isPlaceholder(fresh.nodeValue)) {
				live.nodeValue = fresh.nodeValue;
			}
			return;
		}
		if (live.nodeType !== 1 || fresh.nodeType !== 1) return;
		if (live.nodeName !== fresh.nodeName || SKIP_TAGS[live.nodeName]) return;

		TEXT_ATTRS.forEach(function (a) {
			if (fresh.hasAttribute(a) && live.getAttribute(a) !== fresh.getAttribute(a)) {
				live.setAttribute(a, fresh.getAttribute(a));
			}
		});
		if (VALUE_TAGS[live.nodeName]) return;

		var pairs = align(live, fresh);
		if (!pairs) return;
		pairs.forEach(function (pair) { sync(pair[0], pair[1]); });
	}

	function refreshDerivedLabels() {
		Array.prototype.forEach.call(document.querySelectorAll('[data-fh-aria-from-title]'), function (el) {
			var title = el.getAttribute('title');
			if (title) el.setAttribute('aria-label', title);
		});
	}

	function apply(html, href) {
		var doc = new DOMParser().parseFromString(html, 'text/html');
		var data = doc.getElementById('i18n-data');
		if (!data || !doc.body) throw new Error('unexpected response');
		var top = align(document.body, doc.body);
		if (!top) throw new Error('page structure changed');

		window.I18N = JSON.parse(data.textContent);
		window.LANG = doc.documentElement.getAttribute('lang') || window.LANG;
		document.documentElement.setAttribute('lang', window.LANG);

		top.forEach(function (pair) { sync(pair[0], pair[1]); });
		refreshDerivedLabels();

		var freshSwitch = doc.querySelector('.lang-switch');
		var liveSwitch = document.querySelector('.lang-switch');
		if (freshSwitch && liveSwitch) liveSwitch.innerHTML = freshSwitch.innerHTML;

		var title = doc.querySelector('title');
		if (title) document.title = title.textContent;

		cleanAddress(href);
		document.dispatchEvent(new CustomEvent('fh:languagechange', { detail: { lang: window.LANG } }));
	}

	// A password-reset token never goes back into the address bar.
	function cleanAddress(href) {
		try {
			var url = new URL(href, window.location.href);
			['lang', 'token', 'action'].forEach(function (name) { url.searchParams.delete(name); });
			window.history.replaceState({}, '', url.pathname + url.search + url.hash);
		} catch (e) { }
	}

	var PICKED = 'pickedLanguage';
	var userMeta = document.querySelector('meta[name="session-user"]');
	var signedIn = Number(userMeta ? userMeta.getAttribute('content') : 0) > 0;
	document.addEventListener('fh:signedin', function () { signedIn = true; });

	function keepPicked() {
		var picked = window.FHStorage ? window.FHStorage.session.get(PICKED) : null;
		if (!picked) return;
		window.FHStorage.session.remove(PICKED);
		if (picked !== window.LANG) return;
		cleanAddress(window.location.href);
		if (signedIn && window.FHApi) {
			window.FHApi.post('user_set_language', { language: picked }).catch(function () {});
		}
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', keepPicked);
	else keepPicked();

	function msg(key, params) {
		return { key: key, params: params || null };
	}

	function textOf(value) {
		if (value && typeof value === 'object' && value.key) return window.t(value.key, value.params || undefined);
		return value === undefined || value === null ? '' : String(value);
	}

	var WRITTEN = { text: 'data-fh-i18n', title: 'data-fh-i18n-title', label: 'data-fh-i18n-label' };

	function write(el, kind, value) {
		var text = textOf(value);
		if (kind === 'text') {
			if (el.textContent !== text) el.textContent = text;
		} else {
			el.setAttribute(kind === 'label' ? 'aria-label' : 'title', text);
		}
		var attr = WRITTEN[kind];
		if (value && typeof value === 'object' && value.key) {
			el.setAttribute(attr, JSON.stringify([value.key, value.params]));
		} else {
			el.removeAttribute(attr);
		}
	}

	document.addEventListener('fh:languagechange', function () {
		Object.keys(WRITTEN).forEach(function (kind) {
			Array.prototype.forEach.call(document.querySelectorAll('[' + WRITTEN[kind] + ']'), function (el) {
				var entry = JSON.parse(el.getAttribute(WRITTEN[kind]));
				write(el, kind, msg(entry[0], entry[1]));
			});
		});
	});

	window.FHLang = Object.freeze({
		align: align,
		sync: sync,
		apply: apply,
		msg: msg,
		textOf: textOf,
		setText: function (el, value) { write(el, 'text', value); },
		setTitle: function (el, value) { write(el, 'title', value); },
		setLabel: function (el, value) { write(el, 'label', value); }
	});

	document.addEventListener('click', function (e) {
		var link = e.target.closest ? e.target.closest('.lang-switch .lang-opt') : null;
		if (!link || e.metaKey || e.ctrlKey || e.shiftKey || e.button > 0) return;
		if (link.classList.contains('active')) { e.preventDefault(); return; }
		if (window.FHStorage) window.FHStorage.session.set(PICKED, link.getAttribute('hreflang'));
		if (document.body.hasAttribute('data-lang-reload')) return;

		e.preventDefault();
		var href = link.getAttribute('href');
		fetch(href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
			.then(function (r) {
				if (!r.ok) throw new Error('HTTP ' + r.status);
				return r.text();
			})
			.then(function (html) { apply(html, href); keepPicked(); })
			.catch(function () { window.location.href = href; });
	});
})();
