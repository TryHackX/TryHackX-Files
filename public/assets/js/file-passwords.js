(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const second = () => new Promise(resolve => window.setTimeout(resolve, 1000));
	let created = 0;

	function make(tag, className, text) {
		const element = document.createElement(tag);
		if (className) element.className = className;
		if (text) element.textContent = text;
		return element;
	}

	function passwordField(labelText) {
		const row = make('div', 'form-group');
		const label = make('label', '', labelText);
		const input = make('input', 'auth-input');
		created += 1;
		input.id = 'filePassword' + created;
		input.type = 'password';
		input.maxLength = 1024;
		input.autocomplete = 'off';
		label.htmlFor = input.id;
		label.title = labelText;
		row.append(label, input);
		return { row, input };
	}

	function mount(holder, files) {
		const fields = files.map(file => {
			const id = String(file.id || '');
			const { row, input } = passwordField(String(file.name || id));
			const note = make('small', 'field-status status-bad', t('fpw.wrong'));
			note.id = input.id + 'Note';
			note.hidden = true;
			row.appendChild(note);
			const field = { id, row, input, note, own: false };
			input.addEventListener('input', () => {
				field.own = input.value !== '';
				unmark(field);
			});
			return field;
		});
		const rows = fields.map(field => field.row);
		if (fields.length > 1) {
			const common = passwordField(t('fpw.same'));
			common.input.addEventListener('input', () => {
				fields.filter(field => !field.own).forEach(field => {
					field.input.value = common.input.value;
					unmark(field);
				});
			});
			rows.unshift(common.row);
		}
		holder.replaceChildren(...rows);
		window.FHUi.addEyes(holder);

		function mark(field, wrong) {
			field.wrong = wrong;
			field.note.hidden = !wrong;
			field.note.classList.toggle('show', wrong);
			field.input.classList.toggle('error', wrong);
			field.input.setAttribute('aria-invalid', String(wrong));
			if (wrong) field.input.setAttribute('aria-describedby', field.note.id);
			else field.input.removeAttribute('aria-describedby');
		}
		function unmark(field) {
			if (field.wrong) mark(field, false);
		}

		return {
			focus() { holder.querySelector('input')?.focus(); },
			values() {
				return Object.fromEntries(fields.filter(field => field.input.value !== '').map(field => [field.id, field.input.value]));
			},
			markWrong(list) {
				const ids = new Set(list.map(file => String(file.id)));
				fields.forEach(field => mark(field, ids.has(field.id)));
				const first = fields.find(field => field.wrong);
				if (first) {
					first.input.focus();
					first.input.select();
				}
			},
			dropWrong() {
				fields.filter(field => field.wrong).forEach(field => {
					field.input.value = '';
					field.own = true;
					unmark(field);
				});
			}
		};
	}

	async function send(action, body, progress = () => {}, stopped = () => false) {
		for (;;) {
			const answer = await window.FHApi.post(action, body);
			if (!answer || !answer.continue || stopped()) return answer;
			progress(t('fpw.progress', { n: answer.left }));
			for (let left = Number(answer.retry_after) || 0; left > 0; left -= 1) {
				progress(t('fpw.wait', { seconds: left, n: answer.left }));
				await second();
				if (stopped()) return answer;
			}
		}
	}

	window.FHFilePasswords = Object.freeze({ mount, send });
}());
