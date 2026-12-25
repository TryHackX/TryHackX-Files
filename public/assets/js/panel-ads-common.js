(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const openModal = (id) => window.openModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const panel = window.FHUtil.readConfig('panelBootstrap');
	const flashMessage = (...args) => window.flashMessage(...args);

	function fieldError(messageId, fieldId, text) {
		flashMessage(messageId, text, 'error');
		const field = typeof fieldId === 'string' ? document.getElementById(fieldId) : fieldId;
		if (field && field.focus) field.focus();
	}

	function adStatusBadge(status) {
		const map = {
			active: ['badge-success', 'panel.ads.status_active'],
			paused: ['badge-muted', 'panel.ads.status_paused'],
			pending: ['badge-info', 'panel.ads.status_pending'],
			draft: ['badge-muted', 'panel.ads.status_draft'],
			rejected: ['badge-danger', 'panel.ads.status_rejected'],
			expired: ['badge-muted', 'panel.ads.status_expired']
		};
		const [cls, key] = map[status] || ['badge-muted', 'panel.ads.status_paused'];
		return `<span class="badge ${cls}">${esc(t(key))}</span>`;
	}

	const FALLBACK_BOX = { w: 960, h: 120 };

	const bannerTooBig = (file) => Number(panel.adsMaxBytes) > 0 && file.size > Number(panel.adsMaxBytes);

	async function uploadBanner(adId, file, activate = false) {
		const fd = new FormData();
		fd.append('id', adId);
		fd.append('file', file);
		if (activate) fd.append('activate', '1');
		try {
			return await FHApi.postForm('admin_ad_upload', fd);
		} catch (e) {
			return { success: false, error: t('common.connection_error') };
		}
	}

	function renderAdsChartInto(holderId, series) {
		const holder = document.getElementById(holderId);
		if (!holder || !series) return;
		const days = series.days || [];
		if (!days.length) { window.FHPanelChart.clear(holder, t('panel.dash.no_data')); return; }
		window.FHPanelChart.draw(holder, {
			name: t('panel.ads.chart_title'),
			points: days.map(window.FHUtil.formatServerDay),
			marks: fits => window.FHPanelChart.some(days.map(day => day.slice(5)), fits),
			format: value => window.FHUtil.formatNumber(Math.round(value)),
			series: [
				{ name: t('panel.ads.stat_impressions'), values: series.impressions || [] },
				{ name: t('panel.ads.stat_clicks'), values: series.clicks || [], color: 'success', line: true }
			]
		});
	}

	const BANNER_TYPES = /^image\/(jpeg|png|webp|gif)$/;
	const adUploaders = {};
	const adCrop = { img: null, file: null, url: null, dims: null, cb: null, zoom: 1, ox: 0, oy: 0, fw: 0, fh: 0, wired: false };

	function adCropCover() { return Math.max(adCrop.fw / adCrop.img.naturalWidth, adCrop.fh / adCrop.img.naturalHeight); }
	function adCropClamp() {
		const s = adCropCover() * adCrop.zoom;
		adCrop.ox = Math.min(0, Math.max(adCrop.fw - adCrop.img.naturalWidth * s, adCrop.ox));
		adCrop.oy = Math.min(0, Math.max(adCrop.fh - adCrop.img.naturalHeight * s, adCrop.oy));
	}
	function adCropPaint() {
		const imgEl = document.getElementById('adCropImg');
		const s = adCropCover() * adCrop.zoom;
		imgEl.style.width = (adCrop.img.naturalWidth * s) + 'px';
		imgEl.style.height = (adCrop.img.naturalHeight * s) + 'px';
		imgEl.style.transform = `translate(${adCrop.ox}px, ${adCrop.oy}px)`;
	}
	function adCropCenter() {
		if (!adCrop.img) return;
		adCrop.zoom = 1;
		document.getElementById('adCropZoom').value = 100;
		const s = adCropCover();
		adCrop.ox = (adCrop.fw - adCrop.img.naturalWidth * s) / 2;
		adCrop.oy = (adCrop.fh - adCrop.img.naturalHeight * s) / 2;
		adCropPaint();
	}
	function adCropZoomTo(pct) {
		const old = adCropCover() * adCrop.zoom;
		adCrop.zoom = Math.min(3, Math.max(1, pct / 100));
		document.getElementById('adCropZoom').value = Math.round(adCrop.zoom * 100);
		const now = adCropCover() * adCrop.zoom;
		adCrop.ox = adCrop.fw / 2 - ((adCrop.fw / 2 - adCrop.ox) / old) * now;
		adCrop.oy = adCrop.fh / 2 - ((adCrop.fh / 2 - adCrop.oy) / old) * now;
		adCropClamp();
		adCropPaint();
	}

	function adCropWire() {
		if (adCrop.wired) return;
		adCrop.wired = true;
		const frame = document.getElementById('adCropFrame');
		const zoomEl = document.getElementById('adCropZoom');
		document.getElementById('adCropModal')?.addEventListener('fh:modal-dismissed', releaseCropStage);
		let dragging = null;
		frame.addEventListener('pointerdown', e => {
			if (!adCrop.img) return;
			e.preventDefault();
			dragging = { x: e.clientX - adCrop.ox, y: e.clientY - adCrop.oy };
			frame.setPointerCapture(e.pointerId);
		});
		frame.addEventListener('pointermove', e => {
			if (!dragging) return;
			adCrop.ox = e.clientX - dragging.x;
			adCrop.oy = e.clientY - dragging.y;
			adCropClamp();
			adCropPaint();
		});
		frame.addEventListener('pointerup', () => { dragging = null; });
		frame.addEventListener('keydown', e => {
			const step = e.shiftKey ? 1 : 10;
			const move = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[e.key];
			const zoom = { '+': 10, '=': 10, '-': -10 }[e.key];
			if (!adCrop.img || (!move && !zoom)) return;
			e.preventDefault();
			if (zoom) { adCropZoomTo(adCrop.zoom * 100 + zoom); return; }
			adCrop.ox += move[0];
			adCrop.oy += move[1];
			adCropClamp();
			adCropPaint();
		});
		frame.addEventListener('wheel', e => {
			if (!adCrop.img) return;
			e.preventDefault();
			adCropZoomTo(adCrop.zoom * 100 + (e.deltaY < 0 ? 12 : -12));
		}, { passive: false });
		zoomEl.addEventListener('input', () => adCropZoomTo(parseInt(zoomEl.value, 10)));
	}

	function openAdCrop(file, dims, cb) {
		adCropWire();
		adCrop.file = file;
		adCrop.dims = dims;
		adCrop.cb = cb;
		releaseCropUrl();
		const url = URL.createObjectURL(file);
		adCrop.url = url;
		const probe = new Image();
		probe.onerror = () => {
			releaseCropUrl();
			adCrop.cb = null;
			showNotification(t('panel.ads.crop_bad'), 'error');
		};
		probe.onload = () => {
			adCrop.img = probe;
			const frame = document.getElementById('adCropFrame');
			document.getElementById('adCropModalDims').textContent = dims.w + '×' + dims.h + ' px';
			openModal('adCropModal');
			requestAnimationFrame(() => {
				const maxW = Math.min(520, frame.parentElement.clientWidth || 520);
				adCrop.fw = maxW;
				adCrop.fh = Math.max(40, Math.round(maxW * dims.h / dims.w));
				frame.style.height = adCrop.fh + 'px';
				document.getElementById('adCropImg').src = url;
				adCropCenter();
			});
		};
		probe.src = url;
	}

	function releaseCropUrl() {
		if (adCrop.url) {
			URL.revokeObjectURL(adCrop.url);
			adCrop.url = null;
		}
	}

	function adCropApply() {
		if (!adCrop.img || !adCrop.cb) { closeModal('adCropModal'); return; }
		const scale = adCropCover() * adCrop.zoom;
		const canvas = document.createElement('canvas');
		canvas.width = adCrop.dims.w;
		canvas.height = adCrop.dims.h;
		canvas.getContext('2d').drawImage(
			adCrop.img,
			-adCrop.ox / scale, -adCrop.oy / scale, adCrop.fw / scale, adCrop.fh / scale,
			0, 0, adCrop.dims.w, adCrop.dims.h
		);
		const type = adCrop.file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png';
		canvas.toBlob(b => {
			const out = b ? new File([b], 'banner.' + (type === 'image/png' ? 'png' : 'jpg'), { type }) : adCrop.file;
			const cb = adCrop.cb;
			closeModal('adCropModal');
			adCrop.img = null;
			adCrop.cb = null;
			releaseCropUrl();
			cb(out, canvas.toDataURL(type, 0.7));
		}, type, 0.9);
	}

	function adCropCancel() {
		closeModal('adCropModal');
		releaseCropStage();
	}

	function releaseCropStage() {
		adCrop.img = null;
		adCrop.cb = null;
		releaseCropUrl();
	}

	function initAdUploader(prefix, getDims) {
		const drop = document.getElementById(prefix + 'Drop');
		const input = document.getElementById(prefix + 'File');
		if (!drop || !input || adUploaders[prefix]) return;
		const st = adUploaders[prefix] = { getDims, file: null, raw: null };

		function showDone(thumbUrl) {
			document.getElementById(prefix + 'DropIdle').style.display = 'none';
			const done = document.getElementById(prefix + 'DropDone');
			done.style.display = '';
			document.getElementById(prefix + 'DropThumb').src = thumbUrl;
			drop.classList.add('has-file');
		}

		function acceptFile(file) {
			if (!BANNER_TYPES.test(file.type)) { showNotification(t('panel.ads.crop_bad'), 'error', drop); return; }
			st.raw = file;
			if (file.type === 'image/gif') {
				st.file = file;
				if (st.gifUrl) URL.revokeObjectURL(st.gifUrl);
				st.gifUrl = URL.createObjectURL(file);
				showDone(st.gifUrl);
				showNotification(t('panel.ads.crop_gif_note'), 'success', drop);
				return;
			}
			const dims = st.getDims();
			openAdCrop(file, dims, (cropped, thumb) => {
				st.file = cropped;
				st.box = dims;
				showDone(thumb);
			});
		}

		const onButton = (event) => event.target.closest && event.target.closest('button');
		drop.addEventListener('click', e => { if (!onButton(e)) input.click(); });
		drop.addEventListener('keydown', e => {
			if (onButton(e) || (e.key !== 'Enter' && e.key !== ' ')) return;
			e.preventDefault();
			input.click();
		});
		drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('is-over'); });
		drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
		drop.addEventListener('drop', e => {
			e.preventDefault();
			drop.classList.remove('is-over');
			if (e.dataTransfer.files[0]) acceptFile(e.dataTransfer.files[0]);
		});
		input.addEventListener('change', () => {
			const file = input.files[0];
			input.value = '';
			if (file) acceptFile(file);
		});
	}

	function adUploaderRecrop(prefix, onlyIfResized = false) {
		const st = adUploaders[prefix];
		if (!st || !st.raw || st.raw.type === 'image/gif') return;
		const dims = st.getDims();
		if (onlyIfResized && st.box && st.box.w === dims.w && st.box.h === dims.h) return;
		openAdCrop(st.raw, dims, (cropped, thumb) => {
			st.file = cropped;
			st.box = dims;
			document.getElementById(prefix + 'DropThumb').src = thumb;
		});
	}

	function adCropClear(prefix) {
		const st = adUploaders[prefix];
		if (!st) return;
		st.file = null;
		st.raw = null;
		if (st.gifUrl) {
			URL.revokeObjectURL(st.gifUrl);
			st.gifUrl = null;
		}
		const input = document.getElementById(prefix + 'File');
		if (input) input.value = '';
		document.getElementById(prefix + 'DropIdle').style.display = '';
		document.getElementById(prefix + 'DropDone').style.display = 'none';
		document.getElementById(prefix + 'Drop').classList.remove('has-file');
	}

	function adUploaderBlob(prefix) {
		return adUploaders[prefix]?.file || null;
	}

	function adUploaderReset(prefix) {
		if (adUploaders[prefix]) adCropClear(prefix);
	}

	window.FHPanelAdsCommon = Object.freeze({
		adCropClear, adCropApply, adCropCancel, adCropCenter, adUploaderRecrop, initAdUploader,
		adStatusBadge, renderAdsChartInto, fieldError, uploadBanner, bannerTooBig, adUploaderBlob,
		adUploaderReset, openAdCrop, BANNER_TYPES, FALLBACK_BOX
	});
}());
