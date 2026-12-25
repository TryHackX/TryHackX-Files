(function () {
	'use strict';

	const { esc } = window.FHUtil;
	const PAD = { left: 62, right: 12, top: 14, bottom: 26 };
	const LEVELS = 4;
	const LABEL_WIDTH = 48;
	const drawn = new Map();

	const sum = values => values.reduce((all, value) => all + value, 0);

	function draw(holder, chart) {
		drawn.set(holder, chart);
		holder.classList.add('chart');
		holder.tabIndex = 0;
		holder.setAttribute('role', 'group');
		holder.setAttribute('aria-label', chart.name);
		const words = (series, value) => (series.format || chart.format)(value);
		holder.innerHTML = `<svg aria-hidden="true"></svg><p class="chart-value" role="status"></p><table class="visually-hidden"><thead><tr><th></th>${
			chart.series.map(series => `<th>${esc(series.name)}</th>`).join('')}</tr></thead><tbody>${
			chart.points.map((point, at) => `<tr><th>${esc(point)}</th>${chart.series.map(series => `<td>${esc(words(series, series.values[at] || 0))}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
		paint(holder);
		tell(holder, -1);
	}

	function paint(holder) {
		const { points, series, format, marks: marksFor } = drawn.get(holder);
		const width = Math.max(260, Math.round(holder.clientWidth || 640));
		const height = Math.round(Math.min(300, Math.max(190, width * 0.33)));
		const room = { width: width - PAD.left - PAD.right, height: height - PAD.top - PAD.bottom };
		const base = PAD.top + room.height;
		const top = Math.max(1, ...series.flatMap(one => one.values));
		const slot = room.width / points.length;
		const gap = Math.min(10, slot * 0.3);
		const y = value => base - (value / top) * room.height;
		const bars = series.filter(one => !one.line);
		const each = Math.max(1, (slot - gap) / bars.length);
		const marks = marksFor(Math.max(1, Math.floor(room.width / LABEL_WIDTH)));
		const color = one => `var(--${one.color || 'accent'})`;
		const at = (number, digits = 1) => Number(number.toFixed(digits));

		const grid = Array.from({ length: LEVELS + 1 }, (_, level) => {
			const value = (top / LEVELS) * level;
			const dash = level === 0 ? '' : level === LEVELS ? ' stroke-dasharray="5 4"' : ' stroke-dasharray="2 5"';
			return `<line x1="${PAD.left}" y1="${at(y(value))}" x2="${width - PAD.right}" y2="${at(y(value))}" stroke="var(--border)" stroke-width="${level ? 1 : 1.5}"${dash}/>`
				+ `<text x="${PAD.left - 8}" y="${at(y(value) + 4)}" text-anchor="end">${esc(format(value))}</text>`;
		}).join('');
		const places = points.map((_, place) => {
			const x = PAD.left + place * slot;
			const label = marks[place] ? `<text x="${at(x + slot / 2)}" y="${height - 8}" text-anchor="middle">${esc(marks[place])}</text>` : '';
			return bars.map((one, number) => {
				const value = one.values[place] || 0;
				return `<rect x="${at(x + gap / 2 + number * each)}" y="${at(y(value))}" width="${at(each, 2)}" height="${at(base - y(value))}" rx="${each > 4 ? 3 : 1}" fill="${color(one)}"/>`;
			}).join('') + label;
		}).join('');
		const lines = series.filter(one => one.line).map(one => `<path d="${points.map((_, place) =>
			`${place ? 'L' : 'M'}${at(PAD.left + (place + 0.5) * slot)},${at(y(one.values[place] || 0))}`).join('')}" fill="none" stroke="${color(one)}" stroke-width="2" stroke-linejoin="round"/>`).join('');

		const picture = holder.querySelector('svg');
		picture.setAttribute('viewBox', `0 0 ${width} ${height}`);
		picture.innerHTML = `<rect class="chart-place" y="${PAD.top}" width="${at(slot, 2)}" height="${room.height}" hidden/>${grid}${places}${lines}`;
		holder.dataset.width = String(width);
	}

	function tell(holder, place) {
		const { points, series, format } = drawn.get(holder);
		const width = Number(holder.dataset.width);
		const mark = holder.querySelector('.chart-place');
		holder.dataset.place = String(place);
		mark.toggleAttribute('hidden', place < 0);
		if (place >= 0) mark.setAttribute('x', String(PAD.left + place * (width - PAD.left - PAD.right) / points.length));
		const value = one => (one.format || format)(place < 0 ? sum(one.values) : one.values[place] || 0);
		holder.querySelector('.chart-value').textContent = `${place < 0 ? window.t('panel.chart.all') : points[place]} · ${series.map(one => `${one.name}: ${value(one)}`).join(' · ')}`;
	}

	const chartOf = target => {
		const holder = target instanceof Element ? target.closest('.chart') : null;
		return holder && drawn.has(holder) && holder.querySelector('.chart-place') ? holder : null;
	};

	function placeUnder(holder, clientX) {
		const box = holder.querySelector('svg').getBoundingClientRect();
		const width = Number(holder.dataset.width);
		const x = (clientX - box.left) * width / box.width - PAD.left;
		const count = drawn.get(holder).points.length;
		const place = Math.floor(x / ((width - PAD.left - PAD.right) / count));
		return place >= 0 && place < count ? place : -1;
	}

	['pointermove', 'click'].forEach(type => document.addEventListener(type, event => {
		const holder = chartOf(event.target);
		if (!holder || !event.target.closest('svg')) return;
		const place = placeUnder(holder, event.clientX);
		if (String(place) !== holder.dataset.place) tell(holder, place);
	}));
	document.addEventListener('pointerout', event => {
		const holder = chartOf(event.target);
		if (holder && event.pointerType === 'mouse' && !holder.contains(event.relatedTarget)) tell(holder, -1);
	});
	document.addEventListener('keydown', event => {
		const holder = event.target instanceof Element && event.target.matches('.chart') ? chartOf(event.target) : null;
		if (!holder) return;
		const last = drawn.get(holder).points.length - 1;
		const now = Number(holder.dataset.place);
		const next = { ArrowLeft: now < 0 ? last : Math.max(0, now - 1), ArrowRight: Math.min(last, now + 1), Home: 0, End: last, Escape: -1 }[event.key];
		if (next === undefined || (event.key === 'Escape' && now < 0)) return;
		event.preventDefault();
		tell(holder, next);
	});

	const sizes = new ResizeObserver(entries => entries.forEach(({ target }) => {
		if (!drawn.has(target) || !target.querySelector('svg') || Math.abs(target.clientWidth - Number(target.dataset.width)) < 2 || target.clientWidth < 1) return;
		paint(target);
		tell(target, Number(target.dataset.place));
	}));

	window.FHPanelChart = Object.freeze({
		some: (names, fits) => names.map((name, at) => (at % Math.ceil(names.length / fits) === 0 ? name : '')),
		draw(holder, chart) {
			draw(holder, chart);
			sizes.observe(holder);
		},
		clear(holder, text = '') {
			drawn.delete(holder);
			sizes.unobserve(holder);
			holder.classList.remove('chart');
			['tabindex', 'role', 'aria-label', 'data-place', 'data-width'].forEach(name => holder.removeAttribute(name));
			holder.textContent = text;
		}
	});
}());
