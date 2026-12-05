// The grouped menu in a real browser, 1920 and 390: switching a feature on in
// Settings › Features brings its sidebar entry and tabs; switching it off
// takes them away again; full-page screenshots of each group.
//
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... SHOTS=<dir> node tests/menu/ui.mjs
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client, BASE, adminLogin, check, summary } from '../settings-kit/lib.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pw = require(process.env.PLAYWRIGHT || path.resolve(here, '../../../mowp/mowp/node_modules/playwright-core'));
const SHOTS = process.env.SHOTS || '';
const SLUG = 'moksa-for-line';
const OPTS = ['inbox_enabled', 'feature_autoreply', 'ai_enabled', 'feature_broadcast', 'feature_richmenu', 'feature_ordernotify', 'feature_pay', 'member_card', 'feature_liff', 'feature_connectors'];

const admin = await new Client().login(...adminLogin());
const raw = async () => Object.fromEntries((await admin.rest('GET', '/g3/v1/options')).json.map((r) => [r.option_name, r.option_value]));
const saved = await raw();
const set = (name, value) => admin.rest('POST', '/g3/v1/set', value === null ? { name, delete: true } : { name, value });

const browser = await pw.chromium.launch();
try {
	for (const o of OPTS) await set('mofoline_' + o, '0');

	const open = async (width) => {
		const ctx = await browser.newContext({ viewport: { width, height: width === 1920 ? 1080 : 844 } });
		await ctx.addCookies([...admin.jar].map(([name, value]) => ({ name, value: decodeURIComponent(value), url: BASE })));
		const p = await ctx.newPage();
		const errors = [];
		p.on('pageerror', (e) => errors.push(e.message));
		return { ctx, p, errors };
	};
	const entries = async (p) => (await p.locator('#toplevel_page_moksa-for-line .wp-submenu li:not(.wp-submenu-head) a').allTextContents()).map((t) => t.replace(/\d+$/, '').trim());
	const wide = (p) => p.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
	const shot = async (p, name) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, name), fullPage: true }); };

	const { ctx, p, errors } = await open(1920);

	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG);
	check('all off: sidebar has Dashboard and Settings only', JSON.stringify(await entries(p)) === JSON.stringify(['Dashboard', 'Settings']), JSON.stringify(await entries(p)));
	await shot(p, 'menu-off-dashboard-1920.png');

	// Switch broadcast and auto replies on through the settings form.
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-settings&tab=features');
	await shot(p, 'menu-settings-features-1920.png');
	const pane = p.locator('.mowp-pane[data-pane="features"]');
	check('features pane visible', await pane.isVisible());
	const toggle = (key) => pane.locator(`input[name="mofoline_${key}"]`);
	check('features pane lists the switches', (await pane.locator('input[type=checkbox]').count()) >= 7, String(await pane.locator('input[type=checkbox]').count()));
	await toggle('feature_broadcast').check({ force: true });
	await toggle('feature_autoreply').check({ force: true });
	await Promise.all([p.waitForResponse((r) => r.url().includes('settings') && r.request().method() === 'POST').catch(() => null), p.locator('.mowp-save button, .mowp-save input[type=submit]').first().click()]);
	await p.waitForTimeout(1500);
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-settings&tab=features');
	check('saved: broadcast on', await toggle('feature_broadcast').isChecked());
	check('saved: sidebar gains Messages', JSON.stringify(await entries(p)) === JSON.stringify(['Dashboard', 'Messages', 'Settings']), JSON.stringify(await entries(p)));

	await p.locator('#toplevel_page_moksa-for-line .wp-submenu a', { hasText: 'Messages' }).click();
	await p.waitForLoadState('load');
	check('Messages opens broadcast', p.url().includes('page=' + SLUG + '-broadcast'), p.url());
	const tabTexts = await p.locator('.mofoline-group-tabs .nav-tab').allTextContents();
	check('messages tabs: broadcast, replies, flows and the content editors', tabTexts.length === 6, JSON.stringify(tabTexts));
	await shot(p, 'menu-messages-broadcast-1920.png');
	await p.locator('.mofoline-group-tabs .nav-tab', { hasText: 'Conversation flows' }).click();
	await p.waitForLoadState('load');
	check('flows tab active', (await p.locator('.mofoline-group-tabs .nav-tab-active').textContent()).trim() === 'Conversation flows');
	check('sidebar keeps Messages highlighted', (await p.locator('#toplevel_page_moksa-for-line li.current a').textContent()).trim() === 'Messages');
	await shot(p, 'menu-messages-flows-1920.png');

	// A switched-off screen opened by its old address.
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-richmenus');
	check('rich menus (off) says so', (await p.locator('.notice', { hasText: 'switched off' }).count()) === 1);
	await shot(p, 'menu-off-notice-1920.png');

	// Everything on.
	for (const o of OPTS) await set('mofoline_' + o, '1');
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-notifications');
	await shot(p, 'menu-orders-1920.png');
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-connectors');
	await shot(p, 'menu-connectors-1920.png');
	await p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + '-users');
	await shot(p, 'menu-users-1920.png');
	check('1920: no page errors', errors.length === 0, errors.join(' | '));
	await ctx.close();

	const m = await open(390);
	for (const [page, name] of [['-flows', 'menu-messages-flows-390.png'], ['-replies', 'menu-messages-replies-390.png'], ['-templates', 'menu-messages-templates-390.png'], ['-broadcast', 'menu-messages-broadcast-390.png'], ['-notifications', 'menu-orders-notifications-390.png'], ['-settings&tab=features', 'menu-settings-features-390.png'], ['-connectors', 'menu-connectors-390.png'], ['-payments', 'menu-orders-390.png'], ['', 'menu-dashboard-390.png']]) {
		await m.p.goto(BASE + '/wp-admin/admin.php?page=' + SLUG + page);
		check(`390 ${page}: no sideways scroll`, !(await wide(m.p)));
		await shot(m.p, name);
	}
	check('390: no page errors', m.errors.length === 0, m.errors.join(' | '));
	await m.ctx.close();
} finally {
	await browser.close();
	const now = await raw();
	for (const o of OPTS) {
		const name = 'mofoline_' + o;
		if (!(name in saved)) await set(name, null);
		else if (saved[name] !== now[name]) await set(name, saved[name]);
	}
}

summary();
