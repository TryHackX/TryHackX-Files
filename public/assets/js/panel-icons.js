(function () {
	'use strict';

	const { esc, jsArg, formatNumber } = window.FHUtil;
	const { messageRow } = window.FHPanelLists;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const panel = window.FHUtil.readConfig('panelBootstrap');
	const BUILT_IN = '/assets/fontawesome/css/all.min.css';
	// What the preview shows: what stands on buttons, in the menu, and files by their extension.
	const SHOWN = ['cloud-arrow-up', 'download', 'copy', 'link', 'share-nodes', 'trash', 'pen', 'gear', 'eye', 'lock', 'unlock', 'broom', 'folder', 'folder-open fa-own-files', 'gauge-high',
		'users', 'shield-halved', 'bell', 'user', 'inbox', 'filter', 'magnifying-glass', 'box-archive', 'hourglass-half', 'chart-line', 'triangle-exclamation', 'circle-check', 'gem', 'credit-card', 'paper-plane'];
	const FILES = ['zip', 'rar', 'mp3', 'mp4', 'jpg', 'png', 'pdf', 'docx', 'xlsx', 'txt', 'js', 'json', 'html', 'exe', 'iso', 'ttf'];
	let packs = [];

	const fields = () => ({ pack: byId('site_icon_pack'), style: byId('site_icon_style'), better: document.querySelector('#icon_better_group input[type="checkbox"]') });
	const chosen = () => packs.find(pack => pack.id === fields().pack.value) || null;

	function drawPreview() {
		const { style, better } = fields();
		const pack = chosen();
		const look = getComputedStyle(byId('iconSettings'));
		const sheet = pack ? pack.sheets[better.checked ? 1 : 0][style.value] || pack.sheets[0].solid : panel.appUrl + BUILT_IN;
		const icon = name => `<i class="fa-solid fa-${name}"></i>`;
		byId('iconPreview').srcdoc = `<!DOCTYPE html><link rel="stylesheet" href="${esc(sheet)}"><style>
			body{margin:0;padding:18px;display:flex;flex-wrap:wrap;gap:16px 20px;justify-content:center;align-items:center;color:${look.color};font-size:20px}
			p{margin:0;flex-basis:100%;height:0}</style>${SHOWN.map(icon).join('')}<p></p>${FILES.map(name => window.fileIcon('x.' + name, '')).join('')}`;
	}

	const fitPreview = () => {
		const body = byId('iconPreview').contentDocument?.body;
		if (body) byId('iconPreview').style.height = body.scrollHeight + 2 + 'px';
	};

	/** Styles that the chosen package does not have cannot be picked, and without a package there is nothing to style. */
	function fitFields() {
		const { style } = fields();
		const pack = chosen();
		Array.from(style.options).forEach(option => { option.disabled = Boolean(pack) && !pack.styles.includes(option.value); });
		if (pack && !pack.styles.includes(style.value)) style.value = 'solid';
		['icon_style_group', 'icon_better_group'].forEach(id => { byId(id).hidden = !pack; });
		drawPreview();
	}

	function drawList() {
		const { pack } = fields();
		byId('iconPacksBody').innerHTML = packs.map(one => `<tr>
			<td class="col-primary"><strong>${esc(one.title)}</strong>${one.id === pack.dataset.stored ? ` <span class="badge badge-success">${esc(t('panel.icons.in_use'))}</span>` : ''}<div class="text-muted">${esc(one.id)}</div></td>
			<td>${formatNumber(one.icons)}</td>
			<td>${one.styles.length}</td>
			<td class="col-size">${esc(one.size)}</td>
			<td class="col-actions"><div class="actions">
				<button type="button" class="action-btn del" data-fh-click="removeIconPack(${jsArg(one.id)})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>
			</div></td>
		</tr>`).join('') || messageRow(5, t('panel.icons.none'));
	}

	function take(answer) {
		const { pack } = fields();
		packs = answer.packs;
		const value = pack.value;
		pack.replaceChildren(pack.options[0], ...packs.map(one => {
			const option = window.FHUi.node('option', '', one.title);
			option.value = one.id;
			return option;
		}));
		pack.value = packs.some(one => one.id === value) ? value : '';
		drawList();
		fitFields();
	}

	async function loadIconPacks() {
		const { pack, style, better } = fields();
		pack.dataset.stored = pack.value;
		[pack, style, better].forEach(field => field.addEventListener('change', fitFields));
		byId('iconPackFile').addEventListener('change', event => {
			const file = event.target.files[0];
			event.target.value = '';
			if (file) addIconPack(file);
		});
		byId('iconPreview').addEventListener('load', fitPreview);
		window.addEventListener('resize', fitPreview);
		new MutationObserver(drawPreview).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
		try {
			const answer = await window.FHApi.get('admin_icons');
			if (!answer.success) throw new Error(answer.error);
			take(answer);
		} catch (error) {
			byId('iconPacksBody').innerHTML = messageRow(5, error.message || t('common.connection_error'));
		}
	}

	const chooseIconPack = () => byId('iconPackFile').click();

	const addIconPack = file => window.FHUi.singleFlight('icon-pack', async () => {
		const form = new FormData();
		form.append('file', file);
		window.flashMessage('iconPackMessage', t('panel.icons.adding'), 'info');
		try {
			const answer = await window.FHApi.postForm('admin_icons_add', form);
			if (!answer.success) throw new Error(answer.error);
			take(answer);
			fields().pack.value = answer.added;
			fields().pack.dispatchEvent(new Event('change', { bubbles: true }));
			window.flashMessage('iconPackMessage', t('panel.icons.added', { name: packs.find(one => one.id === answer.added).title }), 'success');
		} catch (error) {
			window.flashMessage('iconPackMessage', error.message || t('common.connection_error'), 'error');
		}
	}, byId('iconPackAdd'));

	function removeIconPack(id) {
		const one = packs.find(pack => pack.id === id);
		window.showConfirm(t('panel.icons.remove_title'), t('panel.icons.remove_q', { name: one.title }), async () => {
			try {
				const answer = await window.FHApi.post('admin_icons_remove', { id });
				if (!answer.success) throw new Error(answer.error);
				take(answer);
			} catch (error) {
				window.flashMessage('iconPackMessage', error.message || t('common.connection_error'), 'error');
			}
		});
	}

	window.FHPanelIcons = Object.freeze({ loadIconPacks, chooseIconPack, removeIconPack });
}());
