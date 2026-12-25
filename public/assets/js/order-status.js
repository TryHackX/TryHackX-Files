(function () {
    'use strict';

    const EVERY_MS = 5000;
    const TRIES = 12;

    const notice = document.querySelector('[data-order]');
    if (!notice || !window.FHApi) return;
    const order = notice.dataset.order;
    let left = TRIES;

    function show(answer) {
        const icon = notice.querySelector('i');
        const text = notice.querySelector('span');
        if (icon) icon.className = `fa-solid ${answer.icon}`;
        if (text) text.textContent = answer.text;
        if (notice.classList.contains('alert')) {
            notice.className = `alert alert-${answer.kind}`;
        } else {
            notice.className = `premium-notice is-${answer.kind}`;
        }
    }

    async function ask() {
        left -= 1;
        try {
            const answer = await window.FHApi.poll('order_status', { order });
            if (answer && answer.success && answer.state !== 'pending') {
                delete notice.dataset.order;
                show(answer);
                return;
            }
        } catch (_error) {
            left -= 1;
        }
        if (left > 0) setTimeout(ask, EVERY_MS);
    }

    setTimeout(ask, EVERY_MS);
}());
