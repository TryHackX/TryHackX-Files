(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const PER_PAGE = 20;
	const MIN_FILES = 2;
	const MATCHES_SHOWN = 3;
	const { esc, formatDate, jsArg, safeHttpUrl, shareUrl } = window.FHUtil;
	const { confirmDeletion, fate } = window.FHPanelLists;
	const t = (key, params) => window.t(key, params);
	const sources = {};
	let ownCollections = null;

	const can = permission => PANEL.isAdmin || (PANEL.perms || []).includes(permission);
	const multiSort = () => can('tables.multi_sort');
	const register = (name, lists) => { sources[name] = lists; };
	const source = fromAll => sources[fromAll ? 'all' : 'own'];
	const anyCollection = id => Object.values(sources).map(lists => lists.collection(id)).find(Boolean);
	const collectionUrl = c => safeHttpUrl(c.url) || shareUrl('collection', c.id);

	const pickBox = row => `<input type="checkbox" data-pick="${esc(row.id)}" aria-label="${esc(t('panel.pick.row', { name: row.name }))}">`;
	const rowButton = (click, icon, label, kind = '') => `<button class="action-btn${kind}" data-fh-click="${click}" title="${esc(t(label))}"><i class="fa-solid ${icon}"></i></button>`;

	function shareBadges(o) {
		const badge = (used, title, inside) => `<span class="file-badge ${used ? 'used' : ''}" title="${esc(title)}">${inside}</span>`;
		const badges = [];
		if (o.oneTime) {
			badges.push(badge(o.consumed, t(o.consumed ? 'panel.my.badge_onetime_used' : 'panel.my.badge_onetime'),
				`<i class="fa-solid fa-fire"></i> ${o.consumed ? esc(t('panel.my.badge_used')) : '1×'}`));
		}
		if (o.hasPassword) badges.push(badge(false, t('panel.my.badge_pw'), '<i class="fa-solid fa-lock"></i>'));
		if (o.expiresAt > 0) {
			const expired = o.expiresAt * 1000 < Date.now();
			badges.push(badge(expired, t(expired ? 'panel.fo.closed_expired' : 'panel.my.badge_expires', { date: formatDate(o.expiresAt) }),
				`<i class="fa-solid fa-hourglass-half"></i>${expired ? ' ' + esc(t('panel.my.badge_expired')) : ''}`));
		}
		if (o.maxDownloads > 0) {
			const spent = o.downloads >= o.maxDownloads;
			badges.push(badge(spent, t(spent ? 'panel.fo.closed_limit' : 'panel.my.badge_limit', { n: o.downloads, max: o.maxDownloads }),
				`<i class="fa-solid fa-download"></i> ${Number(o.downloads)}/${Number(o.maxDownloads)}`));
		}
		return badges.length ? ' ' + badges.join(' ') : '';
	}

	function fileCell(file) {
		const mime = file.mimeType || file.mime || '';
		const icon = typeof window.fileIcon === 'function' ? window.fileIcon(file.name, mime) : '<i class="fa-solid fa-file"></i>';
		const thumb = !file.hasPassword && /^(image|video)\//.test(mime)
			? `<img class="file-thumb" src="${PANEL.appUrl || ''}/api/thumb?id=${file.id}" alt="" loading="lazy" data-fh-error="this.remove()">` : '';
		return `<td class="col-primary"><div class="file-cell">
			<div class="file-icon">${thumb}${icon}</div>
			<div class="file-info"><strong title="${esc(file.name)}">${esc(file.name)}</strong>${shareBadges(file)}<small class="row-id">${file.id}</small></div>
		</div></td>`;
	}

	function fileActions(file, { own, options, remove }) {
		const locked = file.hasPassword ? 'true' : 'false';
		const name = jsArg(file.name);
		return `<td class="col-actions"><div class="actions">
			<a href="${esc(shareUrl('file', file.id))}" target="_blank" class="action-btn" title="${esc(t('panel.files.view'))}"><i class="fa-solid fa-eye"></i></a>
			${rowButton(`downloadFile('${file.id}', ${locked})`, 'fa-download', 'panel.files.download_tooltip')}
			${rowButton(`copyUrl(event, '${file.id}')`, 'fa-copy', 'panel.files.copy_link')}
			${canAddToCollection(own) ? rowButton(`openAddToCollection('${file.id}', ${name}, ${locked})`, 'fa-plus', 'panel.atc.tooltip') : ''}
			${options ? rowButton(`openFileOptions('${file.id}'${own ? '' : ', true'})`, 'fa-gear', 'panel.my.options_tooltip') : ''}
			${remove ? rowButton(`${own ? 'deleteMyFile' : 'deleteFile'}('${file.id}', ${name})`, 'fa-trash', 'common.delete', ' del') : ''}
		</div></td>`;
	}

	function highlight(text, query) {
		const words = String(text);
		const at = query ? words.toLowerCase().indexOf(query) : -1;
		if (at < 0) return esc(words);
		return esc(words.slice(0, at)) + '<span class="search-hl">' + esc(words.slice(at, at + query.length)) + '</span>' + esc(words.slice(at + query.length));
	}

	function collectionMatches(hits, query) {
		if (!query || !hits || !hits.length) return '';
		const shown = hits.slice(0, MATCHES_SHOWN)
			.map(name => `<span class="coll-match"><i class="fa-solid fa-magnifying-glass"></i> ${highlight(name, query)}</span>`).join('');
		const more = hits.length > MATCHES_SHOWN ? `<span class="coll-match-more">+${hits.length - MATCHES_SHOWN}</span>` : '';
		return `<div class="coll-matches">${shown}${more}</div>`;
	}

	function collectionCell(c, query, hits) {
		return `<td class="col-primary"><div class="file-cell"><div class="file-icon"><i class="fa-solid fa-box-archive"></i></div>
			<div class="file-info"><strong title="${esc(c.name)}">${highlight(c.name, query)}</strong>${shareBadges(c)}<small class="row-id">${c.id}</small>${collectionMatches(hits, query)}</div></div></td>`;
	}

	function collectionCount(count) {
		return Number(count)
			? String(Number(count))
			: `<span class="badge badge-danger" title="${esc(t('panel.flt.c_empty_hint'))}">${esc(t('panel.coll.empty_badge'))}</span>`;
	}

	function collectionActions(c, { own, options, remove }) {
		const all = own ? '' : ', true';
		return `<td class="col-actions"><div class="actions">
			<a href="${esc(collectionUrl(c))}" target="_blank" rel="noopener noreferrer" class="action-btn" title="${esc(t('panel.coll.open_tooltip'))}"><i class="fa-solid fa-eye"></i></a>
			${rowButton(`downloadCollection('${c.id}'${all})`, 'fa-download', 'panel.coll.zip_tooltip')}
			${rowButton(`copyCollectionUrl(event, '${c.id}'${all})`, 'fa-copy', 'panel.coll.copy_tooltip')}
			${options ? rowButton(`openCollectionSettings('${c.id}'${all})`, 'fa-gear', 'panel.cc.edit_tooltip') : ''}
			${remove ? rowButton(`deleteCollection('${c.id}', ${jsArg(c.name)}${all})`, 'fa-trash', 'panel.coll.delete_tooltip', ' del') : ''}
		</div></td>`;
	}

	async function ensureMyCollections(force = false) {
		if ((ownCollections && !force) || !can('myfiles.collections')) return;
		try {
			const answer = await window.FHApi.get('user_collections');
			if (answer.success) ownCollections = answer.collections;
		} catch (_error) { return; }
	}

	function canAddToCollection(own) {
		return can(own ? 'myfiles.coll_add' : 'files.coll_add') && (ownCollections || []).length > 0;
	}

	async function collectionsChanged() {
		if (sources.all) sources.all.collections.load();
		await (sources.own ? sources.own.collections.load() : ensureMyCollections(true));
		Object.values(sources).forEach(lists => lists.files.redraw());
	}

	function deleteFiles(own, ids, names, button = '') {
		const { files, filePicks } = source(!own);
		const after = settled => {
			filePicks.drop(settled);
			return files.load();
		};
		confirmDeletion({
			ids,
			names: ids.length > 1 ? names : [],
			title: t(ids.length > 1 ? 'panel.files.bulk_title' : 'panel.modal.del_file'),
			question: (ids.length > 1 ? t('panel.files.bulk_confirm', { n: ids.length }) : t('panel.modal.del_file_q', { name: names[0] })) + ' ' + fate(),
			done: n => t('panel.files.bulk_deleted', { n }),
			action: own ? 'delete_my_files' : 'admin_delete_files',
			button,
			after,
			undo: PANEL.trashDays ? { action: own ? 'trash_restore' : 'admin_trash_restore', after } : null
		});
	}

	function deleteCollections(own, ids, names, button = '') {
		const { collections, collectionPicks } = source(!own);
		confirmDeletion({
			ids,
			names: ids.length > 1 ? names : [],
			title: t(ids.length > 1 ? 'panel.coll.bulk_del_title' : 'panel.cc.del_title'),
			question: ids.length > 1 ? t('panel.coll.bulk_del_q', { n: ids.length }) : t('panel.cc.del_q', { name: names[0] }),
			done: n => t('panel.coll.bulk_deleted', { n }),
			action: own ? 'delete_my_collections' : 'admin_delete_collections',
			button,
			after(gone) {
				collectionPicks.drop(gone);
				return collections.load();
			}
		});
	}

	window.FHPanelFileTools = Object.freeze({
		PER_PAGE, MIN_FILES, appUrl: PANEL.appUrl || '', isAdmin: Boolean(PANEL.isAdmin),
		can, multiSort, register, source, anyCollection, collectionUrl,
		pickBox, fileCell, fileActions, collectionCell, collectionCount, collectionActions,
		ensureMyCollections, canAddToCollection, collectionsChanged, deleteFiles, deleteCollections,
		ownCollections: () => ownCollections || [],
		setOwnCollections: list => { ownCollections = list; },
		deadNote: checked => (checked ? t('panel.files.dead_note', { n: checked }) : '')
	});
}());
