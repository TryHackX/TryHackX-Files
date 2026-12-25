(function () {
	'use strict';

	var HTML_ESCAPES = {
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#39;'
	};

	// Quotes too: the result also goes into attributes.
	function esc(s) {
		if (s === null || s === undefined) return '';
		return String(s).replace(/[&<>"']/g, function (ch) { return HTML_ESCAPES[ch]; });
	}

	var attr = esc;

	function jsArg(value) {
		var text = String(value === null || value === undefined ? '' : value)
			.replace(/\\/g, '\\\\')
			.replace(/'/g, "\\'")
			.replace(/\r/g, '\\r')
			.replace(/\n/g, '\\n');
		return esc("'" + text + "'");
	}

	// The result still has to be escaped before it goes into markup.
	function safeHttpUrl(value) {
		var raw = String(value === null || value === undefined ? '' : value).trim();
		if (!raw || /[\u0000-\u001F\u007F]/.test(raw)) return '';
		if (/^https?:\/\//i.test(raw)) return raw;
		if (/^(?:\/(?!\/)|\.{1,2}\/|[?#])/.test(raw)) return raw;
		if (/^[a-z][a-z0-9+.-]*:/i.test(raw) || /^(?:\\\\|\/\/)/.test(raw)) return '';
		return raw;
	}

	function formatSize(bytes) {
		var value = Math.max(0, Number(bytes) || 0);
		var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
		var i = 0;
		while (value >= 1024 && i < units.length - 1) { value /= 1024; i++; }
		var sign = (window.I18N && window.I18N['common.decimal_separator']) || '.';
		return value.toFixed(2).replace(/\.00$/, '').replace('.', sign) + ' ' + units[i];
	}

	function formatNumber(value) {
		return (Number(value) || 0).toLocaleString(window.LANG || 'pl');
	}

	function formatDuration(seconds) {
		var total = Math.max(0, Math.round(Number(seconds) || 0));
		if (total < 60) return window.t('js.duration_s', { s: total });
		var minutes = Math.round(total / 60);
		if (minutes < 60) return window.t('js.duration_m', { m: minutes });
		var hours = Math.floor(minutes / 60);
		return minutes % 60 ? window.t('js.duration_hm', { h: hours, m: minutes % 60 }) : window.t('js.duration_h', { h: hours });
	}

	function formatDay(ts) {
		if (!ts) return '-';
		var date = new Date(ts * 1000);
		return window.t('common.date_format', {
			day: date.getDate(), month: window.t('common.months').split(' ')[date.getMonth()], year: date.getFullYear()
		});
	}

	function formatDate(ts) {
		if (!ts) return '-';
		var date = new Date(ts * 1000);
		return formatDay(ts) + ', ' + [date.getHours(), date.getMinutes()].map(function (part) {
			return String(part).padStart(2, '0');
		}).join(':');
	}

	var sharePrefixes = null;
	function shareUrl(kind, id) {
		if (!sharePrefixes) {
			var meta = document.querySelector('meta[name="share-links"]');
			try { sharePrefixes = JSON.parse(meta.getAttribute('content')); } catch (e) { sharePrefixes = {}; }
		}
		return (sharePrefixes[kind] || (kind === 'file' ? '/f/' : '/c/')) + encodeURIComponent(id);
	}

	function formatServerDay(text) {
		var parts = String(text || '').split(/[- :]/);
		if (parts.length < 2) return String(text || '');
		var day = formatDay(new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2] || 1)).getTime() / 1000);
		if (!parts[2]) return window.t('common.months').split(' ')[Number(parts[1]) - 1] + ' ' + parts[0];
		return parts[3] ? day + ', ' + parts[3] + ':' + parts[4] : day;
	}

	function readConfig(id) {
		try {
			return JSON.parse(document.getElementById(id).dataset.config) || {};
		} catch (_error) {
			return {};
		}
	}

	function saveBlob(blob, name) {
		var link = document.createElement('a');
		link.href = URL.createObjectURL(blob);
		link.download = name;
		document.body.appendChild(link);
		link.click();
		link.remove();
		setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
	}

	function days(n) {
		var count = Number(n) || 0;
		var few = document.documentElement.lang === 'pl' && count % 10 >= 2 && count % 10 <= 4 && Math.floor(count % 100 / 10) !== 1;
		return window.t(count === 1 ? 'time.days_one' : few ? 'time.days_few' : 'time.days_many', { n: count });
	}

	function sortValue(number) {
		return ' data-sort-value="' + (Number(number) || 0) + '"';
	}

	function serverDate(ts, timeZone) {
		if (!ts) return '';
		var date = new Date(ts * 1000);
		try {
			var parts = {};
			new Intl.DateTimeFormat('en-US', {
				timeZone: timeZone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit'
			}).formatToParts(date).forEach(function (part) { parts[part.type] = part.value; });
			return parts.year + '-' + parts.month + '-' + parts.day;
		} catch (error) {
			return date.toISOString().slice(0, 10);
		}
	}

	function formatMoney(minor, currency) {
		return ((Number(minor) || 0) / 100).toLocaleString(window.LANG || 'pl', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
			+ ' ' + (currency || '');
	}

	function parseAmount(text) {
		var clean = String(text || '').trim().replace(/\s/g, '').replace(',', '.');
		if (clean === '') return 0;
		return /^\d+(\.\d{1,2})?$/.test(clean) ? Math.round(Number(clean) * 100) : NaN;
	}

	function fillCurrencies(select, selected, currencies) {
		if (!select) return;
		var list = (currencies || []).slice();
		if (list.indexOf(selected) === -1) list.push(selected);
		select.innerHTML = list.map(function (code) { return '<option value="' + esc(code) + '">' + esc(code) + '</option>'; }).join('');
		select.value = selected;
	}

	function copyText(text) {
		var value = String(text === null || text === undefined ? '' : text);
		var viaTextarea = function () {
			try {
				var area = document.createElement('textarea');
				area.value = value;
				area.setAttribute('readonly', '');
				area.style.position = 'fixed';
				area.style.top = '-1000px';
				document.body.appendChild(area);
				area.select();
				var ok = document.execCommand('copy');
				document.body.removeChild(area);
				return ok === true;
			} catch (error) {
				return false;
			}
		};
		if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
			return navigator.clipboard.writeText(value).then(
				function () { return true; },
				function () { return viaTextarea(); }
			);
		}
		return Promise.resolve(viaTextarea());
	}

	function removeBrokenImage(image) {
		if (image.complete && image.naturalWidth === 0 && image.getAttribute('src')) {
			image.remove();
			return;
		}
		image.addEventListener('error', function () { image.remove(); }, { once: true });
	}

	function forgetParam(name) {
		var url = new URL(window.location.href);
		if (!url.searchParams.has(name)) return;
		url.searchParams.delete(name);
		window.history.replaceState({}, '', url.pathname + url.search + url.hash);
	}

	window.FHUtil = {
		esc: esc,
		attr: attr,
		jsArg: jsArg,
		safeHttpUrl: safeHttpUrl,
		formatSize: formatSize,
		formatNumber: formatNumber,
		formatDuration: formatDuration,
		formatDay: formatDay,
		formatDate: formatDate,
		shareUrl: shareUrl,
		formatServerDay: formatServerDay,
		days: days,
		readConfig: readConfig,
		saveBlob: saveBlob,
		sortValue: sortValue,
		formatMoney: formatMoney,
		parseAmount: parseAmount,
		fillCurrencies: fillCurrencies,
		serverDate: serverDate,
		copyText: copyText,
		forgetParam: forgetParam,
		removeBrokenImage: removeBrokenImage
	};
})();
