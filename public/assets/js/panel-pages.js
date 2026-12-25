(function () {
	'use strict';

	const { esc, jsArg } = window.FHUtil;
	const { messageRow } = window.FHPanelLists;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const GAP = /\[\[([^[\]]*)\]\]/g;
	let list = { pages: [], languages: {}, values: {} };
	let open = null;

	const nameOf = page => list.pages.find(entry => entry.page === page)?.name || '';

	function drawList() {
		byId('sitePagesBody').innerHTML = list.pages.map(page => {
			const languages = Object.entries(page.languages).map(([code, state]) => `<span class="badge ${state === 'shown' ? 'badge-success' : 'badge-muted'}">${
				esc(state === 'shown' ? list.languages[code] || code : t('panel.pages.draft', { language: list.languages[code] || code }))}</span>`).join(' ');
			return `<tr>
				<td class="col-primary"><strong><i class="fa-solid ${esc(page.icon)}" aria-hidden="true"></i> ${esc(page.name)}</strong></td>
				<td class="col-text">${languages || `<span class="text-muted">${esc(t('panel.pages.none'))}</span>`}</td>
				<td class="col-actions"><div class="actions">
					${page.url ? `<a class="action-btn" href="${esc(page.url)}" target="_blank" rel="noopener" title="${esc(t('panel.pages.open'))}"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>` : ''}
					<button type="button" class="action-btn" data-fh-click="openSitePage(${jsArg(page.page)})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>
				</div></td>
			</tr>`;
		}).join('');
	}

	async function loadSitePages() {
		if (!byId('sitePagesBody')) return;
		try {
			const answer = await window.FHApi.get('admin_site_pages');
			if (!answer.success) throw new Error(answer.error);
			list = answer;
			drawList();
		} catch (error) {
			byId('sitePagesBody').innerHTML = messageRow(3, error.message || t('common.connection_error'));
		}
	}

	function showGaps() {
		const gaps = [...byId('sitePageBody').value.matchAll(GAP)].map(match => match[1]);
		byId('sitePageGaps').hidden = !gaps.length;
		byId('sitePageGaps').textContent = gaps.length ? t('panel.pages.gaps', { gaps: gaps.join('; ') }) : '';
	}

	function edit() {
		byId('sitePagePreview').hidden = true;
		byId('sitePageBody').hidden = false;
		window.FHUi.press(byId('sitePagePreviewBtn'), false);
	}

	function drawDialog() {
		byId('sitePageTitle').textContent = nameOf(open.page);
		byId('sitePageLanguage').innerHTML = Object.entries(list.languages).map(([code, name]) =>
			`<option value="${esc(code)}"${code === open.language ? ' selected' : ''}>${esc(name)}</option>`).join('');
		byId('sitePageBody').value = open.body;
		byId('sitePageValues').innerHTML = Object.entries(list.values).map(([name, value]) =>
			`<div><dt><code>{${esc(name)}}</code></dt><dd>${value ? esc(value) : `<span class="text-muted">${esc(t('panel.pages.value_none'))}</span>`}</dd></div>`).join('');
		edit();
		showGaps();
	}

	async function read(page, language) {
		try {
			const answer = await window.FHApi.get('admin_site_page', { page, language });
			if (!answer.success) throw new Error(answer.error);
			open = { page, language, body: answer.body, template: answer.template, known: answer.updated_at };
			drawDialog();
			return true;
		} catch (error) {
			window.showNotification(error.message || t('common.connection_error'), 'error');
			return false;
		}
	}

	async function openSitePage(page) {
		const written = list.pages.find(entry => entry.page === page)?.languages || {};
		const language = [window.LANG, ...Object.keys(written), ...Object.keys(list.languages)].find(code => code in written) || window.LANG;
		if (await read(page, language in list.languages ? language : Object.keys(list.languages)[0])) window.showModal('sitePageModal');
	}

	const changed = () => open && byId('sitePageBody').value.trim() !== open.body.trim();

	function pickSitePageLanguage() {
		const wanted = byId('sitePageLanguage').value;
		if (!changed()) {
			read(open.page, wanted);
			return;
		}
		byId('sitePageLanguage').value = open.language;
		window.showConfirm(t('panel.pages.drop_title'), t('panel.pages.drop_q'), () => read(open.page, wanted), { confirmLabel: t('panel.pages.drop') });
	}

	function fillSitePage() {
		const fill = () => {
			edit();
			byId('sitePageBody').value = open.template;
			byId('sitePageBody').dispatchEvent(new Event('input', { bubbles: true }));
			byId('sitePageBody').focus();
			byId('sitePageBody').setSelectionRange(0, 0);
			byId('sitePageBody').scrollTop = 0;
		};
		if (byId('sitePageBody').value.trim() === '' || byId('sitePageBody').value.trim() === open.template.trim()) fill();
		else window.showConfirm(t('panel.pages.template'), t('panel.pages.template_q'), fill, { confirmLabel: t('panel.pages.template') });
	}

	async function previewSitePage() {
		const box = byId('sitePagePreview');
		if (!box.hidden) {
			edit();
			return;
		}
		try {
			const answer = await window.FHApi.post('admin_site_page_preview', { body: byId('sitePageBody').value });
			if (!answer.success) throw new Error(answer.error);
			box.innerHTML = answer.html;
			box.hidden = false;
			byId('sitePageBody').hidden = true;
			window.FHUi.press(byId('sitePagePreviewBtn'), true);
		} catch (error) {
			window.flashMessage('sitePageMessage', error.message || t('common.connection_error'), 'error');
		}
	}

	const saveSitePage = () => window.FHUi.singleFlight('site-page', async () => {
		try {
			const body = byId('sitePageBody').value;
			const answer = await window.FHApi.post('admin_site_page_save', { page: open.page, language: open.language, body, known: open.known });
			if (!answer.success) throw new Error(answer.error);
			open.body = body;
			window.closeModal('sitePageModal');
			window.showNotification(t(answer.gaps.length ? 'panel.pages.saved_draft' : body.trim() ? 'panel.pages.saved' : 'panel.pages.removed'), answer.gaps.length ? 'error' : 'success');
			loadSitePages();
		} catch (error) {
			window.flashMessage('sitePageMessage', error.message || t('common.connection_error'), 'error');
		}
	}, byId('sitePageSave'));

	byId('sitePageBody')?.addEventListener('input', showGaps);

	window.FHPanelPages = Object.freeze({ loadSitePages, openSitePage, pickSitePageLanguage, fillSitePage, previewSitePage, saveSitePage });
}());
