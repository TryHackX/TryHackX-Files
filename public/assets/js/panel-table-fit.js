(function () {
	'use strict';

	const SKIP = '.shortcuts-table';
	let needed = new WeakMap();

	const labelOf = th => Array.from(th.childNodes)
		.filter(node => !(node instanceof Element && node.matches('.sort-icon, input')))
		.map(node => node.textContent).join('').trim();

	function describe(table) {
		const headings = Array.from(table.tHead.rows[table.tHead.rows.length - 1].cells);
		const labels = headings.map(labelOf);
		const kinds = headings.map(th => th.className.split(/\s+/).filter(name => name.startsWith('col-')));
		const primary = kinds.findIndex(kind => kind.includes('col-primary'));
		const title = primary >= 0 ? primary : kinds.findIndex(kind => !kind.includes('col-select'));
		Array.from(table.tBodies).forEach(body => Array.from(body.rows).forEach(row => {
			if (row.cells.length !== headings.length) return;
			const subject = (row.cells[title].querySelector('strong') || row.cells[title]).textContent.trim();
			Array.from(row.cells).forEach((cell, index) => {
				cell.classList.add(...kinds[index]);
				cell.classList.toggle('card-title', index === title);
				cell.dataset.label = labels[index];
				const box = cell.querySelector('input[type="checkbox"]');
				if (box && labels[index] && !box.hasAttribute('aria-label')) box.setAttribute('aria-label', labels[index] + ': ' + subject);
				cell.toggleAttribute('data-blank', /^[-–—]?$/.test(cell.textContent.trim()) && !cell.querySelector('input, img, i, button'));
			});
		}));
	}

	function setRoles(table, on) {
		const roles = [[[table], 'table'], ['thead, tbody', 'rowgroup'], ['tr', 'row'], ['th', 'columnheader'], ['td', 'cell']];
		roles.forEach(([which, role]) => (typeof which === 'string' ? table.querySelectorAll(which) : which)
			.forEach(element => (on ? element.setAttribute('role', role) : element.removeAttribute('role'))));
	}

	function fit(table) {
		const box = table.closest('.table-wrap');
		const room = box ? box.clientWidth : 0;
		if (!room) return;
		let cards = room < (needed.get(table) || 0);
		if (!cards) {
			table.classList.remove('as-cards');
			const width = Math.max(table.offsetWidth, box.scrollWidth);
			cards = width > room;
			if (cards) needed.set(table, width);
		}
		table.classList.toggle('as-cards', cards);
		setRoles(table, cards);
		if (cards) window.FHPanelTabs?.reveal(table.tHead.rows[table.tHead.rows.length - 1]);
	}

	const boxes = new ResizeObserver(entries => entries.forEach(entry => entry.target.querySelectorAll('table').forEach(table => {
		if (watched.has(table)) fit(table);
	})));
	const watched = new Set();

	function refresh(root = document) {
		const inside = root.closest?.('table');
		const tables = Array.from(inside ? [inside] : root.querySelectorAll?.('table') || []).filter(table => table.closest('.table-wrap'));
		tables.forEach(table => {
			if (!table.tHead?.rows.length || table.matches(SKIP)) return;
			watched.add(table);
			boxes.observe(table.closest('.table-wrap'));
			describe(table);
			fit(table);
		});
	}

	function start() {
		needed = new WeakMap();
		refresh();
	}

	new MutationObserver(changes => {
		const touched = new Set();
		changes.forEach(change => change.addedNodes.forEach(node => {
			if (node instanceof Element) touched.add(node.closest('table') || node);
		}));
		touched.forEach(node => { if (node.isConnected) refresh(node); });
	}).observe(document.body, { childList: true, subtree: true });
	start();
	window.addEventListener('load', start);
	document.addEventListener('fh:languagechange', start);

	window.FHTableFit = Object.freeze({ refresh });
})();
