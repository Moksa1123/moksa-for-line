// 1.4.0 (per-tab settings pages) → this branch (one settings page).
// Setup: 1.4.0 mounted as moksa-for-line-140 and active, the branch mounted as
// moksa-for-line and inactive, g3-helper.php as a mu-plugin.
//   G3_OUT=<dir> node tests/settings-kit/upgrade-140.mjs
import { Client, adminLogin, formFields, check, summary } from './lib.mjs';
import fs from 'node:fs';

const OUT = process.env.G3_OUT || '.';
const NS = '/mofoline/v1/settings/';
const admin = await new Client().login(...adminLogin());
await admin.req('/wp-admin/');

async function opts() {
	const r = await admin.rest('GET', '/g3/v1/options');
	const map = {};
	for (const row of r.json) map[row.option_name] = { v: row.option_value, a: row.autoload };
	return map;
}
async function plugin(file, status) {
	const r = await admin.rest('POST', '/wp/v2/plugins/' + file, { status });
	return r.status;
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// 1. 1.4.0 active: save every tab through its own REST page.
const values = {
	general: { mofoline_channel_id: '1655000001', mofoline_channel_secret: { action: 'replace', value: 'login-secret-1111' }, mofoline_button_text: 'LINE 登入', mofoline_login_duration: '90', mofoline_sync_profile: 'no' },
	messaging: { mofoline_messaging_channel_id: '1655000002', mofoline_messaging_secret: { action: 'replace', value: 'msg-secret-2222' }, mofoline_greeting_message: '歡迎 {display_name}\n第二行', mofoline_webhook_forward_url: 'https://example.test/n8n?x=1' },
	ai: { mofoline_ai_daily_cap: '42', mofoline_ai_max_chars: '900', mofoline_ai_handoff_keyword: '真人' },
	liff: { mofoline_liff_id: '1655000001-abcd' },
	woo: { mofoline_woo_notify_delay: '15', mofoline_woo_tracking_delay: '120', mofoline_woo_notify_statuses: ['completed'], mofoline_woo_account_tab: 'yes' },
	pay: { mofoline_pay_channel_id: '1655000003', mofoline_pay_channel_secret: { action: 'replace', value: 'pay-secret-4444' } },
	advanced: { mofoline_log_level: 'warning', mofoline_log_retention_days: '14' },
};
await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
for (const [tab, changes] of Object.entries(values)) {
	const g = await admin.rest('GET', NS + tab);
	if (g.status !== 200) { check(`1.4.0 GET ${tab}`, false, `status ${g.status}`); continue; }
	const base = {};
	for (const id of Object.keys(changes)) base[id] = g.json.fields[id].base;
	const r = await admin.rest('POST', NS + tab, { changes, base });
	check(`1.4.0 saved ${tab}`, r.status === 200, `status ${r.status} ${r.text.slice(0, 160)}`);
}
// A 1.4.0 general page as it was open when the update ran.
const oldPage = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
const oldForm = formFields(oldPage.text);
check('1.4.0 form has no panes list', !oldForm.some(([k]) => k === 'panes[]'));

const before = await opts();
fs.writeFileSync(OUT + '/options-1.4.0.json', JSON.stringify(before, null, 1));

// 2. switch to the branch.
check('deactivate 1.4.0', (await plugin('moksa-for-line-140/moksa-for-line', 'inactive')) === 200);
check('activate branch', (await plugin('moksa-for-line/moksa-for-line', 'active')) === 200);
await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
const after = await opts();
fs.writeFileSync(OUT + '/options-1.4.1.json', JSON.stringify(after, null, 1));
const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])].sort();
const changed = keys.filter((k) => !same(before[k], after[k]));
check(`upgrade alone changes no mofoline_* option (${keys.length}, value + autoload)`, changed.length === 0, changed.join(', '));

// 3. the branch reads what 1.4.0 stored.
for (const [key, want] of [['channel_secret', 'login-secret-1111'], ['messaging_secret', 'msg-secret-2222'], ['pay_channel_secret', 'pay-secret-4444']]) {
	const d = await admin.rest('GET', '/g3/v1/decrypt?key=' + key);
	check(`credential ${key} still decrypts`, d.json && d.json.value === want);
}
const m = await admin.rest('GET', NS + 'main');
const f = (m.json && m.json.fields) || {};
check('branch reads 1.4.0 values', f.mofoline_channel_id?.value === '1655000001' && f.mofoline_sync_profile?.value === 'no' && f.mofoline_login_duration?.value === '90' && f.mofoline_ai_daily_cap?.value === '42' && same(f.mofoline_woo_notify_statuses?.value, ['completed']), JSON.stringify([f.mofoline_channel_id?.value, f.mofoline_sync_profile?.value, f.mofoline_woo_notify_statuses?.value]));
check('old per-tab route gone after the update', (await admin.rest('GET', NS + 'general')).status === 404);

// 4. the 1.4.0 page left open, saved after the update, writes only its own tab.
const r4 = await admin.form('/wp-admin/admin-post.php', oldForm.map(([k, v]) => [k, k === 'mofoline_button_text' ? 'Old page ok' : v]));
const afterOld = await opts();
const changedOld = keys.filter((k) => !same(after[k], afterOld[k]));
check('1.4.0 page saved after the update: only the edited setting changes', r4.location.includes('updated=1') && changedOld.length === 1 && changedOld[0] === 'mofoline_button_text' && afterOld.mofoline_button_text.v === 'Old page ok', changedOld.join(', ') + ' ' + r4.location);
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_button_text', value: before.mofoline_button_text ? before.mofoline_button_text.v : 'LINE 登入' });

// 5. saving the one page untouched, from each tab, writes nothing.
const snap = await opts();
for (const tab of Object.keys(values)) {
	const html = await admin.req(`/wp-admin/admin.php?page=moksa-for-line-settings&tab=${tab}`);
	const r = await admin.form('/wp-admin/admin-post.php', formFields(html.text));
	check(`branch untouched save from ${tab}`, r.location.includes('updated=1') && r.location.includes('tab=' + tab), r.location);
}
const resaved = await opts();
const changed2 = Object.keys(Object.assign({}, snap, resaved)).filter((k) => !same(snap[k], resaved[k]));
check('untouched saves after the update change nothing', changed2.length === 0, changed2.join(', '));
fs.writeFileSync(OUT + '/options-1.4.1-resaved.json', JSON.stringify(resaved, null, 1));

process.exitCode = summary();
