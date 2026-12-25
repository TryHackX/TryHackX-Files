(function () {
	'use strict';

	const PAUSES_MS = [1000, 3000, 8000, 20000, 40000];
	const SILENCE_MS = 120000;
	const FINISH_MS = 600000;
	const QUICK_PART_MS = 3000;
	const LARGEST_PART = 4;
	const UNFINISHED = 'unfinishedUploads';
	const { formatSize } = window.FHUtil;
	const { msg } = window.FHLang;

	const pause = (entry, ms) => new Promise(resolve => {
		const timer = setTimeout(resolve, ms);
		entry.abort = () => { clearTimeout(timer); resolve(); };
	});
	const stopped = () => ({ failure: { main: msg('up.cancelled'), sub: '' } });
	const interrupted = (entry, received) => ({
		failure: {
			main: msg('up.net_error'), retry: true, lost: true,
			sub: received > 0 ? msg('up.kept', { done: formatSize(received), size: formatSize(entry.size) }) : undefined
		}
	});

	function alone(key, work) {
		const locks = window.navigator.locks;
		if (!locks) return work();
		return locks.request('upload-' + key, { ifAvailable: true }, lock => (lock ? work() : { failure: { main: msg('up.elsewhere'), sub: msg('up.elsewhere_sub') } }));
	}

	function create({ url, partSize, owner, refusal, headers, forgotten, onProgress, onWait }) {
		const storage = window.FHStorage.local;
		const suits = entry => partSize > 0 && entry.size > 2 * partSize && !entry.whole;
		const markOf = entry => [owner(), entry.size, entry.modified, entry.name].join('|');

		function unfinished() {
			let kept = {};
			try {
				kept = JSON.parse(storage.get(UNFINISHED)) || {};
			} catch (error) { kept = {}; }
			return Object.fromEntries(Object.entries(kept).filter(([, one]) => one && one.key && one.until > Date.now()));
		}

		const keyOf = entry => (suits(entry) ? (unfinished()[markOf(entry)] || {}).key || '' : '');

		function keepKey(entry, key, seconds) {
			const kept = unfinished();
			if (key) kept[markOf(entry)] = { key, until: Date.now() + seconds * 1000 };
			else delete kept[markOf(entry)];
			if (Object.keys(kept).length) storage.set(UNFINISHED, JSON.stringify(kept));
			else storage.remove(UNFINISHED);
		}

		function ask(entry, method, path, sent, { body = null, onSent = null, patience = SILENCE_MS } = {}) {
			return new Promise(resolve => {
				const xhr = new XMLHttpRequest();
				let timer = null;
				const answer = () => {
					clearTimeout(timer);
					let read = {};
					try { read = JSON.parse(xhr.responseText || '{}') || {}; } catch (error) { read = {}; }
					resolve({ status: xhr.status || 0, text: xhr.responseText || '', body: read });
				};
				const listen = () => {
					clearTimeout(timer);
					timer = setTimeout(() => xhr.abort(), patience);
				};
				entry.abort = () => xhr.abort();
				xhr.onload = answer;
				xhr.onerror = answer;
				xhr.onabort = answer;
				if (onSent) {
					xhr.upload.onprogress = event => {
						listen();
						onSent(event.loaded);
					};
				}
				xhr.open(method, url + path, true);
				Object.entries(sent).forEach(([name, value]) => xhr.setRequestHeader(name, value));
				if (body) xhr.setRequestHeader('Content-Type', 'application/octet-stream');
				listen();
				xhr.send(body);
			});
		}

		const refused = answer => ({ failure: refusal(answer.status, answer.text) });

		async function begin(entry, token) {
			const answer = await ask(entry, 'POST', '/start', {
				'X-Filename': encodeURIComponent(entry.name), 'X-Upload-Size': String(entry.size), 'X-Upload-Token': token, 'X-Upload-ID': entry.clientId
			});
			if (entry.stopped) return stopped();
			if (answer.status === 404 || answer.status === 405) return { whole: true };
			if (answer.status === 0) return interrupted(entry, 0);
			if (answer.status !== 200 || !answer.body.key) return refused(answer);
			keepKey(entry, answer.body.key, Number(answer.body.expires_in) || 0);
			return { key: answer.body.key, received: 0 };
		}

		function nextStep(entry, key, received, size, extra) {
			const sent = Object.assign({ 'X-Upload-Key': key }, extra);
			if (received < 0) return ask(entry, 'GET', '/part', sent);
			if (received >= entry.size) return ask(entry, 'POST', '/finish', sent, { patience: FINISH_MS });
			return ask(entry, 'POST', '/part', Object.assign(sent, { 'X-Upload-Offset': String(received) }), {
				body: entry.file.slice(received, received + size),
				onSent: loaded => onProgress(entry, Math.min(entry.size, received + loaded))
			});
		}

		async function goOn(entry, key, received) {
			let size = partSize;
			let best = received;
			let vain = 0;
			for (;;) {
				const asked = Date.now();
				const last = received >= entry.size;
				const extra = last ? await headers(entry, { part_key: key }) : {};
				if (entry.stopped) return stopped();
				if (extra.failure) return extra;
				const answer = await nextStep(entry, key, received, size, extra.headers);
				if (entry.stopped) return stopped();
				if (last && answer.body.code === 'password' && forgotten(entry)) continue;
				if (last && answer.status === 200) {
					const [id, token = ''] = answer.text.split(':');
					return { id, token };
				}
				const place = Number(answer.body.received ?? -1);
				if ((answer.status === 200 || answer.status === 412) && place >= 0) {
					if (place > best) {
						if (received >= 0 && Date.now() - asked < QUICK_PART_MS) size = Math.min(size * 2, partSize * LARGEST_PART);
						best = place;
						vain = 0;
						entry.tries = 0;
					} else if (received >= 0) {
						vain += 1;
						if (vain > PAUSES_MS.length) return interrupted(entry, best);
					}
					received = place;
					onProgress(entry, received);
					continue;
				}
				if (answer.status === 409) return { cut: true };
				if (answer.status === 404) {
					keepKey(entry, '');
					return { failure: { main: msg('up.kept_gone'), retry: true } };
				}
				const passing = !answer.body.code && (answer.status === 0 || answer.status === 429 || (answer.status >= 500 && answer.status !== 507));
				if (!passing) {
					if (answer.body.code === 'blocked_file') keepKey(entry, '');
					return refused(answer);
				}
				if (vain >= PAUSES_MS.length || window.navigator.onLine === false) return interrupted(entry, best);
				onWait(entry, PAUSES_MS[vain], Math.max(0, best));
				await pause(entry, PAUSES_MS[vain]);
				if (entry.stopped) return stopped();
				vain += 1;
				size = partSize;
				received = -1;
				entry.samples = [];
			}
		}

		async function send(entry, key, token) {
			const from = key ? { key, received: -1 } : await begin(entry, token);
			const outcome = from.key ? await alone(from.key, () => goOn(entry, from.key, from.received)) : from;
			if (outcome.id || outcome.cut || entry.cutByAdmin) keepKey(entry, '');
			return outcome;
		}

		function giveUp(entry) {
			const key = keyOf(entry);
			if (!key) return;
			keepKey(entry, '');
			ask(entry, 'POST', '/cancel', { 'X-Upload-Key': key });
		}

		return { giveUp, keyOf, send, suits };
	}

	window.FHUploadParts = { create };
}());
