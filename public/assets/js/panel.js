'use strict';

(function () {
	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const appUrl = PANEL.appUrl;

	window.FHPanelState = Object.freeze({
		getUsers: () => modules.getUsers?.() || [],
		isRootAdmin: userId => Boolean(modules.isRootAdmin?.(userId))
	});
	window.FHPanelCore = Object.freeze({
		fetchLive,
		showSkeleton,
		finishSkeleton,
		renderPager: (...args) => window.FHPanelLists.renderPager(...args),
		refreshUsers: () => modules.refreshCurrentPage?.(),
		resetCreateUserValidation: () => {
			if (resetNewPw) resetNewPw();
			if (resetNewEmail) resetNewEmail();
		},
		resetManageUserPasswordValidation: () => {
			if (resetMuPw) resetMuPw();
		},
		reloadFiles: () => modules.loadFiles(1),
		bindLabels: (...args) => bindLabels(...args),
		resetCollectionValidation: (kind) => {
			if (kind === 'create' && resetCcPw) resetCcPw();
			if (kind === 'settings' && resetCsPw) resetCsPw();
		}
	});

	const esc = window.FHUtil.esc;
	const formatSize = window.FHUtil.formatSize;

	async function copyUrl(e, id) {
		// currentTarget is gone after an await.
		const target = e ? e.target : null;
		if (await window.FHUtil.copyText(window.FHUtil.shareUrl('file', id))) {
			showNotification(t('common.copied'), 'copy', target);
		} else {
			showNotification(t('panel.coll.copy_failed'), 'error', target);
		}
	}

	const liveEtags = {};
	async function fetchLive(url, key, useEtag = true, confirmed = false) {
		const headers = {};
		if (!useEtag) delete liveEtags[key];
		if (useEtag) headers['X-FH-Poll'] = '1';
		if (useEtag && liveEtags[key]) headers['If-None-Match'] = liveEtags[key];
		const res = await fetch(url, { headers, cache: 'no-store' });
		if (res.status === 304) return { notModified: true, status: 304 };
		const data = await res.json();
		const etag = res.headers.get('ETag');
		if (etag && data && data.success) liveEtags[key] = etag;
		if (data && data.code === 'recent_auth_required' && !confirmed && window.FHReauth
			&& await window.FHReauth.confirm({ quiet: useEtag })) {
			return fetchLive(url, key, false, true);
		}
		return { status: res.status, data };
	}

	const tableLoadStates = new WeakMap();
	const nextFrame = callback => {
		if (typeof window.requestAnimationFrame === 'function') {
			window.requestAnimationFrame(callback);
		} else {
			setTimeout(callback, 0);
		}
	};

	function removeTableLoader(tbody, state) {
		state.observer?.disconnect();
		if (state.timer) clearTimeout(state.timer);
		state.table.classList.remove('table-loading-target');
		state.table.removeAttribute('aria-busy');
		state.wrapper.style.setProperty('--table-loader-height', '0px');
		state.overlay.classList.add('is-leaving');
		setTimeout(() => {
			state.overlay.remove();
			if (!state.wrapper.querySelector('.table-loading-overlay')) {
				state.wrapper.classList.remove('table-loading');
				state.wrapper.style.removeProperty('--table-loader-height');
			}
			tableLoadStates.delete(tbody);
		}, 180);
	}

	function showSkeleton(tbodyId) {
		const tbody = document.getElementById(tbodyId);
		if (!tbody) return false;
		const hasRealRows = [...tbody.querySelectorAll('tr')].some(
			tr => !tr.querySelector('td.empty')
		);
		if (hasRealRows) return false;
		if (tableLoadStates.has(tbody)) return true;

		const table = tbody.closest('table');
		const wrapper = table?.closest('.table-wrap');
		if (!table || !wrapper) return false;
		const overlay = document.createElement('div');
		overlay.className = 'table-loading-overlay';
		overlay.setAttribute('aria-hidden', 'true');
		overlay.innerHTML = '<span class="skel table-loading-indicator"></span>';

		wrapper.classList.add('table-loading');
		wrapper.style.setProperty('--table-loader-height', '104px');
		wrapper.appendChild(overlay);
		table.classList.add('table-loading-target');
		table.setAttribute('aria-busy', 'true');

		const state = { table, wrapper, overlay, observer: null, timer: null, finishing: false };
		if (typeof MutationObserver === 'function') {
			state.observer = new MutationObserver(() => finishSkeleton(tbodyId));
			state.observer.observe(tbody, { childList: true, subtree: true });
		}
		state.timer = setTimeout(() => finishSkeleton(tbodyId), 20000);
		tableLoadStates.set(tbody, state);
		return true;
	}

	function finishSkeleton(tbodyId) {
		const tbody = typeof tbodyId === 'string' ? document.getElementById(tbodyId) : tbodyId;
		const state = tbody && tableLoadStates.get(tbody);
		if (!state || state.finishing) return false;
		state.finishing = true;
		state.observer?.disconnect();
		nextFrame(() => nextFrame(() => removeTableLoader(tbody, state)));
		return true;
	}

	function initTableSkeletons() {
		document.querySelectorAll('.table-wrap tbody[id]').forEach(tbody => {
			const placeholder = tbody.querySelector(':scope > tr:only-child > td.empty');
			if (placeholder) showSkeleton(tbody.id);
		});
	}

	const {
		open: openModal, close: closeModal, leaveModal, say: flashMessage, confirm: showConfirm, confirmAction
	} = window.FHPanelDialogs;
	const showModal = openModal;

	let resetNewPw = null, resetNewEmail = null, resetMuPw = null, resetCcPw = null, resetCsPw = null;

	function initA11y() {
		document.querySelectorAll('.scope-btn, .range-btn').forEach(button => window.FHUi.press(button, button.classList.contains('active')));
		document.querySelectorAll('.modal-bg, .auth-modal').forEach((modal, index) => {
			modal.setAttribute('role', 'dialog');
			modal.setAttribute('aria-modal', 'true');
			const h = modal.querySelector('.modal-header h3, h3');
			if (h) {
				if (!h.id) {
					const base = (modal.id || 'fh-dialog-' + index) + '-title';
					let id = base;
					for (let n = 2; document.getElementById(id); n++) id = base + '-' + n;
					h.id = id;
				}
				modal.setAttribute('aria-labelledby', h.id);
			}
		});
		document.querySelectorAll('button[title], a[title]').forEach(el => {
			if (!el.getAttribute('aria-label') && !el.textContent.trim()) {
				el.setAttribute('aria-label', el.getAttribute('title'));
				el.setAttribute('data-fh-aria-from-title', '');
			}
		});
		bindLabels(document);
	}

	let labelSeq = 0;
	const LABEL_CONTROL = 'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]), select, textarea';
	function bindLabels(root) {
		root.querySelectorAll('label:not([for])').forEach(label => {
			if (label.querySelector('input, select, textarea')) return;
			let control = null;
			const next = label.nextElementSibling;
			if (next) {
				if (next.matches(LABEL_CONTROL)) control = next;
				else {
					const inside = next.querySelectorAll(LABEL_CONTROL);
					if (inside.length >= 1 && !next.matches('label')) control = inside[0];
				}
			}
			if (!control) {
				const group = label.closest('.form-group');
				const all = group ? group.querySelectorAll(LABEL_CONTROL) : [];
				if (all.length === 1) control = all[0];
			}
			if (!control) return;
			if (!control.id) control.id = 'fl_' + (++labelSeq);
			label.htmlFor = control.id;
		});
	}

	function showNotification(text, type = 'success', targetEl = null) {
		if (!window.FHUi || typeof window.FHUi.toast !== 'function') return;
		const autosaveKey = !targetEl && type === 'success' && text === t('panel.ctl.saved')
			? 'panel-autosave'
			: '';
		window.FHUi.toast(text, { type: type, target: targetEl, key: autosaveKey });
	}

	const toggleTheme = () => window.FHUi.toggleTheme();

	async function handleLogout(e) {
		if (e) e.preventDefault();
		let answer = { left: false, error: '' };
		try {
			answer = await FHApi.signOut();
		} catch (error) { }
		if (answer.left) {
			window.location.href = appUrl + '/';
			return;
		}
		showNotification(answer.error || t('common.connection_error'), 'error');
	}

	function showAuthModal() {
		openModal('authModal');
		fetchAuthStats();
	}

	function hideAuthModal() {
		closeModal('authModal');
	}

	document.addEventListener('click', event => {
		const trigger = event.target.closest?.('[data-panel-action]');
		if (!trigger) return;
		const action = trigger.dataset.panelAction;
		if (action === 'close-auth') {
			hideAuthModal();
		} else if (action === 'logout') {
			handleLogout(event);
		}
	});

	async function fetchAuthStats() {
		const statsRow = document.getElementById('userStats');
		if (!statsRow) return;
		try {
			const data = await FHApi.get('user_stats');
			if (data.success && data.stats) {
				document.getElementById('statFiles').textContent = data.stats.files_count;
				document.getElementById('statSize').textContent = formatSize(data.stats.total_size);
				document.getElementById('statDownloads').textContent = data.stats.total_downloads;
				statsRow.style.display = '';
			}
		} catch (e) { }
	}

	const modules = Object.assign({}, ...[
		'Filters', 'Files', 'MyFiles', 'Collections', 'FileOptions', 'Trash', 'AccountTools', 'Users', 'Groups', 'Languages', 'Moderation', 'Dashboard', 'Settings', 'Docs', 'Notifications',
		'Plans', 'Premium', 'MyPremium', 'AdsCommon', 'Ads', 'MyAds', 'Mail', 'SettingsHistory', 'Pages', 'Icons', 'BulkOptions', 'Boxes'
	].map(name => window['FHPanel' + name]));

	function wireEmailValidation(inputId, statusId) {
		const input = document.getElementById(inputId);
		const status = document.getElementById(statusId);
		if (!input || !status) return null;
		const check = () => {
			const v = input.value.trim();
			if (!v) { status.className = 'field-status'; status.textContent = ''; input.classList.remove('error', 'success'); return; }
			const ok = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v);
			status.textContent = ok ? t('panel.modal.email_ok') : t('panel.modal.email_invalid');
			status.className = 'field-status show ' + (ok ? 'status-ok' : 'status-bad');
			input.classList.toggle('success', ok);
			input.classList.toggle('error', !ok);
		};
		input.addEventListener('input', check);
		return () => { status.className = 'field-status'; status.textContent = ''; input.classList.remove('error', 'success'); };
	}

	const LIVE_INTERVAL = 20000;
	let liveLastRun = 0;

	function liveRefresher() {
		switch (PANEL.tab) {
			case 'dashboard': return () => modules.loadDashboard(true);
			case 'files': return document.getElementById('filesBody')
				? () => modules.refreshAdmin(true)
				: null;
			case 'users': return () => modules.refreshCurrentPage(true);
			case 'myfiles': return () => modules.refreshMy(true);
			case 'trash': return modules.refreshTrash;
			case 'boxes': return modules.refreshBoxes;
			case 'moderate': return ({ audit: modules.refreshAuditLog, reports: modules.refreshReports, trash: modules.refreshTrash, blocked: modules.refreshBlockedFiles })[PANEL.modTab] || null;
			default: return null;
		}
	}

	function liveTick() {
		if (document.visibilityState !== 'visible') return;
		if (document.querySelector('.modal-bg.show, .auth-modal.show')) return;
		if (Date.now() - liveLastRun < 2000) return;
		const r = liveRefresher();
		if (!r) return;
		liveLastRun = Date.now();
		r();
	}

	function initLiveRefresh() {
		if (!liveRefresher()) return;
		setInterval(liveTick, LIVE_INTERVAL);
		document.addEventListener('visibilitychange', () => {
			if (document.visibilityState === 'visible') liveTick();
		});
		window.addEventListener('focus', liveTick);
	}

	let cmdFiltered = [], cmdIndex = 0;

	function paletteCommands() {
		const runOrNav = (fn, tab) => () => {
			if (PANEL.tab === tab && typeof window[fn] === 'function') window[fn]();
			else window.location.href = 'panel.php?tab=' + tab;
		};
		const commands = (PANEL.pages || []).map(([address, icon, name]) => ({
			label: t('panel.cmd.goto', { target: name }), icon, run: () => { window.location.href = 'panel.php' + address; }
		}));
		if (PANEL.isAdmin) {
			commands.push({ label: t('panel.cmd.add_user'), icon: 'fa-user-plus', run: runOrNav('showCreateUserModal', 'users') });
			commands.push({ label: t('panel.cmd.ip_bans'), icon: 'fa-ban', run: runOrNav('openIPBans', 'users') });
		}
		commands.push({ label: t('panel.cmd.theme'), icon: 'fa-circle-half-stroke', run: toggleTheme });
		commands.push({ label: t('panel.cmd.shortcuts'), icon: 'fa-keyboard', run: () => showModal('shortcutsModal') });
		commands.push({ label: t('panel.cmd.logout'), icon: 'fa-right-from-bracket', run: () => handleLogout() });
		return commands;
	}

	function openCmdPalette() {
		const input = document.getElementById('cmdInput');
		if (!input) return;
		input.value = '';
		renderCmdResults('');
		showModal('cmdPalette');
		setTimeout(() => input.focus(), 60);
	}

	function renderCmdResults(q) {
		const all = paletteCommands();
		const plain = text => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ł/g, 'l');
		q = plain((q || '').trim());
		cmdFiltered = q ? all.filter(c => plain(c.label).includes(q)) : all;
		cmdIndex = 0;
		const ul = document.getElementById('cmdResults');
		if (!ul) return;
		ul.innerHTML = cmdFiltered.length
			? cmdFiltered.map((command, i) => `<li class="cmd-item" id="cmdItem${i}" role="option" data-i="${i}"><span class="cmd-ico"><i class="fa-solid ${command.icon}" aria-hidden="true"></i></span>${esc(command.label)}</li>`).join('')
			: `<li class="cmd-empty" role="presentation">${esc(t('panel.cmd.empty'))}</li>`;
		ul.querySelectorAll('.cmd-item').forEach(li => li.addEventListener('click', () => runCmd(parseInt(li.dataset.i))));
		markCmd();
	}

	function markCmd() {
		document.querySelectorAll('#cmdResults .cmd-item').forEach((li, i) => {
			li.classList.toggle('active', i === cmdIndex);
			li.setAttribute('aria-selected', String(i === cmdIndex));
			if (i === cmdIndex) li.scrollIntoView({ block: 'nearest' });
		});
		const input = document.getElementById('cmdInput');
		if (cmdFiltered.length) input.setAttribute('aria-activedescendant', 'cmdItem' + cmdIndex);
		else input.removeAttribute('aria-activedescendant');
	}

	function moveCmd(delta) {
		if (!cmdFiltered.length) return;
		cmdIndex = (cmdIndex + delta + cmdFiltered.length) % cmdFiltered.length;
		markCmd();
	}

	function runCmd(i) {
		const c = cmdFiltered[i != null ? i : cmdIndex];
		if (!c) return;
		closeModal('cmdPalette');
		setTimeout(() => c.run(), 50);
	}

	function focusSearch() {
		const el = Array.from(document.querySelectorAll('.search')).find(field => field.offsetWidth && !field.closest('.modal-bg'));
		if (el) { el.focus(); el.select(); }
	}

	function initShortcuts() {
		let gPending = false, gTimer = null;
		document.getElementById('cmdInput')?.addEventListener('input', e => renderCmdResults(e.target.value));

		document.addEventListener('keydown', (e) => {
			if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
				e.preventDefault();
				openCmdPalette();
				return;
			}
			const pal = document.getElementById('cmdPalette');
			if (pal && pal.classList.contains('show')) {
				if (e.key === 'ArrowDown') { e.preventDefault(); moveCmd(1); }
				else if (e.key === 'ArrowUp') { e.preventDefault(); moveCmd(-1); }
				else if (e.key === 'Enter') { e.preventDefault(); runCmd(); }
				return;
			}
			const ae = document.activeElement;
			const typing = ae && (/^(INPUT|TEXTAREA|SELECT)$/.test(ae.tagName) || ae.isContentEditable);
			if (typing || document.querySelector('.modal-bg.show, .auth-modal.show')) return;

			if (e.key === '/') { e.preventDefault(); focusSearch(); return; }
			if (e.key === '?') { e.preventDefault(); showModal('shortcutsModal'); return; }
			if (e.key === 'g') { gPending = true; clearTimeout(gTimer); gTimer = setTimeout(() => { gPending = false; }, 1000); return; }
			if (gPending) {
				gPending = false;
				const tab = { d: 'dashboard', f: 'files', u: 'users', m: 'moderate', s: 'settings', a: 'moderate&mstab=audit' }[(e.key || '').toLowerCase()];
				if (tab && (PANEL.pages || []).some(([address]) => address === '?tab=' + tab)) { e.preventDefault(); window.location.href = 'panel.php?tab=' + tab; }
			}
		});
	}

	function init() {
		initA11y();
		initShortcuts();
		modules.toggleEmailFields?.();
		initTableSkeletons();

		document.getElementById('premSearch')?.addEventListener('input', modules.schedulePremiumSearch);
		document.getElementById('premSubsSearch')?.addEventListener('input', modules.scheduleSubscriberSearch);

		const { passwordMeter } = window.FHUi;
		resetMuPw = passwordMeter('mu', 'muPassword', 'muPassword2');
		resetNewPw = passwordMeter('new', 'newPassword', 'newPassword2');
		resetNewEmail = wireEmailValidation('newEmail', 'newEmailStatus');
		resetCcPw = passwordMeter('cc', 'ccPassword', 'ccPassword2');
		resetCsPw = passwordMeter('cs', 'csPassword', 'csPassword2');

		switch (PANEL.tab) {
			case 'dashboard':
				modules.loadTopFilesPref();
				modules.loadTrafficPref();
				modules.loadDashboard();
				modules.initActiveDownloadsLive();
				modules.initHealth();
				break;
			case 'files':
				modules.initFilesTab();
				break;
			case 'users':
				modules.initUsersTab();
				break;
			case 'myfiles':
				modules.initMyFilesTab();
				modules.loadApiKeys();
				modules.loadWebhooks();
				break;
			case 'trash':
				modules.initTrash();
				break;
			case 'boxes':
				modules.initBoxes();
				break;
			case 'notifications':
				modules.bindActions();
				modules.loadNotifications(1);
				modules.loadNotificationPrefs();
				break;
			case 'moderate':
				if (PANEL.modTab === 'audit') modules.loadAuditLog();
				else if (PANEL.modTab === 'trash') modules.initTrash();
				else if (PANEL.modTab === 'blocked') modules.loadBlockedFiles();
				else if (PANEL.modTab === 'reports') modules.loadReports();
				else if (PANEL.modTab === 'premium') {
					modules.loadPremiumOverview();
					modules.loadPremiumPayments(1);
					modules.loadPremiumSubscribers();
					modules.loadMyPremium();
				}
				else if (PANEL.modTab === 'ads') {
					modules.loadAdsManager().then(() => { modules.loadAdsQueue(); modules.loadAdsPackages(); });
					modules.loadAdsStats();
					modules.initAdUploader('adForm', modules.adFormDims);
				}
				break;
			case 'premium':
				modules.loadPremiumOverview?.();
				modules.loadPremiumPayments?.(1);
				modules.loadPremiumSubscribers?.();
				modules.loadMyPremium();
				break;
			case 'settings':
				if (document.getElementById('settingsGroupsBody')) modules.loadGroups();
				if (document.getElementById('languagesBody')) modules.loadLanguages();
				if (document.getElementById('mailQueue')) modules.loadMailQueue();
				if (document.getElementById('settingsHistoryBody')) modules.loadSettingsHistory();
				if (document.getElementById('sitePagesBody')) modules.loadSitePages();
				if (document.getElementById('iconPacksBody')) modules.loadIconPacks();
				if (document.getElementById('plansBody')) { modules.loadPlans(); modules.loadPaymentPlugins(); modules.loadPromoCodes(); }
				if (document.getElementById('notifDefaultsBody')) {
					modules.bindActions();
					modules.loadNotificationDefaults();
				}
				break;
			case 'myads':
				modules.loadMyAds();
				modules.initAdUploader('myAdForm', modules.myAdFormDims);
				break;
			case 'user':
				modules.loadUserStats();
				modules.initPanelValidation();
				modules.load2faStatus();
				break;
		}

		initLiveRefresh();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	const publicActions = {
		openModal, closeModal, leaveModal, showModal, showNotification, flashMessage, toggleTheme, handleLogout,
		showAuthModal, hideAuthModal, copyUrl,
		openCmdPalette, showConfirm, confirmAction,
		...modules
	};
	Object.assign(window, publicActions);
	window.FHPanelActions = Object.freeze(publicActions);
})();
