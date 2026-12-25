(function () {
	'use strict';

	const tools = window.FHPanelFileTools;
	const { MIN_FILES, appUrl, can } = tools;
	const { createList, messageRow } = window.FHPanelLists;
	const { esc, formatSize, jsArg, safeHttpUrl, shareUrl } = window.FHUtil;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const closeModal = id => window.closeModal(id);
	const showModal = id => window.showModal(id);
	const flashMessage = (...args) => window.flashMessage(...args);
	const showNotification = (...args) => window.showNotification(...args);
	const RECENT_SHOWN = 6;

	function clearMessage(id) {
		byId(id).textContent = '';
		byId(id).className = 'auth-message';
	}

	function copyLink(url, anchor) {
		return window.FHUtil.copyText(url).then(
			copied => (copied ? showNotification(t('common.copied'), 'copy', anchor) : showNotification(t('panel.coll.copy_failed'), 'error'))
		);
	}

	function copyCollectionUrl(event, id, fromAll = false) {
		event.preventDefault();
		return copyLink(tools.collectionUrl(tools.source(fromAll).collection(id) || { id }), event.target);
	}

	const deleteCollection = (id, name, fromAll = false) => tools.deleteCollections(!fromAll, [id], [name]);

	let addedFile = null;
	let addedNeedsPassword = false;
	let addedTo = null;

	async function openAddToCollection(fileId, fileName, hasPassword) {
		addedFile = fileId;
		addedNeedsPassword = Boolean(hasPassword);
		addedTo = null;
		byId('atcFileName').textContent = fileName;
		byId('atcSearch').value = '';
		byId('atcPassword').value = '';
		byId('atcPasswordRow').style.display = hasPassword ? '' : 'none';
		clearMessage('addToCollectionMessage');
		showWhetherPicked();
		await tools.ensureMyCollections(true);
		renderAddToCollectionList();
		showModal('addToCollectionModal');
	}

	function renderAddToCollectionList() {
		const holder = byId('atcList');
		const all = tools.ownCollections();
		if (!all.length) {
			byId('atcHint').textContent = '';
			holder.innerHTML = `<p class="atc-empty">${esc(t('panel.atc.none'))}</p>`;
			return;
		}
		const query = byId('atcSearch').value.trim().toLowerCase();
		const found = all.filter(c => c.name.toLowerCase().includes(query)).sort((a, b) => (b.createdAt || 0) - (a.createdAt || 0));
		const shown = query ? found : found.slice(0, RECENT_SHOWN);
		byId('atcHint').textContent = query ? '' : t('panel.atc.recent', { n: shown.length, total: all.length });
		holder.innerHTML = shown.length ? shown.map(c => `
			<button type="button" class="atc-item ${addedTo === c.id ? 'is-picked' : ''}" data-id="${esc(c.id)}"
				data-fh-click="pickAddToCollection(${jsArg(c.id)})">
				<span class="atc-item-name">
					<i class="fa-solid fa-box-archive"></i> ${esc(c.name)}
					${c.hasPassword ? `<i class="fa-solid fa-lock atc-item-lock" title="${esc(t('panel.my.badge_pw'))}"></i>` : ''}
				</span>
				<span class="atc-item-meta">${t('panel.atc.files_n', { n: c.fileCount })}</span>
			</button>`).join('') : `<p class="atc-empty">${esc(t('panel.coll.no_match'))}</p>`;
	}

	function pickAddToCollection(id) {
		addedTo = id;
		document.querySelectorAll('#atcList .atc-item').forEach(item => item.classList.toggle('is-picked', item.dataset.id === id));
		showWhetherPicked();
	}

	function showWhetherPicked() {
		byId('atcSubmit').classList.toggle('is-inactive', !addedTo);
	}

	async function submitAddToCollection() {
		if (!addedTo || !addedFile) return;
		const body = { collection_id: addedTo, file_id: addedFile };
		const password = byId('atcPassword').value;
		if (addedNeedsPassword && password !== '') body.password = password;
		try {
			const answer = await window.FHApi.post('add_file_to_collection', body);
			if (answer && answer.success) {
				closeModal('addToCollectionModal');
				showNotification(t(answer.already ? 'panel.atc.already' : 'panel.atc.done', { name: answer.name }), answer.already ? 'info' : 'success');
				tools.collectionsChanged();
				return;
			}
			if (answer && answer.require_password) {
				byId('atcPasswordRow').style.display = '';
				addedNeedsPassword = true;
			}
			flashMessage('addToCollectionMessage', (answer && answer.error) || t('common.error'), 'error');
		} catch (_error) {
			flashMessage('addToCollectionMessage', t('common.connection_error'), 'error');
		}
	}

	let fromAll = false;
	let filePasswords = {};
	let lockedFields = null;
	let created = { id: null, fromAll: false, url: '' };
	const chosen = () => tools.source(fromAll).filePicks;
	const createAction = () => (fromAll ? 'create_collection_from_all' : 'user_create_collection');

	function openCreateForm() {
		byId('ccCount').textContent = chosen().size();
		['ccName', 'ccExpiry', 'ccMaxDl', 'ccPassword', 'ccPassword2'].forEach(id => { byId(id).value = ''; });
		byId('ccOneTime').checked = false;
		window.FHPanelCore.resetCollectionValidation('create');
		byId('ccFormView').style.display = '';
		byId('ccResultView').style.display = 'none';
		byId('ccRejected').style.display = 'none';
		byId('ccQr').innerHTML = '';
		byId('ccModalHeader').style.display = '';
		clearMessage('createCollectionMessage');
		showModal('createCollectionModal');
		setTimeout(() => byId('ccName').focus(), 60);
	}

	function askForPasswords(locked) {
		lockedFields = window.FHFilePasswords.mount(byId('clLockedList'), locked);
		clearMessage('clLockedMessage');
		byId('clSkipBtn').hidden = true;
		showModal('collLockedModal');
	}

	function begin(all) {
		fromAll = all;
		filePasswords = {};
		return chosen().size() >= MIN_FILES;
	}

	function openCreateCollection() {
		if (!begin(false)) return;
		const locked = chosen().ids().map(id => tools.source(false).file(id)).filter(file => file && file.hasPassword);
		if (locked.length) askForPasswords(locked.map(file => ({ id: file.id, name: file.name })));
		else openCreateForm();
	}

	async function openCollectionFromAll() {
		if (!begin(true)) return;
		try {
			const answer = await window.FHApi.post('check_files_protected', { file_ids: chosen().ids() });
			if (answer && answer.success && (answer.protected || []).length) {
				askForPasswords(answer.protected);
				return;
			}
		} catch (_error) { filePasswords = {}; }
		openCreateForm();
	}

	function continueLockedFiles(skipWrong = false) {
		return window.FHUi.singleFlight('panel-locked-files', () => checkLockedFiles(skipWrong));
	}

	async function checkLockedFiles(skipWrong) {
		if (skipWrong) lockedFields.dropWrong();
		const passwords = lockedFields.values();
		const closed = () => !byId('collLockedModal').classList.contains('show');
		const say = (text, type = 'error') => flashMessage('clLockedMessage', text, type, 0);
		try {
			const answer = await window.FHFilePasswords.send(createAction(), { file_ids: chosen().ids(), passwords, check_only: true }, text => say(text, 'info'), closed);
			if (closed()) return;
			byId('clSkipBtn').hidden = !answer.wrong;
			if (answer.wrong) lockedFields.markWrong(answer.wrong);
			if (!answer.success) {
				say(answer.error || t('common.error'));
				return;
			}
			filePasswords = passwords;
			closeModal('collLockedModal');
			openCreateForm();
		} catch (_error) {
			say(t('common.connection_error'));
		}
	}

	function passwordProblem(prefix) {
		const password = byId(prefix + 'Password').value;
		if (password === '') return '';
		if (password.length < 8) return t('panel.fo.pw_short');
		return password === byId(prefix + 'Password2').value ? '' : t('panel.fo.pw_mismatch');
	}

	function submitCreateCollection() {
		return window.FHUi.singleFlight('panel-collection-create', createCollection);
	}

	async function createCollection() {
		const say = (text, type = 'error') => flashMessage('createCollectionMessage', text, type, type === 'info' ? 0 : undefined);
		const picks = chosen();
		const ids = picks.ids();
		if (ids.length < MIN_FILES) return say(t('panel.coll.min_files', { n: MIN_FILES }));
		const problem = passwordProblem('cc');
		if (problem) return say(problem);
		const password = byId('ccPassword').value;
		const body = {
			name: byId('ccName').value.trim(),
			file_ids: ids,
			expiry_days: parseInt(byId('ccExpiry').value, 10) || 0,
			max_downloads: parseInt(byId('ccMaxDl').value, 10) || 0,
			one_time: byId('ccOneTime').checked,
			passwords: filePasswords
		};
		if (password !== '') body.password = password;
		try {
			const answer = await window.FHFilePasswords.send(createAction(), body, text => say(text, 'info'));
			if (!answer.success) {
				const left = (answer.rejected || []).length ? ' — ' + t('panel.cc.rejected', { names: answer.rejected.join(', ') }) : '';
				return say((answer.error || t('panel.coll.create_failed')) + left);
			}
			showCreatedCollection(answer);
			picks.drop(ids);
			filePasswords = {};
			tools.collectionsChanged();
			return true;
		} catch (_error) {
			return say(t('common.connection_error'));
		}
	}

	function showCreatedCollection(answer) {
		const url = safeHttpUrl(answer.url) || shareUrl('collection', answer.id || '');
		created = { id: answer.id || null, fromAll, url };
		byId('ccUrl').textContent = url;
		byId('ccQr').style.display = '';
		byId('ccQr').innerHTML = `<img alt="${esc(t('qr.alt'))}" width="200" height="200" src="${appUrl}/api/qr?scale=5&data=${encodeURIComponent(url)}"
			data-fh-error="this.parentNode.style.display='none'">`;
		const rejected = answer.rejected || [];
		byId('ccRejected').style.display = rejected.length ? '' : 'none';
		byId('ccRejectedNames').textContent = rejected.join(', ');
		byId('ccOpenBtn').href = url;
		byId('ccEditBtn').hidden = !can('myfiles.collections');
		byId('ccFormView').style.display = 'none';
		byId('ccResultView').style.display = '';
		byId('ccModalHeader').style.display = 'none';
		byId('ccResultHint').textContent = t('home.collection_hint_copy');
		window.FHUtil.copyText(url).then(copied => {
			if (copied && created.url === url) byId('ccResultHint').textContent = t('home.collection_hint');
		});
		showModal('createCollectionModal');
	}

	async function editCreatedCollection() {
		await tools.ensureMyCollections(true);
		const found = tools.ownCollections().find(c => c.id === created.id);
		if (!found) {
			showNotification(t('common.connection_error'), 'error');
			return;
		}
		closeModal('createCollectionModal');
		showSettings(found, created.fromAll);
	}

	const copyCollectionResult = event => copyLink(created.url, event.target.closest('button'));

	let settingsFromAll = false;
	let members = [];
	let unsavedOrder = null;
	let orderTimer = null;
	let orderSaving = null;
	const reloadCollections = () => tools.source(settingsFromAll).collections.load();

	function openCollectionSettings(id, all = false) {
		const c = tools.source(all).collection(id);
		if (c) showSettings(c, all);
	}

	function showSettings(c, all) {
		settingsFromAll = all;
		byId('csId').value = c.id;
		byId('csName').value = c.name || '';
		window.FHPanelFileOptions.fillSharing('cs', c);
		byId('csPassword').value = '';
		byId('csPassword2').value = '';
		byId('csClearPw').checked = false;
		byId('csClearPwRow').style.display = c.hasPassword ? '' : 'none';
		window.FHPanelCore.resetCollectionValidation('settings');
		clearMessage('collSettingsMessage');
		byId('csFilesList').innerHTML = messageRow(0, t('common.loading'));
		membersList.load();
		showModal('collSettingsModal');
	}

	const membersList = createList({
		key: 'csfiles',
		places: [['csFilesList']],
		url: () => window.FHApi.url('user_collection_files', { id: byId('csId').value }),
		draw(data) {
			members = data.files;
			renderMembers();
		}
	});

	function renderMembers() {
		const last = members.length - 1;
		const move = (index, to, icon, label, off) => `<button type="button" class="action-btn" data-move="${to}" ${off ? 'disabled' : ''} data-fh-click="csMoveFile(${index}, ${jsArg(to)})" title="${esc(t(label))}"><i class="fa-solid ${icon}"></i></button>`;
		byId('csFilesList').innerHTML = members.length ? members.map((file, i) => `<div class="cs-file-row">
			<span class="cs-file-pos">${i + 1}.</span>
			<span class="cs-file-name" title="${esc(file.name)}">${esc(file.name)} <small>${formatSize(file.size)}</small></span>
			<span class="cs-file-actions">
				${move(i, 'first', 'fa-angles-up', 'panel.cs.move_first', i === 0)}
				${move(i, 'up', 'fa-arrow-up', 'panel.cs.move_up', i === 0)}
				${move(i, 'down', 'fa-arrow-down', 'panel.cs.move_down', i === last)}
				${move(i, 'last', 'fa-angles-down', 'panel.cs.move_last', i === last)}
				<button type="button" class="action-btn del" data-fh-click="csRemoveFile(${i})" title="${esc(t('panel.cs.remove_file'))}"><i class="fa-solid fa-xmark"></i></button>
			</span>
		</div>`).join('') : `<p class="empty">${esc(t('panel.cs.files_none'))}</p>`;
	}

	function csMoveFile(index, to) {
		const last = members.length - 1;
		const target = { first: 0, up: index - 1, down: index + 1, last }[to];
		if (target === undefined || target < 0 || target > last || target === index) return;
		const [moved] = members.splice(index, 1);
		members.splice(target, 0, moved);
		renderMembers();
		const row = document.querySelectorAll('#csFilesList .cs-file-row')[target];
		const buttons = Array.from(row.querySelectorAll('[data-move]'));
		(buttons.find(button => button.dataset.move === to && !button.disabled) || buttons.find(button => !button.disabled)).focus();
		byId('csOrderStatus').textContent = t('panel.cs.moved', { name: moved.name, n: target + 1, total: last + 1 });
		unsavedOrder = { id: byId('csId').value, files: members.map(file => file.id) };
		clearTimeout(orderTimer);
		orderTimer = setTimeout(saveOrder, 500);
	}

	function saveOrder() {
		clearTimeout(orderTimer);
		if (!orderSaving) orderSaving = sendOrders().finally(() => { orderSaving = null; });
		return orderSaving;
	}

	async function sendOrders() {
		while (unsavedOrder) {
			const order = unsavedOrder;
			unsavedOrder = null;
			let problem = '';
			try {
				const answer = await window.FHApi.post('user_collection_reorder', { collection_id: order.id, order: order.files });
				if (!answer.success) problem = answer.error || t('common.error');
			} catch (_error) {
				problem = t('common.connection_error');
			}
			if (!problem || unsavedOrder) continue;
			showNotification(problem, 'error');
			if (byId('csId').value === order.id) membersList.load();
		}
	}

	function csRemoveFile(index) {
		const file = members[index];
		if (!file) return;
		window.showConfirm(t('panel.cs.remove_file'), t('panel.cs.remove_q', { name: file.name }), async () => {
			try {
				await saveOrder();
				const answer = await window.FHApi.post('user_collection_remove_file', { collection_id: byId('csId').value, file_id: file.id });
				if (!answer.success) {
					flashMessage('collSettingsMessage', answer.error || t('common.error'), 'error');
					return;
				}
				members = members.filter(one => one.id !== file.id);
				renderMembers();
				reloadCollections();
			} catch (_error) {
				flashMessage('collSettingsMessage', t('common.connection_error'), 'error');
			}
		}, { danger: true, icon: 'fa-xmark', confirmLabel: t('panel.cs.remove_file') });
	}

	function saveCollectionSettings() {
		return window.FHUi.singleFlight('collection-settings', saveSettings);
	}

	async function saveSettings() {
		const say = text => flashMessage('collSettingsMessage', text, 'error');
		const clearPassword = byId('csClearPw').checked;
		const problem = clearPassword ? '' : passwordProblem('cs');
		if (problem) return say(problem);
		const body = { id: byId('csId').value, name: byId('csName').value.trim(), clear_password: clearPassword, ...window.FHPanelFileOptions.changedSharing('cs') };
		if (!clearPassword && byId('csPassword').value !== '') body.password = byId('csPassword').value;
		try {
			const answer = await window.FHApi.post('user_update_collection', body);
			if (!answer.success) return say(answer.error || t('common.error'));
			showNotification(t('panel.cc.saved'), 'success');
			closeModal('collSettingsModal');
			reloadCollections();
			return true;
		} catch (_error) {
			return say(t('common.connection_error'));
		}
	}

	let zipped = null;
	let zipFields = null;
	const askWithProof = (action, body) => window.FHCaptcha.withProof(proof => window.FHApi.post(action, proof ? { ...body, captcha_proof: proof } : body));

	function askForMemberPasswords(id, locked) {
		zipped = { id, members: true };
		byId('czCollectionPasswordWrap').hidden = true;
		byId('czIntro').textContent = t('collection.member_passwords_intro');
		byId('czMemberPasswords').hidden = false;
		zipFields = window.FHFilePasswords.mount(byId('czMemberPasswords'), locked || []);
		byId('czSkipBtn').hidden = true;
		byId('czSubmitBtn').innerHTML = `<i class="fa-solid fa-file-zipper"></i> ${esc(t('collection.download_available'))}`;
		showModal('collZipModal');
		zipFields.focus();
	}

	function askForPassword(id) {
		zipped = { id, members: false };
		byId('czCollectionPasswordWrap').hidden = false;
		byId('czMemberPasswords').hidden = true;
		byId('czSkipBtn').hidden = true;
		byId('czIntro').textContent = t('panel.cc.pw_required_download');
		byId('czSubmitBtn').innerHTML = `<i class="fa-solid fa-unlock"></i> ${esc(t('collection.unlock'))}`;
		byId('czPassword').value = '';
		clearMessage('czError');
		showModal('collZipModal');
	}

	function followZip(id, answer) {
		const c = tools.anyCollection(id);
		const url = new URL((c && safeHttpUrl(c.zipUrl)) || `${appUrl}/api/collection?id=${encodeURIComponent(id)}`, window.location.href);
		url.searchParams.set('dt', answer.token);
		if (answer.unlock) url.searchParams.set('t', answer.unlock);
		if (answer.member_token) url.searchParams.set('m', answer.member_token);
		if (Array.isArray(answer.skipped) && answer.skipped.length) {
			showNotification(t('collection.skipped_protected', { n: answer.skipped.length }), 'info');
		}
		window.location.href = url.toString();
	}

	async function downloadCollection(id, all = false) {
		const c = tools.source(all).collection(id);
		if (c && c.hasPassword) {
			askForPassword(id);
			return;
		}
		await window.FHUi.singleFlight('panel-collection-zip', async () => {
			try {
				const answer = await askWithProof('collection_zip_token', { id });
				if (!answer) return;
				if (answer.require_member_passwords) {
					askForMemberPasswords(id, answer.protected);
				} else if (!answer.success) {
					showNotification(answer.error || t('common.error'), 'error');
				} else {
					followZip(id, answer);
					await new Promise(resolve => setTimeout(resolve, 2000));
				}
			} catch (_error) {
				showNotification(t('common.connection_error'), 'error');
			}
		});
	}

	function submitCollectionZipPassword(skipWrong = false) {
		return window.FHUi.singleFlight('panel-collection-zip', () => sendZipPassword(skipWrong));
	}

	async function sendZipPassword(skipWrong) {
		if (!zipped) return;
		const { id } = zipped;
		const closed = () => !byId('collZipModal').classList.contains('show');
		const say = (text, type = 'error') => flashMessage('czError', text, type, 0);
		const take = answer => {
			if (!answer.success) {
				say(answer.error || t('common.error'));
				return;
			}
			closeModal('collZipModal');
			zipped = null;
			followZip(id, answer);
		};
		try {
			if (zipped.members) {
				if (skipWrong) zipFields.dropWrong();
				const body = { id, passwords: zipFields.values(), confirm_member_passwords: true };
				const answer = await window.FHCaptcha.withProof(proof => window.FHFilePasswords.send(
					'collection_zip_token', proof ? { ...body, captcha_proof: proof } : body, text => say(text, 'info'), closed
				));
				if (!answer || closed()) return;
				byId('czSkipBtn').hidden = !answer.wrong;
				if (answer.wrong) zipFields.markWrong(answer.wrong);
				take(answer);
				return;
			}
			const opened = await askWithProof('verify_collection_password', { id, password: byId('czPassword').value });
			if (!opened) return;
			if (!opened.success) {
				say(opened.error || t('pwprompt.wrong'));
				return;
			}
			const answer = await askWithProof('collection_zip_token', { id });
			if (!answer) return;
			if (answer.require_member_passwords) askForMemberPasswords(id, answer.protected);
			else take(answer);
		} catch (_error) {
			say(t('common.connection_error'));
		}
	}

	byId('collSettingsModal')?.addEventListener('fh:modal-dismissed', saveOrder);

	window.FHPanelCollections = Object.freeze({
		copyCollectionUrl, deleteCollection,
		openAddToCollection, renderAddToCollectionList, pickAddToCollection, submitAddToCollection,
		openCreateCollection, openCollectionFromAll, continueLockedFiles, submitCreateCollection, copyCollectionResult, editCreatedCollection,
		openCollectionSettings, saveCollectionSettings, reloadCollections, csMoveFile, csRemoveFile,
		downloadCollection, submitCollectionZipPassword
	});
}());
