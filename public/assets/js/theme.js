(function () {
	'use strict';

	var root = document.documentElement;
	var device = window.matchMedia('(prefers-color-scheme: light)');

	function chosen() {
		return root.getAttribute('data-theme') || 'auto';
	}

	function apply() {
		var theme = chosen();
		root.classList.toggle('light', theme === 'light' || (theme === 'auto' && device.matches));
	}

	function next() {
		var now = device.matches ? 'light' : 'dark';
		var other = device.matches ? 'dark' : 'light';
		var theme = chosen() === 'auto' ? other : chosen() === other ? now : 'auto';
		root.setAttribute('data-theme', theme);
		document.cookie = 'theme=' + theme + '; path=/; max-age=31536000; SameSite=Lax';
		apply();
		return theme;
	}

	device.addEventListener('change', apply);
	apply();
	window.FHTheme = Object.freeze({ chosen: chosen, next: next, isLight: function () { return root.classList.contains('light'); } });
}());
