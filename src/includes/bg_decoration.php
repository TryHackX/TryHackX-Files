<?php

if (!defined('APP_ROOT')) {
	exit;
}
$backgroundMoves = empty($backgroundStill) && SiteOptions::on('background_motion');
?>
<div class="bg-wrap<?= $backgroundMoves ? ' is-moving' : '' ?>">
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>
    <div class="orb orb-3"></div>
    <div class="bg-grid"></div>
</div>
