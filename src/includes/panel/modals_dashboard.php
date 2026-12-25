<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="trafficRangeModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-chart-line"></i> <?= _h('panel.dash.range_custom') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="applyTrafficRange()">
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.top.from') ?></label>
					<input type="date" id="trFrom" class="input" data-fh-change="onTrafficRangeChange()">
				</div>
				<div class="form-group">
					<label><?= _h('panel.top.to') ?></label>
					<input type="date" id="trTo" class="input" data-fh-change="onTrafficRangeChange()">
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.dash.bucket') ?></label>
				<select id="trBucket" class="input">
					<option value=""><?= _h('panel.dash.bucket_auto') ?></option>
					<option value="hour"><?= _h('panel.dash.bucket_hour') ?></option>
					<option value="day"><?= _h('panel.dash.bucket_day') ?></option>
					<option value="month"><?= _h('panel.dash.bucket_month') ?></option>
				</select>
				<small><?= _h('panel.dash.bucket_hint') ?> <span id="trHourHint"></span></small>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('trafficRangeModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.flt.apply') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="topFilesModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-trophy"></i> <?= _h('panel.top.settings') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="applyTopFilesSettings()">
			<div class="form-group">
				<label><?= _h('panel.top.period') ?></label>
				<select id="tfPeriod" class="input" data-fh-change="onTopFilesPeriodChange()">
					<option value="all"><?= _h('panel.top.all') ?></option>
					<?php ?>
					<?php foreach (array_keys(TrafficRepository::rankablePeriods()) as $tfPeriod): ?>
						<option value="<?= htmlspecialchars($tfPeriod) ?>"><?= _h('panel.top.' . $tfPeriod) ?></option>
					<?php endforeach; ?>
					<option value="custom"><?= _h('panel.top.custom') ?></option>
				</select>
				<small><?= _h('panel.top.period_hint', ['time' => Lang::days(TrafficRepository::detailDays())]) ?></small>
			</div>
			<div class="form-row" id="tfCustomRange" style="display:none;">
				<div class="form-group">
					<label><?= _h('panel.top.from') ?></label>
					<input type="date" id="tfFrom" class="input">
				</div>
				<div class="form-group">
					<label><?= _h('panel.top.to') ?></label>
					<input type="date" id="tfTo" class="input">
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.top.count') ?></label>
				<input type="number" id="tfLimit" class="input" min="1" max="20" value="5">
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('topFilesModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>
