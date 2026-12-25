(function () {
	'use strict';

	const tools = window.FHPanelFileTools;
	const { PER_PAGE, MIN_FILES, can, isAdmin, multiSort } = tools;
	const { createList, createPicks, createSorts, everyRow, messageRow, renderPager } = window.FHPanelLists;
	const { esc, formatDate, formatSize } = window.FHUtil;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const SORT_FIELDS = { name: 'original_name', size: 'size', uploadedAt: 'uploaded_at', downloads: 'downloads', owner: 'owner', ip: 'uploaded_ip' };
	const SHOW_ALL = { click: 'showAllFiles()', label: 'panel.flt.show_all' };

	const showsOwner = can('files.see_owner');
	const showsAddress = can('files.see_ip');
	const picksFiles = can('files.collection_all');
	const seesCollections = can('collections.view_all');
	const deletesCollections = can('collections.delete_all');
	const fileColumns = 5 + (showsOwner ? 1 : 0) + (showsAddress ? 1 : 0) + (picksFiles ? 1 : 0);
	const collectionColumns = 5 + (deletesCollections ? 1 : 0) + (showsOwner ? 1 : 0);

	let files = [];
	let filesTotal = 0;
	let filesTruncated = 0;
	let collections = [];
	let collectionsTotal = 0;
	let search = '';
	let searchTimer = null;

	const showsFiles = () => filters.scope() !== 'collections';
	const showsCollections = () => filters.scope() !== 'files' && seesCollections;

	const filters = window.FHPanelFilters.createFilterPanel({
		modal: 'filtersModal',
		prefix: 'flt',
		hint: scope => t('panel.flt.scope_hint_' + scope),
		stored: { files: 'fh.fileFilters', collections: 'fh.collFilters', scope: 'fh.filterScope' },
		indicator: { count: 'filterCount', clear: 'clearFiltersBtn', bar: 'activeFilters', action: 'removeFilter' },
		base: () => (seesCollections ? 'all' : 'files'),
		offers: scope => scope === 'files' || seesCollections,
		facets: [
			{ action: 'file_facets', take: answer => ({ files: answer.facets || {} }) },
			{ action: 'collection_facets', when: () => can('collections.filters'), take: answer => ({ collections: { users: answer.owners || [] } }) }
		],
		describe: (scope, chips) => [
			...(scope === 'collections' ? chips.scope() : []),
			...(scope === 'files' ? [] : chips.collections()),
			...(scope === 'collections' ? [] : chips.files())
		],
		layout(scope) {
			if (byId('filesBlock')) byId('filesBlock').style.display = showsFiles() ? '' : 'none';
			if (byId('collectionsBlock')) byId('collectionsBlock').style.display = showsCollections() ? '' : 'none';
			if (byId('search')) byId('search').placeholder = t({ all: 'panel.flt.search_ph_all', files: 'panel.files.search_ph', collections: 'panel.coll.search_ph' }[scope]);
			document.querySelectorAll('[data-scope-only]').forEach(element => {
				element.style.display = (element.dataset.scopeOnly === 'collections' ? showsCollections() : showsFiles()) ? '' : 'none';
			});
		},
		left() {
			filePicks.drop(filePicks.ids());
			collectionPicks.drop(collectionPicks.ids());
		},
		reload: reloadScopedList
	});

	function query(criteria) {
		const asked = search ? { search } : {};
		if (Object.keys(criteria).length) asked.filters = JSON.stringify(criteria);
		return asked;
	}

	function filesQuery() {
		if (!can('files.advanced_filters')) return query({});
		const criteria = Object.assign({}, filters.values('files'));
		if (!can('filter.in_collection')) delete criteria.in_collection;
		return query(criteria);
	}

	const collectionsQuery = () => query(showsCollections() && can('collections.filters') ? filters.values('collections') : {});

	const fileSorts = createSorts({ action: 'sortBy', column: 'uploadedAt', multi: multiSort, changed: () => loadFiles(1) });
	const sortBy = (column, event) => { if (SORT_FIELDS[column]) fileSorts.toggle(column, event); };
	const filesList = createList({
		key: 'files',
		places: [['filesBody', fileColumns]],
		url(page) {
			const sorts = fileSorts.list();
			const first = sorts[0] || { column: 'uploadedAt', dir: 'desc' };
			const params = { page, per_page: PER_PAGE, sort: SORT_FIELDS[first.column], order: first.dir };
			if (multiSort() && sorts.length > 1) params.sorts = JSON.stringify(sorts.map(sort => ({ key: SORT_FIELDS[sort.column], dir: sort.dir })));
			return window.FHApi.url('list', Object.assign(params, filesQuery()));
		},
		rows: data => data.files,
		draw(data) {
			files = data.files.map(file => ({ ...file, name: String(file.name || file.originalName || 'Unknown') }));
			filesTotal = data.total || 0;
			filesTruncated = data.truncated || 0;
			renderFiles();
		}
	});
	const loadFiles = (page = 1) => filesList.load(page);
	const goPage = loadFiles;
	const filePicks = createPicks({
		body: 'filesBody',
		head: 'selectAllFiles',
		more: 'pickAllFiles',
		buttons: [['bulkCollectionBtn', MIN_FILES], ['bulkOptionsBtn', 1], ['bulkDeleteBtn', 1]],
		everything: () => everyRow('list', filesQuery())
	});

	function ownerCell(file) {
		if (file.owner) return `<span class="owner-name">${esc(file.owner)}</span>`;
		return file.userId
			? `<span class="badge badge-muted" title="#${file.userId}">${esc(t('panel.coll.owner_deleted'))}</span>`
			: `<span class="badge badge-muted">${esc(t('panel.coll.owner_guest'))}</span>`;
	}

	function renderFiles() {
		const asked = filesQuery();
		const found = { total: filesTotal, query: JSON.stringify(asked) };
		const pager = (pages, total, page) => renderPager(byId('filesPagination'), pages, total, page, 'goPage', null, tools.deadNote(filesTruncated));
		if (!files.length) {
			byId('filesBody').innerHTML = Object.keys(asked).length
				? messageRow(fileColumns, t('panel.files.no_match'), SHOW_ALL)
				: messageRow(fileColumns, t('panel.files.none'));
			pager(1, 0, 1);
			filePicks.show([], Object.assign(found, { total: 0 }));
			return;
		}
		byId('filesBody').innerHTML = files.map(file => `<tr>
			${picksFiles ? `<td class="col-select">${tools.pickBox(file)}</td>` : ''}
			${tools.fileCell(file)}
			${showsOwner ? `<td class="col-text">${ownerCell(file)}</td>` : ''}
			<td>${formatSize(file.size)}</td>
			<td class="col-date">${formatDate(file.uploadedAt)}</td>
			${showsAddress ? `<td><code style="font-size:0.75rem">${esc(file.uploadedIP || '-')}</code></td>` : ''}
			<td class="col-downloads">${file.downloads}</td>
			${tools.fileActions(file, { own: false, options: isAdmin, remove: isAdmin })}
		</tr>`).join('');
		pager(Math.ceil(filesTotal / PER_PAGE), filesTotal, filesList.page());
		filePicks.show(files, found);
	}

	const collectionSorts = createSorts({ action: 'sortAdminCollections', column: '', multi: () => false, changed: () => loadAdminCollections(1) });
	const sortAdminCollections = collectionSorts.toggle;
	const collectionsList = createList({
		key: 'admincollections',
		places: [['adminCollectionsBody', collectionColumns]],
		url(page) {
			const sort = collectionSorts.list()[0];
			return window.FHApi.url('admin_collections', Object.assign({ page, per_page: PER_PAGE }, sort ? { sort: sort.column, order: sort.dir } : {}, collectionsQuery()));
		},
		rows: data => data.collections,
		draw(data) {
			collections = data.collections;
			collectionsTotal = data.total || 0;
			renderCollections();
		}
	});
	const loadAdminCollections = page => collectionsList.load(page);
	const goAdminCollectionsPage = loadAdminCollections;
	const collectionPicks = createPicks({
		body: 'adminCollectionsBody',
		head: 'selectAllCollections',
		more: 'pickAllCollections',
		buttons: [['collBulkDeleteBtn', 1]],
		everything: () => everyRow('admin_collections', collectionsQuery())
	});

	function collectionOwner(c) {
		if (c.ownerState === 'ok') return `<span class="owner-name">${esc(c.owner)}</span>`;
		return `<span class="badge badge-muted"${c.userId ? ` title="#${c.userId}"` : ''}>${esc(t(c.ownerState === 'guest' ? 'panel.coll.owner_guest' : 'panel.coll.owner_deleted'))}</span>`;
	}

	function renderCollections() {
		const asked = collectionsQuery();
		const found = { total: collectionsTotal, query: JSON.stringify(asked) };
		if (!collections.length) {
			byId('adminCollectionsBody').innerHTML = Object.keys(asked).length
				? messageRow(collectionColumns, t('panel.coll.no_match'), SHOW_ALL)
				: messageRow(collectionColumns, t('panel.coll.none_all'));
			byId('adminCollectionsPagination').innerHTML = '';
			collectionPicks.show([], found);
			return;
		}
		byId('adminCollectionsBody').innerHTML = collections.map(c => `<tr>
			${deletesCollections ? `<td class="col-select">${tools.pickBox(c)}</td>` : ''}
			${tools.collectionCell(c, search.toLowerCase(), c.fileHits)}
			${showsOwner ? `<td class="col-text">${collectionOwner(c)}</td>` : ''}
			<td>${tools.collectionCount(c.fileCount)}</td>
			<td>${formatSize(c.totalSize)}</td>
			<td class="col-downloads">${c.downloads}</td>
			${tools.collectionActions(c, { own: false, options: isAdmin, remove: deletesCollections })}
		</tr>`).join('');
		renderPager(byId('adminCollectionsPagination'), Math.max(1, Math.ceil(collectionsTotal / PER_PAGE)), collectionsTotal, collectionsList.page(),
			'goAdminCollectionsPage', t('panel.coll.pager_label'));
		collectionPicks.show(collections, found);
	}

	function reloadScopedList() {
		if (showsFiles()) loadFiles(1);
		if (showsCollections()) loadAdminCollections(1);
	}

	function showAllFiles() {
		clearTimeout(searchTimer);
		if (byId('search')) byId('search').value = '';
		search = '';
		filters.clear();
	}

	const deleteFile = (id, name) => tools.deleteFiles(false, [id], [name]);
	const bulkDeleteFiles = () => tools.deleteFiles(false, filePicks.ids(), filePicks.names(), 'bulkDeleteBtn');
	const bulkDeleteCollections = () => tools.deleteCollections(false, collectionPicks.ids(), collectionPicks.names(), 'collBulkDeleteBtn');

	const typed = () => (byId('search')?.value || '').trim();

	function searchFor(words) {
		search = words;
		reloadScopedList();
	}

	function initFilesTab() {
		filters.restore();
		search = typed();
		byId('search')?.addEventListener('input', () => {
			clearTimeout(searchTimer);
			searchTimer = setTimeout(() => searchFor(typed()), 350);
		});
		window.addEventListener('pageshow', () => { if (typed() !== search) searchFor(typed()); });
		fileSorts.mark();
		collectionSorts.mark();
		tools.ensureMyCollections().then(filesList.redraw);
		loadFiles();
		loadAdminCollections();
	}

	function refreshAdmin() {
		if (showsFiles()) filesList.refresh();
		if (showsCollections()) collectionsList.refresh();
	}

	tools.register('all', {
		files: filesList,
		filePicks,
		collections: collectionsList,
		collectionPicks,
		file: id => files.find(file => file.id === id),
		collection: id => collections.find(c => c.id === id)
	});

	window.FHPanelFiles = Object.freeze({
		loadFiles, sortBy, goPage, deleteFile, bulkDeleteFiles, showAllFiles, reloadScopedList,
		loadAdminCollections, sortAdminCollections, goAdminCollectionsPage, bulkDeleteCollections,
		openFiltersModal: filters.open, applyFilters: filters.apply, clearAllFilters: filters.clear, removeFilter: filters.remove,
		setFilterScope: filters.setScope, onEmptyCollectionsToggle: filters.toggleEmpty,
		initFilesTab, refreshAdmin
	});
}());
