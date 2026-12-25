(function () {
	'use strict';

	const DAY = 86400;
	const MIB = 1048576;
	const byId = id => document.getElementById(id);
	const t = (key, params) => window.t(key, params);
	const { esc, jsArg, formatSize, formatDate, sortValue } = window.FHUtil;
	const { createList, messageRow, confirmDeletion } = window.FHPanelLists;
	const say = (text, type) => window.FHPanelDialogs.say('boxMessage', text, type);

	let boxes = [];
	let edited = null;
	let resetPassword = null;

	const badge = (kind, icon, text) => `<span class="badge badge-${kind}"><i class="fa-solid ${icon}" aria-hidden="true"></i> ${esc(text)}</span>`;

	function row(box) {
		const full = Math.min(100, Math.round((box.bytes / box.maxBytes) * 100));
		const state = box.open ? badge('success', 'fa-lock-open', t('panel.boxes.open')) : badge('muted', 'fa-circle-stop', t('panel.boxes.closed'));
		return `<tr>
			<td class="col-primary"><div class="file-cell">
				<div class="file-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></div>
				<div class="file-info">
					<strong title="${esc(box.name)}">${esc(box.name)}</strong>
					<small class="row-id">${esc(box.url)}</small>
					<div class="box-badges">${state}${box.hasPassword ? badge('info', 'fa-lock', t('panel.boxes.locked')) : ''}</div>
				</div>
			</div></td>
			<td class="col-date"${sortValue(box.until)}>${esc(formatDate(box.until))}</td>
			<td${sortValue(box.bytes)}>
				${esc(t('panel.boxes.of', { used: formatSize(box.bytes), all: formatSize(box.maxBytes) }))}
				<div class="box-meter" role="img" aria-label="${full}%"><i style="width:${full}%"></i></div>
			</td>
			<td${sortValue(box.files)}>${esc(t('panel.boxes.of', { used: box.files, all: box.maxFiles }))}</td>
			<td class="col-actions"><div class="actions">
				<button class="action-btn" data-fh-click="copyBox(${jsArg(box.id)}, event)" title="${esc(t('panel.boxes.copy'))}"><i class="fa-solid fa-copy"></i></button>
				<a class="action-btn" href="${esc(box.url)}" target="_blank" rel="noopener noreferrer" title="${esc(t('panel.boxes.visit'))}"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
				${box.collection ? `<a class="action-btn" href="${esc(box.collection)}" target="_blank" rel="noopener noreferrer" title="${esc(t('panel.boxes.files'))}"><i class="fa-solid fa-box-archive"></i></a>` : ''}
				<button class="action-btn" data-fh-click="openBox(${jsArg(box.id)})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>
				<button class="action-btn del" data-fh-click="deleteBox(${jsArg(box.id)})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>
			</div></td>
		</tr>`;
	}

	const list = createList({
		key: 'boxes',
		places: [['boxesBody', 5]],
		url: () => window.FHApi.url('drop_boxes'),
		rows: data => data.boxes,
		draw(data) {
			boxes = data.boxes;
			byId('boxesBody').innerHTML = boxes.length ? boxes.map(row).join('') : messageRow(5, t('panel.boxes.none'));
		}
	});

	const limits = () => JSON.parse(byId('boxModal').dataset.limits);

	function openBox(id = '') {
		edited = boxes.find(box => box.id === id) || null;
		const { days, megabytes } = limits();
		if (!resetPassword) resetPassword = window.FHUi.passwordMeter('box', 'boxPassword', 'boxPassword2');
		byId('boxModal').querySelector('form').reset();
		resetPassword();
		say('');
		byId('boxTitle').textContent = t(edited ? 'panel.boxes.edit' : 'panel.boxes.add');
		byId('boxName').value = edited ? edited.name : '';
		byId('boxNote').value = edited ? edited.note : '';
		byId('boxDays').value = edited ? Math.max(0, Math.ceil((edited.until - Date.now() / 1000) / DAY)) : Math.min(14, days);
		byId('boxMegabytes').value = edited ? Math.round(edited.maxBytes / MIB) : Math.min(500, megabytes);
		byId('boxFiles').value = edited ? edited.maxFiles : 50;
		byId('boxClearRow').hidden = !(edited && edited.hasPassword);
		byId('boxPassword').placeholder = t(edited && edited.hasPassword ? 'panel.cc.pw_keep' : 'panel.cc.pw_none');
		['boxDays', 'boxMegabytes', 'boxFiles'].forEach(field => { byId(field).dataset.before = byId(field).value; });
		window.showModal('boxModal');
	}

	function read() {
		const input = { title: byId('boxName').value.trim(), note: byId('boxNote').value };
		if (edited) input.id = edited.id;
		[['boxDays', 'days'], ['boxMegabytes', 'megabytes'], ['boxFiles', 'files']].forEach(([field, name]) => {
			const { value, dataset } = byId(field);
			if (!edited || value !== dataset.before) input[name] = value.trim();
		});
		if (byId('boxClear').checked) input.clear_password = true;
		else if (byId('boxPassword').value) input.password = byId('boxPassword').value;
		return input;
	}

	function saveBox() {
		const input = read();
		if ('password' in input && input.password !== byId('boxPassword2').value) return say(t('panel.fo.pw_mismatch'), 'error');
		return window.FHUi.singleFlight('drop-box', async () => {
			try {
				const answer = await window.FHApi.post('drop_box_save', input);
				if (!answer.success) {
					say(answer.error || t('common.error'), 'error');
					return;
				}
				window.closeModal('boxModal');
				await list.load();
				if (edited) window.showNotification(t('panel.boxes.saved'), 'success');
				else await share(answer.box.url);
			} catch (error) {
				say(t('common.connection_error'), 'error');
			}
		});
	}

	async function share(url, target) {
		const copied = await window.FHUtil.copyText(url);
		window.FHUi.toast(copied ? t(target ? 'common.copied' : 'panel.boxes.made') : t('panel.coll.copy_failed'), { type: copied ? 'copy' : 'error', target });
	}

	function copyBox(id, event) {
		const box = boxes.find(one => one.id === id);
		return box && share(box.url, event && event.currentTarget);
	}

	function deleteBox(id) {
		const box = boxes.find(one => one.id === id);
		if (!box) return;
		confirmDeletion({
			ids: [id], names: [], title: t('panel.boxes.delete'), question: t('panel.boxes.delete_q', { name: box.name }),
			done: () => t('panel.boxes.deleted'), action: 'drop_boxes_delete', button: '', after: () => list.load()
		});
	}

	window.FHPanelBoxes = Object.freeze({ initBoxes: () => list.load(), refreshBoxes: list.refresh, openBox, saveBox, copyBox, deleteBox });
}());
