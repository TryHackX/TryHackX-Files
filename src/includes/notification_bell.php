<?php

$__nbUrl = filehostUrl();
?>
<div class="notif-wrap" id="notifWrap"<?= isset($_SESSION['user_id']) ? '' : ' hidden' ?>>
	<button class="btn-icon notif-btn" id="notifBtn" type="button" aria-haspopup="dialog" aria-expanded="false"
		title="<?= _h('notif.title') ?>" aria-label="<?= _h('notif.title') ?>">
		<i class="fa-solid fa-bell" aria-hidden="true"></i>
		<?php ?>
		<span class="notif-badge" id="notifBadge" aria-hidden="true" hidden>0</span>
	</button>

	<div class="notif-pop" id="notifPop" role="dialog" aria-label="<?= _h('notif.title') ?>" hidden>
		<div class="notif-pop-head">
			<strong><?= _h('notif.title') ?></strong>
			<button type="button" class="notif-readall" id="notifReadAll"><?= _h('notif.read_all') ?></button>
		</div>
		<div class="notif-list" id="notifList">
			<div class="notif-empty"><?= _h('common.loading') ?></div>
		</div>
		<a class="notif-pop-foot" href="<?= $__nbUrl ?>/panel.php?tab=notifications">
			<?= _h('notif.see_all') ?> <i class="fa-solid fa-arrow-right"></i>
		</a>
	</div>
</div>
