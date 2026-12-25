(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);

	const flashMessage = (...args) => window.flashMessage(...args);
	let languages = [];
	let knownLanguages = [];
	let pendingLangStrings = null;

	async function loadLanguages() {
		const body = document.getElementById('languagesBody');
		if (!body) return;
		try {
			const d = await FHApi.get('admin_languages');
			if (!d.success) {
				body.innerHTML = `<tr><td colspan="7" class="empty">${esc(d.error || t('common.error'))}</td></tr>`;
				return;
			}
			languages = d.languages || [];
			knownLanguages = d.known || [];
			renderLanguages(d.default || 'pl');
			renderHeaderLangSwitch();
		} catch (e) {
			body.innerHTML = `<tr><td colspan="7" class="empty">${esc(t('common.connection_error'))}</td></tr>`;
		}
	}

	function renderHeaderLangSwitch() {
		const box = document.querySelector('.lang-switch');
		if (!box || !languages.length) return;

		const shown = languages.filter(l => l.enabled && l.switcher);
		if (!shown.length) return;

		const current = window.LANG;
		const url = new URL(window.location.href);
		box.innerHTML = shown.map(l => {
			url.searchParams.set('lang', l.code);
			return `<a href="${esc(url.pathname + url.search)}" class="lang-opt${l.code === current ? ' active" aria-current="true' : ''}"
				hreflang="${esc(l.code)}" title="${esc(l.name)}">${esc(l.code.toUpperCase())}</a>`;
		}).join('');
	}

	function renderLanguages(defaultCode) {
		const body = document.getElementById('languagesBody');
		if (!body) return;
		if (!languages.length) {
			body.innerHTML = `<tr><td colspan="7" class="empty">—</td></tr>`;
			return;
		}
		const sw = (code, scope, on) => `<label class="lang-toggle"><input type="checkbox" ${on ? 'checked' : ''}
			data-fh-change="toggleLanguage(${jsArg(code)}, this.checked, '${scope}')"><span></span></label>`;

		body.innerHTML = languages.map(l => {
			const badges =
				(l.builtIn ? ` <span class="badge badge-muted">${esc(t('panel.lang.builtin'))}</span>` : '') +
				(l.added ? ` <span class="badge badge-muted">${esc(t(l.shipped ? 'panel.lang.changed' : 'panel.lang.added'))}</span>` : '') +
				(l.code === defaultCode ? ` <span class="badge badge-success">${esc(t('panel.lang.default'))}</span>` : '');
			const toggle = l.builtIn
				? `<span class="action-btn locked" title="${esc(t('panel.lang.builtin_lock'))}"><i class="fa-solid fa-lock"></i></span>`
				: sw(l.code, 'enabled', l.enabled);
			const missing = l.total - l.strings;
			const fill = missing > 0
				? `<button class="action-btn" data-fh-click="exportLanguage(${jsArg(l.code)}, true)" title="${esc(t('panel.lang.export_missing', { n: missing }))}"><i class="fa-solid fa-list-check"></i></button>`
				: '';
			const del = l.added
				? `<button class="action-btn del" data-fh-click="askDeleteLanguage(${jsArg(l.code)}, ${jsArg(l.name)})" title="${esc(t(l.shipped ? 'panel.lang.restore' : 'common.delete'))}"><i class="fa-solid ${l.shipped ? 'fa-rotate-left' : 'fa-trash'}"></i></button>`
				: '';
			return `<tr>
				<td><strong>${esc(l.name)}</strong>${badges}</td>
				<td><code>${esc(l.code)}</code></td>
				<td><div class="lang-coverage" title="${esc(t('panel.lang.texts', { have: l.strings, total: l.total }))}">
						<i style="width:${l.coverage}%"></i></div>
					<small style="color:var(--text-muted)">${l.coverage}%</small></td>
				<td>${toggle}</td>
				<td>${l.enabled ? sw(l.code, 'switcher', l.switcher) : '<span class="lang-na">—</span>'}</td>
				<td>${l.enabled ? sw(l.code, 'users', l.users) : '<span class="lang-na">—</span>'}</td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="askDuplicateLanguage(${jsArg(l.code)})" title="${esc(t('panel.lang.duplicate'))}"><i class="fa-solid fa-copy"></i></button>
					<button class="action-btn" data-fh-click="exportLanguage(${jsArg(l.code)})" title="${esc(t('panel.lang.export'))}"><i class="fa-solid fa-download"></i></button>
					${fill}${del}
				</div></td>
			</tr>`;
		}).join('');
	}

	async function toggleLanguage(code, enabled, scope = 'enabled') {
		let error = null;
		try {
			const d = await FHApi.post('admin_language_toggle', { code, enabled, scope });
			if (!d.success) error = d.error || t('common.error');
		} catch (e) {
			error = t('common.connection_error');
		}
		await loadLanguages();
		if (error) showNotification(error, 'error');
	}

	let duplicateLanguageSource = null;
	function askDuplicateLanguage(source) {
		duplicateLanguageSource = source;
		document.getElementById('ldSource').textContent = source.toUpperCase();
		document.getElementById('ldSourceBadge').textContent = source.toUpperCase();
		document.getElementById('ldCode').value = '';
		const msg = document.getElementById('languageDuplicateMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		showModal('languageDuplicateModal');
		setTimeout(() => document.getElementById('ldCode').focus(), 60);
	}

	async function submitDuplicateLanguage() {
		const code = (document.getElementById('ldCode').value || '').trim().toLowerCase();
		if (!/^[a-z]{2,3}$/.test(code)) {
			flashMessage('languageDuplicateMessage', t('panel.lang.code_invalid'), 'error');
			return;
		}
		try {
			const d = await FHApi.post('admin_language_duplicate', { source: duplicateLanguageSource, code });
			if (d.success) {
				closeModal('languageDuplicateModal');
				showNotification(t('panel.lang.duplicated', { code: code.toUpperCase() }), 'success');
				loadLanguages();
			} else {
				flashMessage('languageDuplicateMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) {
			flashMessage('languageDuplicateMessage', t('common.connection_error'), 'error');
		}
	}

	function askDeleteLanguage(code, name) {
		const restore = languages.some(l => l.code === code && l.shipped);
		const title = t(restore ? 'panel.lang.restore' : 'panel.lang.del_title');
		showConfirm(title, t(restore ? 'panel.lang.restore_confirm' : 'panel.lang.del_confirm', { name: name }), async () => {
			try {
				const d = await FHApi.post('admin_language_delete', { code });
				if (d.success) showNotification(t(restore ? 'panel.lang.restored' : 'panel.lang.deleted'), 'success');
				else showNotification(d.error || t('common.error'), 'error');
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
			loadLanguages();
		});
	}

	async function exportLanguage(code, missing = false) {
		try {
			const d = await FHApi.get('admin_language_export', missing ? { code, missing: 1 } : { code });
			if (!d || !d.success) { showNotification((d && d.error) || t('common.error'), 'error'); return; }
			window.FHUtil.saveBlob(
				new Blob([JSON.stringify(d.strings, null, 2)], { type: 'application/json' }),
				`tryhackx-files-lang-${code}${missing ? '-missing' : ''}.json`
			);
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	function downloadLanguageTemplate() { exportLanguage('en'); }

	function openLanguageUpload() {
		document.getElementById('langCode').value = '';
		document.getElementById('langFile').value = '';
		document.getElementById('langFileInfo').textContent = t('panel.lang.file_hint');
		document.getElementById('langCodeName').textContent = '';
		document.getElementById('langKeepRow').hidden = true;
		document.getElementById('langKeep').checked = true;
		pendingLangStrings = null;
		showUploadReport(null);
		const msg = document.getElementById('languageUploadMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		renderLanguageSuggestions();
		showModal('languageUploadModal');
	}

	function renderLanguageSuggestions() {
		const holder = document.getElementById('langSuggestions');
		if (!holder) return;
		const free = (knownLanguages || []).filter(l => !l.installed);
		if (!free.length) { holder.innerHTML = ''; return; }
		holder.innerHTML = `<span class="lang-suggest-label">${esc(t('panel.lang.suggestions'))}</span>` +
			free.map(l => `<button type="button" class="chip" data-fh-click="pickLanguageCode(${jsArg(l.code)})">
				<strong>${esc(l.code)}</strong> ${esc(l.name)}</button>`).join('');
	}

	function pickLanguageCode(code) {
		document.getElementById('langCode').value = code;
		onLanguageCodeInput();
	}

	function onLanguageCodeInput() {
		const code = document.getElementById('langCode').value.trim().toLowerCase();
		const out = document.getElementById('langCodeName');
		if (!out) return;
		const installed = languages.find(l => l.code === code);
		document.getElementById('langKeepRow').hidden = !installed || installed.builtIn;
		if (!code) { out.textContent = ''; out.className = 'lang-code-name'; return; }

		const known = (knownLanguages || []).find(l => l.code === code);
		if (installed && installed.builtIn) {
			out.textContent = t('panel.lang.code_builtin');
			out.className = 'lang-code-name warn';
		} else if (installed) {
			out.textContent = t('panel.lang.code_installed', { name: installed.name });
			out.className = 'lang-code-name warn';
		} else if (known) {
			out.textContent = '→ ' + known.name;
			out.className = 'lang-code-name ok';
		} else if (/^[a-z]{2,3}$/.test(code)) {
			out.textContent = t('panel.lang.code_unknown', { code: code.toUpperCase() });
			out.className = 'lang-code-name';
		} else {
			out.textContent = t('panel.lang.bad_code');
			out.className = 'lang-code-name warn';
		}
	}

	function onLanguageFilePicked() {
		const input = document.getElementById('langFile');
		const info = document.getElementById('langFileInfo');
		const file = input.files && input.files[0];
		pendingLangStrings = null;
		if (!file) { info.textContent = t('panel.lang.file_hint'); return; }

		const reader = new FileReader();
		reader.onload = () => {
			try {
				const parsed = JSON.parse(String(reader.result));
				const strings = (parsed && typeof parsed === 'object' && parsed.strings) ? parsed.strings : parsed;
				const keys = Object.keys(strings || {});
				if (!keys.length) throw new Error('empty');
				pendingLangStrings = strings;
				info.textContent = t('panel.lang.file_ok', { n: keys.length });
				if (parsed && parsed.code && !document.getElementById('langCode').value) {
					document.getElementById('langCode').value = String(parsed.code).toLowerCase();
					onLanguageCodeInput();
				}
			} catch (e) {
				info.textContent = t('panel.lang.file_bad');
			}
		};
		reader.readAsText(file);
	}

	function showUploadReport(leftOut) {
		const box = document.getElementById('langReport');
		const reasons = Object.entries(leftOut || {});
		box.hidden = !reasons.length;
		box.replaceChildren(...reasons.map(([reason, { n, keys }]) => {
			const row = document.createElement('li');
			row.textContent = t('panel.lang.left_' + reason, { n: n, keys: keys.join(', ') + (n > keys.length ? '…' : '') });
			return row;
		}));
	}

	function submitLanguageUpload() {
		return window.FHUi.singleFlight('language-upload', sendLanguageUpload);
	}

	async function sendLanguageUpload() {
		const code = document.getElementById('langCode').value.trim().toLowerCase();
		if (!/^[a-z]{2,3}$/.test(code)) { flashMessage('languageUploadMessage', t('panel.lang.bad_code'), 'error'); return; }
		if (!pendingLangStrings) { flashMessage('languageUploadMessage', t('panel.lang.need_file'), 'error'); return; }
		try {
			const d = await FHApi.post('admin_language_upload', { code, strings: pendingLangStrings, keep: document.getElementById('langKeep').checked });
			showUploadReport(d.left_out);
			if (d.success) {
				loadLanguages();
				if (d.left_out && Object.keys(d.left_out).length) {
					flashMessage('languageUploadMessage', t('panel.lang.installed_partly', { n: d.strings }), 'warning', 0);
					document.getElementById('languageUploadMessage').scrollIntoView({ block: 'nearest' });
				} else {
					showNotification(t('panel.lang.installed', { n: d.strings }), 'success');
					closeModal('languageUploadModal');
				}
			} else {
				flashMessage('languageUploadMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) {
			flashMessage('languageUploadMessage', t('common.connection_error'), 'error');
		}
	}

	async function saveUserLanguage() {
		const select = document.getElementById('acctLanguage');
		const language = select.value;
		try {
			const d = await FHApi.post('user_set_language', { language });
			if (d.success) {
				showNotification(t('panel.acct.language_saved'), 'success', select);
				window.FHUtil.forgetParam('lang');
				setTimeout(() => window.location.reload(), 900);
			} else {
				showNotification(d.error || t('common.error'), 'error', select);
			}
		} catch (e) { showNotification(t('common.connection_error'), 'error', select); }
	}

	window.FHPanelLanguages = Object.freeze({
		loadLanguages, toggleLanguage, askDeleteLanguage, exportLanguage,
		downloadLanguageTemplate, askDuplicateLanguage, submitDuplicateLanguage,
		openLanguageUpload, onLanguageFilePicked, submitLanguageUpload,
		saveUserLanguage, onLanguageCodeInput, pickLanguageCode
	});
}());
