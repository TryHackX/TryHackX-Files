<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="myFiltersModal">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-filter"></i> <?= _h('panel.mflt.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="applyMyFilters()">
			<p style="color:var(--text-muted); font-size:0.87rem; margin:0 0 16px;"><?= _h('panel.mflt.intro') ?></p>

			<?php ?>
			<div class="flt-scope" id="mfltScopeRow">
				<span class="detail-label"><?= _h('panel.flt.scope') ?></span>
				<div class="scope-picker">
					<button type="button" class="scope-btn active" data-scope="all" data-fh-click="setMyFilterScope('all')">
						<i class="fa-solid fa-layer-group"></i> <?= _h('panel.mflt.scope_all') ?>
					</button>
					<button type="button" class="scope-btn" data-scope="files" data-fh-click="setMyFilterScope('files')">
						<i class="fa-solid fa-file"></i> <?= _h('panel.mflt.scope_files') ?>
					</button>
					<button type="button" class="scope-btn" data-scope="collections" data-fh-click="setMyFilterScope('collections')">
						<i class="fa-solid fa-box-archive"></i> <?= _h('panel.mflt.scope_collections') ?>
					</button>
				</div>
				<small id="mfltScopeHint"></small>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.date">
				<h4><i class="fa-solid fa-calendar"></i> <?= _h('panel.flt.date') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.top.from') ?></label><input type="date" id="mfltDateFrom" class="input"></div>
					<div class="form-group"><label><?= _h('panel.top.to') ?></label><input type="date" id="mfltDateTo" class="input"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.size">
				<h4><i class="fa-solid fa-weight-scale"></i> <?= _h('panel.flt.size') ?></h4>
				<?= $sizeRange('mflt') ?>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.downloads">
				<h4><i class="fa-solid fa-download"></i> <?= _h('panel.flt.downloads') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="mfltDlMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="mfltDlMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.type">
				<h4><i class="fa-solid fa-file-code"></i> <?= _h('panel.flt.type') ?></h4>
				<div class="flt-field">
					<label><?= _h('panel.flt.extensions') ?></label>
					<input type="search" class="chip-search" id="mfltExtListSearch" data-fh-input="filterChips('mfltExtList')"
						placeholder="<?= _h('panel.flt.search_ph') ?>" aria-label="<?= _h('panel.flt.search_ph') ?>" autocomplete="off">
					<div class="chip-picker" id="mfltExtList"></div>
				</div>
				<div class="form-group">
					<label><?= _h('panel.flt.mime') ?></label>
					<input type="text" id="mfltMime" class="input" placeholder="<?= _h('panel.flt.mime_ph') ?>">
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.sharing">
				<h4><i class="fa-solid fa-share-nodes"></i> <?= _h('panel.flt.sharing') ?></h4>
				<div class="chip-picker" id="mfltSharingList"></div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.in_collection">
				<h4><i class="fa-solid fa-box-archive"></i> <?= _h('panel.mflt.collection') ?></h4>
				<div class="chip-picker" id="mfltCollList"></div>
				<small><?= _h('panel.mflt.collection_hint') ?></small>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.inactive">
				<h4><i class="fa-solid fa-hourglass-end"></i> <?= _h('panel.flt.inactive') ?></h4>
				<div class="form-group">
					<label><?= _h('panel.flt.inactive_days') ?></label>
					<input type="number" id="mfltInactive" class="input" min="1" placeholder="<?= _h('panel.flt.inactive_ph') ?>">
					<small><?= _h('panel.flt.inactive_hint') ?></small>
				</div>
			</div>

			<div class="flt-section" data-scope="all files" data-perm="mfilter.dead">
				<h4><i class="fa-solid fa-skull"></i> <?= _h('panel.flt.dead') ?></h4>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="mfltDead"><span><?= _h('panel.flt.dead_only') ?></span>
					</label>
					<small><?= _h('panel.mflt.dead_hint') ?></small>
				</div>
			</div>

			<?php ?>
			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.empty">
				<h4><i class="fa-solid fa-box-open"></i> <?= _h('panel.flt.c_empty') ?></h4>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="mfltCEmpty" data-fh-change="onMyEmptyCollectionsToggle()"><span><?= _h('panel.flt.c_empty_only') ?></span>
					</label>
					<small><?= _h('panel.flt.c_empty_hint') ?></small>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.files">
				<h4><i class="fa-solid fa-layer-group"></i> <?= _h('panel.flt.c_files') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="mfltCFilesMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="mfltCFilesMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.size">
				<h4><i class="fa-solid fa-weight-scale"></i> <?= _h('panel.flt.c_size') ?></h4>
				<?= $sizeRange('mfltC') ?>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.date">
				<h4><i class="fa-solid fa-calendar"></i> <?= _h('panel.flt.date') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.top.from') ?></label><input type="date" id="mfltCDateFrom" class="input"></div>
					<div class="form-group"><label><?= _h('panel.top.to') ?></label><input type="date" id="mfltCDateTo" class="input"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.downloads">
				<h4><i class="fa-solid fa-download"></i> <?= _h('panel.flt.downloads') ?></h4>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.flt.min') ?></label><input type="number" id="mfltCDlMin" class="input" min="0"></div>
					<div class="form-group"><label><?= _h('panel.flt.max') ?></label><input type="number" id="mfltCDlMax" class="input" min="0"></div>
				</div>
			</div>

			<div class="flt-section" data-scope="all collections" data-perm="mcfilter.sharing">
				<h4><i class="fa-solid fa-share-nodes"></i> <?= _h('panel.flt.sharing') ?></h4>
				<div class="chip-picker" id="mfltCSharingList"></div>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn btn-danger" data-fh-click="clearAllMyFilters(true)"><i class="fa-solid fa-xmark"></i> <?= _h('panel.flt.clear_all') ?></button>
				<button type="button" class="btn" data-fh-click="closeModal('myFiltersModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> <?= _h('panel.flt.apply') ?></button>
			</div>
		</form>
	</div>
</div>
