(function () {
	'use strict';

	function base() {
		return window.API_BASE
			|| (window.APP && window.APP.apiUrl)
			|| (window.PANEL && window.PANEL.apiUrl)
			|| '/api.php';
	}

	function buildUrl(action, params) {
		var url = base() + '?action=' + encodeURIComponent(action);
		if (params) {
			Object.keys(params).forEach(function (k) {
				var v = params[k];
				if (v === undefined || v === null) return;
				url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(v);
			});
		}
		return url;
	}

	async function parse(res) {
		var text = await res.text();
		if (text === '') {
			return {};
		}
		try {
			return JSON.parse(text);
		} catch (e) {
			throw new Error('Non-JSON API response (HTTP ' + res.status + ')');
		}
	}

	function get(action, params, opts) {
		var init = Object.assign({ cache: 'no-store' }, opts || {});
		return fetch(buildUrl(action, params), init).then(parse);
	}

	function poll(action, params) {
		return get(action, params, { headers: { 'X-FH-Poll': '1' } });
	}

	function post(action, body, opts) {
		var init = Object.assign({
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(body || {})
		}, opts || {});
		return fetch(buildUrl(action), init).then(parse);
	}

	function postForm(action, formData, opts) {
		var init = Object.assign({ method: 'POST', body: formData }, opts || {});
		return fetch(buildUrl(action), init).then(parse);
	}

	var leaving = false;

	function navigatePost(action, params) {
		if (leaving) return false;
		leaving = true;
		window.addEventListener('pageshow', function () { leaving = false; }, { once: true });
		var form = document.createElement('form');
		form.method = 'POST';
		form.action = buildUrl(action, params);
		form.style.display = 'none';

		var csrf = document.createElement('input');
		csrf.type = 'hidden';
		csrf.name = '_csrf';
		csrf.value = window.CSRF_TOKEN || '';
		form.appendChild(csrf);

		var key = document.createElement('input');
		key.type = 'hidden';
		key.name = '_idempotency_key';
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			key.value = window.crypto.randomUUID();
		} else {
			var bytes = new Uint8Array(16);
			window.crypto.getRandomValues(bytes);
			key.value = Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
		}
		form.appendChild(key);
		document.body.appendChild(form);
		form.submit();
		return true;
	}

	async function signOut() {
		var uploads = window.FHUploadSession;
		var data = await window.FHApi.post('user_logout', { upload_token: uploads ? uploads.current() : '' });
		var left = Boolean(data && (data.success || data.code === 'signed_out'));
		if (left) {
			if (uploads) uploads.clear();
			if (window.FHSession) window.FHSession.setUser(0);
		}
		return { left: left, error: (data && data.error) || '' };
	}

	window.FHApi = {
		get: get,
		poll: poll,
		post: post,
		postForm: postForm,
		navigatePost: navigatePost,
		signOut: signOut,
		url: buildUrl,
		base: base
	};
})();
