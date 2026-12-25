<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="filtersModal">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-filter"></i> <?= _h('panel.flt.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="applyFilters()">
			<p style="color:var(--text-muted); font-size:0.87rem; margin:0 0 16px;"><?= _h('panel.flt.intro') ?></p>

			<?php ?>
			<div class="flt-scope" id="fltScopeRow">
				<span class="detail-label"><?= _h('panel.flt.scope') ?></span>
				<div class="scope-picker">
					<button type="button" class="scope-btn active" data-scope="all" data-perm="collections.view_all" data-fh-click="setFilterScope('all')">
						<i class="fa-solid fa-layer-group"></i> <?= _h('panel.mflt.scope_all') ?>
					</button>
					<button type="button" class="scope-btn" data-scope="files" data-fh-click="setFilterScope('files')">
						<i class="fa-solid fa-file"></i> <?= _h('panel.mflt.scope_files') ?>
					</button>
					<button type="button" class="scope-btn" data-scope="collections" data-perm="collections.view_all" data-fh-click="setFilterScope('collections')">
						<i class="fa-solid fa-box-archive"></i> <?= _h('panel.mflt.scope_collections') ?>
					</button>
				</div>
				<small id="fltScopeHint"></small>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.date">
				<h4><i class="fa-solid fa-calendar"></i> <?= _h('panel.flt.date') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.top.from') ?></label><input type="date" id="fltDateFrom" class="input"></div>
					<div class="form-group"><label><?= _h('panel.top.to') ?></label><input type="date" id="fltDateTo" class="input"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.size">
				<h4><i class="fa-solid fa-weight-scale"></i> <?= _h('panel.flt.size') ?></h4>
				<?= $sizeRange('flt') ?>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.downloads">
				<h4><i class="fa-solid fa-download"></i> <?= _h('panel.flt.downloads') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="fltDlMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="fltDlMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.type">
				<h4><i class="fa-solid fa-file-code"></i> <?= _h('panel.flt.type') ?></h4>
				<div class="flt-field">
					<label><?= _h('panel.flt.extensions') ?></label>
					<input type="search" class="chip-search" id="fltExtListSearch" data-fh-input="filterChips('fltExtList')"
						placeholder="<?= _h('panel.flt.search_ph') ?>" aria-label="<?= _h('panel.flt.search_ph') ?>" autocomplete="off">
					<div class="chip-picker" id="fltExtList"></div>
				</div>
				<div class="form-group">
					<label><?= _h('panel.flt.mime') ?></label>
					<input type="text" id="fltMime" class="input" placeholder="<?= _h('panel.flt.mime_ph') ?>">
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.user">
				<h4><i class="fa-solid fa-user"></i> <?= _h('panel.flt.user') ?></h4>
				<input type="search" class="chip-search" id="fltUserListSearch" data-fh-input="filterChips('fltUserList')"
					placeholder="<?= _h('panel.flt.search_ph') ?>" aria-label="<?= _h('panel.flt.search_ph') ?>" autocomplete="off">
				<div class="chip-picker" id="fltUserList"></div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.ip">
				<h4><i class="fa-solid fa-globe"></i> <?= _h('panel.flt.ip') ?></h4>
				<input type="search" class="chip-search" id="fltIpListSearch" data-fh-input="filterChips('fltIpList')"
					placeholder="<?= _h('panel.flt.search_ph') ?>" aria-label="<?= _h('panel.flt.search_ph') ?>" autocomplete="off">
				<div class="chip-picker" id="fltIpList"></div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.inactive">
				<h4><i class="fa-solid fa-hourglass-end"></i> <?= _h('panel.flt.inactive') ?></h4>
				<div class="form-group">
					<label><?= _h('panel.flt.inactive_days') ?></label>
					<input type="number" id="fltInactive" class="input" min="1" placeholder="<?= _h('panel.flt.inactive_ph') ?>">
					<small><?= _h('panel.flt.inactive_hint') ?></small>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.dead">
				<h4><i class="fa-solid fa-skull"></i> <?= _h('panel.flt.dead') ?></h4>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="fltDead"><span><?= _h('panel.flt.dead_only') ?></span>
					</label>
					<small><?= _h('panel.flt.dead_hint') ?></small>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="filter.sharing">
				<h4><i class="fa-solid fa-share-nodes"></i> <?= _h('panel.flt.sharing') ?></h4>
				<div class="chip-picker" id="fltSharingList"></div>
			</div>

			<?php ?>
			<div class="flt-section" data-scope="all files" data-perm="filter.in_collection">
				<h4><i class="fa-solid fa-box-archive"></i> <?= _h('panel.mflt.collection') ?></h4>
				<div class="chip-picker" id="fltCollList"></div>
				<small><?= _h('panel.mflt.collection_hint') ?></small>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.empty">
				<h4><i class="fa-solid fa-box-open"></i> <?= _h('panel.flt.c_empty') ?></h4>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="fltCEmpty" data-fh-change="onEmptyCollectionsToggle()"><span><?= _h('panel.flt.c_empty_only') ?></span>
					</label>
					<small><?= _h('panel.flt.c_empty_hint') ?></small>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.files">
				<h4><i class="fa-solid fa-layer-group"></i> <?= _h('panel.flt.c_files') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="fltCFilesMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="fltCFilesMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.size">
				<h4><i class="fa-solid fa-weight-scale"></i> <?= _h('panel.flt.c_size') ?></h4>
				<?= $sizeRange('fltC') ?>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.date">
				<h4><i class="fa-solid fa-calendar"></i> <?= _h('panel.flt.date') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.top.from') ?></label><input type="date" id="fltCDateFrom" class="input"></div>
					<div class="form-group"><label><?= _h('panel.top.to') ?></label><input type="date" id="fltCDateTo" class="input"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.downloads">
				<h4><i class="fa-solid fa-download"></i> <?= _h('panel.flt.downloads') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="fltCDlMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="fltCDlMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.user">
				<h4><i class="fa-solid fa-user"></i> <?= _h('panel.flt.user') ?></h4>
				<input type="search" class="chip-search" id="fltCUserListSearch" data-fh-input="filterChips('fltCUserList')"
					placeholder="<?= _h('panel.flt.search_ph') ?>" aria-label="<?= _h('panel.flt.search_ph') ?>" autocomplete="off">
				<div class="chip-picker" id="fltCUserList"></div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="cfilter.sharing">
				<h4><i class="fa-solid fa-share-nodes"></i> <?= _h('panel.flt.sharing') ?></h4>
				<div class="chip-picker" id="fltCSharingList"></div>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn btn-danger" data-fh-click="clearAllFilters(true)"><i class="fa-solid fa-xmark"></i> <?= _h('panel.flt.clear_all') ?></button>
				<button type="button" class="btn" data-fh-click="closeModal('filtersModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> <?= _h('panel.flt.apply') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="cleanupModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-broom"></i> <?= _h('panel.modal.cleanup') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<p style="color:var(--text-muted); margin-bottom:15px;"><?= _h('panel.modal.cleanup_intro') ?></p>
			<form id="cleanupForm" data-fh-submit="previewCleanup(event)">
				<div class="form-group">
					<label><?= _h('panel.modal.cleanup_days') ?></label>
					<input type="number" name="cleanup_days" placeholder="<?= _h('panel.modal.cleanup_days_ph') ?>" min="1">
				</div>
				<div class="form-group">
					<label><?= _h('panel.modal.cleanup_size') ?></label>
					<div class="field-row">
						<input type="number" name="cleanup_size" placeholder="<?= _h('panel.modal.cleanup_size_ph') ?>" min="0.1" step="0.1">
						<select name="cleanup_unit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.modal.cleanup_size')]) ?>" style="width:80px;">
							<option value="MB">MiB</option>
							<option value="GB">GiB</option>
						</select>
					</div>
				</div>
				<div class="alert alert-warning" style="margin-top:15px; font-size: 0.9rem;"><i class="fa-solid fa-triangle-exclamation"></i> <?= FileQuarantine::enabled() ? _h('panel.pick.fate_trash', ['n' => FileQuarantine::retentionDays()]) : _h('panel.pick.fate_never') ?></div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('cleanupModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-danger"><?= _h('panel.modal.cleanup') ?></button>
				</div>
			</form>
		</div>
	</div>
</div>
