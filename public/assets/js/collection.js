(function () {
    'use strict';

    if (!document.getElementById('collectionBootstrap')) return;

    const config = window.FHUtil.readConfig('collectionBootstrap');

    const byId = (id) => document.getElementById(id);
    const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    let memberFields = null;
    let memberRun = 0;
    let memberModalPreviousFocus = null;
    let memberModalPreviousOverflow = '';
    let memberModalDownTarget = null;

    function memberModalFocusable(modal) {
        return Array.from(modal.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter((element) => element.offsetWidth > 0 || element.offsetHeight > 0 || element === document.activeElement);
    }

    function showError(message) {
        window.FHUi.toast(String(message || window.t('common.connection_error')), { type: 'error' });
    }

    function memberMessage(text) {
        const box = byId('collMembersMessage');
        box.textContent = String(text || '');
        box.hidden = !text;
    }

    async function fetchZipToken(passwords) {
        const run = memberRun;
        const body = { id: config.collectionId };
        if (passwords !== null) {
            body.passwords = passwords;
            body.confirm_member_passwords = true;
        }
        const response = await window.FHCaptcha.withProof((proof) => window.FHFilePasswords.send(
            'collection_zip_token',
            proof ? { ...body, captcha_proof: proof } : body,
            memberMessage,
            () => run !== memberRun
        ));
        return run === memberRun ? response : null;
    }

    function askForPasswordAgain() {
        const url = new URL(window.location.href);
        url.searchParams.set('refused', 'locked');
        window.location.assign(url.toString());
    }

    function showPasswordError(text) {
        const box = byId('collPwError');
        box.textContent = text;
        box.hidden = text === '';
    }

    function openMemberPasswords(files) {
        const modal = document.getElementById('collMembersModal');
        const list = document.getElementById('collMemberPasswordList');
        if (!modal || !list) return;
        if (!modal.classList.contains('show')) {
            memberModalPreviousFocus = document.activeElement;
            memberModalPreviousOverflow = document.body.style.overflow;
        }
        memberFields = window.FHFilePasswords.mount(list, files);
        memberMessage('');
        offerSkip(false);
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        requestAnimationFrame(() => memberFields.focus());
    }

    function offerSkip(on) {
        const button = document.getElementById('collMembersSkip');
        if (button) button.hidden = !on;
    }

    function closeMemberPasswords() {
        const modal = document.getElementById('collMembersModal');
        if (!modal?.classList.contains('show')) return;
        memberRun += 1;
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = memberModalPreviousOverflow;
        try { memberModalPreviousFocus?.focus?.(); } catch (_error) { }
        memberModalPreviousFocus = null;
    }

    async function followZip(response) {
        if (!response) return;
        const url = new URL(config.zipUrl, window.location.href);
        url.searchParams.set('dt', response.token);
        if (response.unlock) url.searchParams.set('t', response.unlock);
        if (response.member_token) url.searchParams.set('m', response.member_token);
        if (Array.isArray(response.skipped) && response.skipped.length) {
            window.FHUi.toast(window.t('collection.skipped_protected', { n: response.skipped.length }), { type: 'info' });
        }
        window.location.assign(url.toString());
        await pause(2000);
    }

    async function requestZip(passwords) {
        const say = passwords === null ? showError : memberMessage;
        try {
            const response = await fetchZipToken(passwords);
            if (!response) return;
            if (response.require_password) {
                askForPasswordAgain();
            } else if (response.require_member_passwords) {
                openMemberPasswords(response.protected || []);
            } else if (response.wrong) {
                memberFields.markWrong(response.wrong);
                memberMessage(response.error);
                offerSkip(true);
            } else if (response.success) {
                closeMemberPasswords();
                await followZip(response);
            } else {
                say(response.error || window.t('common.connection_error'));
            }
        } catch (_error) {
            say(window.t('common.connection_error'));
        }
    }

    function sendMemberPasswords(control) {
        memberMessage('');
        return window.FHUi.singleFlight('collection-members', () => requestZip(memberFields.values()), control);
    }

    function unlockCollection(event) {
        event.preventDefault();
        const input = byId('collPwInput');
        showPasswordError('');
        return window.FHUi.singleFlight('collection-unlock', async () => {
            try {
                const response = await window.FHCaptcha.withProof((proof) => window.FHApi.post('verify_collection_password', {
                    id: config.collectionId,
                    password: input.value,
                    captcha_proof: proof || undefined,
                }));
                if (!response) return;
                if (!response.success) {
                    showPasswordError(response.error || window.t('common.connection_error'));
                    input.select();
                    return;
                }
                window.location.reload();
            } catch (_error) {
                showPasswordError(window.t('common.connection_error'));
            }
        }, byId('collPwBtn'));
    }

    document.querySelectorAll('.cthumb').forEach(window.FHUtil.removeBrokenImage);

    document.querySelectorAll('[data-collection-download]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            window.FHUi.singleFlight('collection-zip', () => requestZip(null), link);
        });
    });

    const passwordForm = document.getElementById('collPwForm');
    if (passwordForm) passwordForm.addEventListener('submit', unlockCollection);

    document.querySelectorAll('[data-member-password-close]').forEach((button) => {
        button.addEventListener('click', closeMemberPasswords);
    });

    const memberModal = document.getElementById('collMembersModal');
    memberModal?.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') return;
        const focusable = memberModalFocusable(memberModal);
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.repeat || !memberModal?.classList.contains('show')) return;
        event.preventDefault();
        closeMemberPasswords();
    });
    memberModal?.addEventListener('mousedown', (event) => {
        memberModalDownTarget = event.target;
    });
    memberModal?.addEventListener('mouseup', (event) => {
        if (event.target === memberModal && memberModalDownTarget === memberModal) closeMemberPasswords();
        memberModalDownTarget = null;
    });

    byId('collMembersForm')?.addEventListener('submit', (event) => {
        event.preventDefault();
        sendMemberPasswords(event.submitter || null);
    });
    byId('collMembersSkip')?.addEventListener('click', (event) => {
        memberFields.dropWrong();
        offerSkip(false);
        sendMemberPasswords(event.currentTarget);
    });

    window.FHUtil.forgetParam('refused');
}());
