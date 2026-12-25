(function () {
	'use strict';

	const tools = window.FHPanelFileTools;
	const { PER_PAGE, MIN_FILES, can, multiSort } = tools;
	const { createList, createPicks, createSorts, messageRow, renderPager, sortRows } = window.FHPanelLists;
	const { esc, formatDate, formatSize } = window.FHUtil;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const SHOW_ALL = { click: 'showAllMyFiles()', label: 'panel.flt.show_all' };
	const FILE_COLUMNS = 6;

	const hasCollections = can('myfiles.collections');
	const deletesCollections = can('myfiles.coll_delete');
	const collectionColumns = deletesCollections ? 6 : 5;

	let files = [];
	let filesTotal = 0;
	let filesTruncated = 0;
	let filesFound = [];
	let filesPage = 1;
	let kept = { days: 0, since: 0, warnDays: 3 };
	let collections = [];
	let collectionsFound = [];
	let collectionsPage = 1;
	let addressRead = false;
	let filterable = null;

	const filters = window.FHPanelFilters.createFilterPanel({
		modal: 'myFiltersModal',
		prefix: 'mflt',
		hint: scope => t('panel.mflt.scope_hint_' + scope),
		stored: { files: 'fh.myFileFilters', collections: 'fh.myCollFilters', scope: 'fh.myFilterScope' },
		indicator: { count: 'myFilterCount', clear: 'myClearFiltersBtn', bar: 'myActiveFilters', action: 'removeMyFilter' },
		base: () => 'all',
		offers: scope => scope === 'all' || !filterable || (scope === 'files' ? filterable.files : filterable.collections && hasCollections),
		facets: [{
			action: 'my_file_facets',
			take(answer) {
				filterable = { files: Boolean(answer.canFilterFiles), collections: Boolean(answer.canFilterCollections) };
				return { files: answer.facets || {} };
			}
		}],
		describe: (scope, chips) => [
			...(can('myfiles.filters') ? chips.files() : []),
			...(can('myfiles.coll_filters') ? chips.collections() : []),
			...(scope === 'all' ? [] : chips.scope())
		],
		layout(scope) {
			if (byId('myFilesBlock')) byId('myFilesBlock').style.display = scope === 'collections' ? 'none' : '';
			if (byId('myCollectionsBlock')) byId('myCollectionsBlock').style.display = scope === 'files' || !hasCollections ? 'none' : '';
		},
		reload() {
			loadMyFiles();
			renderCollections();
		}
	});
	const criteria = () => (can('myfiles.filters') ? filters.values('files') : {});
	const typed = () => (byId('mySearch')?.value || '').trim().toLowerCase();

	function pageOf(rows, page) {
		const pages = Math.ceil(rows.length / PER_PAGE);
		const shown = Math.max(1, Math.min(page, pages));
		return { pages, page: shown, rows: rows.slice((shown - 1) * PER_PAGE, shown * PER_PAGE) };
	}

	const filesList = createList({
		key: 'myfiles',
		places: [['myFilesBody', FILE_COLUMNS]],
		url: () => window.FHApi.url('user_files', Object.keys(criteria()).length ? { filters: JSON.stringify(criteria()) } : {}),
		draw(data) {
			files = data.files;
			filesTotal = data.total || files.length;
			filesTruncated = data.truncated || 0;
			kept = data.retention || { days: 0, since: 0, warnDays: 3 };
			renderFiles();
		}
	});

	function loadMyFiles() {
		filesPage = 1;
		return filesList.load();
	}

	const fileSorts = createSorts({ action: 'sortMyFiles', column: 'uploadedAt', multi: multiSort, changed: () => renderFiles() });
	const sortMyFiles = fileSorts.toggle;
	const filePicks = createPicks({
		body: 'myFilesBody',
		head: 'myFilesSelectAll',
		more: 'pickAllMyFiles',
		buttons: [['createCollectionBtn', MIN_FILES], ['myFilesOptionsBtn', 1], ['deleteMyFilesBtn', 1]],
		everything: async () => filesFound
	});

	function retentionNote(file) {
		const start = Math.max(Number(file.uploadedAt) || 0, Number(kept.since) || 0);
		if (!kept.days || !start) return '';
		const deadline = start + kept.days * 86400;
		const left = Math.ceil((deadline - Date.now() / 1000) / 86400);
		return `<br><small style="color:${left <= kept.warnDays ? 'var(--warning)' : 'var(--text-muted)'}" title="${esc(formatDate(deadline))}">
			<i class="fa-solid fa-hourglass-half"></i> ${esc(left > 0 ? t('panel.my.retention_in', { n: left }) : t('panel.my.retention_soon'))}</small>`;
	}

	function cutNote() {
		if (!filesTruncated) return '';
		return criteria().dead ? tools.deadNote(filesTruncated) : t('panel.my.truncated', { n: filesTruncated, total: filesTotal });
	}

	function renderFiles() {
		const query = typed();
		filesFound = sortRows(files.filter(file => file.name.toLowerCase().includes(query)), fileSorts.list());
		const sum = field => filesFound.reduce((all, file) => all + (parseInt(file[field], 10) || 0), 0);
		Object.entries({ myTotalFiles: filesFound.length, myTotalSize: formatSize(sum('size')), myTotalDownloads: sum('downloads') })
			.forEach(([id, value]) => { if (byId(id)) byId(id).innerText = value; });

		const shown = pageOf(filesFound, filesPage);
		filesPage = shown.page;
		if (!shown.rows.length) {
			byId('myFilesBody').innerHTML = query || Object.keys(criteria()).length
				? messageRow(FILE_COLUMNS, t('panel.files.no_match'), SHOW_ALL)
				: messageRow(FILE_COLUMNS, t('panel.files.none'));
			renderPager(byId('myFilesPagination'), 1, 0, 1, 'goMyPage', null, cutNote());
			filePicks.show([], filesFound);
			return;
		}
		byId('myFilesBody').innerHTML = shown.rows.map(file => `<tr>
			<td class="col-check col-select">${tools.pickBox(file)}</td>
			${tools.fileCell(file)}
			<td>${formatSize(file.size)}</td>
			<td class="col-date">${formatDate(file.uploadedAt)}${retentionNote(file)}</td>
			<td class="col-downloads">${file.downloads}</td>
			${tools.fileActions(file, { own: true, options: true, remove: true })}
		</tr>`).join('');
		renderPager(byId('myFilesPagination'), shown.pages, filesFound.length, filesPage, 'goMyPage', null, cutNote());
		filePicks.show(shown.rows, filesFound);
	}

	function goMyPage(page) {
		filesPage = page;
		renderFiles();
	}

	const collectionsList = createList({
		key: 'mycollections',
		places: [['collectionsBody', collectionColumns]],
		url: () => window.FHApi.url('user_collections'),
		draw(data) {
			collections = data.collections || [];
			tools.setOwnCollections(collections);
			renderCollections();
			openFromAddress();
		}
	});
	const loadCollections = () => collectionsList.load();
	const collectionSorts = createSorts({ action: 'sortMyCollections', column: '', multi: multiSort, changed: () => renderCollections() });
	const sortMyCollections = collectionSorts.toggle;
	const collectionPicks = createPicks({
		body: 'collectionsBody',
		head: 'myCollectionsSelectAll',
		more: 'pickAllMyCollections',
		buttons: [['deleteMyCollectionsBtn', 1]],
		everything: async () => collectionsFound
	});

	function openFromAddress() {
		const address = new URL(window.location.href);
		const id = address.searchParams.get('coll');
		if (addressRead || !id) return;
		addressRead = true;
		if (!collections.some(c => c.id === id)) return;
		window.FHPanelCollections.openCollectionSettings(id);
		address.searchParams.delete('coll');
		window.history.replaceState({}, '', address);
	}

	function matching(query) {
		const wanted = can('myfiles.coll_filters')
			? collections.filter(c => window.FHPanelFilters.collectionMatches(c, filters.values('collections')))
			: collections;
		if (!query) return wanted;
		return wanted
			.map(c => ({ ...c, hits: (c.fileNames || []).filter(name => name.toLowerCase().includes(query)) }))
			.filter(c => c.hits.length || c.name.toLowerCase().includes(query));
	}

	function renderCollections() {
		if (!byId('collectionsBody')) return;
		if (!hasCollections) {
			byId('collectionsBody').innerHTML = '';
			if (byId('collectionsPagination')) byId('collectionsPagination').innerHTML = '';
			return;
		}
		const query = typed();
		collectionsFound = sortRows(matching(query).slice(), collectionSorts.list());
		if (!collectionsFound.length) {
			byId('collectionsBody').innerHTML = collections.length
				? messageRow(collectionColumns, t('panel.coll.no_match'), SHOW_ALL)
				: messageRow(collectionColumns, t('panel.coll.none'));
			byId('collectionsPagination').innerHTML = '';
			collectionPicks.show([], []);
			return;
		}
		const shown = pageOf(collectionsFound, collectionsPage);
		collectionsPage = shown.page;
		byId('collectionsBody').innerHTML = shown.rows.map(c => `<tr>
			${deletesCollections ? `<td class="col-check col-select">${tools.pickBox(c)}</td>` : ''}
			${tools.collectionCell(c, query, c.hits)}
			<td>${tools.collectionCount(c.fileCount)}</td>
			<td>${formatSize(c.totalSize)}</td>
			<td class="col-downloads">${c.downloads}</td>
			${tools.collectionActions(c, { own: true, options: true, remove: deletesCollections })}
		</tr>`).join('');
		renderPager(byId('collectionsPagination'), shown.pages, collectionsFound.length, collectionsPage, 'goCollectionsPage', t('panel.coll.pager_label'));
		collectionPicks.show(shown.rows, collectionsFound);
	}

	function goCollectionsPage(page) {
		collectionsPage = page;
		renderCollections();
	}

	function showAllMyFiles() {
		if (byId('mySearch')) byId('mySearch').value = '';
		filters.clear();
	}

	const deleteMyFile = (id, name) => tools.deleteFiles(true, [id], [name]);
	const bulkDeleteMyFiles = () => tools.deleteFiles(true, filePicks.ids(), filePicks.names(), 'deleteMyFilesBtn');
	const bulkDeleteMyCollections = () => tools.deleteCollections(true, collectionPicks.ids(), collectionPicks.names(), 'deleteMyCollectionsBtn');

	function initMyFilesTab() {
		filters.restore();
		byId('mySearch')?.addEventListener('input', () => {
			filesPage = 1;
			collectionsPage = 1;
			renderFiles();
			renderCollections();
		});
		fileSorts.mark();
		collectionSorts.mark();
		loadMyFiles();
		if (hasCollections) loadCollections().then(filesList.redraw);
	}

	function refreshMy() {
		if (hasCollections) collectionsList.refresh();
		return filesList.refresh();
	}

	tools.register('own', {
		files: filesList,
		filePicks,
		collections: collectionsList,
		collectionPicks,
		file: id => files.find(file => file.id === id),
		collection: id => collections.find(c => c.id === id)
	});

	window.FHPanelMyFiles = Object.freeze({
		loadMyFiles, sortMyFiles, goMyPage, deleteMyFile, bulkDeleteMyFiles, showAllMyFiles,
		loadCollections, sortMyCollections, goCollectionsPage, bulkDeleteMyCollections,
		openMyFiltersModal: filters.open, applyMyFilters: filters.apply, clearAllMyFilters: filters.clear, removeMyFilter: filters.remove,
		setMyFilterScope: filters.setScope, onMyEmptyCollectionsToggle: filters.toggleEmpty,
		initMyFilesTab, refreshMy
	});
}());
