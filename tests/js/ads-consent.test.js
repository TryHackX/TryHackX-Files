'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

const YEAR = 365 * 86400000;

function open({ stored, loader = 'https://google.example/ads.js' } = {}) {
	const page = createPage({
		html: `<div class="ad-slot ad-slot--adsense"></div><footer><button data-ads-consent-open>Ad settings</button></footer>
			<div id="fhAdsConsent" hidden data-loader-src="${loader}"><button id="fhAdsConsentDecline">no</button><button id="fhAdsConsentAccept">yes</button></div>`,
		seedLocal: stored === undefined ? {} : { fh_ads_consent: stored }
	});
	page.location.reload = () => { page.reloads = (page.reloads || 0) + 1; };
	page.run('ads-consent.js');
	page.bar = page.byId('fhAdsConsent');
	page.google = () => page.document.head.querySelectorAll('script').filter(script => String(script.src).includes('google')).length;
	page.saved = () => String(page.window.localStorage.getItem('fh_ads_consent')).split(' ')[0];
	page.slot = () => page.$('.ad-slot--adsense').hidden;
	return page;
}

test('nothing of Google comes before the answer, and the answer holds on the next page', () => {
	const page = open();
	assert.deepEqual([page.bar.hidden, page.google(), page.slot()], [false, 0, true]);
	page.byId('fhAdsConsentAccept').click();
	assert.deepEqual([page.bar.hidden, page.google(), page.slot(), page.saved()], [true, 1, false, 'granted']);
	const next = open({ stored: page.window.localStorage.getItem('fh_ads_consent') });
	assert.deepEqual([next.bar.hidden, next.google()], [true, 1]);
});

test('a consent can be taken back: the link opens the question, and a no loads the page again without Google', () => {
	const page = open({ stored: 'granted ' + Date.now() });
	page.$('[data-ads-consent-open]').click();
	assert.deepEqual([page.bar.hidden, page.document.activeElement.id], [false, 'fhAdsConsentDecline']);
	page.byId('fhAdsConsentDecline').click();
	assert.deepEqual([page.saved(), page.reloads], ['denied', 1]);
	const next = open({ stored: page.window.localStorage.getItem('fh_ads_consent') });
	assert.deepEqual([next.bar.hidden, next.google(), next.slot()], [true, 0, true]);
	next.$('[data-ads-consent-open]').click();
	next.byId('fhAdsConsentAccept').click();
	assert.deepEqual([next.google(), next.reloads], [1, undefined]);
});

test('after a year the question comes back; an answer from before dates were kept counts from now', () => {
	assert.equal(open({ stored: 'denied ' + (Date.now() - YEAR - 1000) }).bar.hidden, false);
	assert.equal(open({ stored: 'granted ' + (Date.now() - YEAR + 60000) }).bar.hidden, true);
	const old = open({ stored: 'granted' });
	assert.equal(old.bar.hidden, true);
	assert.match(old.window.localStorage.getItem('fh_ads_consent'), /^granted \d+$/);
	assert.equal(open({ stored: 'something else' }).bar.hidden, false);
});

test('a page without an ad of Google does not ask by itself, but its link works', () => {
	const page = open({ loader: '' });
	assert.equal(page.bar.hidden, true);
	page.$('[data-ads-consent-open]').click();
	assert.equal(page.bar.hidden, false);
	page.byId('fhAdsConsentAccept').click();
	assert.deepEqual([page.google(), page.saved()], [0, 'granted']);
});
