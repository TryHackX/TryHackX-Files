(function () {
	'use strict';

	var TTL_MS = 30 * 60 * 1000;

	function seenRecently(id) {
		try {
			var t = parseInt(sessionStorage.getItem('fh_ad_seen_' + id) || '0', 10);
			return t > Date.now() - TTL_MS;
		} catch (e) {
			return false;
		}
	}

	function markSeen(id) {
		try {
			sessionStorage.setItem('fh_ad_seen_' + id, String(Date.now()));
		} catch (e) { }
	}

	function collect() {
		var events = [];
		var ids = [];
		var nodes = document.querySelectorAll('[data-ad-id][data-ad-impression]');
		for (var i = 0; i < nodes.length; i++) {
			// A hidden slot was seen by nobody.
			if (nodes[i].offsetParent === null) {
				continue;
			}
			var id = parseInt(nodes[i].getAttribute('data-ad-id'), 10);
			var token = nodes[i].getAttribute('data-ad-impression') || '';
			if (id > 0 && token && ids.indexOf(id) === -1 && !seenRecently(id)) {
				ids.push(id);
				events.push({ id: id, token: token });
			}
		}
		return events;
	}

	function send() {
		var events = collect();
		if (!events.length) {
			return;
		}
		var apiUrl = (window.APP && window.APP.apiUrl) || (window.API_BASE ? window.API_BASE : 'api.php');
		fetch(apiUrl + '?action=ad_track', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ events: events }),
			keepalive: true
		}).then(function () {
			events.forEach(function (event) { markSeen(event.id); });
		}).catch(function () { });
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', send);
	} else {
		send();
	}
})();
