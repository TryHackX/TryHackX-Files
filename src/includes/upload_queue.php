<div class="queue-bar" id="queueBar" hidden>
	<span class="queue-text" id="queueText"></span>
	<button type="button" class="queue-btn" id="queueRetry" hidden><i class="fa-solid fa-arrow-rotate-right" aria-hidden="true"></i> <?= _h('up.retry_all') ?></button>
	<button type="button" class="queue-btn" id="queueClear" hidden><i class="fa-solid fa-broom" aria-hidden="true"></i> <?= _h('up.clear_failed') ?></button>
</div>
<div class="file-list" id="fileList"></div>
<div id="folderPrompts" aria-live="polite"></div>
<div class="visually-hidden" id="uploadStatus" role="status" aria-live="polite"></div>
<div class="session-info" id="sessionInfo"></div>
