(function () {
    'use strict';

    if (!document.getElementById('downloadBootstrap')) return;

    const config = window.FHUtil.readConfig('downloadBootstrap');

    const byId = (id) => document.getElementById(id);
    const showToast = (message, type = 'error') => window.FHUi.toast(String(message || ''), { type });
    let filePassword = '';
    let passwordPromptMode = 'download';

    async function copyFrom(button, text) {
        if (await window.FHUtil.copyText(text)) {
            window.FHUi.toast(window.t('common.copied'), { type: 'copy', target: button });
        } else {
            showToast(window.t('download.copy_failed'));
        }
    }

    function initializeEmbedCodes() {
        const codes = config.embedCodes || {};
        const targets = {
            direct: 'embDirect',
            bbcode: 'embBb',
            html: 'embHtml',
            markdown: 'embMd',
        };
        Object.entries(targets).forEach(([key, id]) => {
            const element = byId(id);
            if (element) element.textContent = codes[key] || '';
        });
    }

    function toggleEmbed() {
        const section = byId('embedSection');
        const button = byId('embedToggleBtn');
        if (!section) return;
        const willOpen = section.hidden;
        section.hidden = !willOpen;
        if (button) button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    }

    function hidePasswordPrompt() {
        byId('pwPromptOverlay')?.classList.remove('show');
    }

    function showPasswordPrompt(mode, showError) {
        passwordPromptMode = mode || 'download';
        const overlay = byId('pwPromptOverlay');
        const input = byId('pwPromptInput');
        const error = byId('pwPromptError');
        if (!overlay || !input || !error) return;

        if (showError && overlay.classList.contains('show')) {
            error.style.display = 'block';
            input.focus();
            input.select();
            const box = overlay.querySelector('.captcha-box');
            if (box) {
                box.classList.remove('shake');
                void box.offsetWidth;
                box.classList.add('shake');
            }
            return;
        }

        error.style.display = showError ? 'block' : 'none';
        input.value = '';
        overlay.classList.add('show');
        window.setTimeout(() => input.focus(), 100);
    }

    function submitPasswordPrompt() {
        const password = byId('pwPromptInput')?.value || '';
        if (passwordPromptMode === 'preview') {
            unlockPreview(password);
        } else {
            filePassword = password;
            doDownload();
        }
    }

    // One request at a time: a double click must not use up two links.
    function doDownload() {
        return window.FHUi.singleFlight('download-token', doDownloadNow, document.querySelector('[data-download-action="download"]'));
    }

    async function doDownloadNow() {
        const password = filePassword;
        try {
            const result = await window.FHCaptcha.withProof((proof) => window.FHApi.post('get_download_token', {
                id: config.fileId,
                captcha_proof: proof || undefined,
                pw: password || undefined,
            }));
            if (!result) return;
            if (result.success && result.token) {
                hidePasswordPrompt();
                revealName(result.name);
                window.location.assign(`${config.downloadUrl}${encodeURIComponent(result.token)}`);
                refreshDownloadCount();
            } else if (result.require_password) {
                filePassword = '';
                showPasswordPrompt('download', Boolean(result.wrong_password));
            } else {
                filePassword = '';
                showToast(result.error || window.t('download.link_conn_error'));
            }
        } catch (_error) {
            showToast(window.t('download.link_conn_error'));
        }
    }

    function revealName(name) {
        const heading = byId('fileName');
        if (!name || !heading) return;
        const hidden = heading.textContent;
        heading.textContent = name;
        document.title = document.title.replace(hidden, name);
        const report = byId('reportTitle');
        if (report) report.value = name;
    }

    async function unlockPreview(password) {
        try {
            const result = await window.FHCaptcha.withProof((proof) => window.FHApi.post('preview_auth', {
                id: config.fileId,
                pw: password,
                captcha_proof: proof || undefined,
            }));
            if (!result) return;
            if (result.success) {
                hidePasswordPrompt();
                revealName(result.name);
                if (result.preview === false) {
                    renderPreviewWithheld();
                } else {
                    renderPreview();
                }
            } else if (result.require_password) {
                showPasswordPrompt('preview', true);
            } else {
                showToast(result.error || window.t('download.unlock_failed'));
            }
        } catch (_error) {
            showToast(window.t('common.connection_error'));
        }
    }

    function renderPreviewWithheld() {
        const slot = byId('previewSlot');
        if (!slot) return;
        const note = document.createElement('p');
        note.className = 'preview-withheld';
        note.textContent = window.t('download.preview_withheld');
        slot.replaceChildren(note);
        const locked = byId('previewLocked');
        if (locked) locked.hidden = true;
    }

    const PERMIT_KEPT_MS = 20 * 60 * 1000;

    async function previewStatus(address) {
        try {
            return (await fetch(address, { headers: { Range: 'bytes=0-0' }, cache: 'no-store' })).status;
        } catch (_error) {
            return 0;
        }
    }

    function keepPlaying(player) {
        let position = 0;
        let tries = 0;
        let waiting = false;
        let restoring = false;
        let resume = false;
        let asked = Date.now();
        const remember = () => {
            if (waiting || restoring) return;
            if (player.currentTime > position + 1) tries = 0;
            position = player.currentTime;
            if (Date.now() - asked < PERMIT_KEPT_MS) return;
            asked = Date.now();
            previewStatus(player.querySelector('source').src);
        };
        const load = () => {
            waiting = false;
            restoring = true;
            player.load();
        };
        const giveUp = (key) => {
            const note = document.createElement('div');
            note.className = 'preview-withheld';
            const text = document.createElement('p');
            text.textContent = window.t(key);
            const again = document.createElement('button');
            again.type = 'button';
            again.className = 'btn';
            again.textContent = window.t('download.player_again');
            again.addEventListener('click', () => {
                note.remove();
                tries = 0;
                resume = true;
                load();
            });
            note.append(text, again);
            player.after(note);
        };
        player.addEventListener('timeupdate', remember);
        player.addEventListener('seeking', remember);
        player.addEventListener('loadedmetadata', () => {
            if (!restoring) return;
            restoring = false;
            if (position > 0) player.currentTime = position;
            if (resume) Promise.resolve(player.play()).catch(() => {});
        });
        player.addEventListener('error', async () => {
            if (waiting) return;
            waiting = true;
            if (!restoring) resume = !player.paused;
            const status = await previewStatus(player.querySelector('source').src);
            const busy = [0, 429, 503].includes(status);
            tries += 1;
            if (status === 403) giveUp('download.preview_withheld');
            else if ([404, 410].includes(status)) giveUp('download.err_gone');
            else if (tries > (busy || position > 0 ? 5 : 1)) giveUp(busy ? 'download.player_busy' : 'download.player_failed');
            else window.setTimeout(load, 3000);
        }, true);
    }

    function decodeText(bytes) {
        if (bytes[0] === 0xff && bytes[1] === 0xfe) return new TextDecoder('utf-16le').decode(bytes);
        if (bytes[0] === 0xfe && bytes[1] === 0xff) return new TextDecoder('utf-16be').decode(bytes);
        if (bytes.includes(0)) return null;
        try {
            return new TextDecoder('utf-8', { fatal: true }).decode(bytes, { stream: true });
        } catch (_error) {
            const language = document.documentElement.lang;
            return new TextDecoder({ es: 'windows-1252', zh: 'gb18030' }[language] || 'windows-1250').decode(bytes);
        }
    }

    async function renderText(slot, address) {
        const { node } = window.FHUi;
        const { msg } = window.FHLang;
        const say = (key) => slot.replaceChildren(node('p', 'preview-withheld', msg(key)));
        if (!config.size) return say('download.text_empty');
        let text = null;
        try {
            const answer = await fetch(address, { headers: { Range: `bytes=0-${config.textBytes - 1}` }, cache: 'no-store' });
            if (!answer.ok) return say({ 403: 'download.preview_withheld', 404: 'download.err_gone', 410: 'download.err_gone' }[answer.status] || 'download.player_busy');
            text = decodeText(new Uint8Array(await answer.arrayBuffer()));
        } catch (_error) {
            return say('common.connection_error');
        }
        if (text === null) return say('download.preview_unavailable');
        const box = node('pre', 'preview-text');
        box.textContent = text;
        box.tabIndex = 0;
        box.setAttribute('role', 'region');
        window.FHLang.setLabel(box, msg('download.preview_alt'));
        const whole = config.size <= config.textBytes;
        const copy = node('button', 'btn btn-copy', msg(whole ? 'download.text_copy' : 'download.text_copy_part'));
        copy.type = 'button';
        copy.addEventListener('click', () => copyFrom(copy, text));
        const bar = node('div', 'preview-text-bar');
        if (!whole) bar.append(node('span', '', msg('download.text_part', { shown: window.FHUtil.formatSize(config.textBytes), size: window.FHUtil.formatSize(config.size) })));
        bar.append(copy);
        return slot.replaceChildren(box, bar);
    }

    function renderPreview() {
        const slot = byId('previewSlot');
        if (!slot) return;
        const url = new URL(config.previewUrl, window.location.href);
        url.searchParams.set('t', String(Date.now()));
        const sourceUrl = url.toString();
        const locked = byId('previewLocked');
        if (locked) locked.hidden = true;
        if (slot.dataset.type === 'text') {
            renderText(slot, sourceUrl);
            return;
        }
        let element = null;

        if (slot.dataset.type === 'image') {
            element = document.createElement('img');
            element.src = sourceUrl;
            element.alt = window.t('download.preview_alt');
        } else if (slot.dataset.type === 'video') {
            element = document.createElement('video');
            element.controls = true;
            element.poster = config.thumbnailUrl;
            const source = document.createElement('source');
            source.src = sourceUrl;
            source.type = slot.dataset.mime || '';
            element.appendChild(source);
        } else if (slot.dataset.type === 'audio') {
            element = document.createElement('audio');
            element.controls = true;
            const source = document.createElement('source');
            source.src = sourceUrl;
            source.type = slot.dataset.mime || '';
            element.appendChild(source);
        } else if (slot.dataset.type === 'pdf') {
            element = document.createElement('iframe');
            element.title = byId('fileName').textContent;
            element.src = sourceUrl;
        }

        slot.replaceChildren(...(element ? [element] : []));
        if (element && ['VIDEO', 'AUDIO'].includes(element.tagName)) keepPlaying(element);
    }

    function refreshDownloadCount() {
        window.setTimeout(async () => {
            try {
                const result = await window.FHApi.get('info', { id: config.fileId });
                const element = byId('downloadCount');
                if (!result.success || !result.data || !element) return;
                const current = Number.parseInt(element.textContent, 10) || 0;
                if (result.data.downloads > current) {
                    element.textContent = result.data.downloads;
                }
            } catch (_error) {
            }
        }, 1500);
    }

    function showDeleteResult(text, done) {
        const box = byId('deleteResult');
        box.className = `delete-result ${done ? 'success' : 'error'}`;
        box.textContent = text;
    }

    async function deleteFile(event) {
        event.preventDefault();
        const token = byId('deleteToken').value.trim();
        if (!token) {
            showDeleteResult(window.t('download.del_need_token'), false);
            return;
        }
        await window.FHUi.singleFlight('download-delete', async () => {
            try {
                const result = await window.FHCaptcha.withProof((proof) => {
                    const form = new FormData();
                    form.append('id', config.fileId);
                    form.append('token', token);
                    if (proof) form.append('captcha_proof', proof);
                    return window.FHApi.postForm('delete', form);
                });
                if (!result) return;
                if (result.success) {
                    showDeleteResult(window.t('download.del_ok'), true);
                    window.setTimeout(() => window.location.assign(config.homeUrl), 2000);
                } else {
                    showDeleteResult(result.error || window.t('download.del_bad_token'), false);
                }
            } catch (_error) {
                showDeleteResult(window.t('common.connection_error'), false);
            }
        }, event.submitter || null);
    }

    function openReportModal() {
        const modal = byId('reportModal');
        if (!modal) return;
        modal.classList.add('show');
        const linkInput = modal.querySelector('input[name="report_link"]');
        if (linkInput) linkInput.value = window.location.href;
    }

    function closeReportModal() {
        byId('reportModal')?.classList.remove('show');
        byId('reportForm')?.reset();
        const message = byId('reportMessage');
        if (message) message.style.display = 'none';
    }

    function submitReport(event) {
        event.preventDefault();
        return window.FHUi.singleFlight('download-report', sendReport, event.submitter || null);
    }

    async function sendReport() {
        const form = byId('reportForm');
        const message = byId('reportMessage');
        if (!form || !message) return;
        const fields = new FormData(form);
        const payload = {
            file_id: config.fileId,
            name: fields.get('reporter_name') || '',
            email: fields.get('reporter_email') || '',
            entity: fields.get('reporter_entity') || '',
            org: fields.get('reporter_org') || '',
            title: fields.get('report_title') || '',
            link: fields.get('report_link') || '',
            info: fields.get('additional_info') || '',
        };

        try {
            const result = await window.FHCaptcha.withProof(
                (proof) => window.FHApi.post('report_file', { ...payload, captcha_proof: proof })
            );
            if (!result) return;
            if (result.success) {
                message.className = 'report-message success';
                message.textContent = window.t('report.sent');
                message.style.display = 'block';
                form.reset();
                window.setTimeout(closeReportModal, 3000);
                return;
            }

            const errorText = result.error || window.t('report.generic_error');
            message.className = result.error_kind === 'validation'
                ? 'report-message warning'
                : 'report-message error';
            message.textContent = errorText;
            message.style.display = 'block';
        } catch (_error) {
            message.className = 'report-message error';
            message.textContent = window.t('common.connection_error');
            message.style.display = 'block';
        }
    }

    function bindBackdropDismissal(modal, close) {
        if (!modal) return;
        let downTarget = null;
        modal.addEventListener('mousedown', (event) => {
            downTarget = event.target;
        });
        modal.addEventListener('mouseup', (event) => {
            if (event.target === modal && downTarget === modal) close();
            downTarget = null;
        });
    }

    document.addEventListener('click', (event) => {
        const actionButton = event.target.closest?.('[data-download-action]');
        if (actionButton) {
            const actions = {
                'open-report': openReportModal,
                download: doDownload,
                'copy-link': (button) => copyFrom(button, window.location.href),
                'toggle-embed': toggleEmbed,
                'unlock-preview': () => showPasswordPrompt('preview', false),
                'close-report': closeReportModal,
                'close-password': hidePasswordPrompt,
            };
            const action = actions[actionButton.dataset.downloadAction];
            if (action) {
                event.preventDefault();
                action(actionButton);
            }
        }

        const embedButton = event.target.closest?.('[data-embed-key]');
        if (embedButton) {
            event.preventDefault();
            copyFrom(embedButton, (config.embedCodes || {})[embedButton.dataset.embedKey] || '');
        }
    });

    byId('reportForm')?.addEventListener('submit', submitReport);
    byId('deleteForm')?.addEventListener('submit', deleteFile);
    byId('pwPromptForm')?.addEventListener('submit', (event) => {
        event.preventDefault();
        submitPasswordPrompt();
    });
    bindBackdropDismissal(byId('reportModal'), closeReportModal);
    bindBackdropDismissal(byId('pwPromptOverlay'), hidePasswordPrompt);
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (byId('reportModal')?.classList.contains('show')) closeReportModal();
        hidePasswordPrompt();
    });

    document.querySelectorAll('img[data-thumb-fallback]').forEach(window.FHUtil.removeBrokenImage);
    document.querySelectorAll('.preview video, .preview audio').forEach(keepPlaying);

    if (byId('previewSlot')?.hasAttribute('data-open')) renderPreview();

    window.FHUtil.forgetParam('refused');
    initializeEmbedCodes();
}());
