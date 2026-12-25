(function () {
    'use strict';

    const forms = Array.from(document.querySelectorAll('form.plan-checkout-form'));
    const applyButton = document.getElementById('promoApply');
    const input = document.getElementById('promoInput');
    const status = document.getElementById('promoStatus');
    const bootstrap = document.getElementById('premiumBootstrap');

    let messages = {};
    try {
        messages = JSON.parse((bootstrap && bootstrap.dataset.messages) || '{}');
    } catch (_error) {
        messages = {};
    }

    let accepted = '';

    function typedCode() {
        return input ? input.value.trim().toUpperCase() : '';
    }

    function say(text, colour) {
        if (!status) return;
        status.style.color = colour;
        status.textContent = text || '';
    }

    function attach(code, prices) {
        accepted = code;
        forms.forEach((form) => {
            const base = form.getAttribute('action').replace(/&code=[^&]*/, '');
            const applies = code !== '' && Object.prototype.hasOwnProperty.call(prices, form.dataset.planId);
            form.setAttribute('action', applies ? `${base}&code=${encodeURIComponent(code)}` : base);
        });
        document.querySelectorAll('[data-plan-price]').forEach((box) => {
            const price = prices[box.dataset.planPrice];
            const old = box.querySelector('strong');
            let fresh = box.querySelector('.plan-price-new');
            if (!old) return;
            if (!price) {
                if (fresh) fresh.remove();
                box.classList.remove('is-reduced');
                return;
            }
            if (!fresh) {
                fresh = document.createElement('strong');
                fresh.className = 'plan-price-new';
                old.after(fresh);
            }
            fresh.textContent = price;
            box.classList.add('is-reduced');
        });
    }

    async function checkPromoCode() {
        const code = typedCode();
        if (!code) {
            attach('', {});
            say('', '');
            return true;
        }
        let answer;
        try {
            answer = await window.FHApi.get('promo_check', { code });
        } catch (_error) {
            answer = null;
        }
        if (typedCode() !== code) return false;
        if (!answer || !answer.success) {
            attach('', {});
            say(messages.connectionError, 'var(--danger)');
            return false;
        }
        if (!answer.valid) {
            attach('', {});
            say(answer.busy ? messages.busy : messages.invalid, 'var(--danger)');
            return false;
        }
        attach(answer.code, answer.prices || {});
        const template = answer.scope === 'plan' ? (messages.validPlan || messages.valid) : messages.valid;
        say(String(template || '')
            .replace(':pct', answer.percentOff)
            .replace(':plan', answer.planName || ''), 'var(--success)');
        return true;
    }

    function lock(form, locked) {
        form.dataset.sent = locked ? '1' : '';
        form.querySelectorAll('button[type="submit"]').forEach((button) => { button.disabled = locked; });
    }

    forms.forEach((form) => {
        form.addEventListener('submit', async (event) => {
            if (form.dataset.sent === '1') {
                event.preventDefault();
                return;
            }
            if (typedCode() === accepted) {
                lock(form, true);
                return;
            }
            event.preventDefault();
            lock(form, true);
            if (await checkPromoCode()) {
                form.submit();
                return;
            }
            lock(form, false);
            input.focus();
        });
    });
    window.addEventListener('pageshow', () => forms.forEach((form) => lock(form, false)));

    if (applyButton && input) {
        applyButton.addEventListener('click', checkPromoCode);
        input.addEventListener('input', () => {
            if (accepted !== '' && typedCode() !== accepted) {
                attach('', {});
                say('', '');
            }
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                checkPromoCode();
            }
        });
    }
}());
