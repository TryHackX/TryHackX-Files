(function () {
    'use strict';

    const bar = document.getElementById('fhAdsConsent');
    if (!bar) return;

    const KEY = 'fh_ads_consent';
    const ASK_AGAIN_AFTER = 365 * 86400000;

    window.dataLayer = window.dataLayer || [];
    function gtag() {
        window.dataLayer.push(arguments);
    }
    gtag('consent', 'default', {
        ad_storage: 'denied',
        ad_user_data: 'denied',
        ad_personalization: 'denied',
        analytics_storage: 'denied',
    });

    function answer() {
        try {
            const [value, at] = String(window.localStorage.getItem(KEY) || '').split(' ');
            if (!['granted', 'denied'].includes(value)) return '';
            if (!at) remember(value);
            return at && Date.now() - Number(at) > ASK_AGAIN_AFTER ? '' : value;
        } catch (_error) {
            return '';
        }
    }

    function remember(value) {
        try {
            window.localStorage.setItem(KEY, value + ' ' + Date.now());
        } catch (_error) {
        }
    }

    function showSlots(visible) {
        document.querySelectorAll('.ad-slot--adsense').forEach(slot => { slot.hidden = !visible; });
    }

    let loaded = false;
    function loadAds() {
        gtag('consent', 'update', { ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted' });
        showSlots(true);
        if (loaded || !bar.dataset.loaderSrc) return;
        loaded = true;
        const script = document.createElement('script');
        script.async = true;
        script.crossOrigin = 'anonymous';
        script.src = bar.dataset.loaderSrc;
        document.head.appendChild(script);
    }

    function decide(value) {
        remember(value);
        bar.hidden = true;
        if (value === 'granted') loadAds();
        else if (loaded) window.location.reload();
    }

    document.getElementById('fhAdsConsentAccept')?.addEventListener('click', () => decide('granted'));
    document.getElementById('fhAdsConsentDecline')?.addEventListener('click', () => decide('denied'));
    document.querySelector('[data-ads-consent-open]')?.addEventListener('click', () => {
        bar.hidden = false;
        document.getElementById('fhAdsConsentDecline')?.focus();
    });

    if (answer() === 'granted') {
        loadAds();
        return;
    }
    showSlots(false);
    bar.hidden = answer() === 'denied' || !bar.dataset.loaderSrc;
}());
