'use strict';

(function () {
	var link = document.getElementById('checkoutContinue');
	if (link && link.href) {
		window.location.replace(link.href);
	}
}());
