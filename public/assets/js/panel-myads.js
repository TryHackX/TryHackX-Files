(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const safeHttpUrl = window.FHUtil.safeHttpUrl;
	const { formatDay, formatNumber } = window.FHUtil;
	const openModal = (id) => window.openModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const showConfirm = (...args) => window.showConfirm(...args);
	const panel = window.FHUtil.readConfig('panelBootstrap');
	const apiUrl = panel.apiUrl || '';
	const flashMessage = (...args) => window.flashMessage(...args);
	const { formatMoney } = window.FHUtil;
	const { createList, messageRow } = window.FHPanelLists;
	const {
		adStatusBadge, adUploaderBlob, adUploaderReset, BANNER_TYPES, bannerTooBig, FALLBACK_BOX, fieldError,
		openAdCrop, renderAdsChartInto, uploadBanner
	} = window.FHPanelAdsCommon;

	let myAdsList = [], myAdsPackages = [], myAdsBoosts = [];
	let myAdsInvoicesEnabled = false;
	let myAdsSelling = true;

	let myAdFormDimsBox = FALLBACK_BOX;
	function myAdFormDims() { return myAdFormDimsBox; }

	const myAdPackageCards = createList({
		key: 'myadpackages',
		places: [['myAdsPackages']],
		url: () => FHApi.url('ad_packages'),
		draw(d) {
			myAdsPackages = d.packages || [];
			myAdsBoosts = d.boosts || [];
			renderMyAdsPackages();
			if (myAdsList.length) renderMyAdsList();
		}
	});
	const myAdCards = createList({
		key: 'myads',
		places: [['myAdsList']],
		url: () => FHApi.url('my_ads'),
		draw(d) {
			myAdsList = d.ads || [];
			myAdsInvoicesEnabled = !!d.invoicesEnabled;
			myAdsSelling = !!d.selling;
			renderMyAdsList();
		}
	});
	const loadMyAds = () => Promise.all([myAdPackageCards.load(), myAdCards.load()]);

	function renderMyAdsPackages() {
		const holder = document.getElementById('myAdsPackages');
		if (!holder) return;
		holder.innerHTML = myAdsPackages.length
			? myAdsPackages.map(p => `<div class="myads-package">
					<strong>${esc(p.name)}</strong>
					<span class="myads-package-zone"><i class="fa-solid fa-location-dot"></i> ${esc(p.zoneLabel)}${p.zoneDims ? ` · ${esc(p.zoneDims)} px` : ''}</span>
					${p.description ? `<p>${esc(p.description)}</p>` : ''}
					<div class="myads-package-foot">
						<span><i class="fa-solid fa-clock"></i> ${esc(FHUtil.days(p.durationDays))}</span>
						<strong>${esc(formatMoney(p.amountMinor, p.currency))}</strong>
					</div>
					${p.full
						? `<span class="badge badge-muted">${esc(t('panel.myads.zone_full'))}</span>`
						: `<button type="button" class="btn btn-primary" data-fh-click="buyPackage(${p.id})">
							<i class="fa-solid fa-cart-shopping"></i> ${esc(t('panel.myads.buy'))}
						</button>`}
				</div>`).join('')
			: messageRow(0, t('panel.myads.no_packages'));
	}

	function renderMyAdsList() {
		const holder = document.getElementById('myAdsList');
		if (!holder) return;
		if (!myAdsList.length) {
			holder.innerHTML = messageRow(0, t('panel.myads.none'));
			return;
		}
		holder.innerHTML = myAdsList.map(a => {
			const actions = [];
			const action = (call, icon, key, cls = '') => `<button type="button" class="btn btn-sm ${cls}" data-fh-click="${call}"><i class="fa-solid ${icon}"></i> ${esc(t(key))}</button>`;
			const resumeUrl = myAdsSelling ? safeHttpUrl(a.resumeUrl || '') : '';
			if (resumeUrl) {
				actions.push(`<a class="btn btn-primary btn-sm" href="${esc(resumeUrl)}" rel="noopener noreferrer"><i class="fa-solid fa-credit-card"></i> ${esc(t('panel.myads.resume_payment'))}</a>`);
			} else if (a.status === 'draft' && myAdsSelling) {
				actions.push(action(`payMyAd(${a.id}, this)`, 'fa-credit-card', 'panel.myads.pay', 'btn-primary'));
			}
			if (a.topUp && !resumeUrl) {
				actions.push(`<button type="button" class="btn btn-primary btn-sm" data-fh-click="payMyAdZones(${a.id}, this)"><i class="fa-solid fa-credit-card"></i> ${esc(a.topUp.free
					? t('panel.myads.submit_zones') : t('panel.myads.pay_zones', { price: a.topUp.amount }))}</button>`);
			}
			if (myAdsSelling && !resumeUrl && (a.status === 'active' || (a.status === 'expired' && a.graceUntil))) {
				actions.push(action(`openMyAdRenew(${a.id})`, 'fa-rotate-right', 'panel.myads.renew', 'btn-primary'));
			}
			if (a.rebuyable) {
				actions.push(action(`rebuyMyAd(${a.id})`, 'fa-cart-shopping', 'panel.myads.rebuy', 'btn-primary'));
			} else if (['draft', 'pending', 'rejected', 'active'].includes(a.status)) {
				actions.push(action(`editMyAd(${a.id})`, 'fa-pen', 'common.edit'));
			}
			if (a.status === 'active' && myAdsBoosts.length && !resumeUrl) {
				actions.push(action(`openMyAdBoost(${a.id})`, 'fa-bolt', 'panel.myads.boost'));
			}
			if (a.deletable) {
				actions.push(action(`askDeleteMyAd(${a.id})`, 'fa-trash', 'common.delete', 'btn-danger'));
			}
			if (a.status === 'active') {
				actions.push(a.selfPaused
					? `<button type="button" class="btn btn-sm" data-fh-click="toggleMyAdPause(${a.id}, false)"><i class="fa-solid fa-play"></i> ${esc(t('panel.myads.resume'))}</button>`
					: `<button type="button" class="btn btn-sm" data-fh-click="toggleMyAdPause(${a.id}, true)"><i class="fa-solid fa-pause"></i> ${esc(t('panel.myads.pause'))}</button>`);
			}
			if (['active', 'expired'].includes(a.status)) {
				actions.push(`<button type="button" class="btn btn-sm" data-fh-click="toggleMyAdMetrics(${a.id})"><i class="fa-solid fa-chart-line"></i> ${esc(t('panel.myads.metrics'))}</button>`);
			}
			if (myAdsInvoicesEnabled && a.orderId
				&& ['COMPLETED', 'REFUNDED'].includes(a.paymentStatus)) {
				actions.push(`<a class="btn btn-sm" href="${apiUrl}?action=invoice&order=${encodeURIComponent(a.orderId)}" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-file-invoice"></i> ${esc(t('panel.prem.invoice_btn'))}</a>`);
			}
			const zoneChips = [`<span class="zone-chip">${esc(a.zoneLabel)}</span>`]
				.concat((a.children || []).map(c => {
					const states = { draft: 'panel.myads.zone_unpaid', pending: 'panel.ads.status_pending', rejected: 'panel.ads.status_rejected' };
					const state = a.status !== 'draft' && states[c.status] ? ` <small>(${esc(t(states[c.status]))})</small>` : '';
					const remove = c.removable
						? ` <button type="button" class="zone-chip-remove" data-fh-click="removeMyAdZone(${c.id})" title="${esc(t('panel.myads.zone_remove'))}" aria-label="${esc(t('panel.myads.zone_remove'))}: ${esc(c.zoneLabel)}"><i class="fa-solid fa-xmark"></i></button>` : '';
					return `<span class="zone-chip" title="${esc(c.rejectReason || (c.hasOwnBanner ? t('panel.myads.addon_own') : t('panel.myads.addon_reuse')))}">${esc(c.zoneLabel)}${c.hasOwnBanner ? ' <i class="fa-solid fa-image"></i>' : ''}${state}${remove}</span>`;
				}));
			const previewUrl = safeHttpUrl(a.imageUrl);
			return `<div class="myad-row" id="myAdRow-${a.id}">
				<div class="myad-thumb">${previewUrl ? `<img src="${esc(previewUrl)}" alt="">` : '<i class="fa-solid fa-image"></i>'}</div>
				<div class="myad-meta">
					<strong>${esc(a.name)}</strong>
					<span>${esc(a.package || '—')} · ${zoneChips.join(' ')}</span>
					<span>${adStatusBadge(a.status)}
						${a.selfPaused ? ` <span class="badge badge-muted" title="${esc(t('panel.myads.paused_note'))}"><i class="fa-solid fa-pause"></i> ${esc(t('panel.myads.paused_badge'))}</span>` : ''}
						${a.status === 'active' && a.endsAt ? ` <small>${esc(t('panel.myads.until', { date: formatDay(a.endsAt) }))}</small>` : ''}
						${a.status === 'expired' && a.graceUntil ? ` <small style="color:var(--warning)">${esc(t('panel.myads.grace_note', { date: formatDay(a.graceUntil) }))}</small>` : ''}
						${a.boostUntil ? ` <span class="badge badge-info" title="${esc(t('panel.myads.boost_active', { n: a.boostWeight, date: formatDay(a.boostUntil) }))}"><i class="fa-solid fa-bolt"></i> +${a.boostWeight}</span>` : ''}
						${a.status === 'rejected' && a.rejectReason ? ` <small style="color:var(--danger)">${esc(a.rejectReason)}</small>` : ''}
						${a.status === 'paused' ? ` <small>${esc(t('panel.myads.paused_by_admin'))}</small>` : ''}
						${a.status === 'draft' && a.paymentOpen ? ` <small>${esc(t('panel.myads.payment_open'))}</small>` : ''}
					</span>
				</div>
				<div class="myad-actions">${actions.join('')}</div>
				<div class="myad-metrics" id="myAdMetrics-${a.id}" style="display:none;"></div>
			</div>`;
		}).join('');
	}

	async function myAdRequest(action, id) {
		try {
			const d = await FHApi.post(action, { id });
			showNotification(d.success ? t('panel.ctl.saved') : (d.error || t('common.error')), d.success ? 'success' : 'error');
			await loadMyAds();
			return !!d.success;
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
			return false;
		}
	}

	function askDeleteMyAd(id) {
		const ad = myAdsList.find(a => a.id === id);
		showConfirm(t('panel.ads.delete_title'), t('panel.myads.delete_q', { name: ad ? ad.name : '#' + id }), () => myAdRequest('my_ad_delete', id));
	}

	function removeMyAdZone(id) {
		showConfirm(t('panel.myads.zone_remove'), t('panel.myads.zone_remove_q'), () => myAdRequest('my_ad_remove_zone', id));
	}

	async function rebuyMyAd(id) {
		if (!await myAdRequest('my_ad_rebuy', id)) return;
		editMyAd(id);
	}

	function toggleMyAdPause(id, paused) {
		const doIt = async () => {
			try {
				const d = await FHApi.post('my_ad_toggle', { id: id, paused: paused });
				if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
				showNotification(t('panel.ctl.saved'), 'success');
				loadMyAds();
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		};
		if (paused) {
			showConfirm(t('panel.myads.pause'), t('panel.myads.pause_warn'), doIt,
				{ danger: true, icon: 'fa-pause', confirmLabel: t('panel.myads.pause') });
		} else {
			doIt();
		}
	}

	function buyPackage(pkgId) {
		const p = myAdsPackages.find(x => x.id === pkgId);
		if (!p) return;
		myAdNext = 'pay';
		openMyAdForm(null, p);
	}

	let myAdAddonFiles = {};
	let myAdOffer = null;
	let myAdNext = null;

	function openMyAdForm(ad, pkg) {
		document.getElementById('myAdFormTitle').textContent = t(ad ? 'panel.myads.form_title_edit' : 'panel.myads.form_title');
		document.getElementById('myAdFormMessage').className = 'auth-message';
		document.getElementById('myAdFormId').value = ad ? ad.id : '';
		document.getElementById('myAdFormPackage').value = pkg ? pkg.id : (ad ? ad.packageId : '');
		document.getElementById('myAdFormPackageInfo').textContent = pkg
			? t('panel.myads.form_package_info', { name: pkg.name, zone: pkg.zoneLabel, time: FHUtil.days(pkg.durationDays), price: formatMoney(pkg.amountMinor, pkg.currency) })
				+ (pkg.zoneDims ? ' · ' + t('panel.ads.form_dims_hint', { dims: pkg.zoneDims }) : '')
			: (ad ? `${ad.package || ''} · ${ad.zoneLabel}` : '');
		document.getElementById('myAdFormName').value = ad ? ad.name : '';
		adUploaderReset('myAdForm');
		myAdZoneIds = {};
		const box = [pkg, ad].find(source => source && source.zoneW);
		myAdFormDimsBox = box ? { w: box.zoneW, h: box.zoneH } : FALLBACK_BOX;
		const dimsEl = document.getElementById('myAdFormDropDims');
		if (dimsEl) dimsEl.textContent = t('panel.ads.form_dims_hint', { dims: myAdFormDimsBox.w + '×' + myAdFormDimsBox.h });
		const previewUrl = ad ? safeHttpUrl(ad.imageUrl) : '';
		document.getElementById('myAdFormPreview').innerHTML = previewUrl ? `<img src="${esc(previewUrl)}" alt="">` : '';
		document.getElementById('myAdFormTargetUrl').value = ad ? ad.targetUrl : '';
		document.getElementById('myAdFormAlt').value = ad ? ad.altText : '';
		document.getElementById('myAdFormSubmitLabel').textContent = t(ad ? 'common.save' : 'panel.myads.form_submit');
		renderMyAdAddons(ad, pkg);
		openModal('myAdFormModal');
	}

	function renderMyAdAddons(ad, pkg) {
		const box = document.getElementById('myAdFormAddonsBox');
		const holder = document.getElementById('myAdFormAddons');
		myAdAddonFiles = {};
		const offer = ad ? { addonZones: ad.addonOffers || [], currency: ad.currency } : pkg;
		const addons = (offer && offer.addonZones) || [];
		myAdOffer = offer;
		const existing = (ad && ad.children) || [];
		if (!box || !holder || !(addons.length || existing.length)) {
			if (box) box.style.display = 'none';
			return;
		}
		box.style.display = '';
		const filePicker = (zone, hint, hidden) => `<div class="myad-addon-file"${hidden ? ' style="display:none;"' : ''}>
				<label class="btn btn-sm"><i class="fa-solid fa-image"></i> ${esc(t('panel.myads.addon_own'))}
					<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden
						data-fh-change="myAdAddonFilePicked(this, ${jsArg(zone)})">
				</label>
				<span class="myad-addon-filename" style="color:var(--text-muted); font-size:0.82rem;">${esc(t(hint))}</span>
			</div>`;
		existing.forEach(c => { myAdZoneIds[c.zone] = c.id; });
		holder.innerHTML = existing.map(c => `<div class="myad-addon-row" data-zone="${esc(c.zone)}" data-w="${c.zoneW || 960}" data-h="${c.zoneH || 120}">
			<span class="form-check"><span>${esc(c.zoneLabel)} <small style="color:var(--text-muted)">${esc(c.zoneDims)} px</small></span></span>
			${filePicker(c.zone, 'panel.myads.addon_keep', false)}
		</div>`).join('') + addons.map(a => `<div class="myad-addon-row" data-zone="${esc(a.zone)}" data-w="${a.w || 960}" data-h="${a.h || 120}">
			<label class="form-check">
				<input type="checkbox" class="myad-addon-check" value="${esc(a.zone)}" data-fh-change="myAdAddonToggled(this)">
				<span>${esc(a.pageLabel)} · ${esc(a.label)} <small style="color:var(--text-muted)">${esc(a.dims)} px</small></span>
			</label>
			<strong class="myad-addon-price">+${esc(formatMoney(a.amountMinor, offer.currency))}</strong>
			${a.until ? `<small class="myad-addon-until">${esc(t('panel.myads.runs_until', { date: formatDay(a.until), n: a.days }))}</small>` : ''}
			${filePicker(a.zone, 'panel.myads.addon_reuse', true)}
		</div>`).join('');
		updateMyAdTotal(offer, !!ad);
	}

	function myAdAddonToggled(check) {
		const row = check.closest('.myad-addon-row');
		row.querySelector('.myad-addon-file').style.display = check.checked ? '' : 'none';
		if (!check.checked) {
			delete myAdAddonFiles[check.value];
			const nameEl = row.querySelector('.myad-addon-filename');
			if (nameEl) nameEl.textContent = t('panel.myads.addon_reuse');
		}
		const editing = !!parseInt(document.getElementById('myAdFormId').value, 10);
		updateMyAdTotal(myAdOffer, editing);
		const label = document.getElementById('myAdFormSubmitLabel');
		if (label && editing) {
			const any = document.querySelectorAll('.myad-addon-check:checked').length > 0;
			label.textContent = t(any ? 'panel.myads.pay_extra' : 'common.save');
		}
	}

	function myAdAddonFilePicked(input, zone) {
		const file = input.files[0];
		input.value = '';
		const row = input.closest('.myad-addon-row');
		const nameEl = row.querySelector('.myad-addon-filename');
		if (!file) return;
		if (!BANNER_TYPES.test(file.type)) { showNotification(t('panel.ads.crop_bad'), 'error'); return; }
		if (file.type === 'image/gif') {
			myAdAddonFiles[zone] = file;
			if (nameEl) nameEl.textContent = file.name;
			return;
		}
		openAdCrop(file, { w: parseInt(row.dataset.w, 10), h: parseInt(row.dataset.h, 10) }, (cropped) => {
			myAdAddonFiles[zone] = cropped;
			if (nameEl) nameEl.textContent = file.name + ' ✓';
		});
	}

	function updateMyAdTotal(pkg, editing) {
		const totalEl = document.getElementById('myAdFormTotal');
		if (!totalEl || !pkg) return;
		let extra = 0;
		document.querySelectorAll('.myad-addon-check:checked').forEach(c => {
			const a = (pkg.addonZones || []).find(x => x.zone === c.value);
			if (a) extra += a.amountMinor;
		});
		totalEl.textContent = editing
			? (extra > 0 ? t('panel.myads.total_extra', { price: formatMoney(extra, pkg.currency) }) : '')
			: t('panel.myads.total', { price: formatMoney(pkg.amountMinor + extra, pkg.currency) });
	}

	function editMyAd(id) {
		const ad = myAdsList.find(a => a.id === id);
		if (!ad) return;
		myAdNext = null;
		if (ad.status === 'active') {
			showConfirm(t('common.edit'), t('panel.myads.edit_warn'), () => openMyAdForm(ad, null),
				{ danger: false, icon: 'fa-pen', confirmLabel: t('common.edit') });
			return;
		}
		openMyAdForm(ad, null);
	}

	function saveMyAdForm() {
		return window.FHUi.singleFlight('panel-my-ad-save', saveMyAdFormNow);
	}

	let myAdZoneIds = {};

	async function saveMyAdFormNow(confirmed = false) {
		const val = (id) => document.getElementById(id)?.value || '';
		const id = parseInt(val('myAdFormId'), 10) || 0;
		const payload = {
			id: id,
			package_id: parseInt(val('myAdFormPackage'), 10) || 0,
			name: val('myAdFormName').trim(),
			target_url: val('myAdFormTargetUrl').trim(),
			alt_text: val('myAdFormAlt').trim(),
			addons: Array.from(document.querySelectorAll('.myad-addon-check:checked')).map(c => c.value),
			confirm_open_order: confirmed
		};
		const fail = (text) => flashMessage('myAdFormMessage', text, 'error');
		const file = adUploaderBlob('myAdForm');
		if (!payload.name) { fieldError('myAdFormMessage', 'myAdFormName', t('panel.ads.err_name')); return; }
		if (!id && !file) { fail(t('panel.myads.err_creative')); return; }
		const picked = payload.addons.map(zone => [zone, myAdAddonFiles[zone]]).filter(pair => pair[1]);
		if ([file, ...picked.map(pair => pair[1])].some(one => one && bannerTooBig(one))) {
			fail(t('panel.ads.err_file_big', { max: panel.adsMaxLabel }));
			return;
		}
		try {
			const d = await FHApi.post('my_ad_save', payload);
			if (d.openOrder) {
				showConfirm(t('common.edit'), d.error, () => saveMyAdFormNow(true), { danger: false, icon: 'fa-pen', confirmLabel: t('common.save') });
				return;
			}
			if (!d.success) { fail(d.error || t('common.error')); return; }
			const savedId = d.id || id;
			document.getElementById('myAdFormId').value = savedId;
			if (d.needPay) myAdNext = 'topup';
			myAdZoneIds = Object.assign(id ? myAdZoneIds : {}, Object.fromEntries(
				(d.children || []).concat(d.newChildren || []).map(child => [child.zone, child.id])
			));
			if (file) {
				const up = await uploadBanner(savedId, file);
				if (!up.success) { fail(up.error || t('common.error')); return; }
			}
			for (const [zone, own] of Object.entries(myAdAddonFiles)) {
				if (!myAdZoneIds[zone]) continue;
				const up = await uploadBanner(myAdZoneIds[zone], own);
				if (!up.success) {
					fail(t('panel.myads.zone_file_failed', { zone: zoneName(zone), error: up.error || t('common.error') }));
					return;
				}
				delete myAdAddonFiles[zone];
			}
			if (myAdNext) {
				leaveToCheckout(
					document.getElementById('myAdFormSubmitLabel')?.closest('button'),
					myAdNext === 'topup' ? { ad: savedId, extra: 1 } : { ad: savedId },
					() => closeModal('myAdFormModal')
				);
				myAdNext = null;
				return;
			}
			closeModal('myAdFormModal');
			showNotification(t(d.pending ? 'panel.myads.resubmitted' : 'panel.ctl.saved'), 'success');
			loadMyAds();
		} catch (e) { fail(t('common.connection_error')); }
	}

	function zoneName(zone) {
		const row = Array.from(document.querySelectorAll('#myAdFormAddons .myad-addon-row')).find(r => r.dataset.zone === zone);
		return row ? row.querySelector('.form-check span').firstChild.textContent.trim() : zone;
	}

	function leaveToCheckout(button, params, onReturn = () => {}) {
		if (!FHApi.navigatePost('ad_checkout', params)) return;
		const before = button ? button.innerHTML : '';
		if (button) {
			button.disabled = true;
			button.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> ${esc(t('panel.myads.leaving'))}`;
		}
		window.addEventListener('pageshow', () => {
			if (button) {
				button.disabled = false;
				button.innerHTML = before;
			}
			onReturn();
			loadMyAds();
		}, { once: true });
	}

	function payMyAd(id, button = null) {
		leaveToCheckout(button, { ad: id });
	}

	function payMyAdZones(id, button = null) {
		leaveToCheckout(button, { ad: id, extra: 1 });
	}

	function openMyAdRenew(adId) {
		const ad = myAdsList.find(a => a.id === adId);
		if (!ad) return;
		const pkg = myAdsPackages.find(p => p.id === ad.packageId);
		const currency = ad.currency || (pkg && pkg.currency) || 'PLN';
		const baseMinor = ad.amountMinor || (pkg && pkg.amountMinor) || 0;
		document.getElementById('myAdRenewAdId').value = adId;
		document.getElementById('myAdRenewName').textContent = ad.name;
		const rows = [`<div class="myad-addon-row">
			<label class="form-check">
				<input type="checkbox" checked disabled>
				<span>${esc(ad.zoneLabel)} <small style="color:var(--text-muted)">${esc(t('panel.myads.renew_base'))}</small></span>
			</label>
			<strong class="myad-addon-price">${esc(formatMoney(baseMinor, currency))}</strong>
		</div>`];
		const renewable = (ad.children || []).filter(c => c.renewable !== false);
		const prices = new Map(renewable.map(c => [String(c.id), Number((ad.addonPrices || {})[c.zone]) || 0]));
		(ad.children || []).forEach(c => {
			if (c.renewable === false) {
				const note = c.status === 'draft' ? 'panel.myads.renew_topup'
					: c.status === 'rejected' ? 'panel.myads.renew_rejected' : 'panel.myads.renew_skipped';
				rows.push(`<div class="myad-addon-row">
					<span class="form-check"><span>${esc(c.zoneLabel)} <small style="color:var(--text-muted)">${esc(t(note))}</small></span></span>
				</div>`);
				return;
			}
			const price = prices.get(String(c.id));
			rows.push(`<div class="myad-addon-row">
				<label class="form-check">
					<input type="checkbox" class="myad-renew-check" value="${c.id}" data-price="${price}" checked>
					<span>${esc(c.zoneLabel)}</span>
				</label>
				<strong class="myad-addon-price">+${esc(formatMoney(price, currency))}</strong>
			</div>`);
		});
		const holder = document.getElementById('myAdRenewList');
		holder.innerHTML = rows.join('');
		const note = document.getElementById('myAdRenewNote');
		if (note) note.textContent = ad.status === 'active' && ad.endsAt ? t('panel.myads.renew_dropped', { date: formatDay(ad.endsAt) }) : t('panel.myads.renew_dropped_now');
		const dropped = new Set();
		const updateTotal = () => {
			let total = baseMinor;
			prices.forEach((price, id) => { if (!dropped.has(id)) total += price; });
			document.getElementById('myAdRenewTotal').textContent = t('panel.myads.total', { price: formatMoney(total, currency) });
		};
		holder.onchange = event => {
			const box = event && event.target;
			if (!box || !box.classList || !box.classList.contains('myad-renew-check')) return;
			if (box.checked) dropped.delete(String(box.value)); else dropped.add(String(box.value));
			updateTotal();
		};
		updateTotal();
		openModal('myAdRenewModal');
	}

	function confirmMyAdRenew(button = null) {
		const adId = parseInt(document.getElementById('myAdRenewAdId').value, 10);
		const drop = Array.from(document.querySelectorAll('#myAdRenewList .myad-renew-check'))
			.filter(c => !c.checked).map(c => c.value);
		leaveToCheckout(button, {
			ad: adId,
			drop: drop.length ? drop.join(',') : undefined
		}, () => closeModal('myAdRenewModal'));
	}

	function openMyAdBoost(adId) {
		const ad = myAdsList.find(a => a.id === adId);
		if (!ad) return;
		document.getElementById('myAdBoostAdId').value = adId;
		document.getElementById('myAdBoostName').textContent = ad.name;
		const now = Math.floor(Date.now() / 1000);
		const warning = document.getElementById('myAdBoostWarning');
		if (warning) {
			warning.hidden = !ad.selfPaused;
			warning.textContent = t('panel.myads.boost_paused');
		}
		document.getElementById('myAdBoostList').innerHTML = myAdsBoosts.map(b => {
			const weaker = ad.boostWeight > b.weightBonus;
			const running = ad.boostUntil ? Math.round((ad.boostUntil - now) * ad.boostWeight / Math.max(b.weightBonus, ad.boostWeight)) : 0;
			const until = now + running + b.durationDays * 86400;
			const notes = [weaker
				? t('panel.myads.boost_weaker', { date: formatDay(ad.boostUntil) })
				: t('panel.myads.runs_until', { date: formatDay(until), n: Math.ceil((until - now) / 86400) })];
			if (!weaker && ad.endsAt && ad.endsAt < until) notes.push(t('panel.myads.boost_ends_first', { date: formatDay(ad.endsAt) }));
			return `<div class="zone-assign-row">
				<span><strong>${esc(b.name)}</strong>
					<small style="color:var(--text-muted)">+${b.weightBonus} · ${esc(FHUtil.days(b.durationDays))}</small>
					${b.description ? `<br><small>${esc(b.description)}</small>` : ''}
					${notes.map(text => `<br><small style="color:var(--text-secondary)">${esc(text)}</small>`).join('')}
				</span>
				<button type="button" class="btn btn-sm btn-primary" data-fh-click="buyMyAdBoost(${adId}, ${b.id}, this)"${weaker ? ' disabled' : ''}>
					${esc(formatMoney(b.amountMinor, b.currency))} <i class="fa-solid fa-arrow-right"></i>
				</button>
			</div>`;
		}).join('');
		openModal('myAdBoostModal');
	}

	function buyMyAdBoost(adId, pkgId, button = null) {
		leaveToCheckout(button, { ad: adId, pkg: pkgId }, () => closeModal('myAdBoostModal'));
	}

	async function toggleMyAdMetrics(id) {
		const holder = document.getElementById('myAdMetrics-' + id);
		if (!holder) return;
		if (holder.style.display !== 'none') { holder.style.display = 'none'; return; }
		holder.style.display = '';
		holder.innerHTML = `<p class="empty">${esc(t('common.loading'))}</p>`;
		try {
			const d = await FHApi.get('my_ad_metrics', { id: id, days: 30 });
			if (!d.success) { holder.innerHTML = `<p class="empty">${esc(d.error || t('common.error'))}</p>`; return; }
			holder.innerHTML = `<div class="myad-metrics-tiles">
					<span><strong>${formatNumber(d.impressions)}</strong> ${esc(t('panel.ads.stat_impressions'))}</span>
					<span><strong>${formatNumber(d.clicks)}</strong> ${esc(t('panel.ads.stat_clicks'))}</span>
					<span><strong>${d.ctr}%</strong> CTR</span>
				</div>
				<div id="myAdChart-${id}"></div>`;
			renderAdsChartInto('myAdChart-' + id, d.series);
		} catch (e) {
			holder.innerHTML = `<p class="empty">${esc(t('common.connection_error'))}</p>`;
		}
	}

	window.FHPanelMyAds = Object.freeze({
		loadMyAds, buyPackage, editMyAd, saveMyAdForm, payMyAd, payMyAdZones, rebuyMyAd, askDeleteMyAd,
		removeMyAdZone, toggleMyAdMetrics, openMyAdBoost, buyMyAdBoost, myAdAddonToggled,
		myAdAddonFilePicked, toggleMyAdPause, openMyAdRenew, confirmMyAdRenew, myAdFormDims
	});
}());
