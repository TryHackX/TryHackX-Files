'use strict';

const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const RAW_TEXT = new Set(['script', 'style']);
const PLAIN_TEXT = new Set(['textarea', 'title']);
const CLOSED_BY = {
	li: ['li'], option: ['option'], tr: ['tr', 'td', 'th'], td: ['td', 'th'], th: ['td', 'th'],
	dt: ['dt', 'dd'], dd: ['dt', 'dd'], tbody: ['tr', 'td', 'th', 'thead', 'tbody'], p: ['p']
};
const SCOPE = new Set(['table', 'ul', 'ol', 'select', 'dl', 'div', 'form', 'section', 'td', 'th']);
const ENTITIES = {
	amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', copy: '©', hellip: '…', ndash: '–', mdash: '—',
	bull: '•', times: '×', middot: '·', larr: '←', rarr: '→', lsaquo: '‹', rsaquo: '›', laquo: '«', raquo: '»'
};
const SVG_CASE = { viewbox: 'viewBox', preserveaspectratio: 'preserveAspectRatio' };
const QUIET = new Set(['load', 'error', 'focus', 'blur', 'mouseenter', 'mouseleave', 'scroll']);
const STRING_PROPS = {
	title: 'title', href: 'href', src: 'src', alt: 'alt', name: 'name', placeholder: 'placeholder', target: 'target',
	rel: 'rel', autocomplete: 'autocomplete', action: 'action', method: 'method', min: 'min', max: 'max', step: 'step',
	lang: 'lang', poster: 'poster', download: 'download', loading: 'loading', accept: 'accept', htmlFor: 'for', content: 'content'
};
const BOOLEAN_PROPS = { hidden: 'hidden', disabled: 'disabled', required: 'required', readOnly: 'readonly', multiple: 'multiple', open: 'open', controls: 'controls' };
const NUMBER_PROPS = { maxLength: ['maxlength', -1], minLength: ['minlength', -1], colSpan: ['colspan', 1], rowSpan: ['rowspan', 1], width: ['width', 0], height: ['height', 0] };

function decodeEntities(value) {
	return String(value).replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (match, name) => {
		if (name[0] !== '#') return Object.prototype.hasOwnProperty.call(ENTITIES, name.toLowerCase()) ? ENTITIES[name.toLowerCase()] : match;
		const code = /^#x/i.test(name) ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);
		return code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : match;
	});
}

const escapeText = value => String(value).replace(/&/g, '&amp;').replace(/\u00a0/g, '&nbsp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const escapeAttribute = value => String(value).replace(/&/g, '&amp;').replace(/\u00a0/g, '&nbsp;').replace(/"/g, '&quot;');
const camel = name => name.replace(/-([a-z])/g, (_match, letter) => letter.toUpperCase());
const dashed = name => name.replace(/[A-Z]/g, letter => '-' + letter.toLowerCase());

function readTag(html, at) {
	const name = /^[a-z][^\s/>]*/i.exec(html.slice(at));
	let i = at + name[0].length;
	const attrs = [];
	let selfClosing = false;
	while (i < html.length) {
		while (/[\s/]/.test(html[i] || '')) { selfClosing = html[i] === '/'; i += 1; }
		if (i >= html.length || html[i] === '>') break;
		selfClosing = false;
		const start = i;
		i += 1;
		while (i < html.length && !/[\s/>=]/.test(html[i])) i += 1;
		const attribute = html.slice(start, i).toLowerCase();
		let next = i;
		while (/\s/.test(html[next] || '')) next += 1;
		let value = '';
		if (html[next] === '=') {
			next += 1;
			while (/\s/.test(html[next] || '')) next += 1;
			const quote = html[next];
			if (quote === '"' || quote === "'") {
				const end = html.indexOf(quote, next + 1);
				value = html.slice(next + 1, end < 0 ? html.length : end);
				i = end < 0 ? html.length : end + 1;
			} else {
				const end = next + (/^[^\s>]*/.exec(html.slice(next))[0].length);
				value = html.slice(next, end);
				i = end;
			}
		}
		if (!attrs.some(([known]) => known === attribute)) attrs.push([attribute, decodeEntities(value)]);
	}
	return { name: name[0].toLowerCase(), attrs, selfClosing, end: Math.min(html.length, i + 1) };
}

function parseInto(root, source, document) {
	const html = String(source);
	const stack = [root];
	const top = () => stack[stack.length - 1];
	const text = value => { if (value) top().appendChild(document.createTextNode(value)); };
	let i = 0;
	while (i < html.length) {
		const open = html.indexOf('<', i);
		if (open < 0) { text(decodeEntities(html.slice(i))); break; }
		if (open > i) text(decodeEntities(html.slice(i, open)));
		if (html.startsWith('<!--', open)) {
			const end = html.indexOf('-->', open + 4);
			i = end < 0 ? html.length : end + 3;
		} else if (html[open + 1] === '!' || html[open + 1] === '?') {
			const end = html.indexOf('>', open);
			i = end < 0 ? html.length : end + 1;
		} else if (/^<\/[a-z]/i.test(html.slice(open, open + 3))) {
			const end = html.indexOf('>', open);
			const name = html.slice(open + 2, end < 0 ? html.length : end).trim().toLowerCase();
			const found = stack.map(node => node.tagName.toLowerCase()).lastIndexOf(name);
			if (found > 0) stack.length = found;
			i = end < 0 ? html.length : end + 1;
		} else if (/^<[a-z]/i.test(html.slice(open, open + 2))) {
			const tag = readTag(html, open + 1);
			const closes = CLOSED_BY[tag.name];
			while (closes && stack.length > 1 && closes.includes(top().tagName.toLowerCase())) stack.pop();
			const inSvg = stack.some(node => node.tagName === 'SVG');
			const element = document.createElement(tag.name);
			tag.attrs.forEach(([name, value]) => element.setAttribute(name, value));
			top().appendChild(element);
			i = tag.end;
			if (RAW_TEXT.has(tag.name) || PLAIN_TEXT.has(tag.name)) {
				const close = html.toLowerCase().indexOf('</' + tag.name, i);
				const body = html.slice(i, close < 0 ? html.length : close);
				if (body) element.appendChild(document.createTextNode(PLAIN_TEXT.has(tag.name) ? decodeEntities(body) : body));
				i = close < 0 ? html.length : html.indexOf('>', close) + 1;
			} else if (!VOID.has(tag.name) && !(tag.selfClosing && (inSvg || tag.name === 'svg'))) {
				stack.push(element);
			}
		} else {
			text('<');
			i = open + 1;
		}
	}
}

function parseSelector(source) {
	const selector = source.trim();
	const parts = [];
	let combinator = null;
	let i = 0;
	while (i < selector.length) {
		const gap = /^\s*([>+~]?)\s*/.exec(selector.slice(i));
		if (parts.length) combinator = gap[1] || ' ';
		i += gap[0].length;
		const compound = { tag: '', tests: [], combinator };
		const tag = /^(?:\*|[a-z][\w-]*)/i.exec(selector.slice(i));
		if (tag) { compound.tag = tag[0] === '*' ? '' : tag[0].toLowerCase(); i += tag[0].length; }
		for (;;) {
			const rest = selector.slice(i);
			let match;
			if ((match = /^[.#]([\w-]+)/.exec(rest))) {
				const [, value] = match;
				compound.tests.push(rest[0] === '.' ? node => node.classList.contains(value) : node => node.id === value);
			} else if ((match = /^\[\s*([\w-]+)\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|'([^']*)'|([^\]\s]+))\s*)?\]/.exec(rest))) {
				const [, name, operator, double, single, bare] = match;
				const wanted = double ?? single ?? bare ?? '';
				compound.tests.push(node => {
					const actual = node.getAttribute(name);
					if (actual === null) return false;
					if (!operator) return true;
					if (operator === '=') return actual === wanted;
					if (operator === '^=') return wanted !== '' && actual.startsWith(wanted);
					if (operator === '$=') return wanted !== '' && actual.endsWith(wanted);
					if (operator === '*=') return wanted !== '' && actual.includes(wanted);
					return actual.split(/\s+/).includes(wanted);
				});
			} else if ((match = /^:(not|is|has)\(((?:[^()]|\([^()]*\))*)\)/.exec(rest))) {
				const [, kind, inner] = match;
				if (kind === 'has') compound.tests.push(node => node.querySelectorAll(inner.trim().replace(/^>\s*/, ':scope > ')).length > 0);
				else compound.tests.push(node => node.matches(inner) === (kind === 'is'));
			} else if ((match = /^:([a-z-]+)(?:\((\d+)\))?/.exec(rest))) {
				const [, name, argument] = match;
				const position = node => (node.parentNode ? node.parentNode.children.indexOf(node) : 0);
				const count = node => (node.parentNode ? node.parentNode.children.length : 1);
				const tests = {
					checked: node => node.checked === true || (node.tagName === 'OPTION' && node.selected),
					disabled: node => node.disabled === true,
					enabled: node => node.disabled !== true,
					'first-child': node => position(node) === 0,
					'last-child': node => position(node) === count(node) - 1,
					'only-child': node => count(node) === 1,
					'nth-child': node => position(node) === Number(argument) - 1,
					scope: (node, scope) => node === scope,
					empty: node => node.childNodes.length === 0,
					invalid: node => node.validity && node.validity.valid === false
				};
				if (!tests[name]) throw new Error('mini-dom: unsupported selector :' + name);
				compound.tests.push(tests[name]);
			} else break;
			i += match[0].length;
		}
		if (!compound.tag && !compound.tests.length && !/^\*/.test(selector)) throw new Error('mini-dom: unsupported selector ' + source);
		parts.push(compound);
	}
	return parts;
}

const selectorCache = new Map();
function selectorsOf(source) {
	if (!selectorCache.has(source)) {
		const list = [];
		let depth = 0;
		let from = 0;
		for (let i = 0; i <= source.length; i += 1) {
			if (source[i] === '(' || source[i] === '[') depth += 1;
			else if (source[i] === ')' || source[i] === ']') depth -= 1;
			else if ((source[i] === ',' && depth === 0) || i === source.length) { list.push(parseSelector(source.slice(from, i))); from = i + 1; }
		}
		selectorCache.set(source, list);
	}
	return selectorCache.get(source);
}

function matchesCompound(node, compound, scope) {
	return node.nodeType === 1
		&& (!compound.tag || node.tagName.toLowerCase() === compound.tag)
		&& compound.tests.every(check => check(node, scope));
}

function matchesParts(node, parts, scope, at = parts.length - 1) {
	if (!matchesCompound(node, parts[at], scope)) return false;
	if (at === 0) return true;
	const { combinator } = parts[at];
	if (combinator === '>') return Boolean(node.parentNode) && matchesParts(node.parentNode, parts, scope, at - 1);
	if (combinator === '+') return Boolean(node.previousElementSibling) && matchesParts(node.previousElementSibling, parts, scope, at - 1);
	if (combinator === '~') {
		for (let other = node.previousElementSibling; other; other = other.previousElementSibling) if (matchesParts(other, parts, scope, at - 1)) return true;
		return false;
	}
	for (let other = node.parentNode; other; other = other.parentNode) if (matchesParts(other, parts, scope, at - 1)) return true;
	return false;
}

class MiniEvents {
	constructor() { this._entries = []; }

	get listeners() {
		const byType = {};
		this._entries.forEach(entry => { (byType[entry.type] ||= []).push(entry.handler); });
		return byType;
	}

	addEventListener(type, handler, options) {
		if (!handler || this._entries.some(entry => entry.type === type && entry.handler === handler)) return;
		const settings = typeof options === 'object' && options ? options : { capture: Boolean(options) };
		this._entries.push({ type, handler, capture: Boolean(settings.capture), once: Boolean(settings.once) });
	}

	removeEventListener(type, handler) {
		this._entries = this._entries.filter(entry => entry.type !== type || entry.handler !== handler);
	}

	_fire(event, capture) {
		let last;
		this._entries.filter(entry => entry.type === event.type && (capture === null || entry.capture === capture)).forEach(entry => {
			if (event._stopNow) return;
			if (entry.once) this.removeEventListener(entry.type, entry.handler);
			try { event.currentTarget = this; } catch (_error) { return; }
			last = typeof entry.handler === 'function' ? entry.handler.call(this, event) : entry.handler.handleEvent(event);
		});
		return last;
	}

	dispatchEvent(event) {
		const node = this;
		if (!event.target) { try { event.target = node; } catch (_error) { return true; } }
		const prevent = event.preventDefault;
		const stop = event.stopPropagation;
		const stopNow = event.stopImmediatePropagation;
		event.preventDefault = function () { event.defaultPrevented = true; if (prevent) prevent.call(event); };
		event.stopPropagation = function () { event._stop = true; if (stop) stop.call(event); };
		event.stopImmediatePropagation = function () { event._stop = true; event._stopNow = true; if (stopNow) stopNow.call(event); };
		const path = [];
		for (let at = node.parentNode; at; at = at.parentNode) path.push(at);
		const document = node.ownerDocument || null;
		if (document && document !== node && (!path.length || !path.includes(document))) path.push(document);
		if (document && document.defaultView) path.push(document.defaultView);
		const reachable = path.filter(at => typeof at._fire === 'function');
		reachable.slice().reverse().forEach(at => { if (!event._stop) at._fire(event, true); });
		if (!event._stop) event.lastResult = node._fire(event, null);
		if (event.bubbles !== undefined ? event.bubbles : !QUIET.has(event.type)) reachable.forEach(at => { if (!event._stop) at._fire(event, false); });
		return !event.defaultPrevented;
	}
}

class MiniNode extends MiniEvents {
	constructor(ownerDocument) {
		super();
		this.ownerDocument = ownerDocument;
		this.parentNode = null;
	}

	get parentElement() { return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null; }
	get isConnected() {
		for (let node = this; node; node = node.parentNode) if (node === this.ownerDocument.documentElement || node === this.ownerDocument.body) return true;
		return false;
	}
	_sibling(step, only) {
		if (!this.parentNode) return null;
		const list = only ? this.parentNode.children : this.parentNode.childNodes;
		return list[list.indexOf(this) + step] || null;
	}
	get nextSibling() { return this._sibling(1, false); }
	get previousSibling() { return this._sibling(-1, false); }
	remove() { if (this.parentNode) this.parentNode.removeChild(this); }
	replaceWith(...nodes) {
		const parent = this.parentNode;
		if (!parent) return;
		nodes.forEach(node => parent.insertBefore(node, this));
		parent.removeChild(this);
	}
	before(...nodes) { nodes.forEach(node => this.parentNode.insertBefore(node, this)); }
	after(...nodes) { const next = this.nextSibling; nodes.forEach(node => this.parentNode.insertBefore(node, next)); }
}

class MiniText extends MiniNode {
	constructor(text, ownerDocument) {
		super(ownerDocument);
		this.nodeType = 3;
		this.data = String(text);
	}

	get nodeName() { return '#text'; }
	get nodeValue() { return this.data; }
	set nodeValue(value) { this.data = String(value); }
	get textContent() { return this.data; }
	set textContent(value) { this.data = String(value); }
	get outerHTML() { return escapeText(this.data); }
	cloneNode() { return new MiniText(this.data, this.ownerDocument); }
}

function makeStyle() {
	const values = {};
	return new Proxy(values, {
		get(target, property) {
			if (property === 'setProperty') return (name, value) => { target[name.startsWith('--') ? name : camel(name)] = String(value); };
			if (property === 'getPropertyValue') return name => target[name.startsWith('--') ? name : camel(name)] ?? '';
			if (property === 'removeProperty') return name => { delete target[name.startsWith('--') ? name : camel(name)]; };
			if (property === 'cssText') return Object.keys(target).filter(key => target[key] !== '').map(key => (key.startsWith('--') ? key : dashed(key)) + ': ' + target[key] + ';').join(' ');
			return typeof property === 'string' && !(property in target) ? '' : target[property];
		},
		set(target, property, value) {
			if (property === 'cssText') {
				Object.keys(target).forEach(key => delete target[key]);
				String(value).split(';').forEach(rule => {
					const at = rule.indexOf(':');
					if (at > 0) target[camel(rule.slice(0, at).trim())] = rule.slice(at + 1).trim();
				});
			} else target[property] = value === null || value === undefined ? '' : String(value);
			return true;
		}
	});
}

class MiniElement extends MiniNode {
	constructor(tagName, ownerDocument) {
		super(ownerDocument);
		const self = this;
		this.nodeType = 1;
		this.tagName = String(tagName).toUpperCase();
		this.childNodes = [];
		this.attributes = {};
		this.style = makeStyle();
		this.dataset = new Proxy({}, {
			get: (_target, key) => (typeof key === 'string' ? self.attributes['data-' + dashed(key)] : undefined),
			set: (_target, key, value) => { self.attributes['data-' + dashed(key)] = String(value); return true; },
			has: (_target, key) => typeof key === 'string' && 'data-' + dashed(key) in self.attributes,
			deleteProperty: (_target, key) => { delete self.attributes['data-' + dashed(key)]; return true; },
			ownKeys: () => Object.keys(self.attributes).filter(name => name.startsWith('data-')).map(name => camel(name.slice(5))),
			getOwnPropertyDescriptor: (_target, key) => ({ enumerable: true, configurable: true, value: self.attributes['data-' + dashed(key)] })
		});
		const names = () => String(self.attributes.class || '').split(/\s+/).filter(Boolean);
		const write = list => { self.attributes.class = list.join(' '); };
		this.classList = {
			add: (...added) => write(Array.from(new Set(names().concat(added)))),
			remove: (...removed) => { if ('class' in self.attributes) write(names().filter(name => !removed.includes(name))); },
			contains: name => names().includes(name),
			toggle(name, force) {
				const on = force === undefined ? !names().includes(name) : Boolean(force);
				if (on) this.add(name); else this.remove(name);
				return on;
			},
			get length() { return names().length; }
		};
	}

	get nodeName() { return this.tagName; }
	get className() { return this.attributes.class || ''; }
	set className(value) { this.attributes.class = String(value); }
	get id() { return this.attributes.id || ''; }
	set id(value) { this.attributes.id = String(value); }
	get type() { return this.attributes.type ?? (this.tagName === 'BUTTON' ? 'submit' : this.tagName === 'INPUT' ? 'text' : ''); }
	set type(value) { this.attributes.type = String(value); }
	get tabIndex() { return this.attributes.tabindex === undefined ? (/^(A|BUTTON|INPUT|SELECT|TEXTAREA)$/.test(this.tagName) ? 0 : -1) : Number(this.attributes.tabindex); }
	set tabIndex(value) { this.attributes.tabindex = String(value); }

	get options() { return this.querySelectorAll('option'); }
	get selected() { return this._selected ?? 'selected' in this.attributes; }
	set selected(value) { this._selected = Boolean(value); }
	get selectedIndex() { return this.options.findIndex(option => option.value === this.value); }
	get value() {
		if (this.tagName === 'SELECT') {
			const options = this.options;
			if (this._value !== undefined && (!options.length || options.some(option => option.value === this._value))) return this._value;
			const chosen = options.find(option => option.selected) || options[0];
			return chosen ? chosen.value : '';
		}
		if (this._value !== undefined) return this._value;
		if (this.tagName === 'TEXTAREA') return this.textContent;
		if (this.tagName === 'OPTION') return this.attributes.value ?? this.textContent;
		if (/^(checkbox|radio)$/.test(this.attributes.type || '')) return this.attributes.value ?? 'on';
		return this.attributes.value ?? '';
	}
	set value(value) { this._value = value === null || value === undefined ? '' : String(value); }
	get checked() { return this._checked ?? 'checked' in this.attributes; }
	set checked(value) { this._checked = Boolean(value); }

	get children() { return this.childNodes.filter(node => node.nodeType === 1); }
	get childElementCount() { return this.children.length; }
	get firstChild() { return this.childNodes[0] || null; }
	get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
	get firstElementChild() { return this.children[0] || null; }
	get lastElementChild() { return this.children[this.children.length - 1] || null; }
	get nextElementSibling() { return this._sibling(1, true); }
	get previousElementSibling() { return this._sibling(-1, true); }
	get rows() { return this.querySelectorAll('tr'); }
	get cells() { return this.children.filter(node => /^T[DH]$/.test(node.tagName)); }
	get cellIndex() { return this.parentNode ? this.parentNode.cells.indexOf(this) : -1; }
	get tHead() { return this.children.find(node => node.tagName === 'THEAD') || null; }
	get tBodies() { return this.children.filter(node => node.tagName === 'TBODY'); }
	get elements() { return this.querySelectorAll('input, select, textarea, button'); }
	get form() { return this.closest('form'); }
	get labels() { return this.ownerDocument.querySelectorAll('label').filter(label => (this.id && label.htmlFor === this.id) || label.contains(this)); }

	get textContent() { return this.childNodes.map(node => node.textContent).join(''); }
	set textContent(value) {
		this._clear();
		if (value !== null && value !== undefined && String(value) !== '') this.appendChild(new MiniText(value, this.ownerDocument));
	}
	get innerText() { return this.textContent; }
	set innerText(value) { this.textContent = value; }

	get innerHTML() { return this.childNodes.map(node => (RAW_TEXT.has(this.tagName.toLowerCase()) ? node.textContent : node.outerHTML)).join(''); }
	set innerHTML(value) {
		this._clear();
		this.assignedHtml = String(value);
		parseInto(this, value, this.ownerDocument);
	}
	get outerHTML() {
		const tag = this.tagName.toLowerCase();
		const style = this.style.cssText;
		const attrs = Object.entries(this.attributes).filter(([name]) => name !== 'style').concat(style ? [['style', style]] : []);
		const open = '<' + tag + attrs.map(([name, value]) => ` ${SVG_CASE[name] || name}="${escapeAttribute(value)}"`).join('') + '>';
		return VOID.has(tag) ? open : open + this.innerHTML + '</' + tag + '>';
	}
	set outerHTML(value) {
		const holder = new MiniElement('div', this.ownerDocument);
		holder.innerHTML = value;
		this.replaceWith(...holder.childNodes.slice());
	}
	insertAdjacentHTML(position, html) {
		const holder = new MiniElement('div', this.ownerDocument);
		holder.innerHTML = html;
		this._insertAdjacent(position, holder.childNodes.slice());
	}
	insertAdjacentElement(position, node) { this._insertAdjacent(position, [node]); return node; }
	_insertAdjacent(position, nodes) {
		if (position === 'beforebegin') this.before(...nodes);
		else if (position === 'afterend') this.after(...nodes);
		else if (position === 'afterbegin') this.prepend(...nodes);
		else this.append(...nodes);
	}

	setAttribute(name, value) {
		const key = String(name).toLowerCase();
		if (key === 'style') this.style.cssText = value;
		this.attributes[key] = String(value);
	}
	getAttribute(name) {
		const key = String(name).toLowerCase();
		if (key === 'style') return this.style.cssText || null;
		return Object.prototype.hasOwnProperty.call(this.attributes, key) ? this.attributes[key] : null;
	}
	hasAttribute(name) { return this.getAttribute(name) !== null; }
	removeAttribute(name) {
		if (name === 'style') this.style.cssText = '';
		delete this.attributes[String(name).toLowerCase()];
	}
	toggleAttribute(name, force) {
		const on = force === undefined ? !this.hasAttribute(name) : Boolean(force);
		if (on) this.setAttribute(name, ''); else this.removeAttribute(name);
		return on;
	}
	getAttributeNames() { return Object.keys(this.attributes); }

	_clear() { this.childNodes.forEach(node => { node.parentNode = null; }); this.childNodes = []; }
	insertBefore(node, reference) {
		if (typeof node === 'string') node = new MiniText(node, this.ownerDocument);
		if (node.nodeType === 11) { node.childNodes.slice().forEach(child => this.insertBefore(child, reference)); return node; }
		if (node.parentNode) node.parentNode.removeChild(node);
		node.parentNode = this;
		const at = reference ? this.childNodes.indexOf(reference) : -1;
		if (at >= 0) this.childNodes.splice(at, 0, node); else this.childNodes.push(node);
		return node;
	}
	appendChild(node) { return this.insertBefore(node, null); }
	append(...nodes) { nodes.forEach(node => this.insertBefore(typeof node === 'object' ? node : String(node), null)); }
	prepend(...nodes) { const first = this.firstChild; nodes.forEach(node => this.insertBefore(typeof node === 'object' ? node : String(node), first)); }
	removeChild(node) {
		const at = this.childNodes.indexOf(node);
		if (at >= 0) this.childNodes.splice(at, 1);
		node.parentNode = null;
		return node;
	}
	replaceChildren(...nodes) { this._clear(); this.append(...nodes); }
	contains(node) { for (let at = node; at; at = at.parentNode) if (at === this) return true; return false; }
	cloneNode(deep) {
		const clone = new MiniElement(this.tagName, this.ownerDocument);
		clone.attributes = Object.assign({}, this.attributes);
		clone.style.cssText = this.style.cssText;
		if (deep) this.childNodes.forEach(node => clone.appendChild(node.cloneNode(true)));
		return clone;
	}

	matches(selector) { return selectorsOf(selector).some(parts => matchesParts(this, parts, this)); }
	closest(selector) {
		for (let node = this; node && node.nodeType === 1; node = node.parentNode) if (node.matches(selector)) return node;
		return null;
	}
	querySelectorAll(selector) {
		const lists = selectorsOf(selector);
		const found = [];
		const walk = node => node.childNodes.forEach(child => {
			if (child.nodeType !== 1) return;
			if (lists.some(parts => matchesParts(child, parts, this))) found.push(child);
			walk(child);
		});
		walk(this);
		return found;
	}
	querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
	getElementsByTagName(tag) { return this.querySelectorAll(tag); }
	getElementsByClassName(name) { return this.querySelectorAll('.' + name); }

	click() {
		if (this.disabled) return;
		if (this.tagName === 'INPUT' && this.type === 'checkbox') this.checked = !this.checked;
		const event = { type: 'click', target: this, button: 0 };
		this.dispatchEvent(event);
		if (this.tagName === 'INPUT' && this.type === 'checkbox') this.dispatchEvent({ type: 'change', target: this });
		if (!event.defaultPrevented && this.type === 'submit' && this.form) this.form.requestSubmit(this);
		return event.lastResult;
	}
	requestSubmit(submitter = null) { return this.dispatchEvent({ type: 'submit', target: this, submitter }); }
	submit() { this.submitted = true; }
	get defaultValue() { return this.getAttribute('value') ?? ''; }
	checkValidity() {
		const value = String(this.value ?? '').trim();
		if (this.disabled || (value === '' && !this.hasAttribute('required'))) return true;
		if (value === '') return false;
		const limit = name => (this.hasAttribute(name) ? Number(this.getAttribute(name)) : NaN);
		return this.type !== 'number' || !(Number.isNaN(Number(value)) || Number(value) < limit('min') || Number(value) > limit('max'));
	}
	reportValidity() {
		const valid = this.checkValidity();
		if (!valid) this.complained = true;
		return valid;
	}
	reset() {
		this.elements.forEach(field => { field._value = undefined; field._checked = undefined; });
		this.dispatchEvent({ type: 'reset', target: this });
	}
	focus() {
		if (this.disabled) return;
		const document = this.ownerDocument;
		if (document.activeElement === this) return;
		if (document.activeElement && document.activeElement.dispatchEvent && document.activeElement !== document.body) document.activeElement.dispatchEvent({ type: 'focusout', target: document.activeElement, relatedTarget: this });
		document.activeElement = this;
		this.dispatchEvent({ type: 'focusin', target: this });
	}
	blur() {
		if (this.ownerDocument.activeElement !== this) return;
		this.ownerDocument.activeElement = this.ownerDocument.body;
		this.dispatchEvent({ type: 'focusout', target: this, relatedTarget: null });
	}
	select() { this.wasSelected = true; }
	setSelectionRange(from, to) { this.selected = [from, to]; }
	scrollIntoView() {}
	scrollTo() {}
	setPointerCapture() {}
	releasePointerCapture() {}

	get isVisible() {
		for (let node = this; node && node.nodeType === 1; node = node.parentNode) if (node.hidden || node.style.display === 'none') return false;
		return true;
	}
	get offsetWidth() { return this._size?.width ?? (this.isVisible ? 40 : 0); }
	set offsetWidth(value) { (this._size ||= {}).width = value; }
	get offsetHeight() { return this._size?.height ?? (this.isVisible ? 30 : 0); }
	set offsetHeight(value) { (this._size ||= {}).height = value; }
	get offsetParent() { return this.isVisible ? this.parentNode : null; }
	get clientWidth() { return this._size?.client ?? this.offsetWidth; }
	set clientWidth(value) { (this._size ||= {}).client = value; }
	get clientHeight() { return this.offsetHeight; }
	get scrollWidth() { return this._size?.scroll ?? this.clientWidth; }
	set scrollWidth(value) { (this._size ||= {}).scroll = value; }
	getBoundingClientRect() { return { left: 10, right: 50, top: 10, bottom: 40, width: this.offsetWidth, height: this.offsetHeight }; }
	getClientRects() { return this.isVisible ? [this.getBoundingClientRect()] : []; }
}

Object.entries(STRING_PROPS).forEach(([property, attribute]) => Object.defineProperty(MiniElement.prototype, property, {
	get() { return this.attributes[attribute] ?? ''; },
	set(value) { this.attributes[attribute] = String(value); }
}));
Object.entries(BOOLEAN_PROPS).forEach(([property, attribute]) => Object.defineProperty(MiniElement.prototype, property, {
	get() { return attribute in this.attributes; },
	set(value) { if (value) this.attributes[attribute] = ''; else delete this.attributes[attribute]; }
}));
Object.entries(NUMBER_PROPS).forEach(([property, [attribute, fallback]]) => Object.defineProperty(MiniElement.prototype, property, {
	get() { return attribute in this.attributes ? Number(this.attributes[attribute]) : fallback; },
	set(value) { this.attributes[attribute] = String(value); }
}));

class MiniFragment extends MiniElement {
	constructor(ownerDocument) { super('#document-fragment', ownerDocument); this.nodeType = 11; }
}

function createMiniDocument({ html = '', loose = false } = {}) {
	const document = new MiniEvents();
	Object.assign(document, {
		nodeType: 9,
		readyState: 'complete',
		visibilityState: 'visible',
		hidden: false,
		cookie: '',
		title: '',
		defaultView: null,
		createElement: tag => new MiniElement(tag, document),
		createElementNS: (_ns, tag) => new MiniElement(tag, document),
		createTextNode: text => new MiniText(text, document),
		createDocumentFragment: () => new MiniFragment(document),
		execCommand: () => false,
		querySelector: selector => document.documentElement.querySelector(selector),
		querySelectorAll: selector => document.documentElement.querySelectorAll(selector),
		getElementsByTagName: tag => document.documentElement.querySelectorAll(tag),
		getElementById(id) {
			const walk = node => {
				for (const child of node.childNodes) {
					if (child.nodeType !== 1) continue;
					const hit = child.id === id ? child : walk(child);
					if (hit) return hit;
				}
				return null;
			};
			const found = walk(document.documentElement);
			return found || !loose || id === 'i18n-data' ? found : document.add('div', id);
		},
		add(tag, id, props = {}) {
			const el = document.createElement(tag);
			if (id) el.id = id;
			const { dataset, ...rest } = props;
			Object.assign(el, rest);
			if (dataset) Object.assign(el.dataset, dataset);
			document.body.appendChild(el);
			return el;
		}
	});
	document.ownerDocument = document;
	document.documentElement = new MiniElement('html', document);
	document.head = new MiniElement('head', document);
	document.body = new MiniElement('body', document);
	document.documentElement.append(document.head, document.body);
	document.activeElement = document.body;
	if (html) document.body.innerHTML = html;
	return document;
}

class MiniDOMParser {
	parseFromString(source) {
		const document = createMiniDocument();
		const html = String(source);
		const lang = /<html[^>]*\blang="([^"]*)"/i.exec(html);
		if (lang) document.documentElement.setAttribute('lang', lang[1]);
		const head = /<head[^>]*>([\s\S]*?)<\/head>/i.exec(html);
		const body = /<body([^>]*)>([\s\S]*?)(?:<\/body>|$)/i.exec(html);
		if (head) document.head.innerHTML = head[1];
		if (body) {
			readTag('body' + body[1] + '>', 0).attrs.forEach(([name, value]) => document.body.setAttribute(name, value));
			document.body.innerHTML = body[2];
		} else if (!head) document.body.innerHTML = html;
		return document;
	}
}

module.exports = { MiniElement, MiniText, MiniEvents, MiniDOMParser, createMiniDocument, decodeEntities };
