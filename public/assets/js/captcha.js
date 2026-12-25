(function () {
	'use strict';

	if (window.FHCaptcha) return;

	var PROVIDERS = {
		recaptcha_v2: {
			sdk: 'grecaptcha',
			script: 'https://www.google.com/recaptcha/api.js',
			invisible: false
		},
		recaptcha_v3: {
			sdk: 'grecaptcha',
			script: 'https://www.google.com/recaptcha/api.js',
			invisible: true
		},
		turnstile: {
			sdk: 'turnstile',
			script: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
			invisible: false
		},
		hcaptcha: {
			sdk: 'hcaptcha',
			script: 'https://js.hcaptcha.com/1/api.js',
			invisible: false
		}
	};

	var DEFAULT_PROVIDER = 'recaptcha_v2';

	var LOAD_TIMEOUT_MS = 15000;

	var state = {
		provider: DEFAULT_PROVIDER,
		siteKey: '',
		action: 'submit',
		loading: false,
		timer: null,
		waiting: []
	};

	var v3Widgets = Object.create(null);
	var v3NextId = 1;

	function spec() {
		return PROVIDERS[state.provider] || PROVIDERS[DEFAULT_PROVIDER];
	}

	function sdk() {
		return window[spec().sdk];
	}

	function isInvisible() {
		return spec().invisible === true;
	}

	function configure(config) {
		if (!config) return;
		var provider = config.captcha_provider || config.captchaProvider;
		if (provider && PROVIDERS[provider]) state.provider = provider;
		var siteKey = config.recaptcha_site_key || config.captchaSiteKey || config.siteKey;
		if (typeof siteKey === 'string') state.siteKey = siteKey;
		var action = config.captcha_action || config.captchaAction;
		if (typeof action === 'string' && action) state.action = action;
		return state.provider;
	}

	function isReady() {
		var api = sdk();
		return !!(api && (api.render || api.execute));
	}

	function settle(outcome) {
		clearTimeout(state.timer);
		state.loading = false;
		state.waiting.splice(0).forEach(function (entry) {
			try {
				entry[outcome]();
			} catch (error) {
				console.error('Captcha handler failed:', error);
			}
		});
	}

	function flushReady() {
		settle('ready');
	}

	function load(onReady, onError) {
		if (isReady()) {
			onReady();
			return;
		}
		state.waiting.push({ ready: onReady, failed: onError || function () {} });
		if (state.loading) return;
		if (!state.siteKey) {
			settle('failed');
			return;
		}

		state.loading = true;
		state.timer = setTimeout(function () { settle('failed'); }, LOAD_TIMEOUT_MS);
		var url = spec().script;
		var script = document.createElement('script');
		script.src = isInvisible()
			? url + '?render=' + encodeURIComponent(state.siteKey)
			: url + '?onload=__fhCaptchaOnLoad&render=explicit';
		script.async = true;
		script.defer = true;
		script.addEventListener('error', function () {
			script.remove();
			settle('failed');
		});

		if (isInvisible()) {
			script.addEventListener('load', function () {
				var api = sdk();
				if (api && typeof api.ready === 'function') {
					api.ready(flushReady);
				} else {
					flushReady();
				}
			});
		}
		document.head.appendChild(script);
	}

	window.__fhCaptchaOnLoad = function () {
		flushReady();
	};

	function fireError(options) {
		var handler = options && (options['error-callback'] || options.errorCallback);
		if (typeof handler === 'function') handler();
	}

	function executeInvisible(id, options) {
		var api = sdk();
		if (!api || typeof api.execute !== 'function') {
			fireError(options);
			return;
		}
		var run = function () {
			try {
				var result = api.execute(state.siteKey, { action: state.action });
				if (!result || typeof result.then !== 'function') {
					fireError(options);
					return;
				}
				result.then(function (token) {
					v3Widgets[id] = token || '';
					if (!token) {
						fireError(options);
						return;
					}
					if (typeof options.callback === 'function') options.callback(token);
				}, function () {
					v3Widgets[id] = '';
					fireError(options);
				});
			} catch (error) {
				console.error('Captcha execute failed:', error);
				fireError(options);
			}
		};
		if (typeof api.ready === 'function') {
			api.ready(run);
		} else {
			run();
		}
	}

	function render(container, options) {
		options = options || {};
		var element = typeof container === 'string' ? document.getElementById(container) : container;
		if (!element || !state.siteKey) return null;

		if (isInvisible()) {
			element.style.display = 'none';
			var id = 'v3-' + (v3NextId++);
			v3Widgets[id] = '';
			executeInvisible(id, options);
			return id;
		}

		var api = sdk();
		if (!api || typeof api.render !== 'function') return null;

		var pageTheme = document.documentElement.classList.contains('light') ? 'light' : 'dark';
		var params = {
			sitekey: state.siteKey,
			theme: options.theme || pageTheme
		};
		if (typeof options.callback === 'function') params.callback = options.callback;
		if (typeof options['error-callback'] === 'function') {
			params['error-callback'] = options['error-callback'];
		}
		if (state.provider === 'turnstile' && state.action) params.action = state.action;

		try {
			return api.render(element, params);
		} catch (error) {
			console.error('Captcha render error:', error);
			return null;
		}
	}

	function getResponse(id) {
		if (id === null || id === undefined) return '';
		if (typeof id === 'string' && id.indexOf('v3-') === 0) return v3Widgets[id] || '';
		var api = sdk();
		if (!api || typeof api.getResponse !== 'function') return '';
		try {
			return api.getResponse(id) || '';
		} catch (error) {
			return '';
		}
	}

	function fresh(id) {
		if (typeof id !== 'string' || id.indexOf('v3-') !== 0) return Promise.resolve(getResponse(id));
		return new Promise(function (resolve) {
			executeInvisible(id, { callback: resolve, 'error-callback': function () { resolve(''); } });
		});
	}

	function reset(id, options) {
		if (id === null || id === undefined) return;
		if (typeof id === 'string' && id.indexOf('v3-') === 0) {
			v3Widgets[id] = '';
			executeInvisible(id, options || {});
			return;
		}
		var api = sdk();
		if (!api || typeof api.reset !== 'function') return;
		try {
			api.reset(id);
		} catch (error) {
		}
	}

	var meta = document.querySelector('meta[name="captcha"]');
	var settings = Object.assign(
		{ enabled: false, lifetime: 120 },
		meta ? JSON.parse(meta.getAttribute('content') || '{}') : {}
	);
	configure(settings);

	function mount(container, options) {
		var host = typeof container === 'string' ? document.getElementById(container) : container;
		var ui = window.FHUi;
		var msg = window.FHLang.msg;
		var area = ui.node('div', 'captcha-widget');
		var note = ui.node('div', 'captcha-note');
		var widget = null;
		area.setAttribute('data-fh-runtime', '');
		note.setAttribute('data-fh-runtime', '');
		host.replaceChildren(area, note);

		function say(text, isError) {
			note.classList.toggle('is-error', Boolean(isError));
			note.setAttribute('role', isError ? 'alert' : 'status');
			note.replaceChildren.apply(note, text ? [ui.node('span', '', text)] : []);
		}

		function start() {
			say(msg('common.loading'));
			load(function () {
				say('');
				widget = render(area, options || {});
			}, function () {
				var retry = ui.node('button', 'btn', msg('common.retry'));
				retry.type = 'button';
				retry.addEventListener('click', start);
				say(msg('captcha.load_failed'), true);
				note.appendChild(retry);
			});
		}

		start();
		return {
			getResponse: function () { return getResponse(widget); },
			fresh: function () { return fresh(widget); },
			reset: function () { reset(widget, options || {}); },
			say: say
		};
	}

	var question = null;

	function ask(options) {
		if (question) return question;
		var ui = window.FHUi;
		var msg = window.FHLang.msg;
		var before = document.activeElement;
		var overlay = ui.node('div', 'captcha-overlay show');
		var box = ui.node('div', 'captcha-box');
		var title = ui.node('h3', '', msg('captcha.title'));
		var place = ui.node('div', 'captcha-place');
		var cancel = ui.node('button', 'btn', msg('common.cancel'));
		var actions = ui.node('div', 'captcha-actions');
		overlay.id = 'captchaOverlay';
		overlay.setAttribute('data-fh-runtime', '');
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-labelledby', 'captchaTitle');
		title.id = 'captchaTitle';
		cancel.type = 'button';
		actions.appendChild(cancel);
		box.append(title, ui.node('p', '', (options && options.text) || msg('captcha.subtitle_short')), place, actions);
		overlay.appendChild(box);
		var covered = Array.prototype.filter.call(document.body.children, function (element) {
			return !element.inert && !element.classList.contains('toast-stack');
		});
		covered.forEach(function (element) { element.inert = true; });
		document.body.appendChild(overlay);
		cancel.focus();

		question = new Promise(function (resolve) {
			var widget = null;
			function close(answer) {
				document.removeEventListener('keydown', onKey, true);
				covered.forEach(function (element) { element.inert = false; });
				overlay.remove();
				question = null;
				if (before && before.isConnected && before.focus) before.focus();
				resolve(answer);
			}
			function onKey(event) {
				if (event.key !== 'Escape') return;
				event.stopPropagation();
				close(null);
			}
			function refuse(text) {
				widget.say(text || msg('captcha.failed'), true);
				widget.reset();
			}
			document.addEventListener('keydown', onKey, true);
			cancel.addEventListener('click', function () { close(null); });
			widget = mount(place, {
				callback: function (token) {
					window.FHApi.post('verify_captcha', { captcha_response: token }).then(function (answer) {
						if (answer && answer.success && answer.token) close(answer);
						else refuse(answer && answer.retry_after ? answer.error : '');
					}, function () { refuse(msg('common.connection_error')); });
				},
				'error-callback': function () { if (widget) refuse(''); }
			});
		});
		return question;
	}

	function withProof(send) {
		function attempt(proof) {
			return send(proof).then(function (answer) {
				if (!answer || !answer.require_captcha) return answer;
				return ask().then(function (solved) { return solved ? attempt(solved.token) : null; });
			});
		}
		return attempt('');
	}

	window.FHCaptcha = Object.freeze({
		settings: Object.freeze(settings),
		configure: configure,
		isReady: isReady,
		load: load,
		render: render,
		getResponse: getResponse,
		reset: reset,
		mount: mount,
		ask: ask,
		withProof: withProof
	});
}());
