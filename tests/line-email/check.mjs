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
const placeholder = s.email;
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

	// Back to the placeholder and out again: still one announcement.
	await admin.rest('POST', `/g3/v1/line-user/${made.id}/email`, { email: placeholder });
	check('placeholder recognised again after switching back', (await get(made.id)).needs_email === true);
	await admin.rest('POST', `/g3/v1/line-user/${made.id}/email`, { email: newEmail });
	const again = (await admin.rest('GET', '/g3/v1/log')).json.completed.filter((c) => c[0] === made.id);
	check('switching back and forth does not announce again', again.length === 1, JSON.stringify(again));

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

// An account that had a real email from the start unlinks as before.
const realClient = await new Client().login(real.login, real.password);
r = await unlink(realClient, real.id);
check('account with a real email can unlink', r.status === 200, String(r.status));

// What counts as a placeholder, and the classic checkout's billing email.
{
	const probe = async (email) => (await admin.rest('GET', '/g3/v1/probe?email=' + encodeURIComponent(email))).json;
	const ph = await probe(placeholder);
	check('classic checkout does not prefill the placeholder', ph.placeholder === true && ph.checkout === '', JSON.stringify(ph));
	const other = await probe('line_U' + 'a'.repeat(23) + '_2@line-user.shop.example');
	check('placeholder from another host and with a suffix recognised', other.placeholder === true, JSON.stringify(other));
	for (const email of ['someone@line-user.example.com', 'line_shop@line-user.example.com', 'line_U' + 'a'.repeat(23) + '@example.com']) {
		const real = await probe(email);
		check(`real address not taken for a placeholder: ${email}`, real.placeholder === false && real.checkout === email, JSON.stringify(real));
	}
}

// Without WooCommerce's account pages the profile screen asks for an email.
{
	const takenClient = await new Client().login(taken.login, taken.password);
	const profile = await takenClient.req('/wp-admin/profile.php?g3_admin=1');
	check('profile screen asks for an email', profile.status === 200 && profile.text.includes('Your account has no email address yet. Add one below so you can reset your password'), String(profile.status));
	check('profile screen offers no unlink to the owner', !/data-mofoline-unlink="/.test(profile.text) && profile.text.includes('To unlink it, first add your email address above'));
}

// The administrator is warned before unlinking such an account.
{
	const edit = await admin.req('/wp-admin/user-edit.php?user_id=' + taken.id);
	check('administrator unlink button carries the warning', /data-mofoline-unlink-warning="[^"]*no password its owner knows/.test(edit.text));
	const browser2 = await pw.chromium.launch();
	const ctx = await browser2.newContext({ viewport: { width: 1920, height: 1080 } });
	await ctx.addCookies([...admin.jar].map(([name, value]) => ({ name, value, url: BASE })));
	const page = await ctx.newPage();
	await page.goto(BASE + '/wp-admin/user-edit.php?user_id=' + taken.id);
	await page.click('[data-mofoline-unlink]');
	await page.waitForTimeout(500);
	check('administrator sees the warning in the dialog', (await page.getByText('no password its owner knows').count()) >= 1);
	if (SHOTS) await page.screenshot({ path: `${SHOTS}/admin-warning-1920.png` });
	await browser2.close();
	check('nothing unlinked by opening the dialog', (await get(taken.id)).meta === taken.line_id);
}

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
	// A valid nonce of its own, so the 403 comes from the ownership check.
	r = await unlink(realClient, other.id);
	check('customer cannot unlink another account', r.status === 403 && r.json && /another user/i.test(r.json.data.message) && (await get(other.id)).meta === other.line_id, String(r.status));
}

process.exit(summary() ? 1 : 0);
