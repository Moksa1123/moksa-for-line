// The Connectors screen in a real browser: add a connector through the form,
// the secret shown once, the edit screen, the confirmations, 1920 and 390.
//
// Local only, same setup as check.mjs:
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... SHOTS=<dir> node tests/integration/ui.mjs
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client, BASE, adminLogin, check, summary } from '../settings-kit/lib.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pw = require(process.env.PLAYWRIGHT || path.resolve(here, '../../../mowp/mowp/node_modules/playwright-core'));
const SHOTS = process.env.SHOTS || '';
const PAGE = '/wp-admin/admin.php?page=moksa-for-line-connectors';

const admin = await new Client().login(...adminLogin());
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_connectors', delete: true });
const run = Date.now().toString(36);
const acct = (await admin.rest('POST', '/g3/v1/integration/account', { login: `g3ui-${run}` })).json;

const browser = await pw.chromium.launch();
try {
	const open = async (width) => {
		const ctx = await browser.newContext({ viewport: { width, height: width === 1920 ? 1080 : 844 } });
		await ctx.addCookies([...admin.jar].map(([name, value]) => ({ name, value: decodeURIComponent(value), url: BASE })));
		const p = await ctx.newPage();
		const errors = [];
		p.on('pageerror', (e) => errors.push(e.message));
		return { ctx, p, errors };
	};
	const wide = (p) => p.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);

	const { ctx, p, errors } = await open(1920);
	await p.goto(BASE + PAGE);
	check('menu has Connectors', (await p.locator('#adminmenu a[href$="page=moksa-for-line-connectors"]').count()) === 1);
	check('empty list says so', (await p.locator('.mofoline-connectors table.widefat tbody tr').count()) === 1);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-empty-1920.png') });

	await p.click('a.page-title-action');
	await p.fill('#mofoline-connector-name', 'ERP');
	const options = await p.locator('#mofoline-connector-user option').allTextContents();
	check('account list offers the no-role account and no administrator', options.includes(acct.login) && !options.includes('admin'), options.join(','));
	await p.selectOption('#mofoline-connector-user', String(acct.id));
	await p.fill('#mofoline-connector-url', 'https://hooks.example.test/ui');
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-new-1920.png'), fullPage: true });
	await Promise.all([p.waitForNavigation(), p.click('#submit')]);
	const secret = (await p.locator('.mofoline-secret-once code').textContent() || '').trim();
	check('after adding: the secret is shown once', /^[0-9a-f]{64}$/.test(secret));
	check('after adding: success notice', (await p.locator('.notice-success').count()) === 1);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-edit-1920.png'), fullPage: true });
	await p.reload();
	check('on reload the secret is gone', (await p.locator('.mofoline-secret-once').count()) === 0);
	check('last four shown', (await p.locator('.wrap').textContent()).includes(secret.slice(-4)));

	// Replace now asks first; cancelling keeps the secret.
	await p.locator('form[data-mofoline-confirm] button', { hasText: /now/i }).first().click();
	const dialog = p.locator('dialog[open]');
	check('replace now: asks before doing it', (await dialog.count()) === 1);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-confirm-1920.png') });
	const urlBefore = p.url();
	await dialog.locator('[data-moksa-confirm-cancel]').click();
	await p.waitForTimeout(500);
	check('replace now: cancel closes the question and changes nothing', p.url() === urlBefore && (await p.locator('dialog[open]').count()) === 0 && (await p.locator('.wrap').textContent()).includes(secret.slice(-4)));

	// A refused save says why and keeps the connector.
	await p.selectOption('#mofoline-connector-user', '0');
	await Promise.all([p.waitForNavigation(), p.click('#submit')]);
	check('saving with no account: error shown', (await p.locator('.notice-error').count()) === 1);

	await p.goto(BASE + PAGE);
	const row = await p.locator('.mofoline-connectors table.widefat tbody tr').first().textContent();
	check('list shows the connector, its account and webhook host', row.includes('ERP') && row.includes(acct.login) && row.includes('hooks.example.test'), row.replace(/\s+/g, ' '));
	check('1920: no sideways scroll, no script errors', !(await wide(p)) && errors.length === 0, errors.join(' | '));
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-list-1920.png') });

	// Delete asks, then deletes.
	await p.click('.mofoline-connectors table.widefat tbody a');
	await p.locator('form[data-mofoline-confirm] button.button-link-delete').click();
	await Promise.all([p.waitForNavigation(), p.locator('dialog[open] [data-moksa-confirm-ok]').click()]);
	check('delete: gone after confirming', (await p.locator('.notice-success').count()) === 1 && (await p.locator('.mofoline-connectors table.widefat tbody tr').count()) === 1);
	await ctx.close();

	// Phone width: the edit screen of a fresh connector.
	const made = (await admin.rest('POST', '/g3/v1/integration/connector', { op: 'create', input: { name: 'Phone', user_id: acct.id, webhook_url: 'https://hooks.example.test/p' } })).json;
	const m = await open(390);
	await m.p.goto(BASE + PAGE + '&connector=' + made.id);
	check('390: edit screen, no sideways scroll, no script errors', !(await wide(m.p)) && m.errors.length === 0, m.errors.join(' | '));
	if (SHOTS) await m.p.screenshot({ path: path.join(SHOTS, 'connectors-edit-390.png'), fullPage: true });
	await m.p.goto(BASE + PAGE);
	check('390: list, no sideways scroll', !(await wide(m.p)));
	if (SHOTS) await m.p.screenshot({ path: path.join(SHOTS, 'connectors-list-390.png'), fullPage: true });
	await m.ctx.close();
	await admin.rest('POST', '/g3/v1/integration/connector', { op: 'delete', id: made.id });
} finally {
	await browser.close();
}

process.exit(summary() ? 1 : 0);
