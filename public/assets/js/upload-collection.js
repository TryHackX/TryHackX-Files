(function () {
	'use strict';

	const { msg } = window.FHLang;
	const { node: makeNode, button: makeButton, icon: makeIcon } = window.FHUi;
	const byId = id => document.getElementById(id);

	function create({ appUrl, results, account, exempt, most }) {
		const overlay = byId('collOverlay');
		const hide = window.FHUi.dismissable(overlay);
		const resetMeter = window.FHUi.passwordMeter('coll', 'collPassword', 'collPassword2');
		const folderBoxes = new Map();
		const own = () => (account() ? results.all().filter(file => file.user === account()) : []);
		let chosen = [];
		let lockedFields = null;

		function refresh() {
			byId('createCollectionHome').hidden = own().length < 2;
		}

		function ask(files, name) {
			if (files.length < 2) return;
			chosen = files.map(file => file.id);
			byId('collCount').textContent = files.length;
			const locked = exempt ? [] : files.filter(file => file.hasPassword);
			byId('collLocked').style.display = locked.length ? '' : 'none';
			lockedFields = window.FHFilePasswords.mount(byId('collLockedList'), locked);

			byId('collName').value = name;
			['collExpiry', 'collMaxDl', 'collPassword', 'collPassword2'].forEach(id => { byId(id).value = ''; });
			byId('collLimitAction').value = 'keep';
			byId('collOneTime').checked = false;
			resetMeter();
			byId('collError').style.display = 'none';
			byId('collError').textContent = '';
			overlay.classList.add('show');
			setTimeout(() => byId('collName').select(), 60);
		}

		function dropFolderBox(folder) {
			folderBoxes.get(folder)?.box.remove();
			folderBoxes.delete(folder);
		}

		function offerFolder(folder, ids) {
			dropFolderBox(folder);
			if (folder.done || !account() || ids.length < 2 || ids.length > most) return;
			const box = makeNode('div', 'login-prompt prompt-row folder-prompt');
			const make = makeNode('button', 'login-prompt-btn');
			make.type = 'button';
			make.append(makeIcon('fa-box-archive'), makeNode('span', '', msg('up.folder_collection')));
			make.addEventListener('click', () => ask(own().filter(file => ids.includes(file.id)), folder.name));
			const close = makeButton('btn-icon', msg('common.close'), 'fa-xmark', () => { folder.done = true; dropFolderBox(folder); });
			box.append(makeNode('p', '', msg('up.folder_done', { name: folder.name, n: ids.length })), make, close);
			folderBoxes.set(folder, { box, ids });
			byId('folderPrompts').append(box);
		}

		function showCreated(answer) {
			const rejected = answer.rejected || [];
			const url = window.FHUtil.safeHttpUrl(answer.url) || window.FHUtil.shareUrl('collection', answer.id || '');
			results.showLink({
				title: t('home.collection_created'),
				hint: rejected.length ? t('panel.cc.rejected', { names: rejected.join(', ') }) : t('home.collection_hint_copy'),
				warn: rejected.length > 0,
				url,
				edit: answer.id && account() ? appUrl + '/panel.php?tab=myfiles&coll=' + encodeURIComponent(answer.id) : ''
			});
			window.FHUtil.copyText(url).then(copied => {
				if (copied && !rejected.length) results.changeHint(url, t('home.collection_hint'));
			});
		}

		async function send() {
			const files = own().filter(file => chosen.includes(file.id));
			if (files.length < 2) return hide();
			const fail = text => {
				byId('collError').textContent = text;
				byId('collError').style.display = 'block';
			};
			byId('collError').style.display = 'none';

			const password = byId('collPassword').value;
			if (password !== '') {
				if (password.length < 8) return fail(t('up.pw_too_short'));
				if (password !== byId('collPassword2').value) return fail(t('up.pw_mismatch'));
			}
			const body = {
				name: byId('collName').value.trim(),
				file_ids: files.map(file => file.id),
				expiry_days: parseInt(byId('collExpiry').value, 10) || 0,
				max_downloads: parseInt(byId('collMaxDl').value, 10) || 0,
				one_time: byId('collOneTime').checked,
				on_limit_action: byId('collLimitAction').value,
				tokens: Object.fromEntries(files.filter(file => file.token).map(file => [file.id, file.token])),
				passwords: lockedFields ? lockedFields.values() : {}
			};
			if (password !== '') body.password = password;

			try {
				const answer = await window.FHFilePasswords.send('user_create_collection', body, fail, () => !overlay.classList.contains('show'));
				if (answer && answer.success && answer.url) {
					hide();
					folderBoxes.forEach((box, folder) => { if (box.ids.every(id => chosen.includes(id))) dropFolderBox(folder); });
					showCreated(answer);
				} else {
					if (answer && answer.wrong) lockedFields.markWrong(answer.wrong);
					const why = (answer && answer.error) || t('home.collection_failed');
					fail(answer && (answer.rejected || []).length ? why + ' — ' + t('panel.cc.rejected', { names: answer.rejected.join(', ') }) : why);
				}
			} catch (error) {
				fail(t('common.connection_error'));
			}
		}

		function submitCollection(event) {
			event.preventDefault();
			return window.FHUi.singleFlight('index-collection-create', send, event.submitter || document.querySelector('#collForm button[type="submit"]'));
		}

		byId('createCollectionHome').addEventListener('click', () => ask(own(), t('home.collection_default') + ' ' + window.FHUtil.formatDate(Date.now() / 1000)));
		byId('collForm').addEventListener('submit', submitCollection);
		byId('collCancelBtn').addEventListener('click', hide);

		return { offerFolder, refresh };
	}

	window.FHUploadCollection = { create };
}());
