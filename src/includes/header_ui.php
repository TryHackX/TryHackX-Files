<?php require __DIR__ . '/bg_decoration.php'; ?>
<a class="skip-link" href="#main"><?= _h('nav.skip') ?></a>
<?php if (!empty($_SESSION['is_admin']) && MaintenanceMode::active()): ?>
    <div class="auth-message show warning" role="status">
        <i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i>
        <?= _h('error.maintenance_bar') ?>
        <a href="<?= $appUrl ?>/panel.php?tab=settings&amp;stab=general"><?= _h('error.maintenance_open') ?></a>
    </div>
<?php endif; ?>
<header>
    <a href="<?= $appUrl ?>/" class="logo">
        <div class="logo-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                <polyline points="17 8 12 3 7 8" />
                <line x1="12" y1="3" x2="12" y2="15" />
            </svg>
        </div>
        <span class="logo-text">
            <?= htmlspecialchars(filehostAppName(), ENT_QUOTES, 'UTF-8') ?>
        </span>
    </a>
    <?php if (!empty($withCommandPalette)): ?>
        <button class="btn-icon header-search" type="button" data-fh-click="openCmdPalette()" aria-haspopup="dialog" title="<?= _h('panel.cmd.open') ?>">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        </button>
    <?php endif; ?>
    <div class="header-actions">
        <?php
        $__langBase = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
        parse_str((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY), $__langQuery);
        unset($__langQuery['token'], $__langQuery['action'], $__langQuery['refused'], $__langQuery['msg']);
        ?>
        <div class="lang-switch" role="group" aria-label="<?= _h('common.language') ?>">
            <?php ?>
            <?php foreach (Lang::forSwitcher() as $__code => $__name): ?>
                <?php $__langQuery['lang'] = $__code; ?>
                <a href="<?= htmlspecialchars($__langBase . '?' . http_build_query($__langQuery)) ?>"
                    class="lang-opt<?= Lang::current() === $__code ? ' active' : '' ?>"
                    <?= Lang::current() === $__code ? 'aria-current="true" ' : '' ?>hreflang="<?= $__code ?>" title="<?= htmlspecialchars($__name) ?>"><?= strtoupper($__code) ?></a>
            <?php endforeach; ?>
        </div>
        <?php
        $__premiumOn = class_exists('Database')
            && Database::getSetting('premium_enabled', '0') === '1'
            && Database::getSetting('premium_show_header', '1') === '1';
        ?>
        <?php if ($__premiumOn): ?>
            <?php ?>
            <a href="<?= $appUrl ?>/premium" class="btn btn-premium" title="<?= _h('premium.nav') ?>" aria-label="<?= _h('premium.nav') ?>">
                <i class="fa-solid fa-gem" aria-hidden="true"></i> <?= _h('premium.nav') ?>
            </a>
        <?php endif; ?>
        <?php ?>
        <?php require __DIR__ . '/notification_bell.php'; ?>
        <button class="btn-icon" type="button" data-fh-action="toggle-theme" title="<?= _h('nav.theme', ['theme' => __('theme.' . Theme::chosen())]) ?>">
            <svg class="theme-icon is-light" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="5" />
                <line x1="12" y1="1" x2="12" y2="3" />
                <line x1="12" y1="21" x2="12" y2="23" />
                <line x1="4.22" y1="4.22" x2="5.64" y2="5.64" />
                <line x1="18.36" y1="18.36" x2="19.78" y2="19.78" />
                <line x1="1" y1="12" x2="3" y2="12" />
                <line x1="21" y1="12" x2="23" y2="12" />
                <line x1="4.22" y1="19.78" x2="5.64" y2="18.36" />
                <line x1="18.36" y1="5.64" x2="19.78" y2="4.22" />
            </svg>
            <svg class="theme-icon is-dark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" />
            </svg>
            <svg class="theme-icon is-auto" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="9" />
                <path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor" stroke="none" />
            </svg>
        </button>
        <button class="btn-icon" id="authBtn" type="button" data-fh-action="open-auth"
            title="<?= isset($_SESSION['user_id']) ? _h('nav.profile') : _h('nav.login') ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
                <circle cx="12" cy="7" r="4" />
            </svg>
        </button>
    </div>
</header>
