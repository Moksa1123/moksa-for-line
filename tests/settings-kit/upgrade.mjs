// 1.3.0 → this branch: save settings with the 1.3.0 form, switch the plugin,
// then compare every mofoline_* option (value + autoload) before and after.
import { Client, adminLogin, formFields, check, summary } from './lib.mjs';
import fs from 'node:fs';

const OUT = process.env.G3_OUT || '.';
const admin = await new Client().login(...adminLogin());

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

// 1. 1.3.0 active: fill every tab through its own form (the old field names).
const old = {
	general: { 'mofoline[channel_id]': '1655000001', 'mofoline[channel_secret]': 'login-secret-1111', 'mofoline[button_text]': 'LINE 登入', 'mofoline[button_bg_color]': '#06C755', 'mofoline[login_duration]': '90' },
	messaging: { 'mofoline[messaging_channel_id]': '1655000002', 'mofoline[messaging_secret]': 'msg-secret-2222', 'mofoline[token_mode]': 'long_lived', 'mofoline[messaging_token]': 'long-token-3333', 'mofoline[greeting_message]': '歡迎 {display_name}\n第二行', 'mofoline[webhook_forward_url]': 'https://example.test/n8n?x=1' },
	ai: { 'mofoline[ai_daily_cap]': '42', 'mofoline[ai_max_chars]': '900', 'mofoline[ai_handoff_keyword]': '真人' },
	liff: { 'mofoline[liff_id]': '1655000001-abcd' },
	woo: { 'mofoline[woo_notify_delay]': '15', 'mofoline[woo_tracking_delay]': '120' },
	pay: { 'mofoline[pay_channel_id]': '1655000003', 'mofoline[pay_channel_secret]': 'pay-secret-4444', 'mofoline[pay_currency]': 'TWD' },
	advanced: { 'mofoline[log_level]': 'warning', 'mofoline[log_retention_days]': '14' },
};
for (const [tab, values] of Object.entries(old)) {
	const html = await admin.req(`/wp-admin/admin.php?page=moksa-for-line-settings&tab=${tab}`);
	let fields = formFields(html.text.replace('<form method="post"', '<form data-moksa-screen="x" method="post"'));
	fields = fields.map(([k, v]) => [k, k in values ? values[k] : v]);
	for (const [k, v] of Object.entries(values)) if (!fields.find(([n]) => n === k)) fields.push([k, v]);
	if (tab === 'woo') fields = fields.filter(([k, v]) => !(k === 'mofoline_woo_statuses[]' && v === 'processing'));
	const r = await admin.form('/wp-admin/admin-post.php', fields);
	check(`1.3.0 saved ${tab}`, r.status === 302 && r.location.includes('updated=1'), r.location);
}
// One unticked box on 1.3.0, so a stored '0' is carried over as well.
{
	const html = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	let fields = formFields(html.text.replace('<form method="post"', '<form data-moksa-screen="x" method="post"'));
	fields = fields.filter(([k]) => k !== 'mofoline[sync_profile]');
	await admin.form('/wp-admin/admin-post.php', fields);
}
const before = await opts();
fs.writeFileSync(OUT + '/options-1.3.0.json', JSON.stringify(before, null, 1));

// 2. switch to the branch.
check('deactivate 1.3.0', (await plugin('moksa-for-line-130/moksa-for-line', 'inactive')) === 200);
check('activate branch', (await plugin('moksa-for-line/moksa-for-line', 'active')) === 200);
await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
const after = await opts();
fs.writeFileSync(OUT + '/options-1.4.0.json', JSON.stringify(after, null, 1));

const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])].sort();
const changed = keys.filter((k) => JSON.stringify(before[k]) !== JSON.stringify(after[k]));
check('upgrade alone changes no mofoline_* option (value + autoload)', changed.length === 0, changed.join(', '));

// 3. the branch reads what 1.3.0 stored.
for (const [key, want] of [['channel_secret', 'login-secret-1111'], ['messaging_secret', 'msg-secret-2222'], ['messaging_token', 'long-token-3333'], ['pay_channel_secret', 'pay-secret-4444']]) {
	const d = await admin.rest('GET', '/g3/v1/decrypt?key=' + key);
	check(`credential ${key} still decrypts`, d.json && d.json.value === want);
}
const g = await admin.rest('GET', '/mofoline/v1/settings/general');
check('branch reads 1.3.0 values', g.json.fields.mofoline_channel_id.value === '1655000001' && g.json.fields.mofoline_sync_profile.value === 'no' && g.json.fields.mofoline_login_duration.value === '90');
const w = await admin.rest('GET', '/mofoline/v1/settings/woo');
check('notify statuses read in form order', JSON.stringify(w.json.fields.mofoline_woo_notify_statuses.value) === '["completed"]', JSON.stringify(w.json.fields.mofoline_woo_notify_statuses.value));

// 4. saving every tab untouched with the branch writes nothing.
for (const tab of Object.keys(old)) {
	const html = await admin.req(`/wp-admin/admin.php?page=moksa-for-line-settings&tab=${tab}`);
	const r = await admin.form('/wp-admin/admin-post.php', formFields(html.text));
	check(`branch untouched save ${tab}`, r.location.includes('updated=1'), r.location);
}
const resaved = await opts();
const changed2 = keys.filter((k) => JSON.stringify(before[k]) !== JSON.stringify(resaved[k]));
check('untouched saves after upgrade change nothing', changed2.length === 0, changed2.join(', '));
fs.writeFileSync(OUT + '/options-1.4.0-resaved.json', JSON.stringify(resaved, null, 1));

process.exitCode = summary();
