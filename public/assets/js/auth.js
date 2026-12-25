'use strict';

    const authBootstrap = document.getElementById('authBootstrap');
    const authApiUrl = authBootstrap ? authBootstrap.dataset.api : '/api.php';
    let currentUser = JSON.parse(
        authBootstrap && authBootstrap.dataset.user ? authBootstrap.dataset.user : 'null'
    );

    let appConfig = {
        registration_enabled: true,
        recaptcha_enabled: false,
        recaptcha_site_key: '',
        recaptcha_on_login: false,
        recaptcha_register_always: false,
        input_limits: { username_min: 3, username_max: 32, email_max: 254, password_min: 8, password_max: 72 }
    };

    function clearAuthNode(node) {
        if (node) node.replaceChildren();
    }

    function authTextElement(tag, text, className) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = String(text);
        return element;
    }

    function renderResendButton(container) {
        clearAuthNode(container);
        const button = authTextElement('button', t('js.resend_button'), 'btn btn-resend');
        button.type = 'button';
        button.addEventListener('click', () => requestResendVerification(button));
        container.appendChild(button);
    }

    function renderResendCountdown(container, remaining) {
        clearAuthNode(container);
        const label = authTextElement('span', t('js.resend_available_in') + ' ');
        label.style.color = 'var(--text-muted)';
        label.style.fontSize = '0.9em';
        const countdown = authTextElement('span', formatDuration(remaining), 'mono');
        countdown.id = 'resendCountdown';
        countdown.setAttribute('aria-live', 'off');
        label.appendChild(countdown);
        container.appendChild(label);
    }

    function bindAuthEvents() {
        const modal = document.getElementById('authModal');
        if (!modal || modal.dataset.authBound === '1') return;
        modal.dataset.authBound = '1';
        modal.addEventListener('click', event => {
            const trigger = event.target.closest('[data-auth-action], [data-auth-tab]');
            if (!trigger || !modal.contains(trigger)) return;
            event.preventDefault();
            if (trigger.dataset.authTab) {
                showAuthTab(trigger.dataset.authTab);
                return;
            }
            switch (trigger.dataset.authAction) {
                case 'close': hideAuthModal(); break;
                case 'recovery': showRecoveryForm(); break;
                case 'cancel-2fa': cancel2faLogin(); break;
                case 'logout': handleLogout(); break;
            }
        });
        const submitHandlers = {
            loginForm: handleLogin,
            twofaForm: handle2faLogin,
            registerForm: handleRegister,
            recoveryForm: handleRecovery,
            resetForm: handleResetPassword
        };
        Object.keys(submitHandlers).forEach(id => {
            const form = document.getElementById(id);
            if (form) form.addEventListener('submit', submitHandlers[id]);
        });
    }

    function showAuthModal() {
        document.getElementById('authModal').classList.add('show');
        updateAuthUI();
        if (currentUser) {
            fetchUserStats();
        }
        fetchConfig();
    }

    function hideAuthModal() {
        document.getElementById('authModal').classList.remove('show');
        clearAuthMessage();
        if (guestView) {
            guestView = false;
            updateAuthUI();
        }
    }

    let guestView = false;

    function showGuestForm(id) {
        guestView = true;
        showAuthModal();
        showForm(id);
    }

    function showForm(id) {
        document.querySelectorAll('.auth-form').forEach(form => form.classList.toggle('active', form.id === id));
        const tabs = Array.from(document.querySelectorAll('.auth-tab'));
        const chosen = tabs.find(tab => tab.dataset.authTab + 'Form' === id);
        tabs.forEach(tab => {
            tab.classList.toggle('active', tab === chosen);
            tab.setAttribute('aria-selected', String(tab === chosen));
            tab.tabIndex = tab === (chosen || tabs[0]) ? 0 : -1;
        });
    }

    function clearAuthMessage() {
        const msg = document.getElementById('authMessage');
        if (msg) {
            msg.style.display = 'none';
            msg.textContent = '';
            msg.className = 'auth-message';
        }
    }

    function showAuthTab(tab) {
        if (tab === 'login') {
            showForm('loginForm');
            if (appConfig.recaptcha_enabled && appConfig.recaptcha_on_login && appConfig.login_captcha_required) {
                initLoginCaptcha();
            }
            return;
        }
        if (!appConfig.registration_enabled) {
            refuseRegistration();
            return;
        }
        if (!document.getElementById('registerForm')) {
            showAuthTab('login');
            return;
        }
        showForm('registerForm');
        if (appConfig.recaptcha_register_always && appConfig.recaptcha_enabled) {
            initRegisterCaptcha();
        }
    }

    function showRecoveryForm() {
        showForm('recoveryForm');
        clearAuthMessage();
    }

    let configReady = null;

    function fetchConfig() {
        configReady = configReady || loadConfig().catch(error => {
            console.error('Failed to load config', error);
            configReady = null;
        });
        return configReady;
    }

    async function loadConfig() {
        appConfig = { ...appConfig, ...await FHApi.get('config') };
        applyConfiguredInputLimits();

        const onScreen = id => document.getElementById(id)?.classList.contains('active');
        const regTab = document.querySelectorAll('.auth-tab')[1];
        if (!appConfig.registration_enabled) {
            if (regTab) regTab.style.display = 'none';
            if (onScreen('registerForm')) refuseRegistration();
        } else if (appConfig.recaptcha_register_always && appConfig.recaptcha_enabled && onScreen('registerForm')) {
            initRegisterCaptcha();
        }
        if (onScreen('loginForm')) initLoginCaptcha();
    }

    function refuseRegistration() {
        showAuthTab('login');
        showAuthMessage(t('js.reg_disabled'), 'error');
    }

    function updateAuthUI() {
        const guest = document.getElementById('authGuest');
        const user = document.getElementById('authUser');

        const tabs = document.querySelector('.auth-tabs');
        if (tabs) tabs.style.display = currentUser && guestView ? 'none' : '';

        if (currentUser && !guestView) {
            if (guest) guest.style.display = 'none';
            if (user) user.style.display = 'block';

            const initialEl = document.getElementById('userInitial');
            if (initialEl) initialEl.textContent = currentUser.username.charAt(0).toUpperCase();

            const nameEl = document.getElementById('userName');
            if (nameEl) nameEl.textContent = currentUser.username;

            const roleEl = document.getElementById('userRole');
            if (roleEl) roleEl.textContent = currentUser.is_admin ? t('auth.role_admin') : t('auth.role_user');

            const loginPrompt = document.getElementById('loginPrompt');
            if (loginPrompt) loginPrompt.style.display = 'none';
        } else {
            if (guest) guest.style.display = 'block';
            if (user) user.style.display = 'none';

            const loginPrompt = document.getElementById('loginPrompt');
            if (loginPrompt) loginPrompt.style.display = currentUser ? 'none' : 'block';
        }

        if (typeof updateLimits === 'function') {
            updateLimits(currentUser);
        }
    }

    async function fetchUserStats() {
        const statsRow = document.getElementById('userStats');
        if (!statsRow) return;

        try {
            const data = await FHApi.get('user_stats');
            if (data.success && data.stats) {
                if (document.getElementById('statFiles')) document.getElementById('statFiles').textContent = data.stats.files_count;
                if (document.getElementById('statSize')) document.getElementById('statSize').textContent = window.FHUtil.formatSize(data.stats.total_size);
                if (document.getElementById('statDownloads')) document.getElementById('statDownloads').textContent = data.stats.total_downloads;
                statsRow.style.display = '';
            }
        } catch (e) {
            console.error('Error fetching stats:', e);
        }
    }

    let loginCaptcha = null;
    let registerCaptcha = null;

    async function handleLogin(e) {
        e.preventDefault();
        const form = e.target;
        const btn = document.getElementById('loginBtn');
        const username = form.username.value;
        const password = form.password.value;
        const originalText = btn.textContent;

        btn.disabled = true;
        btn.textContent = t('js.logging_in');

        try {
            const rememberField = document.getElementById('loginRemember');
            const remember = Number.parseInt(rememberField?.value ?? '0', 10);

            const data = await FHApi.post('user_login', {
                username,
                password,
                remember: Number.isFinite(remember) ? remember : 0,
                captcha_response: loginCaptcha ? await loginCaptcha.fresh() : '',
                upload_token: window.FHUploadSession ? window.FHUploadSession.current() : ''
            });

            if (data.require_2fa) {
                show2faLoginForm();
                return;
            }

            if (data.success) {
                finishSignIn(data);
            } else {
                showAuthMessage(data.error || t('auth.login_error'), 'error');

                if (data.require_captcha) initLoginCaptcha(true);

                if (data.inactive) {
                    const msgDiv = document.getElementById('authMessage');
                    const resendDiv = document.createElement('div');
                    resendDiv.className = 'resend-activation-container';

                    const now = data.server_time || Math.floor(Date.now() / 1000);
                    const last = data.last_activation_sent || 0;
                    const cd = (data.cooldown_minutes || 30) * 60;
                    const diff = now - last;
                    const remaining = cd - diff;

                    if (remaining > 0) {
                        renderResendCountdown(resendDiv, remaining);
                        startResendCountdown(remaining, resendDiv);
                    } else {
                        renderResendButton(resendDiv);
                    }
                    msgDiv.appendChild(resendDiv);
                }
            }

        } catch (err) {
            showAuthMessage(t('common.connection_error'), 'error');
            console.error(err);
        } finally {
            if (loginCaptcha) loginCaptcha.reset();
            btn.disabled = false;
            btn.textContent = originalText;
        }
    }

    let panelTarget = '';

    function readPanelTarget(next) {
        const wanted = new URLSearchParams();
        new URLSearchParams(next || '').forEach((value, name) => {
            if (['tab', 'stab', 'mstab', 'astab'].includes(name) && /^[a-z_]{1,32}$/.test(value)) wanted.set(name, value);
        });
        return wanted.toString() ? authApiUrl.replace(/\/api\.php$/, '') + '/panel.php?' + wanted : '';
    }

    function finishSignIn(data) {
        adoptUploadToken(data);
        adoptAccount(data);
        updateAuthUI();
        showAuthMessage(data.notice || t('auth.login_success'), 'success');
        if (panelTarget) {
            window.location.href = panelTarget;
            return;
        }
        fetchUserStats();
    }

    function show2faLoginForm() {
        showForm('twofaForm');
        const msg = document.getElementById('authMessage');
        if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
        const input = document.getElementById('twofaLoginCode');
        if (input) { input.value = ''; setTimeout(() => input.focus(), 80); }
    }

    function cancel2faLogin() {
        showForm('loginForm');
        const msg = document.getElementById('authMessage');
        if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
    }

    async function handle2faLogin(e) {
        e.preventDefault();
        const btn = document.getElementById('twofaLoginBtn');
        const originalText = btn.textContent;
        btn.disabled = true;
        btn.textContent = t('auth.verifying');

        try {
            const data = await FHApi.post('user_2fa_login', { code: document.getElementById('twofaLoginCode').value.trim() });

            if (data.success) {
                cancel2faLogin();
                finishSignIn(data);
            } else {
                if (!data.require_2fa) cancel2faLogin();
                showAuthMessage(data.error || t('auth.2fa_bad_code'), 'error');
                const input = document.getElementById('twofaLoginCode');
                if (input) { input.value = ''; input.focus(); }
            }
        } catch (err) {
            showAuthMessage(t('common.connection_error'), 'error');
            console.error(err);
        } finally {
            btn.disabled = false;
            btn.textContent = originalText;
        }
    }

    function requestResendVerification(btn) {
        if (!btn) return;
        const container = btn.closest('.resend-activation-container');
        if (!container) return;

        clearAuthNode(container);
        const prompt = authTextElement(
            'div',
            t('js.resend_confirm'),
            'resend-confirm-prompt'
        );
        const actions = document.createElement('div');
        actions.className = 'resend-confirm-actions';
        const confirm = authTextElement('button', t('js.resend_yes'), 'btn btn-sm btn-primary');
        confirm.type = 'button';
        confirm.addEventListener('click', () => executeResendVerification(container));
        const cancel = authTextElement('button', t('js.resend_no'), 'btn btn-sm');
        cancel.type = 'button';
        cancel.addEventListener('click', () => cancelResendVerification(cancel));
        actions.append(confirm, cancel);
        container.append(prompt, actions);
    }

	function applyConfiguredInputLimits() {
		const limits = appConfig.input_limits || {};
		const assignments = [
			['regUsername', 'minLength', limits.username_min],
			['regUsername', 'maxLength', limits.username_max],
			['regEmail', 'maxLength', limits.email_max],
			['regPassword', 'minLength', limits.password_min],
			['regPassword', 'maxLength', limits.password_max],
			['regPassword2', 'maxLength', limits.password_max],
			['resetPass', 'minLength', limits.password_min],
			['resetPass', 'maxLength', limits.password_max],
			['resetPass2', 'maxLength', limits.password_max],
			['recoveryInput', 'maxLength', Math.max(Number(limits.username_max) || 0, Number(limits.email_max) || 0)]
		];
		assignments.forEach(([id, property, value]) => {
			const input = document.getElementById(id);
			if (input && Number(value) > 0) input[property] = Number(value);
		});
		const requirement = document.getElementById('regReqLen');
		if (requirement) requirement.firstChild.textContent = t('pwd.req_len_configured', { min: limits.password_min || 8 });
	}

    function cancelResendVerification(btn) {
        const container = btn.closest('.resend-activation-container');
        if (!container) return;

        renderResendButton(container);
    }

    async function executeResendVerification(container) {
        clearAuthNode(container);
        container.appendChild(authTextElement('div', t('js.sending'), 'mono resend-status'));

        try {
            const data = await FHApi.post('resend_verification', {});
            if (data.success) {
                showAuthMessage(data.message, 'success');
                clearAuthNode(container);
                container.appendChild(
                    authTextElement('div', t('js.resend_sent'), 'resend-status success')
                );
            } else {
                showAuthMessage(data.error || t('js.generic_error'), 'error');
                setTimeout(() => {
                    renderResendButton(container);
                }, 2000);
            }
        } catch (e) {
            showAuthMessage(t('common.connection_error'), 'error');
            setTimeout(() => {
                renderResendButton(container);
            }, 2000);
        }
    }

    function initLoginCaptcha(demanded = false) {
        if (!demanded
            && (!appConfig.recaptcha_enabled || !appConfig.recaptcha_on_login || !appConfig.login_captcha_required)) {
            return;
        }

        document.getElementById('recaptchaContainer').style.display = 'flex';
        loginCaptcha = loginCaptcha || FHCaptcha.mount('authCaptchaWidget');
    }

    function initRegisterCaptcha() {
        const container = document.getElementById('recaptchaRegisterContainer');
        if (!container) return;

        container.style.display = 'flex';
        registerCaptcha = registerCaptcha || FHCaptcha.mount('authCaptchaRegisterWidget');
    }

    async function handleRegister(e) {
        e.preventDefault();
        const form = e.target;
        const btn = document.getElementById('registerBtn');
        const username = form.username.value;
        const email = form.email.value;
        const password = form.password.value;
        const originalText = btn.textContent;

        if (password !== form.password2.value) {
            showAuthMessage(t('pwd.match_bad'), 'error');
            form.password2.focus();
            return;
        }

        btn.disabled = true;
        btn.textContent = t('js.registering');

        try {
            const data = await FHApi.post('user_register', {
                username,
                email,
                password,
                captcha_response: registerCaptcha ? await registerCaptcha.fresh() : ''
            });

            if (data.success) {
                form.reset();
                clearFieldStatuses(form);
                if (data.activation_required) {
                    form.classList.remove('active');
                    showAuthMessage(data.message, 'success');
                    const place = authTextElement('div', '', 'resend-activation-container');
                    const back = authTextElement('button', t('auth.back_to_login'), 'btn btn-sm');
                    back.type = 'button';
                    back.dataset.authTab = 'login';
                    place.append(back);
                    document.getElementById('authMessage').append(place);
                } else {
                    showAuthMessage(t('js.account_created'), 'success');
                    setTimeout(() => showAuthTab('login'), 1500);
                }
            } else {
                showAuthMessage(data.error || t('js.generic_error'), 'error');
            }
        } catch (err) {
            showAuthMessage(t('common.connection_error'), 'error');
        } finally {
            if (registerCaptcha) registerCaptcha.reset();
            btn.disabled = false;
            btn.textContent = originalText;
        }
    }

    function clearFieldStatuses(form) {
        form.querySelectorAll('.field-status').forEach(status => {
            status.textContent = '';
            status.className = 'field-status';
        });
        form.querySelectorAll('.auth-input').forEach(input => input.classList.remove('error', 'success'));
        resetPasswordMeter();
    }

    async function handleRecovery(e) {
        e.preventDefault();
        const form = e.target;
        const btn = document.getElementById('recoveryBtn');
        const input = form.input.value;

        btn.disabled = true;
        btn.textContent = t('js.sending');

        try {
            const data = await FHApi.post('recover_password', { input });

            if (data.success) {
                let msg = data.message || t('js.recovery_sent');
                if (data.remaining_attempts !== undefined) {
                    msg += ' — ' + t('js.attempts_left', { n: Number(data.remaining_attempts) || 0 });
                }
                showAuthMessage(msg, 'success');
                form.reset();
            } else {
                let errorMsg = data.error || t('js.generic_error');
                if (data.remaining_attempts !== undefined) {
                    errorMsg += ' — ' + t('js.attempts_left', { n: Number(data.remaining_attempts) || 0 });
                }
                showAuthMessage(errorMsg, 'error');
            }
        } catch (err) {
            showAuthMessage(t('common.connection_error'), 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = t('auth.recovery_btn');
        }
    }

    function adoptUploadToken(data) {
        if (!window.FHUploadSession) return;
        if (data && data.upload_token) {
            window.FHUploadSession.replace(data.upload_token, (Number(data.upload_token_expires_at) || 0) * 1000);
        } else if (typeof window.FHUploadSession.refresh === 'function') {
            window.FHUploadSession.refresh();
        }
    }

    function adoptAccount(data) {
        currentUser = data.user;
        if (window.FHSession) window.FHSession.setUser(data.user.id);
        document.dispatchEvent(new CustomEvent('fh:signedin'));
    }

    async function handleLogout() {
        showAuthMessage(t('js.logging_out'), 'success');
        let answer = { left: false, error: '' };
        try {
            answer = await FHApi.signOut();
        } catch (e) {
            console.error('Logout error', e);
        }
        if (!answer.left) {
            showAuthMessage(answer.error || t('common.connection_error'), 'error');
            return;
        }
        currentUser = null;
        updateAuthUI();
        showAuthMessage(t('js.logged_out'), 'success');
        leaveSignedOut(1000);
    }

    function leaveSignedOut(delay) {
        setTimeout(() => {
            if (window.location.pathname.includes('panel.php')) {
                const baseUrl = authApiUrl.replace('/api.php', '');
                window.location.href = baseUrl || './';
            } else {
                window.location.reload();
            }
        }, delay);
    }

    function formatDuration(seconds) {
        if (seconds < 60) return t('js.duration_s', { s: seconds });
        return t('js.duration_ms', { m: Math.floor(seconds / 60), s: seconds % 60 });
    }

    function startResendCountdown(seconds, container) {
        let left = seconds;
        const timer = setInterval(() => {
            left--;
            const el = document.getElementById('resendCountdown');
            if (el) el.textContent = formatDuration(left);

            if (left <= 0) {
                clearInterval(timer);
                renderResendButton(container);
            }
        }, 1000);
    }

    function showAuthMessage(text, type) {
        const msg = document.getElementById('authMessage');
        if (!msg) return;
        msg.setAttribute('role', type === 'error' ? 'alert' : 'status');
        msg.textContent = String(text);
        msg.className = 'auth-message show ' + type;
        msg.style.display = 'block';
        msg.scrollIntoView({ block: 'nearest' });
    }

    function showAvailability(input, status, data, freeKey, takenKey) {
        const known = typeof data.available === 'boolean';
        status.textContent = data.available ? t(freeKey) : data.error || t(known ? takenKey : 'js.check_failed');
        status.className = 'field-status show ' + (data.available ? 'status-ok' : known ? 'status-bad' : 'status-load');
        input.classList.toggle('success', data.available === true);
        input.classList.toggle('error', data.available === false);
    }

    function initAuthValidation() {
        const regUsername = document.getElementById('regUsername');
        const regEmail = document.getElementById('regEmail');
        const regPassword = document.getElementById('regPassword');
        const regPassword2 = document.getElementById('regPassword2');

        if (!regUsername || !regEmail || !regPassword || !regPassword2) return;

        let usernameTimer;
        regUsername.addEventListener('input', function () {
            clearTimeout(usernameTimer);
            const status = document.getElementById('usernameStatus');
            const val = this.value.trim();

			const usernameMin = Number(regUsername.minLength) || 3;
			if (val.length < usernameMin) {
				status.textContent = val.length > 0 ? t('js.name_min_configured', { min: usernameMin }) : '';
                status.className = 'field-status' + (val.length > 0 ? ' status-bad show' : '');
                return;
            }

            status.textContent = t('js.checking');
            status.className = 'field-status status-load show';

            usernameTimer = setTimeout(async () => {
                const data = await FHApi.get('check_username', { username: val }).catch(() => ({}));
                showAvailability(regUsername, status, data, 'js.name_free', 'js.name_taken');
            }, 500);
        });

        let emailTimer;
        regEmail.addEventListener('input', function () {
            clearTimeout(emailTimer);
            const status = document.getElementById('emailStatus');
            const val = this.value.trim();

            if (!val) {
                status.className = 'field-status';
                regEmail.classList.remove('error', 'success');
                return;
            }

            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRegex.test(val)) {
                status.textContent = t('js.bad_format');
                status.className = 'field-status status-bad show';
                regEmail.classList.remove('success');
                regEmail.classList.add('error');
                return;
            }

            status.textContent = t('js.checking');
            status.className = 'field-status status-load show';

            emailTimer = setTimeout(async () => {
                const data = await FHApi.get('check_email', { email: val }).catch(() => ({}));
                showAvailability(regEmail, status, data, 'js.email_free', 'js.email_taken');
            }, 500);
        });

        resetPasswordMeter = window.FHUi.passwordMeter('reg', 'regPassword', 'regPassword2');
    }

    let resetPasswordMeter = () => {};

    function initAuthTabs() {
        document.querySelector('.auth-tabs')?.addEventListener('keydown', event => {
            const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
            const tabs = Array.from(document.querySelectorAll('.auth-tab')).filter(tab => tab.style.display !== 'none');
            const at = tabs.indexOf(event.target);
            if (!step || at < 0 || tabs.length < 2) return;
            event.preventDefault();
            const next = tabs[(at + step + tabs.length) % tabs.length];
            showAuthTab(next.dataset.authTab);
            next.focus();
        });
    }

    function initAuthScripts() {
        initAuthValidation();
        initAuthTabs();

        const modal = document.getElementById('authModal');
        if (modal) {
            let downTarget = null;
            modal.addEventListener('mousedown', function (e) {
                downTarget = e.target;
            });
            modal.addEventListener('mouseup', function (e) {
                if (e.target === modal && downTarget === modal) {
                    hideAuthModal();
                }
                downTarget = null;
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && modal.classList.contains('show')) {
                    hideAuthModal();
                }
            });
        }

        openFromAddress();
    }

    function openFromAddress() {
        const url = new URL(window.location.href);
        const { action, token, next } = Object.fromEntries(url.searchParams);
        if (action === 'login') {
            panelTarget = readPanelTarget(next);
            showAuthModal();
            showAuthTab('login');
        } else if (action === 'register') {
            showAuthModal();
            fetchConfig().then(() => showAuthTab('register'));
        } else if (action === 'recovery') {
            showGuestForm('recoveryForm');
        } else if (action === 'reset' && token) {
            showGuestForm('resetForm');
            document.getElementById('resetToken').value = token;
        } else {
            return;
        }
        ['action', 'token', 'next'].forEach(name => url.searchParams.delete(name));
        window.history.replaceState({}, '', url);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAuthScripts);
    } else {
        initAuthScripts();
    }

    async function handleResetPassword(e) {
        e.preventDefault();
        const form = e.target;
        const btn = document.getElementById('resetBtn');
        const token = form.token.value;
        const password = form.password.value;
        const password_confirm = form.password_confirm.value;
        const originalText = btn.textContent;

        if (password !== password_confirm) {
            showAuthMessage(t('pwd.match_bad'), 'error');
            return;
        }

        btn.disabled = true;
        btn.textContent = t('js.sending');

        try {
            const data = await FHApi.post('reset_password_submit', { token, password });

            if (data.success) {
                currentUser = null;
                guestView = false;
                updateAuthUI();
                showAuthMessage(t('js.password_changed_login'), 'success');
                setTimeout(() => showAuthTab('login'), 2000);
                form.reset();
            } else {
                showAuthMessage(data.error || t('api.pass_change_error'), 'error');
            }
        } catch (err) {
            showAuthMessage(t('common.connection_error'), 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = originalText;
        }
    }

    (function () {
        var OVERLAY_SEL = '.auth-modal, .captcha-overlay, .captcha-modal';
        var trap = { el: null, prev: null, handler: null };

        function focusables(c) {
            return Array.prototype.slice.call(c.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
            )).filter(function (el) { return el.offsetWidth > 0 || el.offsetHeight > 0 || el === document.activeElement; });
        }

        function release(restore) {
            if (trap.el && trap.handler) trap.el.removeEventListener('keydown', trap.handler);
            if (restore && trap.prev && typeof trap.prev.focus === 'function') { try { trap.prev.focus(); } catch (e) { } }
            trap = { el: null, prev: null, handler: null };
        }

        function engage(el) {
            if (trap.el === el) return;
            release(false);
            trap.el = el;
            trap.prev = document.activeElement;
            var f = focusables(el);
            var target = f.filter(function (x) { return /^(INPUT|SELECT|TEXTAREA)$/.test(x.tagName); })[0] || f[0];
            if (target) setTimeout(function () { try { target.focus(); } catch (e) { } }, 60);
            trap.handler = function (e) {
                if (e.key !== 'Tab') return;
                var ff = focusables(el);
                if (!ff.length) return;
                var first = ff[0], last = ff[ff.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            };
            el.addEventListener('keydown', trap.handler);
        }

        function scan() {
            var open = null;
            document.querySelectorAll(OVERLAY_SEL).forEach(function (el) {
                if (el.classList.contains('show')) open = el;
            });
            if (open) engage(open);
            else if (trap.el) release(true);
        }

        // The id is never random: the live language switch compares the page with a fresh copy.
        function labelDialog(modal, index) {
            var h = modal.querySelector('h1, h2, h3, .captcha-title');
            if (!h) return;
            if (!h.id) {
                var base = (modal.id || 'fh-dialog-' + index) + '-title';
                var id = base;
                for (var n = 2; document.getElementById(id); n++) id = base + '-' + n;
                h.id = id;
                h.setAttribute('data-fh-runtime-id', '');
            }
            modal.setAttribute('aria-labelledby', h.id);
        }

        function initA11y() {
            document.querySelectorAll(OVERLAY_SEL).forEach(function (modal, index) {
                modal.setAttribute('role', 'dialog');
                modal.setAttribute('aria-modal', 'true');
                labelDialog(modal, index);
            });
            document.querySelectorAll('button[title], a[title]').forEach(function (el) {
                if (!el.getAttribute('aria-label') && !el.textContent.trim()) {
                    el.setAttribute('aria-label', el.getAttribute('title'));
                    el.setAttribute('data-fh-aria-from-title', '');
                }
            });
            document.querySelectorAll('.auth-close, .modal-close, .captcha-close').forEach(function (el) {
                if (!el.getAttribute('aria-label') && !el.textContent.trim()) el.setAttribute('aria-label', t('js.close'));
            });
        }

        function start() {
            bindAuthEvents();
            initA11y();
            var overlays = document.querySelectorAll(OVERLAY_SEL);
            if (window.MutationObserver && overlays.length) {
                var obs = new MutationObserver(function (muts) {
                    for (var i = 0; i < muts.length; i++) {
                        if (muts[i].attributeName === 'class') { scan(); return; }
                    }
                });
                overlays.forEach(function (el) { obs.observe(el, { attributes: true, attributeFilter: ['class'] }); });
            }
            scan();
        }

        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
        else start();
    })();
