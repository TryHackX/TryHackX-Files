(function () {
	'use strict';

	const KEPT = 'uploadResults';
	const MOST_KEPT = 300;
	const PICTURES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'avif', 'mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v'];
	const { msg, setTitle } = window.FHLang;
	const { node: makeNode, button: makeButton, icon: makeIcon, toast, confirmClick } = window.FHUi;
	const byId = id => document.getElementById(id);

	async function copyWithTip(target, text, doneLabel) {
		if (await window.FHUtil.copyText(text)) toast(doneLabel, { type: 'copy', target });
		else toast(t('download.copy_failed'), { type: 'error' });
	}

	function create(config) {
		const storage = window.FHStorage.session;
		const files = new Map();
		const all = () => Array.from(files.values());
		let shownLink = '';

		function save() {
			const kept = config.keep ? all().slice(-MOST_KEPT) : [];
			if (!kept.length) {
				storage.remove(KEPT);
				return;
			}
			storage.set(KEPT, JSON.stringify(kept.map(file => ({
				id: file.id, name: file.name, token: file.token, user: file.user || 0, hasPassword: Boolean(file.hasPassword),
				until: file.until || 0, limit: file.limit || 0, once: Boolean(file.once)
			}))));
		}

		function restore(account) {
			let kept = [];
			try { kept = config.keep ? JSON.parse(storage.get(KEPT) || '[]') : []; } catch (error) { kept = []; }
			if (!Array.isArray(kept)) return;
			kept.filter(file => file && typeof file.id === 'string' && typeof file.name === 'string' && (!file.user || file.user === account)).forEach(add);
			save();
		}

		function refresh() {
			byId('results').classList.toggle('show', files.size > 0);
			byId('copyAll').hidden = files.size < 2;
			byId('copyTokens').hidden = files.size < 2 || !all().some(file => file.token);
			config.onChange();
		}

		function forget(id) {
			files.delete(id);
			byId('r-' + id)?.remove();
			refresh();
			save();
			config.onForget(id);
		}

		async function remove(file) {
			const form = new FormData();
			form.append('id', file.id);
			form.append('token', file.token);
			let error = '';
			try {
				const answer = await window.FHApi.postForm('delete', form);
				if (answer && answer.success) {
					forget(file.id);
					return true;
				}
				error = (answer && answer.error) || '';
			} catch (failure) {
				error = t('common.connection_error');
			}
			toast(t('up.delete_failed') + (error ? ': ' + error : ''), { type: 'error' });
			return false;
		}

		function picture(file) {
			const icon = makeNode('div', 'result-icon');
			if (PICTURES.includes((file.name.split('.').pop() || '').toLowerCase())) {
				const thumb = makeNode('img', 'result-thumb');
				thumb.src = config.appUrl + '/api/thumb?id=' + encodeURIComponent(file.id);
				thumb.alt = '';
				thumb.loading = 'lazy';
				window.FHUtil.removeBrokenImage(thumb);
				icon.appendChild(thumb);
			}
			icon.appendChild(window.fileIconElement(file.name));
			return icon;
		}

		function description(file) {
			const info = makeNode('div', 'result-info');
			const name = makeNode('div', 'result-name', file.name);
			name.title = file.name;
			info.append(name, makeNode('div', 'result-url', file.url));
			const chosen = config.describe({ until: file.until, limit: file.limit, once: file.once });
			if (chosen.length) {
				const line = makeNode('div', 'result-options');
				line.append(...chosen);
				info.append(line);
			}
			return info;
		}

		function buttons(file) {
			const actions = makeNode('div', 'result-actions');
			actions.appendChild(makeButton('result-btn', msg('up.qr_title'), 'fa-qrcode', () => showLink({ title: t('qr.title'), hint: t('qr.subtitle'), url: file.url })));
			if (file.token) {
				const passwordButton = makeButton('result-btn', msg('up.pw_title_set'), 'fa-lock', () => config.onPassword(file.id));
				passwordButton.id = 'pwbtn-' + file.id;
				actions.appendChild(passwordButton);
			}
			actions.appendChild(makeButton('result-btn', msg('common.copy'), 'fa-copy', button => copyWithTip(button, file.url, t('common.copied'))));
			const open = makeNode('a', 'result-btn');
			open.href = file.url;
			open.target = '_blank';
			open.rel = 'noopener noreferrer';
			setTitle(open, msg('up.open'));
			open.appendChild(makeIcon('fa-up-right-from-square'));
			actions.appendChild(open);
			if (file.token) {
				actions.appendChild(makeButton('result-btn danger', msg('up.remove_delete'), 'fa-trash', button => {
					confirmClick(button, { text: msg('up.remove_ask') }, async () => {
						button.disabled = true;
						if (await remove(file)) config.onDeleted(file.id);
						else button.disabled = false;
					});
				}));
			}
			return actions;
		}

		function tokenBox(file) {
			const box = makeNode('div', 'result-token');
			const label = makeNode('div', 'token-label');
			label.append(makeIcon('fa-shield-halved'), ' ', makeNode('span', '', msg('up.delete_token_label')));
			const row = makeNode('div', 'token-row');
			const input = makeNode('input', 'token-input');
			input.type = 'text';
			input.value = file.token;
			input.readOnly = true;
			window.FHLang.setLabel(input, msg('up.delete_token_label'));
			const copy = makeNode('button', 'token-copy', msg('common.copy'));
			copy.type = 'button';
			copy.addEventListener('click', () => copyWithTip(copy, file.token, t('common.copied')));
			row.append(input, copy);
			box.append(label, row);
			return box;
		}

		function add(result) {
			const file = Object.assign({}, result, { url: window.FHUtil.shareUrl('file', result.id) });
			files.set(file.id, file);
			const item = makeNode('div', 'result-item');
			item.id = 'r-' + file.id;
			const main = makeNode('div', 'result-main');
			main.append(picture(file), description(file), buttons(file));
			item.appendChild(main);
			if (file.token) item.appendChild(tokenBox(file));
			byId('resultList').appendChild(item);
			if (file.hasPassword) markPassword(file.id, true);
			refresh();
		}

		function clear() {
			files.clear();
			byId('resultList').replaceChildren();
			refresh();
			save();
			config.onClear();
		}

		function markPassword(id, on) {
			const button = byId('pwbtn-' + id);
			if (!button) return;
			button.classList.toggle('has-pw', on);
			setTitle(button, msg(on ? 'up.pw_title_change' : 'up.pw_title_set'));
		}

		const linkOverlay = byId('qrOverlay');
		const hint = linkOverlay.querySelector('p');

		function showLink({ title, hint: words, url, edit = '', warn = false }) {
			linkOverlay.querySelector('h3').textContent = title;
			hint.textContent = words;
			hint.classList.toggle('qr-warn', warn);
			const image = makeNode('img');
			image.alt = t('qr.alt');
			image.width = 240;
			image.height = 240;
			image.src = config.appUrl + '/api/qr?scale=6&data=' + encodeURIComponent(url);
			byId('qrHolder').replaceChildren(image);
			byId('qrLink').textContent = url;
			byId('qrOpenBtn').href = url;
			byId('qrOpenBtn').style.display = '';
			byId('qrCopyBtn').style.display = '';
			byId('qrEditBtn').style.display = edit ? '' : 'none';
			if (edit) byId('qrEditBtn').href = edit;
			shownLink = url;
			linkOverlay.classList.add('show');
		}

		function changeHint(url, words) {
			if (shownLink === url) hint.textContent = words;
		}

		const hideLink = window.FHUi.dismissable(linkOverlay);

		byId('copyAll').addEventListener('click', event => copyWithTip(event.currentTarget, all().map(file => file.url).join('\n'), t('up.copied_all')));
		byId('copyTokens').addEventListener('click', event => {
			const text = all().map(file => [file.name, file.url].concat(file.token ? [t('up.delete_token_label') + ' ' + file.token] : []).join('\n')).join('\n\n');
			copyWithTip(event.currentTarget, text, t('up.copied_all'));
		});
		byId('clearResults').addEventListener('click', event => confirmClick(event.currentTarget, { icon: 'fa-broom', text: msg('home.clear_ask') }, clear));
		byId('qrCopyBtn').addEventListener('click', event => {
			if (shownLink) copyWithTip(event.currentTarget, shownLink, t('common.copied'));
		});
		byId('qrCloseBtn').addEventListener('click', hideLink);

		return { add, all, changeHint, get: id => files.get(id), markPassword, remove, restore, save, showLink };
	}

	window.FHUploadResults = { copyWithTip, create };
}());
