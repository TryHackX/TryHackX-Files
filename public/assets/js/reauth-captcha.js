(function () {
	'use strict';

	var field = document.getElementById('reauthCaptchaResponse');
	if (!field) return;
	window.FHCaptcha.mount('reauthCaptcha', {
		callback: function (token) { field.value = token || ''; },
		'error-callback': function () { field.value = ''; }
	});
}());
