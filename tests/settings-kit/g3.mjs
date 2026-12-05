// G3 for line settings on moksa-kit, against a local Playground.
// The screen is one kit page (`main`); the tabs are panes of one form.
import { Client, adminLogin, formFields, check, summary } from './lib.mjs';

const NS = '/mofoline/v1/settings/';
const MAIN = NS + 'main';
// Tabs and how many settings each shows (all of them on the one REST page).
const PAGES = {
	general: 17, features: 10, messaging: 8, ai: 5, liff: 3, woo: 10, pay: 5, advanced: 3,
};
const TOTAL = Object.values(PAGES).reduce((a, b) => a + b, 0);

const admin = await new Client().login(...adminLogin());
// The first admin visit on a fresh site is WooCommerce's own setup redirect.
await admin.req('/wp-admin/');
await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings');

async function opts() {
	const r = await admin.rest('GET', '/g3/v1/options');
	const map = {};
	for (const row of r.json) map[row.option_name] = { v: row.option_value, a: row.autoload };
	return map;
}
async function setRaw(name, value) {
	return admin.rest('POST', '/g3/v1/set', { name, value });
}
async function delRaw(name) {
	return admin.rest('POST', '/g3/v1/set', { name, delete: true });
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// Every tab is drawn only while its feature is on: AI replies (which needs the
// inbox or auto replies), LIFF, LINE Pay; the order notification settings only
// while order notifications are on.
const FEATURE_KEYS = ['mofoline_inbox_enabled', 'mofoline_ai_enabled', 'mofoline_feature_liff', 'mofoline_feature_pay', 'mofoline_feature_ordernotify'];
const featuresBefore = await opts();
for (const k of FEATURE_KEYS) await setRaw(k, '1');

// ---------- 1. pages render, fields registered ----------
for (const page of Object.keys(PAGES)) {
	const html = await admin.req(`/wp-admin/admin.php?page=moksa-for-line-settings&tab=${page}`);
	check(`page ${page} renders`, html.status === 200 && html.text.includes('data-moksa-screen="mofoline"') && !/Fatal error|Warning:|Notice:/.test(html.text));
	check(`page ${page} loads kit script`, html.text.includes('moksa-kit-admin-screen') || html.text.includes('admin-screen.js'));
	check(`page ${page} has no old field names`, !/name="mofoline\[/.test(html.text) && !html.text.includes('mofoline_booleans'));
	check(`page ${page} shows its own pane first`, new RegExp(`nav-tab nav-tab-active" data-tab="${page}"`).test(html.text) && new RegExp(`name="tab" value="${page}"`).test(html.text));
	const panes = (html.text.match(/data-pane="/g) || []).length;
	check(`page ${page} holds every pane`, panes === Object.keys(PAGES).length, `got ${panes}`);
}
{
	const g = await admin.rest('GET', MAIN);
	const n = g.json && g.json.fields ? Object.keys(g.json.fields).length : -1;
	check(`REST GET main lists ${TOTAL} fields`, g.status === 200 && n === TOTAL, `got ${n}`);
	for (const page of Object.keys(PAGES)) {
		const old = await admin.rest('GET', NS + page);
		check(`old per-tab route ${page} is gone (404)`, old.status === 404, `status ${old.status}`);
	}
}

// ---------- 2. unregistered keys refused (whitelist 400) ----------
const before = await opts();
for (const id of ['mofoline_db_version', 'mofoline_ai_fallback_only', 'mofoline_pay_capture', 'siteurl', 'mofoline_no_such_setting']) {
	const r = await admin.rest('POST', MAIN, { changes: { [id]: 'yes' }, base: {} });
	check(`400 for ${id}`, r.status === 400 && r.json && r.json.code === 'moksa_unknown_field', `status ${r.status}`);
}
for (const page of ['general', 'liff']) {
	const r = await admin.rest('POST', NS + page, { changes: { mofoline_liff_id: 'old-route' }, base: {} });
	check(`POST to old route ${page} → 404, nothing written`, r.status === 404, `status ${r.status}`);
}
check('whitelist refusals wrote nothing', same(before, await opts()));

// ---------- 3. 422: bad values, whole batch refused ----------
const bad = [
	['advanced', 'mofoline_log_retention_days', '-1', 'out_of_range'],
	['advanced', 'mofoline_log_level', 'loud', 'invalid_choice'],
	['messaging', 'mofoline_webhook_forward_url', 'javascript:alert(1)', 'bad_format'],
	['general', 'mofoline_channel_id', 'me@example.com', 'bad_format'],
	['messaging', 'mofoline_messaging_channel_id', '12ab', 'bad_format'],
	['pay', 'mofoline_pay_channel_id', '123', 'bad_format'],
	['general', 'mofoline_button_bg_color', 'red', 'bad_format'],
	['general', 'mofoline_new_user_role', 'administrator', 'invalid_choice'],
	['ai', 'mofoline_ai_max_chars', '6000', 'out_of_range'],
	['general', 'mofoline_channel_secret', { action: 'steal' }, 'bad_format'],
	['woo', 'mofoline_woo_notify_statuses', ['completed', 'bogus'], 'invalid_choice'],
];
for (const [page, id, value, code] of bad) {
	const ok = page === 'general' ? { mofoline_button_text: 'Batch partner ' + id } : page === 'advanced' ? { mofoline_inbox_retention_days: '77' } : {};
	const r = await admin.rest('POST', MAIN, { changes: Object.assign({}, ok, { [id]: value }), base: {} });
	check(`422 ${id}=${JSON.stringify(value)}`, r.status === 422 && r.json && r.json.data && r.json.data.errors && r.json.data.errors[id] === code, `status ${r.status} ${r.text.slice(0, 160)}`);
}
check('422 batches wrote nothing (incl. valid partner fields)', same(before, await opts()));

// ---------- 4. round trip per type: stored format and autoload ----------
async function save(page, changes) {
	const g = await admin.rest('GET', MAIN);
	const base = {};
	for (const id of Object.keys(changes)) base[id] = g.json.fields[id].base;
	return admin.rest('POST', MAIN, { changes, base });
}
const rt = [
	['general', 'mofoline_sync_profile', 'no', '0'],
	['general', 'mofoline_sync_profile', 'yes', '1'],
	['ai', 'mofoline_ai_daily_cap', '5', '5'],
	['advanced', 'mofoline_log_level', 'error', 'error'],
	['messaging', 'mofoline_webhook_forward_url', 'https://example.test/hook?a=1&b=%20x', 'https://example.test/hook?a=1&b=%20x'],
	['messaging', 'mofoline_greeting_message', 'Hi {display_name}\nline two', 'Hi {display_name}\nline two'],
	['woo', 'mofoline_woo_notify_statuses', ['processing', 'completed', 'on-hold'], '["processing","completed","on-hold"]'],
	['general', 'mofoline_button_text', 'Sign in', 'Sign in'],
	['general', 'mofoline_button_bg_color', '#123abc', '#123abc'],
	['general', 'mofoline_channel_id', '1234567890', '1234567890'],
	['general', 'mofoline_login_duration', '30', '30'],
];
for (const [page, id, value, raw] of rt) {
	const r = await save(page, { [id]: value });
	const o = (await opts())[id];
	check(`round trip ${id}`, r.status === 200 && o && o.v === raw && /^(no|off)$/.test(o.a), `status ${r.status} stored ${o && JSON.stringify(o.v)} autoload ${o && o.a}`);
}

// toggles read back the same
{
	const g = await admin.rest('GET', MAIN);
	check('toggle reads yes after 1', g.json.fields.mofoline_sync_profile.value === 'yes');
}

// ---------- 5. secrets ----------
{
	const r1 = await save('general', { mofoline_channel_secret: { action: 'replace', value: 'abcdEFGH1234secret' } });
	const o = await opts();
	const dec = await admin.rest('GET', '/g3/v1/decrypt?key=channel_secret');
	check('secret replace 200, response hides value', r1.status === 200 && same(r1.json.saved.mofoline_channel_secret, { set: true }) && !r1.text.includes('abcdEFGH'));
	check('secret stored encrypted, decrypts back', o.mofoline_channel_secret && !o.mofoline_channel_secret.v.includes('abcdEFGH') && dec.json.value === 'abcdEFGH1234secret');
	check('secret _rev written, autoload off', o.mofoline_channel_secret_rev && /^(no|off)$/.test(o.mofoline_channel_secret_rev.a) && /^(no|off)$/.test(o.mofoline_channel_secret.a));
	const g = await admin.rest('GET', MAIN);
	check('GET never returns secret value or hash', same(g.json.fields.mofoline_channel_secret.value, { set: true }) && !g.text.includes('abcdEFGH') && g.json.fields.mofoline_channel_secret.base === o.mofoline_channel_secret_rev.v);
	const html = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	check('page shows mask, never the secret', html.text.includes('1234') && !html.text.includes('abcdEFGH1234secret') && html.text.includes('mofoline_channel_secret__clear'));

	// stale secret base → 409 without values
	const staleRev = g.json.fields.mofoline_channel_secret.base;
	await save('general', { mofoline_channel_secret: { action: 'replace', value: 'second-secret-9999' } });
	const r409 = await admin.rest('POST', MAIN, { changes: { mofoline_channel_secret: { action: 'clear' } }, base: { mofoline_channel_secret: staleRev } });
	check('clear with stale rev → 409, secret_changed, no value', r409.status === 409 && same(r409.json.data.secret_changed, ['mofoline_channel_secret']) && !r409.text.includes('second-secret') && same(r409.json.data.conflicts, []));
	const dec2 = await admin.rest('GET', '/g3/v1/decrypt?key=channel_secret');
	check('409 left the secret in place', dec2.json.value === 'second-secret-9999');
	const rc = await save('general', { mofoline_channel_secret: { action: 'clear' } });
	const o2 = await opts();
	check('clear with current rev → stored empty', rc.status === 200 && o2.mofoline_channel_secret.v === '' && same(rc.json.saved.mofoline_channel_secret, { set: false }));
}

// ---------- 6. 409 for ordinary fields ----------
{
	const g = await admin.rest('GET', MAIN);
	const stale = g.json.fields.mofoline_liff_id.base;
	await save('liff', { mofoline_liff_id: 'first-1234' });
	const r = await admin.rest('POST', MAIN, { changes: { mofoline_liff_id: 'mine-5678' }, base: { mofoline_liff_id: stale } });
	const o = await opts();
	check('stale base → 409 with current value', r.status === 409 && r.json.data.conflicts[0].id === 'mofoline_liff_id' && r.json.data.conflicts[0].current === 'first-1234');
	check('409 wrote nothing', o.mofoline_liff_id.v === 'first-1234');
	const f = await admin.rest('POST', MAIN, { changes: { mofoline_liff_id: 'mine-5678' }, base: { mofoline_liff_id: stale }, force: ['mofoline_liff_id'] });
	check('force → 200 and written', f.status === 200 && (await opts()).mofoline_liff_id.v === 'mine-5678');
}

// ---------- 7. nonce and roles ----------
{
	const r = await admin.rest('POST', MAIN, { changes: { mofoline_liff_id: 'no-nonce' }, base: {} }, { nonce: false });
	check('no X-WP-Nonce → refused', r.status === 401 || r.status === 403, `status ${r.status}`);
	const anon = new Client();
	const a = await anon.rest('GET', MAIN, undefined, { nonce: false });
	check('anonymous GET → 401', a.status === 401, `status ${a.status}`);
	for (const role of ['editor', 'shop_manager', 'subscriber']) {
		const made = await admin.rest('POST', '/g3/v1/user', { login: 'g3_' + role, role });
		const c = await new Client().login('g3_' + role, made.json.password);
		const gr = await c.rest('GET', MAIN);
		const pr = await c.rest('POST', MAIN, { changes: { mofoline_liff_id: 'by-' + role }, base: {} });
		check(`${role}: REST GET/POST forbidden`, gr.status === 403 && pr.status === 403, `${gr.status}/${pr.status}`);
		const fp = await c.form('/wp-admin/admin-post.php', [['action', 'mofoline_save_settings'], ['tab', 'liff'], ['mofoline_liff_id', 'by-' + role]]);
		check(`${role}: admin-post forbidden`, fp.status === 403 || fp.status === 302 && !fp.location.includes('updated=1'), `status ${fp.status}`);
	}
	check('roles changed nothing', (await opts()).mofoline_liff_id.v === 'mine-5678');
}

// ---------- 8. no-JS: every tab saved untouched → byte-identical ----------
async function noJs(page, edit) {
	const html = await admin.req(`/wp-admin/admin.php?page=moksa-for-line-settings&tab=${page}`);
	let fields = formFields(html.text);
	if (edit) fields = edit(fields);
	return admin.form('/wp-admin/admin-post.php', fields);
}
{
	const snap = await opts();
	for (const page of Object.keys(PAGES)) {
		const r = await noJs(page);
		check(`no-JS save untouched ${page} → updated`, r.status === 302 && r.location.includes('updated=1'), r.location);
	}
	const after = await opts();
	const diff = Object.keys(Object.assign({}, snap, after)).filter((k) => !same(snap[k], after[k]));
	check('no-JS untouched saves: every option byte-identical (value+autoload)', diff.length === 0, diff.join(','));

	// change one value without JS
	const r = await noJs('advanced', (f) => f.map(([k, v]) => [k, k === 'mofoline_log_retention_days' ? '45' : v]));
	check('no-JS change written', r.location.includes('updated=1') && (await opts()).mofoline_log_retention_days.v === '45');
	// invalid change without JS → refused, nothing written
	const r2 = await noJs('advanced', (f) => f.map(([k, v]) => [k, k === 'mofoline_log_retention_days' ? '-3' : k === 'mofoline_inbox_retention_days' ? '12' : v]));
	const o = await opts();
	check('no-JS invalid → refused list, nothing written', r2.location.includes('refused=log_retention_days%3Aout_of_range') || r2.location.includes('refused=log_retention_days:out_of_range'), r2.location);
	check('no-JS invalid batch wrote nothing', o.mofoline_log_retention_days.v === '45' && (!o.mofoline_inbox_retention_days || o.mofoline_inbox_retention_days.v !== '12'));
	const shown = await admin.req(r2.location.replace(/^https?:\/\/[^/]+/, ''));
	check('refused field marked on page with anchor', shown.text.includes('moksa-has-error') && shown.text.includes('href="#moksa-row-log_retention_days"'));
	// toggle off without JS (unticked box posts nothing)
	await noJs('general', (f) => f.filter(([k]) => k !== 'mofoline_button_divider'));
	check('no-JS unticked toggle → stored 0', (await opts()).mofoline_button_divider.v === '0');
	// secret replace + clear without JS
	await noJs('pay', (f) => f.map(([k, v]) => [k, k === 'mofoline_pay_channel_secret' ? 'pay-secret-4321' : v]));
	const dec = await admin.rest('GET', '/g3/v1/decrypt?key=pay_channel_secret');
	check('no-JS secret replace', dec.json.value === 'pay-secret-4321');
	const keep = await noJs('pay');
	const dec2 = await admin.rest('GET', '/g3/v1/decrypt?key=pay_channel_secret');
	check('no-JS empty secret box keeps it', keep.location.includes('updated=1') && dec2.json.value === 'pay-secret-4321');
	const htmlPay = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=pay');
	const formPay = formFields(htmlPay.text);
	await setRaw('mofoline_pay_channel_secret_rev', 'someone-else');
	const conflicted = await admin.form('/wp-admin/admin-post.php', [...formPay, ['mofoline_pay_channel_secret__clear', '1']]);
	check('no-JS clear with stale rev → refused as conflict', conflicted.location.includes('pay_channel_secret%3Aconflict') || conflicted.location.includes('pay_channel_secret:conflict'), conflicted.location);
	const cleared = await noJs('pay', (f) => [...f, ['mofoline_pay_channel_secret__clear', '1']]);
	check('no-JS clear with current rev', cleared.location.includes('updated=1') && (await opts()).mofoline_pay_channel_secret.v === '');
}

// ---------- 9. stored values the rules refuse ----------
{
	await setRaw('mofoline_button_text_color', 'white');
	await setRaw('mofoline_messaging_channel_id', 'me@example.com');
	const page = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	check('legacy invalid shows hint', page.text.includes('does not meet the current rules'));
	// no-JS: untouched invalid value does not block
	const r = await noJs('general', (f) => f.map(([k, v]) => [k, k === 'mofoline_button_text' ? 'Legacy ok' : v]));
	const o = await opts();
	check('no-JS other field saves despite legacy invalid', r.location.includes('updated=1') && o.mofoline_button_text.v === 'Legacy ok' && o.mofoline_button_text_color.v === 'white');
	const rm = await noJs('messaging');
	check('no-JS untouched messaging (legacy channel id) saves', rm.location.includes('updated=1') && (await opts()).mofoline_messaging_channel_id.v === 'me@example.com');
	// REST: sending the stored invalid value back counts as untouched
	const g = await admin.rest('GET', MAIN);
	const rr = await admin.rest('POST', MAIN, { changes: { mofoline_button_text_color: 'white', mofoline_button_text: 'REST ok' }, base: { mofoline_button_text_color: g.json.fields.mofoline_button_text_color.base, mofoline_button_text: g.json.fields.mofoline_button_text.base } });
	const o2 = await opts();
	check('REST untouched legacy invalid is dropped, other saved', rr.status === 200 && o2.mofoline_button_text.v === 'REST ok' && o2.mofoline_button_text_color.v === 'white', `status ${rr.status}`);
	// changing it to another invalid value is refused
	const ri = await admin.rest('POST', MAIN, { changes: { mofoline_button_text_color: 'black' }, base: {}, force: ['mofoline_button_text_color'] });
	check('changing legacy invalid to invalid → 422', ri.status === 422);
	await setRaw('mofoline_button_text_color', '#FFFFFF');
	await setRaw('mofoline_messaging_channel_id', '');
}

// ---------- 10. uppercase colour is not a change ----------
{
	await setRaw('mofoline_button_bg_color', '#06C755');
	const g = await admin.rest('GET', MAIN);
	check('colour handed to the kit in lower case', g.json.fields.mofoline_button_bg_color.value === '#06c755');
	const r = await noJs('general', (f) => f.map(([k, v]) => [k, k === 'mofoline_button_bg_color' ? '#06c755' : v]));
	check('lower-case colour from the form leaves #06C755 untouched', r.location.includes('updated=1') && (await opts()).mofoline_button_bg_color.v === '#06C755');
}

// ---------- 11. G4 findings ----------
{
	// stored choice no longer offered stays selected and untouched
	await setRaw('mofoline_woo_tracking_status', 'gone-status');
	const page = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=woo');
	check('unavailable choice shown selected', page.text.includes('gone-status (no longer available)') || page.text.includes('gone-status'));
	const r = await noJs('woo');
	check('no-JS untouched keeps unavailable choice', r.location.includes('updated=1') && (await opts()).mofoline_woo_tracking_status.v === 'gone-status', r.location);
	await setRaw('mofoline_woo_tracking_status', 'wc-completed');

	// short hex colour shown as text and kept
	await setRaw('mofoline_button_text_color', '#fff');
	const g = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	check('short hex colour drawn as text input', /type="text"\s+id="moksa-button_text_color"/.test(g.text));
	const r2 = await noJs('general');
	check('no-JS untouched keeps #fff', r2.location.includes('updated=1') && (await opts()).mofoline_button_text_color.v === '#fff');
	await setRaw('mofoline_button_text_color', '#FFFFFF');

	// `tab` only says which pane to come back to
	const html = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general');
	const all = formFields(html.text);
	check('form lists every pane it was drawn with', all.filter(([k]) => k === 'panes[]').length === Object.keys(PAGES).length);
	await setRaw('mofoline_auto_register', '1');
	const r3 = await admin.form('/wp-admin/admin-post.php', all.map(([k, v]) => [k, k === 'tab' ? 'nosuchtab' : v]).filter(([k]) => k !== 'mofoline_auto_register'));
	check('unknown tab: saved, back on the first tab', r3.location.includes('updated=1') && r3.location.includes('tab=general') && (await opts()).mofoline_auto_register.v === '0', r3.location);
	const r3b = await admin.form('/wp-admin/admin-post.php', all.map(([k, v]) => [k, k === 'tab' ? 'woo' : v]));
	check('save returns to the pane it was on', r3b.location.includes('tab=woo'), r3b.location);
	await setRaw('mofoline_auto_register', '1');

	// a form drawn without the WooCommerce tab never switches its settings off
	await setRaw('mofoline_woo_account_tab', '1');
	await setRaw('mofoline_woo_notify_statuses', JSON.stringify(['wc-processing']));
	const noWoo = all.filter(([k, v]) => !(k === 'panes[]' && v === 'woo') && !/^mofoline_woo_/.test(k));
	const snapW = await opts();
	const r3c = await admin.form('/wp-admin/admin-post.php', noWoo);
	const afterW = await opts();
	const wooKeys = Object.keys(snapW).filter((k) => /^mofoline_woo_/.test(k));
	check('form without the woo pane: woo settings untouched', r3c.location.includes('updated=1') && wooKeys.length > 0 && wooKeys.every((k) => same(snapW[k], afterW[k])), wooKeys.filter((k) => !same(snapW[k], afterW[k])).join(','));

	// a form from the per-tab screen (no panes) only reads its own tab
	const snapL = await opts();
	const liffOnly = [['_wpnonce', all.find(([k]) => k === '_wpnonce')[1]], ['_wp_http_referer', '/wp-admin/admin.php?page=moksa-for-line-settings&tab=liff'], ['action', 'mofoline_save_settings'], ['tab', 'liff'], ['mofoline_liff_id', 'legacy-form-1']];
	const r3d = await admin.form('/wp-admin/admin-post.php', liffOnly);
	const afterL = await opts();
	const changedL = Object.keys(Object.assign({}, snapL, afterL)).filter((k) => !same(snapL[k], afterL[k]));
	check('per-tab form: only its own tab written', r3d.location.includes('updated=1') && changedL.every((k) => k === 'mofoline_liff_id' || k === 'mofoline_liff_id_rev') && afterL.mofoline_liff_id.v === 'legacy-form-1', changedL.join(',') + ' ' + r3d.location);

	// REST: a value sent unchanged is reported saved
	const gg = await admin.rest('GET', MAIN);
	const cur = gg.json.fields.mofoline_liff_id.value;
	const r4 = await admin.rest('POST', MAIN, { changes: { mofoline_liff_id: cur, mofoline_liff_chat_id: 'chat-' + Date.now() % 1000 }, base: { mofoline_liff_id: gg.json.fields.mofoline_liff_id.base, mofoline_liff_chat_id: gg.json.fields.mofoline_liff_chat_id.base } });
	check('unchanged field still reported saved with base', r4.status === 200 && r4.json.saved.mofoline_liff_id === cur && r4.json.base.mofoline_liff_id === gg.json.fields.mofoline_liff_id.base, r4.text.slice(0, 200));

	// REST: route in another case still drops untouched legacy values
	await setRaw('mofoline_button_text_color', 'white');
	const g2 = await admin.rest('GET', MAIN);
	const r5 = await admin.rest('POST', '/MOFOLINE/v1/settings/main', { changes: { mofoline_button_text_color: 'white', mofoline_button_text: 'Upper ok' }, base: { mofoline_button_text_color: g2.json.fields.mofoline_button_text_color.base, mofoline_button_text: g2.json.fields.mofoline_button_text.base } });
	check('upper-case route: untouched legacy dropped', r5.status === 200 && (await opts()).mofoline_button_text.v === 'Upper ok', `status ${r5.status}`);
	await setRaw('mofoline_button_text_color', '#FFFFFF');

	// emptied number box means 0
	const r6 = await save('ai', { mofoline_ai_daily_cap: '' });
	check('emptied number stored as 0', r6.status === 200 && (await opts()).mofoline_ai_daily_cap.v === '0', `status ${r6.status}`);
	// emptied text stored empty, not the default
	const r7 = await save('ai', { mofoline_ai_handoff_keyword: '' });
	check('emptied text stored empty', r7.status === 200 && (await opts()).mofoline_ai_handoff_keyword.v === '');

	// CRLF from the form is the same text
	await save('messaging', { mofoline_greeting_message: 'A\nB' });
	const r8 = await noJs('messaging', (ff) => ff.map(([k, v]) => [k, k === 'mofoline_greeting_message' ? v.replace(/\r?\n/g, '\r\n') : v]));
	check('CRLF form post leaves LF text untouched', r8.location.includes('updated=1') && (await opts()).mofoline_greeting_message.v === 'A\nB');

	// control character in a credential refused on both paths
	const r9 = await noJs('pay', (ff) => ff.map(([k, v]) => [k, k === 'mofoline_pay_channel_secret' ? 'bad\u0001secret' : v]));
	check('no-JS credential with control char refused', r9.location.includes('pay_channel_secret'), r9.location);

	// credential save asks for a reload
	const r10 = await save('pay', { mofoline_pay_channel_secret: { action: 'replace', value: 'reload-me-5555' } });
	check('credential save returns reload', r10.status === 200 && r10.json.reload === true);
	const page2 = await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=pay');
	check('credential box tells password managers to stay out', page2.text.includes('data-lpignore="true"') && page2.text.includes('data-1p-ignore'));
}

// ---------- 12. a page left open does not write back what others saved ----------
{
	await setRaw('mofoline_ai_enabled', '1');
	await setRaw('mofoline_ai_daily_cap', '300');
	await setRaw('mofoline_button_text', 'Before');
	const open = formFields((await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general')).text);
	check('form carries the versions it was drawn with', open.some(([k]) => /^moksa_shown\[mofoline_ai_enabled\]$/.test(k)));
	check('form has novalidate', /<form [^>]*novalidate[^>]*data-moksa-screen/.test((await admin.req('/wp-admin/admin.php?page=moksa-for-line-settings&tab=general')).text));

	// someone else switches automatic sign-up off and changes the daily cap
	// (AI replies stay on: switching them off would also take the AI tab away)
	await setRaw('mofoline_auto_register', '0');
	await setRaw('mofoline_ai_daily_cap', '55');

	// the open page only edits the button text
	const r1 = await admin.form('/wp-admin/admin-post.php', open.map(([k, v]) => [k, k === 'mofoline_button_text' ? 'After' : v]));
	const o1 = await opts();
	check('open page: its own edit saved', r1.location.includes('updated=1') && o1.mofoline_button_text.v === 'After', r1.location);
	check('open page: untouched settings saved by others are kept', o1.mofoline_auto_register.v === '0' && o1.mofoline_ai_daily_cap.v === '55', `${o1.mofoline_auto_register.v}/${o1.mofoline_ai_daily_cap.v}`);

	// the open page edits the same setting someone else changed: reported, not overwritten
	const r2 = await admin.form('/wp-admin/admin-post.php', open.map(([k, v]) => [k, k === 'mofoline_ai_daily_cap' ? '77' : v]));
	const o2 = await opts();
	check('same setting changed by both: refused as a conflict', (r2.location.includes('ai_daily_cap%3Aconflict') || r2.location.includes('ai_daily_cap:conflict')) && o2.mofoline_ai_daily_cap.v === '55', r2.location);

	// a form without versions (drawn by the earlier screen) still saves as sent
	const legacy = open.filter(([k]) => !k.startsWith('moksa_shown['));
	const r3 = await admin.form('/wp-admin/admin-post.php', legacy.map(([k, v]) => [k, k === 'mofoline_button_text' ? 'Legacy' : v]));
	check('form without versions: saved as sent', r3.location.includes('updated=1') && (await opts()).mofoline_button_text.v === 'Legacy', r3.location);
	await setRaw('mofoline_ai_daily_cap', '300');
	await setRaw('mofoline_auto_register', '1');
}

for (const k of FEATURE_KEYS) {
	if (featuresBefore[k]) await setRaw(k, featuresBefore[k].v);
	else await delRaw(k);
}

process.exitCode = summary();
