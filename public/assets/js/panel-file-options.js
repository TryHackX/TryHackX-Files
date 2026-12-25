(function () {
	'use strict';

	const tools = window.FHPanelFileTools;
	const { formatDate, esc, jsArg } = window.FHUtil;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const flashMessage = (...args) => window.flashMessage(...args);
	const showNotification = (...args) => window.showNotification(...args);

	let sharingBefore = {};
	let fromAll = false;
	let resetPassword = null;
	let downloaded = null;

	function readSharing(prefix) {
		const value = name => byId(prefix + name).value.trim();
		return { expiry_days: value('Expiry'), max_downloads: value('MaxDl'), on_limit_action: value('LimitAction'), one_time: byId(prefix + 'OneTime').checked };
	}

	function fillSharing(prefix, item) {
		const daysLeft = item.expiresAt > 0 ? Math.ceil((item.expiresAt - Date.now() / 1000) / 86400) : 0;
		byId(prefix + 'Expiry').value = daysLeft > 0 ? daysLeft : '';
		byId(prefix + 'MaxDl').value = item.maxDownloads > 0 ? item.maxDownloads : '';
		byId(prefix + 'LimitAction').value = item.onLimitAction === 'delete' ? 'delete' : 'keep';
		byId(prefix + 'OneTime').checked = Boolean(item.oneTime);
		byId(prefix + 'Downloaded').textContent = t('panel.fo.downloaded', { n: item.downloads || 0 });
		sharingBefore = readSharing(prefix);

		const closed = [];
		const button = (action, label) => ` <button type="button" class="btn" data-fh-click="${action}(${jsArg(prefix)})">${esc(t(label))}</button>`;
		if (item.expiresAt > 0 && daysLeft <= 0) {
			closed.push(esc(t('panel.fo.closed_expired', { date: formatDate(item.expiresAt) })) + button('extendLink', 'panel.fo.extend'));
		}
		if (item.consumed) closed.push(esc(t('panel.fo.closed_used')) + button('rearmLink', 'panel.fo.rearm'));
		if (item.maxDownloads > 0 && item.downloads >= item.maxDownloads) {
			closed.push(esc(t('panel.fo.closed_limit', { n: item.downloads, max: item.maxDownloads })));
		}
		byId(prefix + 'Closed').innerHTML = closed.map(line => `<p>${line}</p>`).join('');
		byId(prefix + 'Closed').style.display = closed.length ? '' : 'none';
	}

	function changedSharing(prefix) {
		return Object.fromEntries(Object.entries(readSharing(prefix))
			.filter(([key, value]) => value !== sharingBefore[key])
			.map(([key, value]) => [key, key === 'expiry_days' || key === 'max_downloads' ? parseInt(value, 10) || 0 : value]));
	}

	function extendLink(prefix) {
		const field = byId(prefix + 'Expiry');
		if (!field.value) field.value = 7;
		field.focus();
	}

	const reloadFiles = () => tools.source(fromAll).files.load();

	async function rearmLink(prefix) {
		const ofFile = prefix === 'fo';
		const say = text => flashMessage(ofFile ? 'fileOptionsMessage' : 'collSettingsMessage', text, 'error');
		try {
			const answer = ofFile
				? await window.FHApi.post('user_set_file_options', { file_id: byId('foFileId').value, rearm: true })
				: await window.FHApi.post('user_update_collection', { id: byId('csId').value, rearm: true });
			if (!answer.success) return say(answer.error || t('common.error'));
			showNotification(t('panel.fo.rearmed'), 'success');
			window.closeModal(ofFile ? 'fileOptionsModal' : 'collSettingsModal');
			return ofFile ? reloadFiles() : window.FHPanelCollections.reloadCollections();
		} catch (_error) {
			return say(t('common.connection_error'));
		}
	}

	function openFileOptions(id, all = false) {
		fromAll = all;
		const file = tools.source(all).file(id) || {};
		if (!resetPassword) resetPassword = window.FHUi.passwordMeter('fo', 'foPassword', 'foPassword2');
		byId('foFileId').value = id;
		fillSharing('fo', file);
		byId('foPassword').value = '';
		byId('foPassword2').value = '';
		byId('foClearPw').checked = false;
		byId('foClearPwRow').style.display = file.hasPassword ? '' : 'none';
		resetPassword();
		byId('fileOptionsMessage').textContent = '';
		byId('fileOptionsMessage').className = 'auth-message';
		window.showModal('fileOptionsModal');
	}

	function saveFileOptions() {
		return window.FHUi.singleFlight('file-options', saveOptions);
	}

	async function saveOptions() {
		const say = text => flashMessage('fileOptionsMessage', text, 'error');
		const password = byId('foPassword').value;
		const clearPassword = byId('foClearPw').checked;
		if (!clearPassword && password !== '') {
			if (password.length < 8) return say(t('panel.fo.pw_short'));
			if (password !== byId('foPassword2').value) return say(t('panel.fo.pw_mismatch'));
		}
		try {
			const answer = await window.FHApi.post('user_set_file_options', { file_id: byId('foFileId').value, password, clear_password: clearPassword, ...changedSharing('fo') });
			if (!answer.success) return say(answer.error || t('panel.fo.save_error'));
			window.closeModal('fileOptionsModal');
			showNotification(t('panel.fo.saved'), 'success');
			reloadFiles();
			return true;
		} catch (_error) {
			return say(t('common.connection_error'));
		}
	}

	async function openBulkOptions(own) {
		const { files, filePicks } = tools.source(!own);
		const chosen = { ids: filePicks.ids(), names: filePicks.names() };
		if (!chosen.ids.length) return;
		await tools.ensureMyCollections(true);
		window.FHPanelBulkOptions.showBulkOptions(Object.assign(chosen, {
			button: own ? 'myFilesOptionsBtn' : 'bulkOptionsBtn',
			collections: tools.canAddToCollection(own) ? tools.ownCollections() : [],
			after(settled) {
				filePicks.drop(settled);
				tools.collectionsChanged();
				return files.load();
			}
		}));
	}

	async function startDownload(id, password) {
		const answer = await window.FHCaptcha.withProof(proof => window.FHApi.post('get_download_token',
			Object.assign(password ? { id, pw: password } : { id }, proof ? { captcha_proof: proof } : {})));
		if (answer && answer.success && answer.token) {
			window.location.href = `${tools.appUrl}/api/download?token=${encodeURIComponent(answer.token)}`;
			return { ok: true };
		}
		return { ok: false, cancelled: answer === null, needsPassword: Boolean(answer && answer.require_password), error: answer && answer.error };
	}

	async function downloadFile(id, hasPassword) {
		if (hasPassword) {
			downloaded = id;
			byId('fdPassword').value = '';
			byId('fdError').textContent = '';
			byId('fdError').className = 'auth-message';
			window.showModal('fileDownloadModal');
			return;
		}
		try {
			const started = await startDownload(id, null);
			if (started.needsPassword) downloadFile(id, true);
			else if (!started.ok && !started.cancelled) showNotification(started.error || t('download.link_conn_error'), 'error');
		} catch (_error) {
			showNotification(t('common.connection_error'), 'error');
		}
	}

	async function submitFileDownloadPassword() {
		if (!downloaded) return;
		try {
			const started = await startDownload(downloaded, byId('fdPassword').value);
			if (started.ok) {
				window.closeModal('fileDownloadModal');
				downloaded = null;
			} else if (!started.cancelled) {
				flashMessage('fdError', started.needsPassword ? t('pwprompt.wrong') : (started.error || t('common.error')), 'error', 4000);
			}
		} catch (_error) {
			flashMessage('fdError', t('common.connection_error'), 'error', 4000);
		}
	}

	window.FHPanelFileOptions = Object.freeze({
		fillSharing, changedSharing, extendLink, rearmLink,
		openFileOptions, saveFileOptions, openBulkOptions, downloadFile, submitFileDownloadPassword
	});
}());
