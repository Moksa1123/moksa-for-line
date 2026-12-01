// Settings-screen checks (moksa-kit) for a throwaway local site.
//
// These scripts WRITE settings, credentials and users. They refuse any site
// that is not on this machine. Setup: WordPress Playground with WooCommerce,
// this plugin mounted and active, g3-helper.php mounted as a mu-plugin, no
// auto-login. The local admin login comes from the environment, never from
// this repository:
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/settings-kit/g3.mjs
//   (upgrade-140.mjs: 1.4.0 mounted as moksa-for-line-140 and active first)
export const BASE = process.env.G3_BASE || 'http://127.0.0.1:9400';

if (!/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?$/.test(BASE)) {
	throw new Error('Refusing to run against ' + BASE + ': these checks change settings and only run on a local site.');
}

/** The local site's admin login, from MOFOLINE_G3_USER / MOFOLINE_G3_PASS. */
export function adminLogin() {
	const user = process.env.MOFOLINE_G3_USER;
	const pass = process.env.MOFOLINE_G3_PASS;
	if (!user || !pass) {
		throw new Error('Set MOFOLINE_G3_USER and MOFOLINE_G3_PASS to the local test site\'s admin login.');
	}
	return [user, pass];
}

export class Client {
	constructor() {
		this.jar = new Map();
		this.nonce = '';
	}
	cookieHeader() {
		return [...this.jar].map(([k, v]) => `${k}=${v}`).join('; ');
	}
	store(res) {
		const set = res.headers.getSetCookie ? res.headers.getSetCookie() : [];
		for (const c of set) {
			const [pair] = c.split(';');
			const i = pair.indexOf('=');
			const k = pair.slice(0, i).trim();
			const v = pair.slice(i + 1).trim();
			if (/expires=Thu, 01[- ]Jan[- ]1970/i.test(c) || v === 'deleted') this.jar.delete(k);
			else this.jar.set(k, v);
		}
	}
	async req(path, opts = {}) {
		const headers = Object.assign({}, opts.headers || {});
		if (this.jar.size) headers.Cookie = this.cookieHeader();
		const res = await fetch(BASE + path, { method: opts.method || 'GET', headers, body: opts.body, redirect: 'manual' });
		this.store(res);
		const text = await res.text();
		let json = null;
		try { json = JSON.parse(text); } catch (e) { /* not json */ }
		return { status: res.status, text, json, location: res.headers.get('location') || '' };
	}
	async login(user, pass) {
		this.jar.set('wordpress_test_cookie', 'WP%20Cookie%20check');
		const body = new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', testcookie: '1', redirect_to: BASE + '/wp-admin/' });
		const r = await this.req('/wp-login.php', { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
		if (r.status !== 302) throw new Error('login failed for ' + user + ' status ' + r.status);
		const n = await this.req('/wp-admin/admin-ajax.php?action=rest-nonce');
		this.nonce = n.status === 200 ? n.text.trim() : '';
		return this;
	}
	async rest(method, path, data, { nonce = true } = {}) {
		const headers = { 'Content-Type': 'application/json' };
		if (nonce && this.nonce) headers['X-WP-Nonce'] = this.nonce;
		return this.req('/wp-json' + path, { method, headers, body: data === undefined ? undefined : JSON.stringify(data) });
	}
	async form(path, fields) {
		const body = new URLSearchParams();
		for (const [k, v] of fields) body.append(k, v);
		return this.req(path, { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
	}
}

const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&#0?38;/g, '&').replace(/&amp;/g, '&');
const attr = (tag, name) => {
	const m = tag.match(new RegExp('\\s' + name + '="([^"]*)"'));
	return m ? decode(m[1]) : null;
};
const has = (tag, name) => new RegExp('\\s' + name + '(\\s|=|>|/)').test(tag);

// The fields a browser would submit for the settings form on a page.
export function formFields(html) {
	const start = html.indexOf('data-moksa-screen=');
	if (start < 0) throw new Error('settings form not found');
	const open = html.lastIndexOf('<form', start);
	const end = html.indexOf('</form>', start);
	const form = html.slice(open, end);
	const out = [];
	const re = /<input\b[^>]*>|<select\b[^>]*>[\s\S]*?<\/select>|<textarea\b[^>]*>[\s\S]*?<\/textarea>/g;
	let m;
	while ((m = re.exec(form))) {
		const el = m[0];
		const tag = el.match(/^<[^>]*>/)[0];
		const name = attr(tag, 'name');
		if (!name || has(tag, 'disabled')) continue;
		if (el.startsWith('<input')) {
			const type = (attr(tag, 'type') || 'text').toLowerCase();
			if (type === 'checkbox' || type === 'radio') {
				if (has(tag, 'checked')) out.push([name, attr(tag, 'value') ?? 'on']);
			} else if (type !== 'submit' && type !== 'button') {
				out.push([name, attr(tag, 'value') ?? '']);
			}
		} else if (el.startsWith('<select')) {
			const opts = [...el.matchAll(/<option\b([^>]*)>/g)];
			let chosen = opts.find((o) => /\sselected/.test(o[1]));
			if (!chosen) chosen = opts[0];
			if (chosen) out.push([name, attr(chosen[0], 'value') ?? '']);
		} else {
			const body = el.replace(/^<textarea\b[^>]*>/, '').replace(/<\/textarea>$/, '');
			out.push([name, decode(body).replace(/^\r?\n/, '')]);
		}
	}
	return out;
}

let pass = 0;
let fail = 0;
export const results = [];
export function check(name, ok, detail = '') {
	if (ok) pass++; else fail++;
	const line = `${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ' — ' + detail : ''}`;
	results.push(line);
	console.log(line);
}
export function summary() {
	console.log(`\n${pass} passed, ${fail} failed`);
	return fail;
}
