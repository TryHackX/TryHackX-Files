'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-moderation.js');
const load = (options = {}) => loadPanelModule('panel-moderation.js', Object.assign({ tab: 'moderate', loose: false }, options));

test('moderation module exposes a frozen bans, reports and audit API', () => {
	const { window } = load();
	assert.equal(Object.isFrozen(window.FHPanelModeration), true);
	for (const action of [
		'loadIPBans', 'executeAddBan', 'loadReports', 'showReportDetails', 'confirmRejectReport', 'rejectFromDetails', 'deleteFromDetails', 'loadAuditLog', 'refreshReports'
	]) assert.equal(typeof window.FHPanelModeration[action], 'function', action);
});

test('report and audit loaders are no-ops outside moderation markup', async () => {
	const { window, calls } = load();
	await window.FHPanelModeration.loadReports();
	await window.FHPanelModeration.loadAuditLog();
	assert.deepEqual(calls, []);
});

test('moderation templates use declarative event attributes', () => {
	assert.doesNotMatch(source, /(?<!\.)\bon(?:click|submit|change|input|error|load)\s*=/i);
	assert.match(source, /data-fh-click=/);
});

const report = (id, extra = {}) => Object.assign({ id, status: 'open', file_id: 'f' + id, original_name: `umowa <b>${id}</b>.pdf`, report_title: 'Copyright', reporter_name: 'x', reporter_email: 'x@example.test', created_at: 1000 }, extra);
const reportsHtml = `<table><tbody id="reportsBody"></tbody></table><div id="reportsPagination"></div><div id="reportDetailsContent"></div>
	<div id="rejectReportModal"><ul id="rejectReportNames"></ul><textarea id="rejectReason"></textarea></div>
	<div id="deleteReportedModal"><ul id="deleteReportedNames"></ul><input type="checkbox" id="deleteReportedBlock">
		<div id="deleteReportedCopiesRow"><input type="checkbox" id="deleteReportedCopies"><span id="deleteReportedCopiesLabel"></span></div></div>`;

test('deleting a reported file names the file and the report, and goes out once', async () => {
	const page = load({ html: reportsHtml, perms: ['moderation.reports.resolve', 'moderation.files.delete'], api: {
		get_reported_files: { success: true, reports: [report(4), report(5)], total: 2 }, delete_reported_file: { success: true, answered: 1, copies: 0 }, get_report_details: { success: true, report: report(5, { size: 1, copies: 0 }) }
	} });
	const moderation = page.window.FHPanelModeration;
	const names = () => page.$$('#deleteReportedNames li').map(line => line.textContent);
	await moderation.loadReports();
	page.$$('[data-report-action="delete"]')[1].click();
	await page.flush();
	assert.deepEqual(page.opened, ['deleteReportedModal']);
	assert.deepEqual(names(), ['umowa <b>5</b>.pdf', 'Copyright']);
	assert.equal(page.$$('#deleteReportedNames b').length, 0);
	assert.equal(page.byId('deleteReportedCopiesRow').hidden, true, 'there are no copies to offer');
	assert.equal(page.sent('delete_reported_file').length, 0);
	await Promise.all([moderation.confirmDeleteReported(), moderation.confirmDeleteReported()]);
	assert.deepEqual(page.sent('delete_reported_file').map(call => call.body), [{ file_id: 'f5', report_id: 5 }]);
	assert.deepEqual(page.notes.at(-1), ['panel.mod.deleted_answered {"n":1}', 'success']);

	await moderation.showReportDetails(5);
	moderation.deleteFromDetails();
	assert.deepEqual(names(), ['umowa <b>5</b>.pdf', 'Copyright']);
	assert.equal(page.sent('get_report_details').length, 2, 'the details already say how many copies there are');
});

test('a reported file can be refused for good and its copies deleted, only when somebody ticks it', async () => {
	const page = load({ html: reportsHtml, perms: ['moderation.files.delete'], api: {
		get_reported_files: { success: true, reports: [report(4)], total: 1 }, get_report_details: { success: true, report: report(4, { copies: 3 }) },
		delete_reported_file: [{ success: true, answered: 1, copies: 3, blocked: true }, { success: true, answered: 1, copies: 0, blocked: false }]
	} });
	const moderation = page.window.FHPanelModeration;
	await moderation.loadReports();
	for (const expected of ['success', 'error']) {
		page.$('[data-report-action="delete"]').click();
		await page.flush();
		assert.equal(page.byId('deleteReportedCopiesRow').hidden, false);
		assert.equal(page.byId('deleteReportedCopiesLabel').textContent, 'panel.blocked.copies_too {"n":3}');
		assert.deepEqual([page.byId('deleteReportedBlock').checked, page.byId('deleteReportedCopies').checked], [false, false]);
		page.byId('deleteReportedBlock').checked = true;
		page.byId('deleteReportedCopies').checked = true;
		await moderation.confirmDeleteReported();
		assert.deepEqual(page.sent('delete_reported_file').at(-1).body, { file_id: 'f4', report_id: 4, block: true, copies: true });
		assert.equal(page.notes.at(-1)[1], expected);
	}
	assert.match(page.notes[0][0], /panel\.blocked\.copies_deleted \{"n":3\} panel\.blocked\.done$/);
	assert.match(page.notes[1][0], /panel\.blocked\.unknown$/);
});

test('the list of blocked files says who tried, deletes copies and unblocks', async () => {
	const sum = 'ab'.repeat(32);
	const page = load({ html: '<input id="blockedSearch"><table><tbody id="blockedBody"></tbody></table><div id="blockedPagination"></div>', perms: ['moderation.files.delete'], api: {
		admin_blocked_files: { success: true, total: 1, rows: [{ sum, name: '<b>bad</b>.txt', size: 1024, blockedAt: 86400, blockedBy: 'judge', attempts: 2, lastAt: 172800, lastBy: 'sender', lastIp: '203.0.113.9', copies: 4 }] },
		admin_delete_blocked_copies: { success: true, deleted: 4, left: 0 }, admin_unblock_file: { success: false, error: 'Gone' }
	} });
	const moderation = page.window.FHPanelModeration;
	await moderation.loadBlockedFiles();
	const text = page.byId('blockedBody').textContent.replace(/\s+/g, ' ');
	assert.match(text, /<b>bad<\/b>\.txtSHA-256 abababababababab….*1 KiB.*judge.*2.*sender, 203\.0\.113\.9.*4/);
	moderation.deleteBlockedCopies(sum, 'bad.txt', 4);
	moderation.unblockFile(sum, 'bad.txt');
	assert.equal(page.sent('admin_delete_blocked_copies').length, 0);
	for (const [, , run] of page.confirms.slice()) await run();
	await page.flush();
	assert.deepEqual([page.sent('admin_delete_blocked_copies')[0].body, page.sent('admin_unblock_file')[0].body], [{ sum }, { sum }]);
	assert.deepEqual(page.notes, [['panel.blocked.copies_deleted {"n":4}', 'success'], ['Gone', 'error']]);
});

test('rejecting a report shows what is being rejected, as text', async () => {
	const page = load({ html: reportsHtml, perms: ['moderation.reports.resolve'], api: { get_reported_files: { success: true, reports: [report(4)], total: 1 }, reject_report: { success: true } } });
	await page.window.FHPanelModeration.loadReports();
	page.$('[data-report-action="reject"]').click();
	assert.deepEqual(page.$$('#rejectReportNames li').map(line => line.textContent), ['umowa <b>4</b>.pdf', 'Copyright']);
	assert.equal(page.$$('#rejectReportNames b').length, 0);
	page.byId('rejectReason').value = 'Not justified';
	await page.window.FHPanelModeration.confirmRejectReport();
	assert.deepEqual(page.sent('reject_report')[0].body, { report_id: 4, reason: 'Not justified' });
});

test('a report whose file is gone is closed instead, and a closed one only shows the decision', async () => {
	const gone = report(6, { file_id: null, original_name: 'gone.pdf' });
	const closed = report(7, { file_id: null, status: 'rejected', resolved_at: 1766618400, resolved_name: 'judge', resolution_note: 'fine', reporter_email: '', reporter_name: '' });
	const page = load({
		html: reportsHtml + '<select id="reportsState"><option value="open" selected>o</option><option value="closed">c</option></select><button id="reportDetailsReject"></button><button id="reportDetailsDelete"></button><button id="reportDetailsClose"></button>',
		perms: ['moderation.reports.resolve', 'moderation.files.delete'],
		api: {
			get_reported_files: call => ({ success: true, total: 1, reports: [call.params.state === 'closed' ? closed : gone] }),
			get_report_details: call => ({ success: true, report: call.params.id === '7' ? closed : gone }), close_report: { success: true }
		}
	});
	const actions = () => page.$$('[data-report-action]').map(button => button.getAttribute('data-report-action'));
	await page.window.FHPanelModeration.loadReports();
	assert.deepEqual(actions(), ['details', 'close']);
	assert.equal(page.$$('#reportsBody a').length, 0, 'no link to a file that is not there');
	assert.match(page.byId('reportsBody').textContent, /gone\.pdf/);
	page.$('[data-report-action="close"]').click();
	page.confirms[0][2]();
	await page.flush();
	assert.deepEqual(page.sent('close_report').map(call => call.body), [{ report_id: 6 }]);
	await page.window.FHPanelModeration.showReportDetails(6);
	assert.deepEqual(['Reject', 'Delete', 'Close'].map(name => page.byId('reportDetails' + name).hidden), [true, true, false]);

	page.byId('reportsState').value = 'closed';
	await page.window.FHPanelModeration.loadReports();
	assert.deepEqual(actions(), ['details']);
	assert.match(page.byId('reportsBody').textContent, /panel\.mod\.st_rejected[\s\S]*panel\.mod\.reporter_forgotten[\s\S]*judge/);
	await page.window.FHPanelModeration.showReportDetails(7);
	assert.match(page.byId('reportDetailsContent').textContent, /judge[\s\S]*fine/);
	assert.deepEqual(['Reject', 'Delete', 'Close'].map(name => page.byId('reportDetails' + name).hidden), [true, true, true]);
});

const bansHtml = `<div id="ipBansModal"><div id="ipBansMessage"></div>
	<div id="ipBansContent"><input id="ipBansSearch"><table><tbody id="ipBansBody"></tbody></table><div id="ipBansPagination"></div></div>
	<div id="ipBansConfirmView"><p id="unbanConfirmMessage"></p></div></div>
	<select id="banTypeInput"><option value="ip">ip</option><option value="username">username</option></select>
	<input id="banValueInput"><input id="banReasonInput"><select id="banDurationInput"><option value="0">0</option></select>
	<div id="addBanMessage"></div>`;
const banRow = id => ({ id, type: 'ip', value: '198.51.100.' + id, reason: '', expires_at: null });

test('the ban list has pages, a search box and says how many bans there are', async () => {
	const page = load({
		html: bansHtml,
		api: { admin_ip_bans: call => ({ success: true, total: 25, bans: Number(call.params.page) === 1 ? Array.from({ length: 20 }, (_, i) => banRow(i + 1)) : [banRow(21)] }) }
	});
	const { window, byId, timers, sent, opened } = page;
	byId('ipBansSearch').value = 'left over from last time';
	await window.FHPanelModeration.openIPBans();
	assert.deepEqual(opened, ['ipBansModal']);
	assert.equal(sent('admin_ip_bans')[0].params.search, undefined);
	assert.deepEqual(byId('ipBansPagination').querySelectorAll('button').map(button => button.getAttribute('data-fh-click')), ['loadIPBans(0)', 'loadIPBans(1)', 'loadIPBans(2)', 'loadIPBans(2)']);
	assert.equal(byId('ipBansPagination').querySelector('.page-info').textContent, '25 panel.modal.bans_pager');
	await window.FHPanelModeration.loadIPBans(2);
	assert.match(byId('ipBansBody').textContent, /198\.51\.100\.21/);

	for (const text of ['1', '19', '198']) {
		byId('ipBansSearch').value = text;
		window.FHPanelModeration.scheduleBanSearch();
	}
	await timers.advance(1000);
	assert.equal(sent('admin_ip_bans').length, 3, 'one request once typing pauses');
	const last = sent('admin_ip_bans').at(-1);
	assert.deepEqual([last.params.page, last.params.search], ['1', '198']);
	assert.deepEqual(opened, ['ipBansModal'], 'searching does not open the dialog again and take the focus away');
});

test('taking off the last ban of the last page goes back to the page before', async () => {
	let total = 21;
	const page = load({
		html: bansHtml,
		api: {
			admin_ip_bans: call => ({ success: true, total, bans: Number(call.params.page) === 1 ? [banRow(1)] : (total > 20 ? [banRow(21)] : []) }),
			admin_unban_ip: () => { total = 20; return { success: true }; }
		}
	});
	await page.window.FHPanelModeration.loadIPBans(2);
	page.window.FHPanelModeration.unbanIP(21, 'ip', '198.51.100.21', '-');
	await page.window.FHPanelModeration.confirmUnban();
	await page.flush();
	assert.deepEqual(page.sent('admin_ip_bans').map(call => call.params.page), ['2', '2', '1']);
	assert.match(page.byId('ipBansBody').textContent, /198\.51\.100\.1/);
	assert.equal(page.byId('ipBansContent').style.display, 'block');
});

test('a name as short as the site allows can be banned', async () => {
	const page = load({
		html: bansHtml,
		config: { inputLimits: { usernameMin: 2 } },
		api: { admin_ban_ip: { success: true }, admin_ip_bans: { success: true, total: 0, bans: [] } }
	});
	page.byId('banTypeInput').value = 'username';
	page.byId('banDurationInput').value = '0';
	page.byId('banValueInput').value = 'a';
	await page.window.FHPanelModeration.executeAddBan();
	assert.equal(page.sent('admin_ban_ip').length, 0);
	assert.match(page.byId('addBanMessage').textContent, /username_short_configured \{"min":2\}/);
	page.byId('banValueInput').value = 'ab';
	await page.window.FHPanelModeration.executeAddBan();
	assert.equal(page.sent('admin_ban_ip')[0].body.value, 'ab');
});
