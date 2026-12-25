(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const safeHttpUrl = window.FHUtil.safeHttpUrl;
	const openModal = (id) => window.openModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const showConfirm = (...args) => window.showConfirm(...args);
	const panel = window.FHUtil.readConfig('panelBootstrap');
	const flashMessage = (...args) => window.flashMessage(...args);
	const { formatDate, formatDay, formatNumber, formatMoney, parseAmount, fillCurrencies, sortValue } = window.FHUtil;
	const { createList, messageRow } = window.FHPanelLists;
	const {
		adStatusBadge, adUploaderBlob, adUploaderRecrop, adUploaderReset, bannerTooBig, fieldError,
		renderAdsChartInto, uploadBanner
	} = window.FHPanelAdsCommon;

	let adsData = { ads: [], zones: [] };
	let adsPackages = [];
	let adsDays = 30;

	let packageCheckout = null;

	function adTypeLabel(type) {
		return type === 'html' ? t('panel.ads.type_html')
			: type === 'adsense' ? 'AdSense' : t('panel.ads.type_image');
	}

	function zoneLabel(zoneId) {
		const z = adsData.zones.find(z => z.id === zoneId);
		return z ? `${z.pageLabel} · ${z.label}` : zoneId;
	}

	function fillAdsSettings(s) {
		const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
		const check = (id, v) => { const el = document.getElementById(id); if (el) el.checked = v === '1'; };
		check('adsEnabled', s.ads_enabled);
		check('adsAdminPreview', s.ads_admin_preview);
		check('adsTrackImpressions', s.ads_track_impressions);
		check('adsTrackClicks', s.ads_track_clicks);
		set('adsAdsenseClient', s.ads_adsense_client);
		check('adsAdsenseAuto', s.ads_adsense_auto);
		set('adsConsentMode', s.ads_consent_mode || 'off');
		check('adsSellingEnabled', s.ads_selling_enabled);
		check('adsInvoiceEnabled', s.invoice_enabled);
		set('adsInvoiceSeller', s.invoice_seller);
		set('adsInvoicePrefix', s.invoice_prefix || 'FH');
		set('adsInvoiceFooter', s.invoice_footer);
		set('adsInvoiceBuyerYears', s.invoice_buyer_years);
		set('adsWarnDays', s.ads_warn_days);
		set('adsZoneMax', s.ads_zone_max);
		set('adsGraceDays', s.ads_grace_days);
		set('adsReviewComp', s.ads_review_comp_days);
		set('adsMaxDrafts', s.ads_max_drafts);
		set('adsDraftDays', s.ads_draft_days);
		set('adsTxtContent', s.ads_txt_content);
		set('adsCspExtra', s.ads_csp_extra);
		set('adsContact', s.ads_contact);
		const kb = parseInt(s.ads_max_banner_kb, 10) || 5120;
		const asMb = kb >= 1024 && kb % 1024 === 0;
		set('adsMaxBanner', asMb ? kb / 1024 : kb);
		set('adsMaxBannerUnit', asMb ? 'MB' : 'KB');
		const off = String(s.ads_zones_disabled || '').split(',').map(x => x.trim());
		document.querySelectorAll('#adsZonesList .ads-zone-check').forEach(c => {
			c.checked = off.indexOf(c.value) === -1;
		});
		let dims = {};
		try { dims = JSON.parse(s.ads_zone_dims || '{}') || {}; } catch (e) { }
		document.querySelectorAll('#adsZonesList .ads-zone-w').forEach(i => { i.value = dims[i.dataset.zone] ? dims[i.dataset.zone][0] : ''; });
		document.querySelectorAll('#adsZonesList .ads-zone-h').forEach(i => { i.value = dims[i.dataset.zone] ? dims[i.dataset.zone][1] : ''; });
	}

	async function saveAdsSettings(btn = null) {
		const val = (id) => document.getElementById(id)?.value || '';
		const on = (id) => document.getElementById(id)?.checked ? '1' : '0';
		const zonesOff = Array.from(document.querySelectorAll('#adsZonesList .ads-zone-check'))
			.filter(c => !c.checked).map(c => c.value).join(',');
		const unit = val('adsMaxBannerUnit') === 'MB' ? 1024 : 1;
		const bannerCap = parseFloat(val('adsMaxBanner').replace(',', '.'));
		if (!(bannerCap > 0)) {
			fieldError('adsSettingsMessage', 'adsMaxBanner', t('panel.ads.err_banner_cap'));
			return;
		}
		const dims = {};
		document.querySelectorAll('#adsZonesList .ads-zone-row').forEach(row => {
			const w = row.querySelector('.ads-zone-w');
			const h = row.querySelector('.ads-zone-h');
			if (w && h && (w.value || h.value)) {
				dims[w.dataset.zone] = [parseInt(w.value || w.placeholder, 10), parseInt(h.value || h.placeholder, 10)];
			}
		});
		try {
			const d = await FHApi.post('admin_ads_settings', {
				ads_enabled: on('adsEnabled'),
				ads_admin_preview: on('adsAdminPreview'),
				ads_track_impressions: on('adsTrackImpressions'),
				ads_track_clicks: on('adsTrackClicks'),
				ads_adsense_client: val('adsAdsenseClient').trim(),
				ads_adsense_auto: on('adsAdsenseAuto'),
				ads_consent_mode: val('adsConsentMode') || 'off',
				ads_selling_enabled: on('adsSellingEnabled'),
				invoice_enabled: on('adsInvoiceEnabled'),
				invoice_seller: val('adsInvoiceSeller'),
				invoice_prefix: val('adsInvoicePrefix').trim(),
				invoice_footer: val('adsInvoiceFooter'),
				invoice_buyer_years: val('adsInvoiceBuyerYears'),
				ads_warn_days: val('adsWarnDays'),
				ads_max_banner_kb: String(Math.round(bannerCap * unit)),
				ads_zone_max: val('adsZoneMax'),
				ads_grace_days: val('adsGraceDays'),
				ads_review_comp_days: val('adsReviewComp'),
				ads_max_drafts: val('adsMaxDrafts'),
				ads_draft_days: val('adsDraftDays'),
				ads_zones_disabled: zonesOff,
				ads_zone_dims: Object.keys(dims).length ? JSON.stringify(dims) : '',
				ads_contact: val('adsContact'),
				ads_txt_content: val('adsTxtContent'),
				ads_csp_extra: val('adsCspExtra')
			});
			if (d.success) {
				if (d.settings) fillAdsSettings(d.settings);
				window.FHPanelSettings.markSaved('adsSettings');
				showNotification(t('panel.ctl.saved') + (d.notes || ''), 'success', btn);
			} else flashMessage('adsSettingsMessage', d.error || t('common.error'), 'error');
		} catch (e) { flashMessage('adsSettingsMessage', t('common.connection_error'), 'error'); }
	}

	const adsManager = createList({
		key: 'ads',
		places: [['adsListBody', 8], ['adsZonesNote']],
		url: () => FHApi.url('admin_ads'),
		draw(d) {
			adsData = { ads: d.ads || [], zones: d.zones || [] };
			renderAdsList();
			renderZoneGrid();
		}
	});

	async function loadAdsManager() {
		if (document.getElementById('adsListBody') || document.getElementById('adsZonesNote')) return adsManager.load();
		if (!document.getElementById('adFormZone')) return false;
		try {
			const d = await FHApi.get('admin_ads');
			if (d.success) adsData = { ads: d.ads || [], zones: d.zones || [] };
			return Boolean(d.success);
		} catch (e) {
			return false;
		}
	}

	const isBought = (ad) => !!(ad.ownerId || ad.formerOwner);
	const mayEdit = (ad) => panel.isAdmin || !['html', 'adsense'].includes(ad.type);

	function adOwnerCell(ad) {
		if (ad.ownerId) return esc(ad.ownerName || ('#' + ad.ownerId));
		return ad.formerOwner
			? `<span class="badge badge-muted">${esc(t('panel.coll.owner_deleted'))}</span>`
			: `<span class="badge badge-info">${esc(t('panel.ads.house'))}</span>`;
	}

	function adStateCell(ad) {
		if (ad.status === 'expired' && !isBought(ad)) return `<span class="badge badge-muted">${esc(t('panel.ads.status_ended'))}</span>`;
		return adStatusBadge(ad.status);
	}

	function renderAdsList() {
		const body = document.getElementById('adsListBody');
		if (!body) return;
		if (!adsData.ads.length) {
			body.innerHTML = messageRow(8, t('panel.ads.none'));
			return;
		}
		body.innerHTML = adsData.ads.map(a => {
			const previewUrl = safeHttpUrl(a.imageUrl);
			const schedule = a.startsAt || a.endsAt || ['active', 'paused'].includes(a.status)
				? (a.startsAt ? formatDay(a.startsAt) : '…') + ' → ' + (a.endsAt ? formatDay(a.endsAt) : '∞') : '—';
			const canPause = a.status === 'active';
			const canResume = a.status === 'paused';
			const canRestart = a.status === 'expired' && !isBought(a) && mayEdit(a);
			return `<tr>
				<td><div class="admin-ad-title">${previewUrl
					? `<a class="admin-ad-thumb" href="${esc(previewUrl)}" target="_blank" rel="noopener noreferrer" title="${esc(t('panel.ads.preview'))}"><img src="${esc(previewUrl)}" alt=""></a>`
					: '<span class="admin-ad-thumb admin-ad-thumb--empty"><i class="fa-solid fa-image"></i></span>'}
					<strong>${esc(a.name)}</strong></div></td>
				<td>${esc(adTypeLabel(a.type))}</td>
				<td>${esc(a.zoneLabel)}</td>
				<td>${adOwnerCell(a)}</td>
				<td>${adStateCell(a)}${a.pausedAt && isBought(a) ? `<br><small style="color:var(--text-muted)">${esc(t('panel.ads.paused_since', { date: formatDay(a.pausedAt) }))}</small>` : ''}</td>
				<td>${a.weight}</td>
				<td><small>${esc(schedule)}</small></td>
				<td class="col-actions"><div class="actions">
					${canRestart ? `<button class="action-btn" data-fh-click="restartAd(${a.id})" title="${esc(t('panel.ads.restart'))}"><i class="fa-solid fa-rotate-right"></i></button>` : ''}
					${mayEdit(a) ? `<button class="action-btn" data-fh-click="openAdForm(${a.id})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>` : ''}
					${canPause ? `<button class="action-btn" data-fh-click="pauseAd(${a.id})" title="${esc(t('panel.ads.pause'))}"><i class="fa-solid fa-pause"></i></button>` : ''}
					${canResume ? `<button class="action-btn" data-fh-click="adAction(${a.id}, 'resume')" title="${esc(t('panel.ads.resume'))}"><i class="fa-solid fa-play"></i></button>` : ''}
					<button class="action-btn del" data-fh-click="askDeleteAd(${a.id})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>
				</div></td>
			</tr>`;
		}).join('');
	}

	function renderZoneGrid() {
		if (!document.querySelector('.zones-grid')) return;
		document.getElementById('adsZonesNote').replaceChildren();
		adsData.zones.forEach(z => {
			const holder = document.getElementById('zoneAds-' + z.id);
			if (!holder) return;
			const here = adsData.ads.filter(a => a.zone === z.id && ['active', 'paused', 'pending'].includes(a.status));
			holder.innerHTML = here.length
				? here.map(a => `<button type="button" class="zone-chip zone-chip--${a.status}" data-fh-click="openAdForm(${a.id})" title="${esc(adTypeLabel(a.type))}">
						<i class="fa-solid ${a.type === 'adsense' ? 'fa-google' : a.type === 'html' ? 'fa-code' : 'fa-image'}"></i>
						${esc(a.name)}${a.weight > 1 ? ` <small>×${a.weight}</small>` : ''}
					</button>`).join('')
				: `<span class="zone-empty">${esc(t('panel.ads.zone_empty'))}</span>`;
		});
	}

	function fillZoneSelect(selectId, selected) {
		const sel = document.getElementById(selectId);
		if (!sel) return;
		sel.innerHTML = adsData.zones.map(z =>
			`<option value="${esc(z.id)}"${z.id === selected ? ' selected' : ''}>${esc(z.pageLabel)} · ${esc(z.label)}${z.dims ? ' (' + esc(z.dims) + ')' : ''}${z.disabled ? ' — ' + esc(t('panel.ads.zone_off')) : ''}</option>`).join('');
	}

	function updateAdFormZoneHint() {
		const sel = document.getElementById('adFormZone');
		const dims = document.getElementById('adFormDropDims');
		if (!sel) return;
		const z = adsData.zones.find(z => z.id === sel.value);
		if (dims) dims.textContent = z && z.dims ? t('panel.ads.form_dims_hint', { dims: z.dims }) : '';
	}

	function adFormDims() {
		const sel = document.getElementById('adFormZone');
		const z = sel ? adsData.zones.find(z => z.id === sel.value) : null;
		return { w: (z && z.w) || 960, h: (z && z.h) || 120 };
	}

	function openAdForm(adId = null, presetZone = null) {
		const ad = adId ? adsData.ads.find(a => a.id === adId) : null;
		const owned = !!(ad && isBought(ad));
		document.querySelectorAll('input[name="adFormType"]').forEach(r => { r.disabled = owned; });
		['adFormZone', 'adFormWeight', 'adFormStatus', 'adFormStarts', 'adFormEnds'].forEach(fid => {
			const el = document.getElementById(fid);
			if (el) el.disabled = owned;
		});
		const ownedNote = document.getElementById('adFormOwnedNote');
		if (ownedNote) ownedNote.style.display = owned ? '' : 'none';
		document.getElementById('adFormTitle').textContent = t(ad ? 'panel.ads.form_title_edit' : 'panel.ads.form_title');
		document.getElementById('adFormMessage').className = 'auth-message';
		document.getElementById('adFormId').value = ad ? ad.id : '';
		document.getElementById('adFormName').value = ad ? ad.name : '';
		const type = ad ? ad.type : 'image';
		document.querySelectorAll('input[name="adFormType"]').forEach(r => { r.checked = r.value === type; });
		fillZoneSelect('adFormZone', ad ? ad.zone : (presetZone || (adsData.zones[0] || {}).id));
		document.getElementById('adFormZone').onchange = () => {
			updateAdFormZoneHint();
			adUploaderRecrop('adForm', true);
		};
		updateAdFormZoneHint();
		adUploaderReset('adForm');
		document.getElementById('adFormPreview').innerHTML = ad && a2url(ad) ? `<img src="${esc(a2url(ad))}" alt="">` : '';
		document.getElementById('adFormImageUrl').value = ad && !ad.hasUpload ? ad.imageUrl : '';
		document.getElementById('adFormTargetUrl').value = ad ? ad.targetUrl : '';
		document.getElementById('adFormAlt').value = ad ? ad.altText : '';
		document.getElementById('adFormHtml').value = ad ? ad.html : '';
		document.getElementById('adFormAdsenseSlot').value = ad ? ad.adsenseSlot : '';
		document.getElementById('adFormWeight').value = ad ? ad.weight : 1;
		document.getElementById('adFormStatus').value = ad && ad.status === 'paused' ? 'paused' : 'active';
		const toDate = ts => window.FHUtil.serverDate(ts, panel.timeZone);
		document.getElementById('adFormStarts').value = ad ? toDate(ad.startsAt) : '';
		document.getElementById('adFormEnds').value = ad ? toDate(ad.endsAt) : '';
		adFormTypeChanged();
		openModal('adFormModal');
	}

	function restartAd(id) {
		openAdForm(id);
		document.getElementById('adFormStatus').value = 'active';
		document.getElementById('adFormStarts').value = '';
		document.getElementById('adFormEnds').value = '';
		document.getElementById('adFormEnds').focus();
	}

	function a2url(ad) { return safeHttpUrl(ad.imageUrl); }

	function adFormTypeChanged() {
		const type = document.querySelector('input[name="adFormType"]:checked')?.value || 'image';
		document.getElementById('adFormImageFields').style.display = type === 'image' ? '' : 'none';
		document.getElementById('adFormHtmlFields').style.display = type === 'html' ? '' : 'none';
		document.getElementById('adFormAdsenseFields').style.display = type === 'adsense' ? '' : 'none';
	}

	function saveAdForm() {
		return window.FHUi.singleFlight('panel-ad-save', saveAdFormNow);
	}

	async function saveAdFormNow() {
		const val = (id) => document.getElementById(id)?.value || '';
		const id = parseInt(val('adFormId'), 10) || 0;
		const payload = {
			id: id,
			name: val('adFormName').trim(),
			type: document.querySelector('input[name="adFormType"]:checked')?.value || 'image',
			zone: val('adFormZone'),
			image_url: val('adFormImageUrl').trim(),
			target_url: val('adFormTargetUrl').trim(),
			alt_text: val('adFormAlt').trim(),
			html: val('adFormHtml'),
			adsense_slot: val('adFormAdsenseSlot').trim(),
			weight: parseInt(val('adFormWeight'), 10) || 1,
			status: val('adFormStatus'),
			starts_at: val('adFormStarts'),
			ends_at: val('adFormEnds')
		};
		const file = payload.type === 'image' ? adUploaderBlob('adForm') : null;
		if (file && bannerTooBig(file)) {
			flashMessage('adFormMessage', t('panel.ads.err_file_big', { max: panel.adsMaxLabel }), 'error');
			return;
		}
		try {
			const d = await FHApi.post('admin_ad_save', payload);
			if (!d.success) { flashMessage('adFormMessage', d.error || t('common.error'), 'error'); return; }
			const savedId = d.id || id;
			document.getElementById('adFormId').value = savedId;
			if (file) {
				const up = await uploadBanner(savedId, file, payload.status === 'active');
				if (!up.success) { flashMessage('adFormMessage', up.error || t('common.error'), 'error'); loadAdsManager(); return; }
			}
			closeModal('adFormModal');
			if (d.waitsForImage && !file) showNotification(d.message, 'info');
			else showNotification(t('panel.ctl.saved'), 'success');
			loadAdsManager();
		} catch (e) { flashMessage('adFormMessage', t('common.connection_error'), 'error'); }
	}

	function pauseAd(id) {
		const ad = adsData.ads.find(a => a.id === id);
		if (!ad || !isBought(ad)) { adAction(id, 'pause'); return; }
		document.getElementById('adPauseId').value = id;
		document.getElementById('adPauseName').textContent = ad.name;
		document.getElementById('adPauseReason').value = '';
		openModal('adPauseModal');
	}

	function confirmAdPause() {
		closeModal('adPauseModal');
		adAction(parseInt(document.getElementById('adPauseId').value, 10), 'pause', document.getElementById('adPauseReason').value.trim());
	}

	async function adAction(id, action, reason = '', version = undefined) {
		try {
			const d = await FHApi.post('admin_ad_action', { id: id, do: action, reason, version });
			if (d.changed) loadAdsQueue();
			if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
			showNotification(t('panel.ctl.saved'), 'success');
			loadAdsManager();
			loadAdsQueue();
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	function askDeleteAd(id) {
		const ad = adsData.ads.find(a => a.id === id);
		showConfirm(t('panel.ads.delete_title'), t('panel.ads.delete_q', { name: ad ? ad.name : '#' + id }), async () => {
			try {
				const d = await FHApi.post('admin_ad_delete', { id: id });
				if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
				showNotification(t('panel.ctl.saved'), 'success');
				loadAdsManager();
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		});
	}

	function openZoneAssign(zoneId) {
		document.getElementById('zoneAssignZone').value = zoneId;
		document.getElementById('zoneAssignLabel').textContent = zoneLabel(zoneId);
		const list = document.getElementById('zoneAssignList');
		const movable = adsData.ads.filter(a => !isBought(a) && mayEdit(a) && a.zone !== zoneId && ['active', 'paused'].includes(a.status));
		list.innerHTML = movable.length
			? movable.map(a => `<div class="zone-assign-row">
					<span>${esc(a.name)} <small style="color:var(--text-muted)">${esc(adTypeLabel(a.type))} · ${esc(a.zoneLabel)}</small> ${adStatusBadge(a.status)}</span>
					<button type="button" class="btn btn-sm btn-primary" data-fh-click="assignAdToZone(${a.id}, ${jsArg(zoneId)})">
						<i class="fa-solid fa-arrow-right"></i> ${esc(t('panel.ads.assign_here'))}
					</button>
				</div>`).join('')
			: `<p class="empty">${esc(t('panel.ads.assign_none'))}</p>`;
		openModal('zoneAssignModal');
	}

	async function assignAdToZone(adId, zoneId) {
		const ad = adsData.ads.find(a => a.id === adId);
		if (!ad) return;
		try {
			const d = await FHApi.post('admin_ad_save', {
				id: ad.id, name: ad.name, type: ad.type, zone: zoneId,
				image_url: ad.hasUpload ? '' : ad.imageUrl, target_url: ad.targetUrl, alt_text: ad.altText,
				html: ad.html, adsense_slot: ad.adsenseSlot, weight: ad.weight,
				status: ad.status === 'paused' ? 'paused' : 'active',
				starts_at: ad.startsAt || '', ends_at: ad.endsAt || ''
			});
			if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
			closeModal('zoneAssignModal');
			showNotification(t('panel.ctl.saved'), 'success');
			loadAdsManager();
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	let adsQueueData = [];

	function updateQueueBadges(count) {
		const badgeLinks = Array.from(document.querySelectorAll('a.sub-tab')).filter(link => {
			const href = link.getAttribute('href') || '';
			return /[?&]mstab=ads$/.test(href) || /[?&]astab=queue(?:$|&)/.test(href);
		});
		badgeLinks.forEach(link => {
			let badge = link.querySelector('.tab-badge');
			if (count > 0) {
				if (!badge) {
					badge = document.createElement('span');
					badge.className = 'tab-badge';
					link.appendChild(document.createTextNode(' '));
					link.appendChild(badge);
				}
				badge.textContent = count;
			} else if (badge) {
				badge.remove();
			}
		});
	}

	const adsQueue = createList({
		key: 'adsqueue',
		places: [['adsQueueList']],
		url: () => FHApi.url('admin_ad_queue'),
		draw(d) {
			const holder = document.getElementById('adsQueueList');
			const list = d.queue || [];
			adsQueueData = list;
			updateQueueBadges(list.length);
			if (!list.length) {
				holder.innerHTML = messageRow(0, t('panel.ads.queue_empty'));
				return;
			}
			holder.innerHTML = list.map(a => {
				const orders = (a.orders || []).map(o => `${esc(o.amount)} · <code style="font-size:0.78rem;">${esc(o.id)}</code>`);
				const state = a.addonOnly ? 'panel.ads.queue_addon' : (a.edited ? 'panel.ads.queue_edited' : 'panel.ads.queue_new');
				const chip = (label, img, ownBanner, active) => {
					const previewUrl = safeHttpUrl(img);
					return `<button type="button" class="zone-chip${active ? ' zone-chip--active' : ''}" ${previewUrl ? `data-preview="${esc(previewUrl)}"` : 'disabled'}
						title="${esc(ownBanner ? t('panel.myads.addon_own') : t('panel.myads.addon_reuse'))}">${label}${ownBanner ? ' <i class="fa-solid fa-image"></i>' : ''}</button>`;
				};
				const places = (a.addonOnly ? [] : [{ zoneLabel: zoneLabel(a.zone), imageUrl: a.imageUrl, ownBanner: true }]).concat(a.children || []);
				const zones = places.map((place, i) => chip(esc(place.zoneLabel), place.imageUrl || a.imageUrl, place.ownBanner, i === 0));
				const previewUrl = safeHttpUrl((places[0] && places[0].imageUrl) || a.imageUrl);
				const targetUrl = safeHttpUrl(a.targetUrl);
				return `<div class="ads-queue-card">
				<div class="ads-queue-preview">${previewUrl
					? `<img src="${esc(previewUrl)}" alt="${esc(a.altText)}">`
					: `<i class="fa-solid fa-image" style="color:var(--text-muted); font-size:1.6rem;"></i>`}</div>
				<div class="ads-queue-meta">
					<strong>${esc(a.name)} <span class="badge badge-info">${esc(t(state))}</span></strong>
					<span>${esc(t('panel.ads.th_owner'))}: <strong>${a.formerOwner ? esc(t('panel.coll.owner_deleted')) : esc(a.ownerName || '—')}</strong></span>
					<span>${esc(t('panel.ads.queue_package'))}: ${esc(a.packageName || '—')}</span>
					<span>${esc(t('panel.ads.th_zone'))}: ${zones.join(' ')}</span>
					<span>${esc(t('panel.ads.queue_paid'))}: ${orders.length ? orders.join('<br>') : esc(a.edited ? t('panel.ads.queue_ran') : '—')}</span>
					<span>${esc(t('panel.ads.queue_target'))}: ${targetUrl ? `<a href="${esc(targetUrl)}" target="_blank" rel="noopener noreferrer nofollow">${esc(a.targetUrl)}</a>` : '—'}</span>
					<small style="color:var(--text-muted)">${esc(t('panel.ads.queue_since'))} ${formatDate(a.waitingSince)}</small>
					${a.approvable ? '' : `<small class="premium-stuck-reason">${esc(t('panel.ads.queue_blocked'))}</small>`}
				</div>
				<div class="ads-queue-actions">
					<button type="button" class="btn btn-primary" data-fh-click="approveAd(${a.id})"${a.approvable ? '' : ' disabled'}><i class="fa-solid fa-check"></i> ${esc(t('panel.ads.approve'))}</button>
					<button type="button" class="btn btn-danger" data-fh-click="openAdReject(${a.id})"><i class="fa-solid fa-xmark"></i> ${esc(t('panel.ads.reject'))}</button>
				</div>
			</div>`;
			}).join('');
			if (!holder.dataset.previewWired) {
				holder.dataset.previewWired = '1';
				holder.addEventListener('click', e => {
					const chipEl = e.target.closest('.zone-chip[data-preview]');
					if (!chipEl) return;
					const card = chipEl.closest('.ads-queue-card');
					const img = card?.querySelector('.ads-queue-preview img');
					if (!img) return;
					img.src = chipEl.dataset.preview;
					card.querySelectorAll('.zone-chip--active').forEach(c => c.classList.remove('zone-chip--active'));
					chipEl.classList.add('zone-chip--active');
				});
			}
		}
	});
	const loadAdsQueue = () => adsQueue.load();

	function approveAd(id) {
		const seen = adsQueueData.find(a => a.id === id);
		if (!seen) return;
		const zones = (seen.addonOnly ? [] : [zoneLabel(seen.zone)]).concat((seen.children || []).map(child => child.zoneLabel));
		showConfirm(t('panel.ads.approve'), t('panel.ads.approve_q'), () => adAction(id, 'approve', '', seen.version),
			{ danger: false, icon: 'fa-check', confirmLabel: t('panel.ads.approve'), names: [seen.name, zones.join(', ')] });
	}

	function openAdReject(id) {
		const ad = adsQueueData.find(a => a.id === id) || adsData.ads.find(a => a.id === id);
		document.getElementById('adRejectId').value = id;
		document.getElementById('adRejectName').textContent = ad ? ad.name : '#' + id;
		document.getElementById('adRejectReason').value = '';
		const refundRow = document.getElementById('adRejectRefundRow');
		const refundable = ad && ad.canRefund && (ad.orders || []).length > 0;
		refundRow.style.display = refundable ? '' : 'none';
		document.getElementById('adRejectRefund').checked = false;
		if (refundable) {
			document.getElementById('adRejectRefundLabel').textContent =
				t('panel.ads.reject_refund', { amount: ad.orderTotal, n: ad.orders.length });
		}
		openModal('adRejectModal');
	}

	async function confirmAdReject() {
		const id = parseInt(document.getElementById('adRejectId').value, 10);
		const reason = document.getElementById('adRejectReason').value.trim();
		const refund = document.getElementById('adRejectRefundRow').style.display !== 'none'
			&& document.getElementById('adRejectRefund').checked;
		try {
			const d = await FHApi.post('admin_ad_action', { id: id, do: 'reject', reason: reason, refund: refund });
			if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
			closeModal('adRejectModal');
			const refunds = d.refunds || [];
			if (!refunds.length) showNotification(t('panel.ctl.saved'), 'success');
			refunds.forEach(r => showNotification(
				(refunds.length > 1 && r.amount ? `${r.amount}: ` : '') + r.text,
				r.state === 'failed' ? 'error' : 'success'
			));
			loadAdsQueue();
			loadAdsManager();
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	const packageTable = createList({
		key: 'adpackages',
		places: [['adsPackagesBody', 8]],
		url: () => FHApi.url('admin_ad_packages'),
		draw(d) {
			const body = document.getElementById('adsPackagesBody');
			adsPackages = d.packages || [];
			packageCheckout = d.checkout || null;
			if (!adsData.zones.length) adsData.zones = d.zones || [];
			if (!adsPackages.length) {
				body.innerHTML = messageRow(8, t('panel.ads.packages_none'));
				return;
			}
			body.innerHTML = adsPackages.map(p => {
				const isBoost = (p.kind || 'placement') === 'boost';
				return `<tr>
				<td><strong>${esc(p.name)}</strong></td>
				<td>${isBoost
					? `<span class="badge badge-info"><i class="fa-solid fa-bolt"></i> ${esc(t('panel.ads.kind_boost'))}</span>`
					: `<span class="badge badge-muted">${esc(t('panel.ads.kind_placement'))}</span>`}</td>
				<td>${isBoost ? '—' : esc(zoneLabel(p.zone))}</td>
				<td>${esc(FHUtil.days(p.duration_days))}</td>
				<td>${isBoost ? '+' + Number(p.weight_bonus || 0) : Number(p.priority || 10)}</td>
				<td class="money">${esc(formatMoney(p.amount_minor, p.currency))}</td>
				<td>${Number(p.enabled)
					? `<span class="badge badge-success">${esc(t('panel.users.active'))}</span>`
					: `<span class="badge badge-muted">${esc(t('panel.users.inactive'))}</span>`}</td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="openPackageForm(${p.id})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>
					<button class="action-btn del" data-fh-click="askDeletePackage(${p.id})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>
				</div></td>
			</tr>`;
			}).join('');
		}
	});
	const loadAdsPackages = () => packageTable.load();

	function openPackageForm(pkgId = null) {
		const p = pkgId ? adsPackages.find(x => x.id === pkgId) : null;
		document.getElementById('packageFormTitle').textContent = t(p ? 'panel.ads.package_form_edit' : 'panel.ads.package_form_title');
		document.getElementById('packageFormMessage').className = 'auth-message';
		document.getElementById('packageFormId').value = p ? p.id : '';
		document.getElementById('packageFormName').value = p ? p.name : '';
		document.getElementById('packageFormDesc').value = p ? (p.description || '') : '';
		const kind = p ? (p.kind || 'placement') : 'placement';
		document.querySelectorAll('input[name="packageFormKind"]').forEach(r => { r.checked = r.value === kind; });
		fillZoneSelect('packageFormZone', p && p.zone ? p.zone : (adsData.zones[0] || {}).id);
		document.getElementById('packageFormPriority').value = p ? (p.priority || 10) : 10;
		document.getElementById('packageFormBonus').value = p ? (p.weight_bonus || 20) : 20;
		document.getElementById('packageFormDays').value = p ? p.duration_days : 30;
		document.getElementById('packageFormPrice').value = p ? ((p.amount_minor || 0) / 100).toFixed(2) : '';
		fillCurrencies(
			document.getElementById('packageFormCurrency'),
			(p && p.currency) || (packageCheckout && packageCheckout.currency) || 'PLN',
			packageCheckout && packageCheckout.currencies
		);
		document.getElementById('packageFormSort').value = p ? p.sort : 0;
		document.getElementById('packageFormEnabled').checked = p ? !!Number(p.enabled) : true;
		renderPackageAddons(p);
		document.getElementById('packageFormZone').onchange = () => renderPackageAddons(collectCurrentPackageState());
		packageKindChanged();
		openModal('packageFormModal');
	}

	function collectCurrentPackageState() {
		const addon_zones = {};
		document.querySelectorAll('#packageFormAddons .pkg-addon-check:checked').forEach(c => {
			const price = c.closest('.myad-addon-row').querySelector('.pkg-addon-price');
			addon_zones[c.value] = price.value.trim() === '' ? NaN : parseAmount(price.value);
		});
		return { addon_zones: addon_zones, zone: document.getElementById('packageFormZone').value };
	}

	function renderPackageAddons(p) {
		const holder = document.getElementById('packageFormAddons');
		if (!holder) return;
		let stored = {};
		if (p && p.addon_zones) {
			try { stored = typeof p.addon_zones === 'string' ? (JSON.parse(p.addon_zones) || {}) : p.addon_zones; } catch (e) { }
		}
		const baseZone = document.getElementById('packageFormZone').value;
		holder.innerHTML = adsData.zones.filter(z => z.id !== baseZone).map(z => {
			const on = stored[z.id] != null;
			return `<div class="myad-addon-row">
				<label class="form-check">
					<input type="checkbox" class="pkg-addon-check" value="${esc(z.id)}" ${on ? 'checked' : ''}>
					<span>${esc(z.pageLabel)} · ${esc(z.label)} <small style="color:var(--text-muted)">${esc(z.dims)}</small></span>
				</label>
				<span class="myad-addon-price">+
					<input type="number" class="pkg-addon-price input" min="0" step="0.01" style="width:118px;"
						value="${on && !Number.isNaN(stored[z.id]) ? ((stored[z.id] || 0) / 100).toFixed(2) : ''}" ${on ? '' : 'disabled'} placeholder="${esc(t('panel.ads.price_ph'))}">
				</span>
			</div>`;
		}).join('');
		if (!holder.dataset.wired) {
			holder.dataset.wired = '1';
			holder.addEventListener('change', e => {
				const check = e.target.closest('.pkg-addon-check');
				if (!check) return;
				const price = check.closest('.myad-addon-row').querySelector('.pkg-addon-price');
				price.disabled = !check.checked;
				if (check.checked) price.focus();
			});
		}
	}

	function packageKindChanged() {
		const kind = document.querySelector('input[name="packageFormKind"]:checked')?.value || 'placement';
		const isBoost = kind === 'boost';
		document.getElementById('packageFormZoneRow').style.display = isBoost ? 'none' : '';
		document.getElementById('packageFormBonusCol').style.display = isBoost ? '' : 'none';
		document.getElementById('packageFormPriorityRow').querySelector('.form-group').style.display = isBoost ? 'none' : '';
		const addonsRow = document.getElementById('packageFormAddonsRow');
		if (addonsRow) addonsRow.style.display = isBoost ? 'none' : '';
		const hint = document.getElementById('packageFormKindHint');
		if (hint) hint.textContent = t(isBoost ? 'panel.ads.kind_boost_hint' : 'panel.ads.kind_placement_hint');
	}

	function savePackageForm() {
		return window.FHUi.singleFlight('panel-package-save', savePackageFormNow);
	}

	async function savePackageFormNow() {
		const val = (id) => document.getElementById(id)?.value || '';
		const enabled = document.getElementById('packageFormEnabled').checked;
		const price = parseAmount(val('packageFormPrice'));
		const addons = collectCurrentPackageState().addon_zones;
		const missing = Object.keys(addons).find(zone => Number.isNaN(addons[zone]));
		const days = Number(val('packageFormDays'));
		if (Number.isNaN(price) || (enabled && price < 1)) {
			fieldError('packageFormMessage', 'packageFormPrice', t('ads.err_price'));
			return;
		}
		if (missing) {
			const row = Array.from(document.querySelectorAll('#packageFormAddons .pkg-addon-check')).find(c => c.value === missing);
			fieldError('packageFormMessage', row?.closest('.myad-addon-row').querySelector('.pkg-addon-price'), t('ads.err_surcharge'));
			return;
		}
		if (!Number.isInteger(days) || days < 1) {
			fieldError('packageFormMessage', 'packageFormDays', t('ads.err_days'));
			return;
		}
		const payload = {
			id: parseInt(val('packageFormId'), 10) || 0,
			name: val('packageFormName').trim(),
			description: val('packageFormDesc'),
			kind: document.querySelector('input[name="packageFormKind"]:checked')?.value || 'placement',
			zone: val('packageFormZone'),
			priority: parseInt(val('packageFormPriority'), 10) || 10,
			weight_bonus: parseInt(val('packageFormBonus'), 10) || 0,
			addon_zones: addons,
			duration_days: days,
			amount_minor: price,
			currency: val('packageFormCurrency'),
			sort: parseInt(val('packageFormSort'), 10) || 0,
			enabled: enabled
		};
		try {
			const d = await FHApi.post('admin_ad_package_save', payload);
			if (!d.success) { flashMessage('packageFormMessage', d.error || t('common.error'), 'error'); return; }
			closeModal('packageFormModal');
			showNotification(t('panel.ctl.saved'), 'success');
			loadAdsPackages();
		} catch (e) { flashMessage('packageFormMessage', t('common.connection_error'), 'error'); }
	}

	function askDeletePackage(id) {
		const p = adsPackages.find(x => x.id === id);
		showConfirm(t('panel.ads.package_delete'), t('panel.ads.package_delete_q', { name: p ? p.name : '#' + id }), async () => {
			try {
				const d = await FHApi.post('admin_ad_package_delete', { id: id });
				if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
				showNotification(d.message || t('panel.ctl.saved'), d.result === 'disabled' ? 'info' : 'success');
				loadAdsPackages();
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		});
	}

	function setAdsRange(days) {
		adsDays = days;
		document.querySelectorAll('#adsRange .scope-btn').forEach(b => {
			window.FHUi.press(b, Number(b.dataset.days) === days);
		});
		loadAdsStats();
	}

	const adsStats = createList({
		key: 'adsstats',
		places: [['adsChart'], ['adsPerAdBody', 6]],
		url: () => FHApi.url('admin_ads_stats', { days: adsDays }),
		draw(d) {
			const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
			set('adsStatImpressions', formatNumber(d.totals.impressions));
			set('adsStatClicks', formatNumber(d.totals.clicks));
			set('adsStatCtr', (d.totals.ctr || 0) + '%');
			set('adsStatActive', d.totals.active || 0);
			renderAdsChartInto('adsChart', d.series);
			const meta = document.getElementById('adsChartMeta');
			if (meta) meta.textContent = t('panel.ads.chart_meta');
			renderAdsPerAd(d.perAd || []);
		}
	});
	const loadAdsStats = () => adsStats.load();

	function renderAdsPerAd(rows) {
		const body = document.getElementById('adsPerAdBody');
		if (!body) return;
		if (!rows.length) {
			body.innerHTML = messageRow(6, t('panel.ads.none'));
			return;
		}
		body.innerHTML = rows.map(r => `<tr>
			<td><strong>${esc(r.name)}</strong></td>
			<td>${esc(r.zoneLabel || zoneLabel(r.zone))}</td>
			<td>${adStatusBadge(r.status)}</td>
			<td${sortValue(r.impressions)}>${formatNumber(r.impressions)}</td>
			<td${sortValue(r.clicks)}>${formatNumber(r.clicks)}</td>
			<td>${r.ctr}%</td>
		</tr>`).join('');
	}

	window.FHPanelAds = Object.freeze({
		saveAdsSettings, loadAdsManager, openAdForm, restartAd, adFormTypeChanged, saveAdForm, adAction,
		pauseAd, confirmAdPause, askDeleteAd, openZoneAssign, assignAdToZone, loadAdsQueue, approveAd,
		openAdReject, confirmAdReject, loadAdsPackages, openPackageForm, packageKindChanged, savePackageForm,
		askDeletePackage, setAdsRange, loadAdsStats, adFormDims
	});
}());
