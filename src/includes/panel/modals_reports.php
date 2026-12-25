<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="reportDetailsModal">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-flag"></i> <?= _h('panel.modal.report_details') ?> <span class="report-id" id="reportDetailsId"></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="reportDetailsContent"></div>
			<div class="modal-btns report-actions">
				<button type="button" class="btn" data-fh-click="closeModal('reportDetailsModal')"><?= _h('common.close') ?></button>
				<a href="#" target="_blank" class="btn" id="reportDetailsOpen"><i class="fa-solid fa-eye"></i> <?= _h('panel.mod.view_file') ?></a>
				<?php if (Permissions::has('moderation.reports.resolve')): ?>
					<button type="button" class="btn" id="reportDetailsReject" data-fh-click="rejectFromDetails()"><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.modal.reject_btn') ?></button>
					<button type="button" class="btn btn-primary" id="reportDetailsClose" data-fh-click="closeFromDetails()" hidden><i class="fa-solid fa-check"></i> <?= _h('panel.modal.close_report_btn') ?></button>
				<?php endif; ?>
				<?php if (Permissions::has('moderation.files.delete')): ?>
					<button type="button" class="btn btn-danger" id="reportDetailsDelete" data-fh-click="deleteFromDetails()"><i class="fa-solid fa-trash"></i> <?= _h('panel.modal.del_file_btn') ?></button>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="deleteReportedModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-trash"></i> <?= _h('panel.modal.del_reported') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<p><?= _h('panel.modal.del_reported_q') ?> <?= _h('panel.modal.del_reported_note') ?></p>
			<ul id="deleteReportedNames" class="confirm-names"></ul>
			<div class="form-group">
				<label class="form-check"><input type="checkbox" id="deleteReportedBlock"> <span><?= _h('panel.blocked.block_too') ?></span></label>
			</div>
			<div class="form-group" id="deleteReportedCopiesRow" hidden>
				<label class="form-check"><input type="checkbox" id="deleteReportedCopies"> <span id="deleteReportedCopiesLabel"></span></label>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('deleteReportedModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" data-fh-click="confirmDeleteReported()"><?= _h('panel.modal.del_file_btn') ?></button>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="rejectReportModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.modal.reject_report') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="confirmRejectReport()">
			<p><?= _h('panel.modal.reject_q') ?></p>
			<ul id="rejectReportNames" class="confirm-names"></ul>
			<div class="form-group">
				<label><?= _h('panel.modal.reject_reason') ?></label>
				<textarea id="rejectReason" rows="3" class="auth-input" placeholder="<?= _h('panel.modal.reject_reason_ph') ?>"></textarea>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('rejectReportModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-danger"><?= _h('panel.modal.reject_btn') ?></button>
			</div>
		</form>
	</div>
</div>
