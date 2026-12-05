// The Connectors screen in a real browser: add a connector through the form,
// the API key and signing secret shown once, making and revoking keys, the
// confirmations, 1920 and 390.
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
// Connectors are a feature that has to be switched on.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_feature_connectors', value: '1' });

const health = async (key) => (await fetch(BASE + '/wp-json/mofoline/v1/health', { headers: { Authorization: 'Bearer ' + key } })).status;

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
	const text = async (p) => (await p.locator('.wrap').textContent()) || '';

	const { ctx, p, errors } = await open(1920);
	await p.goto(BASE + PAGE);
	check('reached from the Settings tabs', (await p.locator('.mofoline-group-tabs a[href$="page=moksa-for-line-connectors"].nav-tab-active').count()) === 1);
	check('sidebar highlights Settings', (await p.locator('#toplevel_page_moksa-for-line li.current a').textContent()).trim() === 'Settings');
	check('empty list says so', (await p.locator('.mofoline-connectors table.widefat tbody tr').count()) === 1);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-empty-1920.png') });

	await p.click('a.page-title-action');
	await p.fill('#mofoline-connector-name', 'ERP');
	check('no account to choose any more', (await p.locator('#mofoline-connector-user').count()) === 0);
	await p.fill('#mofoline-connector-url', 'https://hooks.example.test/ui');
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-new-1920.png'), fullPage: true });
	const [resp] = await Promise.all([p.waitForNavigation(), p.click('#submit')]);
	const key = ((await p.locator('.mofoline-key-once code').textContent()) || '').trim();
	const secret = ((await p.locator('.mofoline-secret-once:not(.mofoline-key-once) code').textContent()) || '').trim();
	check('after adding: the key and the secret are shown once', /^mofoline_[0-9a-f]{12}_[0-9a-f]{64}$/.test(key) && /^[0-9a-f]{64}$/.test(secret), key.slice(0, 22));
	check('after adding: the page answering is no-store and not a redirect', /no-store/.test(resp.headers()['cache-control'] || '') && resp.request().method() === 'POST', JSON.stringify(resp.headers()['cache-control']));
	check('after adding: success notice', (await p.locator('.notice-success').count()) === 1);
	check('the key works', (await health(key)) === 200);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-created-1920.png'), fullPage: true });

	await p.goto(BASE + PAGE);
	await p.click('.mofoline-connectors table.widefat tbody a');
	check('opened again: neither is shown, last four of each are', (await p.locator('.mofoline-secret-once').count()) === 0 && (await text(p)).includes(key.slice(-4)) && (await text(p)).includes(secret.slice(-4)));
	check('one key listed, does not expire', (await p.locator('table.mofoline-keys tbody tr').count()) === 1 && (await p.locator('table.mofoline-keys').textContent()).includes('Does not expire'));
	const editUrl = p.url();

	// A second key: the first keeps working for a day.
	await Promise.all([p.waitForNavigation(), p.locator('form button', { hasText: 'Make a new key' }).click()]);
	const key2 = ((await p.locator('.mofoline-key-once code').textContent()) || '').trim();
	check('new key shown once, two keys listed, the old one with an end time', /^mofoline_/.test(key2) && key2 !== key && (await p.locator('table.mofoline-keys tbody tr').count()) === 2 && !(await p.locator('table.mofoline-keys tbody tr').first().textContent()).includes('Does not expire'));
	check('both keys work', (await health(key)) === 200 && (await health(key2)) === 200);
	check('two keys: "Make a new key" is switched off', await p.locator('form button', { hasText: 'Make a new key' }).isDisabled());
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-two-keys-1920.png'), fullPage: true });

	// Revoke asks; cancel changes nothing; confirming stops that key only.
	await p.locator('table.mofoline-keys tbody tr').first().locator('button').click();
	const dialog = p.locator('dialog[open]');
	check('revoke: asks before doing it', (await dialog.count()) === 1);
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-confirm-1920.png') });
	await dialog.locator('[data-moksa-confirm-cancel]').click();
	await p.waitForTimeout(500);
	check('revoke: cancel changes nothing', (await p.locator('dialog[open]').count()) === 0 && (await health(key)) === 200);
	const revokeForm = await p.locator('table.mofoline-keys tbody tr').first().locator('form').evaluate((f) => ({ action: f.action, data: Object.fromEntries(new FormData(f)) }));
	await p.locator('table.mofoline-keys tbody tr').first().locator('button').click();
	await Promise.all([p.waitForNavigation(), p.locator('dialog[open] [data-moksa-confirm-ok]').click()]);
	const again = await ctx.request.post(revokeForm.action, { form: revokeForm.data });
	check('the same form sent twice: refused the second time', /error=mofoline_resubmitted/.test(again.url()) && (await again.text()).includes('already sent'), again.url());
	check('revoke: that key stops, the other works', (await health(key)) === 401 && (await health(key2)) === 200 && (await p.locator('table.mofoline-keys tbody tr').count()) === 1);
	await p.reload();
	check('after a redirect nothing secret is shown', (await p.locator('.mofoline-secret-once').count()) === 0 && /done=key_revoked/.test(p.url()), p.url());

	// A refused save says why and keeps the connector.
	await p.fill('#mofoline-connector-url', 'http://hooks.example.test/plain');
	await Promise.all([p.waitForNavigation(), p.click('#submit')]);
	check('saving an http webhook: error shown', (await p.locator('.notice-error').count()) === 1);

	await p.goto(BASE + PAGE);
	const row = await p.locator('.mofoline-connectors table.widefat tbody tr').first().textContent();
	check('list shows the connector, its key hint and webhook host', row.includes('ERP') && row.includes(key2.slice(-4)) && row.includes('hooks.example.test'), row.replace(/\s+/g, ' '));
	check('1920: no sideways scroll, no script errors', !(await wide(p)) && errors.length === 0, errors.join(' | '));
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-list-1920.png') });

	// Delete asks, then deletes; its key stops.
	await p.click('.mofoline-connectors table.widefat tbody a');
	if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'connectors-edit-1920.png'), fullPage: true });
	await p.locator('form[data-mofoline-confirm] button', { hasText: 'Delete connector' }).click();
	await Promise.all([p.waitForNavigation(), p.locator('dialog[open] [data-moksa-confirm-ok]').click()]);
	check('delete: gone after confirming', (await p.locator('.notice-success').count()) === 1 && (await p.locator('.mofoline-connectors table.widefat tbody tr').count()) === 1);
	await ctx.close();

	// Phone width: the edit screen of a fresh connector.
	const made = (await admin.rest('POST', '/g3/v1/integration/connector', { op: 'create', input: { name: 'Phone', webhook_url: 'https://hooks.example.test/p' } })).json;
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
