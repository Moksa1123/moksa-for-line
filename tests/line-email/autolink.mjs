// LINE sign-in for an email address that already has an account, the
// "No LINE sign-in for" roles, and the login button size.
//
// Local only, same setup as check.mjs:
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/line-email/autolink.mjs
import { createRequire } from 'node:module';
import crypto from 'node:crypto';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client, BASE, adminLogin, check, summary, formFields } from '../settings-kit/lib.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pw = require(process.env.PLAYWRIGHT || path.resolve(here, '../../../mowp/mowp/node_modules/playwright-core'));
const SHOTS = process.env.SHOTS || '';

const admin = await new Client().login(...adminLogin());
const set = (name, value) => admin.rest('POST', '/g3/v1/set', value === null ? { name, delete: true } : { name, value });
const signIn = async (email, lineId = '') => (await admin.rest('POST', '/g3/v1/line-login', { email, line_id: lineId })).json;
const run = Date.now().toString(36);
let seq = 0;
const user = async (role) => {
	const login = `g3al-${role}-${run}-${++seq}`;
	const made = (await admin.rest('POST', '/g3/v1/user', { login, role })).json;
	return { id: made.id, email: login + '@example.test' };
};

// --- Defaults ---------------------------------------------------------------------
await set('mofoline_link_by_email', null);
await set('mofoline_login_disabled_roles', null);
await set('mofoline_button_size', null);

// --- Same email, any role: linked and signed in ----------------------------------
const linked = {};
for (const role of ['administrator', 'shop_manager', 'customer', 'subscriber']) {
	const u = await user(role);
	const before = (await admin.rest('POST', '/g3/v1/session', { id: u.id })).json.sessions;
	const r = await signIn(u.email);
	check(`${role}: sessions from before the link are signed out`, before >= 1 && r.sessions === 0, JSON.stringify({ before, after: r.sessions }));
	check(`${role}: signs into the account with that email`, r.id === u.id && r.linked === u.id, JSON.stringify(r));
	linked[role] = { ...u, line: r.line_id };
}

// A stand-in address is never matched, even when an account carries it.
{
	const u = await user('customer');
	const stand = `line_U${crypto.randomBytes(12).toString("hex").slice(0, 23)}@line-user.example.test`;
	await admin.rest('POST', `/g3/v1/line-user/${u.id}/email`, { email: stand });
	const r = await signIn(stand);
	check('stand-in address: not matched to the account that has it', !r.error && r.id !== u.id, JSON.stringify(r));
}

// Signing in again with the same LINE account lands in the same place.
let r = await signIn(linked.administrator.email, linked.administrator.line);
check('same LINE account again: same account', r.id === linked.administrator.id, JSON.stringify(r));

// A second LINE account with the same email: refused, and says why.
r = await signIn(linked.customer.email);
check('other LINE account, same email: refused', r.error === 'mofoline_email_account_linked', JSON.stringify(r));
check('refusal names the other LINE account', /different LINE account/.test(r.message || ''), r.message);
check('refusal does not ask to link from the profile', !/link LINE from your profile/i.test(r.message || ''));

// --- No LINE sign-in for a role --------------------------------------------------------
await set('mofoline_login_disabled_roles', JSON.stringify(['shop_manager']));
const sm = await user('shop_manager');
r = await signIn(sm.email);
check('blocked role, new match: refused', r.error === 'mofoline_role_login_disabled', JSON.stringify(r));
check('blocked role: message asks for the password', /password/i.test(r.message || ''), r.message);
r = await signIn(linked.shop_manager.email, linked.shop_manager.line);
check('blocked role, already linked: refused', r.error === 'mofoline_role_login_disabled', JSON.stringify(r));
r = await signIn(linked.customer.email, linked.customer.line);
check('other roles still sign in', r.id === linked.customer.id, JSON.stringify(r));
await set('mofoline_login_disabled_roles', null);
r = await signIn(sm.email);
check('nothing ticked: shop manager signs in again', r.id === sm.id, JSON.stringify(r));

// --- Match by email switched off: a separate account, as before ----------------------
await set('mofoline_link_by_email', '0');
const cu = await user('customer');
r = await signIn(cu.email);
check('switched off: a new account, not the existing one', r.id && r.id !== cu.id, JSON.stringify(r));
await set('mofoline_link_by_email', null);

// --- Settings screen: save the role list and the size through the real form --------
const page = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
check('settings: role list shown', page.text.includes('name="mofoline_login_disabled_roles[]"'));
check('settings: size select shown', /<select[^>]*name="mofoline_button_size"/.test(page.text));
check('settings: Match by email on by default', /name="mofoline_link_by_email"[^>]*checked/.test(page.text) || /checked[^>]*name="mofoline_link_by_email"/.test(page.text));
check('settings: no section list', !page.text.includes('data-moksa-toc="'));
const fields = formFields(page.text).filter(([k]) => k !== 'mofoline_button_size');
fields.push(['mofoline_login_disabled_roles[]', 'editor'], ['mofoline_button_size', 'large']);
const saved = await admin.form('/wp-admin/admin-post.php', fields);
check('settings: form saves', saved.status === 302 && saved.location.includes('updated=1'), saved.location);
const opts = Object.fromEntries((await admin.rest('GET', '/g3/v1/options')).json.map((o) => [o.option_name, o.option_value]));
check('settings: role list stored', opts.mofoline_login_disabled_roles === '["editor"]', opts.mofoline_login_disabled_roles);
check('settings: size stored', opts.mofoline_button_size === 'large', opts.mofoline_button_size);
const again = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
check('settings: preview carries the large size', again.text.includes('--mofoline-button-pad:14px 26px'));
await set('mofoline_login_disabled_roles', null);

// --- Login button size on the shop's sign-in form ---------------------------------
// The button only shows once a channel ID is set; any well-formed one will do here.
await set('mofoline_channel_id', '1234567890');
const browser = await pw.chromium.launch();
try {
	const heights = {};
	for (const size of ['small', 'medium', 'large']) {
		await set('mofoline_button_size', size === 'medium' ? null : size);
		for (const width of [1920, 390]) {
			const ctx = await browser.newContext({ viewport: { width, height: width === 1920 ? 1080 : 844 } });
			const p = await ctx.newPage();
			const errors = [];
			p.on('pageerror', (e) => errors.push(e.message));
			await p.goto(BASE + '/my-account/');
			const box = await p.locator('.mofoline-woo-login .mofoline-button').first().boundingBox();
			const overflow = await p.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
			check(`[${width}] ${size}: button shown, no sideways scroll, no errors`, !!box && !overflow && errors.length === 0, JSON.stringify({ box, overflow, errors }));
			if (width === 1920 && box) heights[size] = Math.round(box.height);
			if (SHOTS) await p.screenshot({ path: path.join(SHOTS, `button-${size}-${width}.png`), fullPage: width === 390 });
			await ctx.close();
		}
	}
	check('small < medium < large', heights.small < heights.medium && heights.medium < heights.large, JSON.stringify(heights));

	// Settings screen in a real browser: no section list, nothing pushed sideways.
	const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
	await ctx.addCookies([...admin.jar].map(([name, value]) => ({ name, value: decodeURIComponent(value), url: BASE })));
	const p = await ctx.newPage();
	const errors = [];
	p.on('pageerror', (e) => errors.push(e.message));
	await p.goto(BASE + '/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	await p.waitForSelector('form[data-moksa-ready="1"]', { timeout: 30000 });
	const before = await p.locator('.mowp-section-card').first().boundingBox();
	await p.waitForTimeout(800);
	const after = await p.locator('.mowp-section-card').first().boundingBox();
	check('settings: no section list in the browser', (await p.locator('nav.mowp-toc').count()) === 0);
	check('settings: cards do not move after load', before && after && before.x === after.x && before.width === after.width, JSON.stringify({ before, after }));
	check('settings: no script errors', errors.length === 0, errors.join(' | '));
	if (SHOTS) {
		const card = p.locator('.mowp-section-card', { hasText: 'Login button' }).first();
		await card.scrollIntoViewIfNeeded();
		await p.screenshot({ path: path.join(SHOTS, 'settings-general-1920.png') });
	}
	await ctx.close();
} finally {
	await browser.close();
	await set('mofoline_button_size', null);
	await set('mofoline_channel_id', null);
}

process.exit(summary() ? 1 : 0);
