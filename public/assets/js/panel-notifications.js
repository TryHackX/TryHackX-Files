(function () {
    'use strict';

    const pageSize = 20;
    let currentFilter = 'all';

    const t = (key, params) => window.t(key, params);
    const api = () => window.FHApi;
    const notify = (message, type = 'info', anchor = null) => {
        if (typeof window.showNotification === 'function') {
            window.showNotification(message, type, anchor);
        } else {
            window.FHUi?.toast(message, { type, target: anchor });
        }
    };

    function emptyRow(columns, text) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = columns;
        cell.className = 'empty';
        cell.textContent = text;
        row.appendChild(cell);
        return row;
    }

    function iconElement(iconName) {
        const icon = document.createElement('i');
        const safeNames = String(iconName || '')
            .split(/\s+/)
            .filter((name) => /^fa-[a-z0-9-]+$/.test(name));
        icon.className = ['fa-solid', ...safeNames].join(' ');
        icon.setAttribute('aria-hidden', 'true');
        return icon;
    }

    function toggle(className, checked, locked) {
        const label = document.createElement('label');
        label.className = 'lang-toggle';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.className = className;
        input.checked = Boolean(checked);
        input.disabled = Boolean(locked);
        if (locked) label.title = t('notif.locked');
        label.append(input, document.createElement('span'));
        return label;
    }

    function typeCell(record) {
        const cell = document.createElement('td');
        const wrapper = document.createElement('span');
        wrapper.className = 'notif-type';
        const text = document.createElement('span');
        text.append(document.createTextNode(t(`notif.type.${record.type}`)));
        const description = document.createElement('small');
        description.textContent = t(`notif.desc.${record.type}`);
        text.appendChild(description);
        if (record.locked) {
            const note = document.createElement('small');
            note.append(iconElement('fa-lock'), document.createTextNode(` ${t('notif.locked')}`));
            text.appendChild(note);
        }
        wrapper.append(iconElement(record.icon), text);
        cell.appendChild(wrapper);
        return cell;
    }

    function unavailableCell() {
        const cell = document.createElement('td');
        const marker = document.createElement('span');
        marker.className = 'is-na';
        marker.textContent = '\u2014';
        cell.appendChild(marker);
        return cell;
    }

    function toggleCell(className, checked, locked = false) {
        const cell = document.createElement('td');
        cell.appendChild(toggle(className, checked, locked));
        return cell;
    }

    function renderPager(total, currentPage) {
        const holder = document.getElementById('notifPagination');
        if (!holder) return;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        holder.replaceChildren();
        if (totalPages <= 1) return;

        const label = document.createElement('span');
        label.textContent = t('notif.pager_label', {
            page: currentPage,
            pages: totalPages,
            total,
        });
        const previous = document.createElement('button');
        previous.type = 'button';
        previous.className = 'btn btn-sm';
        previous.disabled = currentPage <= 1;
        previous.setAttribute('aria-label', t('collection.previous_page'));
        previous.textContent = '\u2039';
        previous.addEventListener('click', () => loadNotifications(currentPage - 1));
        const next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn btn-sm';
        next.disabled = currentPage >= totalPages;
        next.setAttribute('aria-label', t('collection.next_page'));
        next.textContent = '\u203a';
        next.addEventListener('click', () => loadNotifications(currentPage + 1));
        holder.append(previous, label, next);
    }

    const notificationList = window.FHPanelLists.createList({
        key: 'notifications',
        perPage: pageSize,
        places: [['notifPageList']],
        url: (page) => api().url('notifications', { page, per_page: pageSize, filter: currentFilter }),
        rows: (data) => data.items,
        draw(data, page) {
            const badge = document.getElementById('notifUnreadBadge');
            if (badge) {
                badge.textContent = data.unread;
                badge.style.display = data.unread ? '' : 'none';
            }
            if (page === 1 && data.fresh) {
                api().post('notification_seen', {}).then((seen) => { if (seen.success) window.FHNotify?.setBadge(0); }).catch(() => {});
            }

            const holder = document.getElementById('notifPageList');
            if (data.items.length) {
                holder.replaceChildren(...data.items.map((item) => {
                    const row = window.FHNotify.itemElement(item);
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'notif-row-del';
                    remove.title = t('common.delete');
                    remove.appendChild(iconElement('fa-xmark'));
                    remove.addEventListener('click', (event) => deleteNotification(event, item.id));
                    row.appendChild(remove);
                    return row;
                }));
            } else {
                const empty = document.createElement('div');
                empty.className = 'notif-empty';
                empty.textContent = t('notif.empty');
                holder.replaceChildren(empty);
            }
            renderPager(Number(data.total) || 0, page);
        },
    });
    const loadNotifications = (page) => notificationList.load(page);

    function setNotifFilter(filter) {
        currentFilter = String(filter || 'all');
        document.querySelectorAll('#notifFilter .range-btn').forEach((button) => {
            window.FHUi.press(button, button.dataset.filter === currentFilter);
        });
        loadNotifications(1);
    }

    async function changeList(action, payload) {
        try {
            const response = await api().post(action, payload);
            if (!response.success) notify(response.error || t('common.error'), 'error');
            loadNotifications();
            return response;
        } catch (_error) {
            notify(t('common.connection_error'), 'error');
            return { success: false };
        }
    }

    function deleteNotification(event, id) {
        event?.preventDefault();
        event?.stopPropagation();
        return changeList('notification_delete', { ids: [id] });
    }

    async function markAllNotificationsRead() {
        const response = await changeList('notification_read', { all: true });
        if (response.success) window.FHNotify?.setBadge(0);
    }

    function clearNotifications() {
        window.showConfirm(t('notif.clear'), t('notif.clear_confirm'), async () => {
            const response = await changeList('notification_delete', { all: true, read_only: true });
            if (response.success && !response.deleted) notify(t('notif.clear_none'), 'info');
        });
    }

    function bindHistoryRead() {
        document.getElementById('notifPageList')?.addEventListener('click', (event) => {
            const row = event.target.closest?.('[data-id]');
            if (!row?.classList.contains('is-unread')) return;
            window.FHNotify.markUnread(row, false);
            const badge = document.getElementById('notifUnreadBadge');
            if (badge) {
                const left = Math.max(0, (Number.parseInt(badge.textContent, 10) || 0) - 1);
                badge.textContent = left;
                if (!left) badge.style.display = 'none';
            }
            api().post('notification_read', { ids: [Number(row.dataset.id)] })
                .then(() => window.FHNotify?.refreshCount())
                .catch(() => {});
        });
    }

    let actionsBound = false;
    function bindActions() {
        if (actionsBound) return;
        actionsBound = true;
        bindHistoryRead();
        document.addEventListener('click', (event) => {
            const button = event.target.closest?.('[data-notification-action]');
            if (!button) return;
            const actions = {
                filter: () => setNotifFilter(button.dataset.filter),
                readAll: () => markAllNotificationsRead(),
                clear: () => clearNotifications(),
                savePrefs: () => saveNotificationPrefs(button),
                saveDefaults: () => saveNotificationDefaults(button),
                broadcast: () => sendNotificationBroadcast(button),
            };
            actions[button.dataset.notificationAction]?.();
        });
        document.getElementById('notifBroadcastChannel')
            ?.addEventListener('change', updateBroadcastFields);
        document.getElementById('notifBroadcastFormat')
            ?.addEventListener('change', updateBroadcastFields);
        updateBroadcastFields();
    }

    function updateBroadcastFields() {
        const channel = document.getElementById('notifBroadcastChannel')?.value || 'app';
        const format = document.getElementById('notifBroadcastFormat')?.value || 'standard';
        const hasApp = channel === 'app' || channel === 'both';
        const hasEmail = channel === 'email' || channel === 'both';
        const appGroup = document.getElementById('notifBroadcastAppGroup');
        const emailFields = document.getElementById('notifBroadcastEmailFields');
        const formatGroup = document.getElementById('notifBroadcastFormatGroup');
        const formatHint = document.getElementById('notifBroadcastFormatHint');
        if (appGroup) appGroup.hidden = !hasApp;
        if (emailFields) emailFields.hidden = !hasEmail;
        if (formatGroup) formatGroup.hidden = !hasEmail;
        if (formatHint) {
            formatHint.textContent = t(format === 'html'
                ? 'notif.broadcast_html_hint'
                : 'notif.broadcast_standard_hint');
        }
    }

    async function loadNotificationPrefs() {
        const body = document.getElementById('notifPrefsBody');
        if (!body) return;
        try {
            const response = await api().get('notification_prefs');
            if (!response.success || !response.types.length) {
                body.replaceChildren(emptyRow(3, t('notif.prefs_none')));
                return;
            }
            body.replaceChildren(...response.types.map((record) => {
                const row = document.createElement('tr');
                row.dataset.type = record.type;
                row.append(
                    typeCell(record),
                    toggleCell('np-app', record.app, record.locked),
                    record.mailable ? toggleCell('np-mail', record.mail, record.locked) : unavailableCell(),
                );
                return row;
            }));
        } catch (_error) {
            body.replaceChildren(emptyRow(3, t('common.connection_error')));
        }
    }

    function loadedRows(bodyId, button) {
        const rows = document.querySelectorAll('#' + bodyId + ' tr[data-type]');
        if (!rows.length) notify(t('notif.not_loaded'), 'error', button);
        return rows;
    }

    async function saveNotificationPrefs(button = null) {
        const prefs = {};
        const rows = loadedRows('notifPrefsBody', button);
        if (!rows.length) return;
        rows.forEach((row) => {
            const mail = row.querySelector('.np-mail');
            prefs[row.dataset.type] = {
                app: Boolean(row.querySelector('.np-app')?.checked),
                mail: mail ? Boolean(mail.checked) : false,
            };
        });
        try {
            const response = await api().post('notification_prefs_save', { prefs });
            notify(
                response.success ? t('panel.ctl.saved') : (response.error || t('common.error')),
                response.success ? 'success' : 'error',
                button,
            );
        } catch (_error) {
            notify(t('common.connection_error'), 'error', button);
        }
    }

    async function loadNotificationDefaults() {
        const body = document.getElementById('notifDefaultsBody');
        if (!body) return;
        try {
            const response = await api().get('admin_notification_defaults');
            if (!response.success) throw new Error('failed');
            body.replaceChildren(...response.types.map((record) => {
                const row = document.createElement('tr');
                row.dataset.type = record.type;
                row.append(
                    typeCell(record),
                    toggleCell('nd-enabled', record.enabled),
                    toggleCell('nd-app', record.app),
                    record.mailable ? toggleCell('nd-mail', record.mail) : unavailableCell(),
                );
                return row;
            }));
        } catch (_error) {
            body.replaceChildren(emptyRow(4, t('common.connection_error')));
        }
    }

    async function saveNotificationDefaults(button = null) {
        const defaults = {};
        const rows = loadedRows('notifDefaultsBody', button);
        if (!rows.length) return;
        rows.forEach((row) => {
            const mail = row.querySelector('.nd-mail');
            defaults[row.dataset.type] = {
                enabled: Boolean(row.querySelector('.nd-enabled')?.checked),
                app: Boolean(row.querySelector('.nd-app')?.checked),
                mail: mail ? Boolean(mail.checked) : false,
            };
        });
        try {
            const response = await api().post('admin_notification_defaults_save', { defaults });
            notify(
                response.success ? t('panel.ctl.saved') : (response.error || t('common.error')),
                response.success ? 'success' : 'error',
                button,
            );
        } catch (_error) {
            notify(t('common.connection_error'), 'error', button);
        }
    }

    async function sendNotificationBroadcast(button = null) {
        const value = (id) => (document.getElementById(id)?.value || '').trim();
        const message = value('notifBroadcastText');
        const channel = value('notifBroadcastChannel') || 'app';
        const format = value('notifBroadcastFormat') || 'standard';
        const subject = value('notifBroadcastSubject');
        const emailBody = value('notifBroadcastEmailBody');
        const problem = (key) => notify(t(key), 'error', button);
        if ((channel !== 'email' && !message)
            || (channel !== 'app' && (!subject || !emailBody))) {
            problem('api.notif_bad_message');
            return;
        }
        let audience;
        try {
            audience = await api().get('admin_notification_audience');
        } catch (_error) {
            problem('common.connection_error');
            return;
        }
        if (!audience.success) {
            notify(audience.error || t('common.error'), 'error', button);
            return;
        }
        if (channel === 'email' && !audience.mail) {
            problem('notif.broadcast_nobody');
            return;
        }
        const names = [
            ...(channel === 'email' ? [] : [t('notif.broadcast_to_app', { n: audience.app })]),
            ...(channel === 'app' ? [] : [t('notif.broadcast_to_mail', { n: audience.mail })]),
        ];
        const empty = (...ids) => ids.forEach((id) => { document.getElementById(id).value = ''; });
        window.showConfirm(t('notif.broadcast_title'), t('notif.broadcast_confirm'), async () => {
            try {
                const response = await api().post('admin_notification_broadcast', {
                    message,
                    channel,
                    format,
                    subject,
                    email_body: emailBody,
                });
                if (!response.success) {
                    notify(response.error || t('common.error'), 'error', button);
                    return;
                }
                if (response.appSent) empty('notifBroadcastText');
                if (response.emailQueued) empty('notifBroadcastSubject', 'notifBroadcastEmailBody');
                notify(t('notif.broadcast_done_channels', {
                    app: response.appSent || 0,
                    mail: response.emailQueued || 0,
                }), 'success', button);
                window.FHNotify?.refreshCount();
            } catch (_error) {
                problem('common.connection_error');
            }
        }, { names, danger: false, icon: 'fa-paper-plane', confirmLabel: t('notif.broadcast_send') });
    }

    window.FHPanelNotifications = Object.freeze({ bindActions, loadNotifications, loadNotificationPrefs, loadNotificationDefaults });
}());
