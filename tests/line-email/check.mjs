// Accounts created through LINE without an email address.
//
// Local only, same setup as tests/settings-kit (Playground + WooCommerce, this
// plugin mounted, tests/settings-kit/g3-helper.php and tests/line-email/helper.php
// mounted as mu-plugins, no auto-login):
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/line-email/check.mjs
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client, BASE, adminLogin, check, summary } from '../settings-kit/lib.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pw = require(process.env.PLAYWRIGHT || path.resolve(here, '../../../mowp/mowp/node_modules/playwright-core'));
const SHOTS = process.env.SHOTS || '';

const admin = await new Client().login(...adminLogin());
const get = async (id) => (await admin.rest('GET', '/g3/v1/line-user/' + id)).json;

// --- Role setting ---------------------------------------------------------------
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_new_user_role', value: 'customer' });
const settings = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=login');
check('role select offers Customer', /<option[^>]*value="customer"/.test(settings.text));
check('role description recommends Customer on a shop', settings.text.includes('choose Customer'));
check('role select never offers administrator', !/<option[^>]*value="administrator"/.test(settings.text));

await admin.rest('DELETE', '/g3/v1/log');

// --- Account without an email --------------------------------------------------
const made = (await admin.rest('POST', '/g3/v1/line-user', { email: '' })).json;
let s = await get(made.id);
check('placeholder email on the new account', /^line_U[0-9a-f]{23}@line-user\.127\.0\.0\.1$/.test(s.email), s.email);
check('new account has the Customer role', s.roles.join() === 'customer', s.roles.join());
check('LINE id stored in mofoline_user_id', s.meta === made.line_id);
check('placeholder recognised', s.needs_email === true);
check('billing email hides the placeholder', s.billing_view === '', JSON.stringify(s.billing_view));

// Account whose LINE email is taken also gets a placeholder.
const taken = (await admin.rest('POST', '/g3/v1/line-user', { email: 'admin@localhost.com' })).json;
check('email already used gives a placeholder too', (await get(taken.id)).needs_email === true);

// Account with a real email is left alone.
const real = (await admin.rest('POST', '/g3/v1/line-user', { email: 'g3-real-' + Date.now() + '@example.test' })).json;
check('real LINE email kept', (await get(real.id)).needs_email === false);

// --- As the customer ------------------------------------------------------------
const customer = await new Client().login(made.login, made.password);
const unlink = async (client, userId) => {
	const nonce = (await client.rest('GET', '/g3/v1/link-nonce')).json.nonce;
	const body = new URLSearchParams({ action: 'mofoline_unlink', nonce, user_id: String(userId) });
	return client.req('/wp-admin/admin-ajax.php', { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
};

let r = await unlink(customer, made.id);
check('self-unlink refused while only a placeholder', r.status === 409, String(r.status));
check('refusal says why', r.json && /email address/i.test(r.json.data.message));
s = await get(made.id);
check('still linked after the refusal', s.meta === made.line_id && s.linked === made.id);

// Store API (block checkout) billing email.
const cart = await customer.req('/wp-json/wc/store/v1/cart');
const storeEmail = cart.json && cart.json.billing_address ? cart.json.billing_address.email : null;
check('block checkout does not prefill the placeholder', !String(storeEmail || '').includes('@line-user.'), JSON.stringify(storeEmail));

// --- Browser ----------------------------------------------------------------------
const browser = await pw.chromium.launch();
for (const width of [1920, 390]) {
	const ctx = await browser.newContext({ viewport: { width, height: width === 1920 ? 1080 : 844 } });
	await ctx.addCookies([...customer.jar].map(([name, value]) => ({ name, value, url: BASE })));
	const page = await ctx.newPage();
	const errors = [];
	page.on('pageerror', (e) => errors.push(e.message));

	await page.goto(BASE + '/my-account/');
	const notice = page.locator('.woocommerce-info, .woocommerce-message, .wc-block-components-notice-banner').filter({ hasText: 'no email address yet' });
	check(`[${width}] account notice shown`, (await notice.count()) === 1);
	check(`[${width}] notice links to account details`, (await notice.locator('a[href*="edit-account"]').count()) === 1);
	if (SHOTS) await page.screenshot({ path: `${SHOTS}/account-${width}.png`, fullPage: true });

	await page.goto(BASE + '/my-account/line-account/');
	check(`[${width}] no unlink button while only a placeholder`, (await page.locator('[data-mofoline-unlink]').count()) === 0);
	check(`[${width}] hint explains how to unlink`, (await page.getByText('LINE is the only way into this account').count()) === 1);
	const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
	check(`[${width}] no horizontal scroll on the LINE tab`, !overflow);
	if (SHOTS) await page.screenshot({ path: `${SHOTS}/line-tab-${width}.png`, fullPage: true });

	await page.goto(BASE + '/my-account/edit-account/');
	check(`[${width}] email field starts empty`, (await page.inputValue('#account_email')) === '');
	check(`[${width}] edit page notice is the no-link wording`, (await page.getByText('Add one below').count()) === 1);
	if (SHOTS) await page.screenshot({ path: `${SHOTS}/edit-account-${width}.png`, fullPage: true });
	check(`[${width}] no script errors`, errors.length === 0, errors.join(' | '));
	await ctx.close();
}

// Save the account form with a real address, in the browser.
const newEmail = 'g3-added-' + Date.now() + '@example.test';
{
	const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
	await ctx.addCookies([...customer.jar].map(([name, value]) => ({ name, value, url: BASE })));
	const page = await ctx.newPage();
	await page.goto(BASE + '/my-account/edit-account/');
	await page.fill('#account_first_name', 'G3');
	await page.fill('#account_last_name', 'Tester');
	await page.fill('#account_email', newEmail);
	await Promise.all([page.waitForNavigation(), page.click('button[name="save_account_details"]')]);
	s = await get(made.id);
	check('account form saved the real email', s.email === newEmail, s.email);
	check('placeholder no longer recognised', s.needs_email === false);

	const log = (await admin.rest('GET', '/g3/v1/log')).json;
	const completed = log.completed.filter((c) => c[0] === made.id);
	check('mofoline_email_completed fired once with the new address', completed.length === 1 && completed[0][1] === newEmail, JSON.stringify(completed));
	check('no mail sent to a placeholder', !log.mail.some((m) => m.to.includes('@line-user.')), JSON.stringify(log.mail));

	await page.goto(BASE + '/my-account/');
	check('notice gone after adding an email', (await page.getByText('no email address yet').count()) === 0);

	// Unlink through the button and the confirmation dialog.
	await page.goto(BASE + '/my-account/line-account/');
	check('unlink button shown once an email is on the account', (await page.locator('[data-mofoline-unlink]').count()) === 1);
	await page.click('[data-mofoline-unlink]');
	await page.click('[data-moksa-confirm-ok]');
	await page.waitForLoadState('load');
	await page.waitForTimeout(1500);
	s = await get(made.id);
	check('unlinked after confirming', s.meta === '' && s.linked === 0, JSON.stringify(s));
	await ctx.close();
}
await browser.close();

// A later edit of an account that already had a real email fires nothing.
await admin.rest('DELETE', '/g3/v1/log');
const realClient = await new Client().login(real.login, real.password);
r = await unlink(realClient, real.id);
check('account with a real email can unlink', r.status === 200, String(r.status));

// An administrator may unlink someone who only has a placeholder.
{
	const nonceSrc = await admin.req('/wp-admin/user-edit.php?user_id=' + taken.id);
	const nonce = (nonceSrc.text.match(/data-mofoline-unlink="\d+"\s+data-nonce="([0-9a-f]+)"/) || [])[1];
	const body = new URLSearchParams({ action: 'mofoline_unlink', nonce, user_id: String(taken.id) });
	r = await admin.req('/wp-admin/admin-ajax.php', { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
	check('administrator can unlink a placeholder account', r.status === 200 && (await get(taken.id)).meta === '', String(r.status));
}

// Another customer cannot unlink someone else.
{
	const other = (await admin.rest('POST', '/g3/v1/line-user', { email: 'g3-other-' + Date.now() + '@example.test' })).json;
	const page = await realClient.req('/my-account/line-account/');
	const nonce = (page.text.match(/_wpnonce=([0-9a-f]+)/) || page.text.match(/data-nonce="([0-9a-f]+)"/) || [])[1];
	const body = new URLSearchParams({ action: 'mofoline_unlink', nonce, user_id: String(other.id) });
	r = await realClient.req('/wp-admin/admin-ajax.php', { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
	check('customer cannot unlink another account', r.status === 403 && (await get(other.id)).meta === other.line_id, String(r.status));
}

process.exit(summary() ? 1 : 0);
