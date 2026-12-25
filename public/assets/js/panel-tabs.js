(function () {
	'use strict';

	const ROWS = '.tabs, .sub-tabs, .as-cards > thead > tr';

	function markEdges(row) {
		const rest = row.scrollWidth - row.clientWidth - row.scrollLeft;
		const more = [row.scrollLeft > 2 && 'left', rest > 2 && 'right'].filter(Boolean);
		if (!more.length || row.scrollWidth <= row.clientWidth + 2) delete row.dataset.more;
		else row.dataset.more = more.length > 1 ? 'both' : more[0];
	}

	function reveal(row) {
		const active = row.querySelector('.tab.active, .sub-tab.active');
		if (active && row.scrollWidth > row.clientWidth) {
			const left = active.getBoundingClientRect().left - row.getBoundingClientRect().left + row.scrollLeft;
			row.scrollLeft = Math.max(0, left - (row.clientWidth - active.offsetWidth) / 2);
		}
		markEdges(row);
	}

	const revealAll = () => document.querySelectorAll(ROWS).forEach(reveal);

	document.addEventListener('scroll', event => {
		if (event.target instanceof Element && event.target.matches(ROWS)) markEdges(event.target);
	}, { capture: true, passive: true });
	window.addEventListener('resize', () => document.querySelectorAll(ROWS).forEach(markEdges));
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', revealAll);
	else revealAll();
	window.addEventListener('load', revealAll);

	window.FHPanelTabs = Object.freeze({ reveal });
})();
