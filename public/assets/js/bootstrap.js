(function () {
	'use strict';

	var csrfMeta = document.querySelector('meta[name="csrf-token"]');
	var userMeta = document.querySelector('meta[name="session-user"]');
	var apiMeta = document.querySelector('meta[name="api-base"]');
	var token = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';
	window.CSRF_TOKEN = token;
	window.API_BASE = apiMeta ? apiMeta.getAttribute('content') || '/api.php' : '/api.php';

	var data = document.getElementById('i18n-data');
	window.LANG = document.documentElement.getAttribute('lang') || 'en';
	window.I18N = data ? JSON.parse(data.textContent) : {};

	// One pass, so that a parameter called n cannot eat the front of :name.
	window.t = function (key, params) {
		var value = (window.I18N && window.I18N[key]) || key;
		if (params) {
			value = value.replace(/:([A-Za-z_][A-Za-z0-9_]*)/g, function (match, name) {
				return Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : match;
			});
		}
		return value;
	};

	// With site data blocked even reading localStorage throws.
	function safeArea(name) {
		var memory = Object.create(null);
		function area() {
			try {
				return window[name] || null;
			} catch (error) {
				return null;
			}
		}
		return {
			get: function (key) {
				var store = area();
				if (store) {
					try {
						var value = store.getItem(key);
						if (value !== null && value !== undefined) return value;
					} catch (error) { }
				}
				return Object.prototype.hasOwnProperty.call(memory, key) ? memory[key] : null;
			},
			set: function (key, value) {
				var store = area();
				if (store) {
					try {
						store.setItem(key, String(value));
						return true;
					} catch (error) { }
				}
				memory[key] = String(value);
				return false;
			},
			remove: function (key) {
				delete memory[key];
				var store = area();
				if (store) {
					try { store.removeItem(key); } catch (error) { }
				}
			}
		};
	}
	window.FHStorage = { local: safeArea('localStorage'), session: safeArea('sessionStorage') };

	var uploadSessionListeners = [];
	function announceUploadSession(token, expiresAtMs) {
		uploadSessionListeners.forEach(function (listener) {
			try { listener(token, expiresAtMs); } catch (error) { }
		});
	}
	window.FHUploadSession = {
		replace: function (token, expiresAtMs) {
			window.FHStorage.session.set('uploadToken', token);
			window.FHStorage.session.set('uploadTokenExpiry', String(expiresAtMs));
			announceUploadSession(token, expiresAtMs);
		},
		clear: function () {
			window.FHStorage.session.remove('uploadToken');
			window.FHStorage.session.remove('uploadTokenExpiry');
			announceUploadSession('', 0);
		},
		refresh: function () {
			var token = window.FHStorage.session.get('uploadToken') || '';
			announceUploadSession(token, token ? Number(window.FHStorage.session.get('uploadTokenExpiry')) || 0 : 0);
		},
		current: function () {
			return window.FHStorage.session.get('uploadToken') || '';
		},
		subscribe: function (listener) {
			if (typeof listener === 'function') uploadSessionListeners.push(listener);
		}
	};

	var sessionUser = Number(userMeta ? userMeta.getAttribute('content') : 0) || 0;
	var plainFetch = window.fetch;
	var refreshing = null;
	function refreshSession() {
		if (!refreshing) {
			refreshing = plainFetch.call(window, window.API_BASE + '?action=session', {
				cache: 'no-store',
				credentials: 'same-origin'
			}).then(function (response) {
				return response.json();
			}).then(function (data) {
				if (!data || !data.csrf) return null;
				token = data.csrf;
				window.CSRF_TOKEN = token;
				if (csrfMeta) csrfMeta.setAttribute('content', token);
				document.querySelectorAll('input[name="_csrf"]').forEach(function (field) {
					field.value = token;
				});
				return { userId: Number(data.user_id) || 0 };
			}).catch(function () {
				return null;
			}).finally(function () {
				refreshing = null;
			});
		}
		return refreshing;
	}
	window.FHSession = {
		userId: function () { return sessionUser; },
		setUser: function (id) { sessionUser = Number(id) || 0; },
		refresh: refreshSession
	};

	function isStaleToken(response) {
		if (!response || response.status !== 403 || typeof response.clone !== 'function') {
			return Promise.resolve(false);
		}
		return response.clone().json().then(function (data) {
			return Boolean(data && data.code === 'csrf');
		}, function () {
			return false;
		});
	}

	function sessionChanged(userId) {
		return new Response(JSON.stringify({
			success: false,
			code: userId === 0 ? 'signed_out' : 'account_changed',
			error: window.t(userId === 0 ? 'js.session_ended' : 'js.session_other')
		}), { status: userId === 0 ? 401 : 409, headers: { 'Content-Type': 'application/json' } });
	}

	if (window.fetch && !window.fetch.__fhCsrfWrapped) {
		var originalFetch = window.fetch;
		var wrappedFetch = function (input, init) {
			var self = this;
			init = init || {};
			var method = (
				init.method
				|| (input && typeof input === 'object' && input.method)
				|| 'GET'
			).toUpperCase();

			if (method !== 'GET' && method !== 'HEAD') {
				var url = typeof input === 'string' ? input : (input && input.url) || '';
				var sameOrigin = false;
				try {
					sameOrigin = url === ''
						|| new URL(url, window.location.href).origin === window.location.origin;
				} catch (error) {
					sameOrigin = false;
				}
				if (sameOrigin) {
					var headers = new Headers(
						init.headers
						|| (input && typeof input === 'object' && input.headers)
						|| {}
					);
					var ownToken = headers.has('X-CSRF-Token');
					if (!ownToken) headers.set('X-CSRF-Token', token);
					init.headers = headers;
					if (!ownToken && typeof input === 'string') {
						return originalFetch.call(self, input, init).then(function (response) {
							return isStaleToken(response).then(function (stale) {
								if (!stale) return response;
								return refreshSession().then(function (session) {
									if (!session) return response;
									if (session.userId !== sessionUser) return sessionChanged(session.userId);
									headers.set('X-CSRF-Token', token);
									return originalFetch.call(self, input, init);
								});
							});
						});
					}
				}
			}
			return originalFetch.call(this, input, init);
		};
		wrappedFetch.__fhCsrfWrapped = true;
		window.fetch = wrappedFetch;
	}
})();
