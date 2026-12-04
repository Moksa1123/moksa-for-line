// Connectors: binding lookups, the checks every call passes, the call log,
// binding events sent to a webhook, and the import command.
//
// Local only. Playground with this plugin, tests/settings-kit/g3-helper.php,
// tests/line-email/helper.php and tests/integration/helper.php mounted as
// mu-plugins, with integration-wpcli-stub.php in a g3-stubs/ folder there:
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/integration/check.mjs
import crypto from 'node:crypto';
import { Client, BASE, adminLogin, check, summary } from '../settings-kit/lib.mjs';

const admin = await new Client().login(...adminLogin());
const run = Date.now().toString(36);
const lineId = () => 'U' + crypto.randomBytes(16).toString('hex');
const H = (path, data) => admin.rest('POST', '/g3/v1/integration/' + path, data).then((r) => r.json);
const connector = (op, more = {}) => H('connector', { op, ...more });
const bind = (op, more = {}) => H('bind', { op, ...more });
const hooks = (more = {}) => H('hooks', more);
const cron = (runIt = false) => H('cron', { run: runIt });
const user = async (role = 'customer') => (await admin.rest('POST', '/g3/v1/user', { login: `g3i-${role}-${run}-${Math.random().toString(36).slice(2, 7)}`, role })).json.id;

async function api(account, path, { auth = 'good' } = {}) {
	const headers = {};
	if (account && auth !== 'none') {
		const pass = auth === 'bad' ? 'xxxx xxxx xxxx xxxx xxxx xxxx' : account.password;
		headers.Authorization = 'Basic ' + Buffer.from(account.login + ':' + pass).toString('base64');
	}
	const res = await fetch(BASE + '/wp-json/mofoline/v1' + path, { headers });
	const text = await res.text();
	let json = null;
	try { json = JSON.parse(text); } catch { /* not json */ }
	return { status: res.status, json, retryAfter: res.headers.get('retry-after') };
}

const verify = (header, body, secret) => {
	const parts = header.split(',');
	const t = parts.find((p) => p.startsWith('t=')).slice(2);
	const want = crypto.createHmac('sha256', secret).update(t + '.' + body).digest('hex');
	return { t: Number(t), sigs: parts.filter((p) => p.startsWith('v1=')).map((p) => p.slice(3)), want };
};

await bind('clear-cron');
await hooks({ reset: true, status: 200 });
// Start from no connectors, whatever an earlier run left behind.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_connectors', delete: true });

// --- Nothing exists until a connector is added -------------------------------------
{
	const r = await api(null, '/links/by-user/1');
	check('no connector: the route does not exist', r.status === 404 && r.json?.code === 'rest_no_route', JSON.stringify(r.json));
}

// --- Accounts and connectors ---------------------------------------------------------
const acctA = await H('account', { login: `g3ia-${run}` });
const acctB = await H('account', { login: `g3ib-${run}` });
const adminId = (await admin.rest('GET', '/wp/v2/users/me')).json.id;

let made = await connector('create', { input: { name: 'Admin', user_id: adminId } });
check('an account that can manage the site cannot be chosen', made.code === 'mofoline_invalid_account', JSON.stringify(made));

made = await connector('create', { input: { name: 'ERP', user_id: acctA.id, webhook_url: 'https://hooks.example.test/a' } });
const cid = made.id;
let secret = made.secret_plain;
check('connector created with a 64-character secret shown once', /^c\d+$/.test(cid) && /^[0-9a-f]{64}$/.test(secret || ''), JSON.stringify({ id: cid }));
let st = await connector('state', { id: cid });
check('stored secret is not the plain secret, last 4 kept', st.connector.secret !== secret && st.connector.secret_last4 === secret.slice(-4));
check('capability added to the account and recorded', st.caps.mofoline_links_read === true && JSON.stringify(st.connector.granted) === '["mofoline_links_read"]', JSON.stringify(st.caps));
check('default scopes and events', JSON.stringify(st.connector.scopes) === '["line:links:read"]' && st.connector.events.length === 2);
check('connectors option is not autoloaded', st.autoload.connectors === null);

made = await connector('create', { input: { name: 'Second', user_id: acctA.id } });
check('one account, one connector', made.code === 'mofoline_account_taken', JSON.stringify(made));
made = await connector('create', { input: { name: 'Plain', user_id: acctB.id, webhook_url: 'http://hooks.example.test/b' } });
check('webhook address must be https', made.code === 'mofoline_invalid_webhook_url', JSON.stringify(made));

// --- Lookups ----------------------------------------------------------------------------
const member = await user();
const memberLine = lineId();
let r = await api(acctA, `/links/by-user/${member}`);
check('unbound account: 404 mofoline_not_found', r.status === 404 && r.json?.code === 'mofoline_not_found', JSON.stringify(r.json));
await bind('link', { wp_user_id: member, line_user_id: memberLine });
r = await api(acctA, `/links/by-user/${member}`);
const keys = r.json ? Object.keys(r.json).sort().join(',') : '';
check('by-user: 200 with only the ids, linked_at and schema_version', r.status === 200 && keys === 'line_user_id,linked_at,schema_version,wp_user_id', keys);
check('by-user: values', r.json?.wp_user_id === member && r.json?.line_user_id === memberLine && r.json?.schema_version === 1, JSON.stringify(r.json));
check('linked_at is ISO 8601 UTC and recent', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(r.json?.linked_at || '') && Math.abs(Date.parse(r.json.linked_at) - Date.now()) < 300000, r.json?.linked_at);
r = await api(acctA, `/links/by-line/${memberLine}`);
check('by-line: same answer', r.status === 200 && r.json?.wp_user_id === member, JSON.stringify(r.json));
r = await api(acctA, '/links/by-line/not-a-line-id');
check('by-line: malformed id is 400', r.status === 400 && r.json?.code === 'mofoline_invalid_line_user_id', JSON.stringify(r.json));
r = await api(acctA, `/links/by-line/${lineId()}`);
check('by-line: unknown id is 404', r.status === 404 && r.json?.code === 'mofoline_not_found');
{
	const old = await user();
	const oldLine = lineId();
	await bind('link', { wp_user_id: old, line_user_id: oldLine });
	await bind('meta', { wp_user_id: old, key: '_mofoline_linked_at', value: '' });
	r = await api(acctA, `/links/by-user/${old}`);
	check('a binding with no recorded time: linked_at is null', r.status === 200 && r.json?.linked_at === null, JSON.stringify(r.json));
}

// --- The checks, in order ---------------------------------------------------------------
r = await api(acctA, `/links/by-user/${member}`, { auth: 'none' });
check('no credentials: 401', r.status === 401, JSON.stringify(r.json));
r = await api(acctA, `/links/by-user/${member}`, { auth: 'bad' });
check('wrong application password: 401', r.status === 401, JSON.stringify(r.json));
r = await api(acctB, `/links/by-user/${member}`);
check('account without a connector: 403 mofoline_connector_disabled', r.status === 403 && r.json?.code === 'mofoline_connector_disabled', JSON.stringify(r.json));

await connector('update', { id: cid, input: { enabled: false } });
st = await connector('state', { id: cid });
r = await api(acctA, `/links/by-user/${member}`);
check('switched off: 403 mofoline_connector_disabled', r.status === 403 && r.json?.code === 'mofoline_connector_disabled', JSON.stringify(r.json));
check('switched off: capability taken away', !st.caps.mofoline_links_read && st.connector.granted.length === 0, JSON.stringify(st.caps));
await connector('update', { id: cid, input: { enabled: true } });
st = await connector('state', { id: cid });
check('switched on again: capability back', st.caps.mofoline_links_read === true);

await connector('update', { id: cid, input: { scopes: [] } });
r = await api(acctA, `/links/by-user/${member}`);
check('scope not ticked: 403 mofoline_scope_denied', r.status === 403 && r.json?.code === 'mofoline_scope_denied', JSON.stringify(r.json));
await connector('update', { id: cid, input: { scopes: ['line:links:read'] } });
await bind('remove-cap', { wp_user_id: acctA.id, cap: 'mofoline_links_read' });
r = await api(acctA, `/links/by-user/${member}`);
check('ticked but the account lacks the capability: 403 mofoline_scope_denied', r.status === 403 && r.json?.code === 'mofoline_scope_denied', JSON.stringify(r.json));
await connector('update', { id: cid, input: { name: 'ERP' } });
st = await connector('state', { id: cid });
check('saving the connector puts its own capability back', st.caps.mofoline_links_read === true);

// --- Only an application password, only a narrow account ----------------------------
r = await admin.rest('GET', `/mofoline/v1/links/by-user/${member}`);
check('a signed-in browser session is not enough: 401', r.status === 401 && r.json?.code === 'rest_not_logged_in', JSON.stringify(r.json));
await bind('set-role', { wp_user_id: acctA.id, role: 'editor' });
r = await api(acctA, `/links/by-user/${member}`);
check('account given a role afterwards: calls refused', r.status === 403 && r.json?.code === 'mofoline_connector_disabled', JSON.stringify(r.json));
made = await connector('update', { id: cid, input: { name: 'ERP' } });
check('switched on with that account: saving says why', made.code === 'mofoline_invalid_account', JSON.stringify(made));
made = await connector('update', { id: cid, input: { enabled: false } });
check('but it can always be switched off', made.enabled === false, JSON.stringify(made.code || ''));
await bind('set-role', { wp_user_id: acctA.id, role: '' });
await connector('update', { id: cid, input: { enabled: true } });
{
	const ed = await user('editor');
	made = await connector('update', { id: cid, input: { user_id: ed } });
	check('an account with a role cannot be chosen', made.code === 'mofoline_invalid_account', JSON.stringify(made));
}
r = await api(acctA, `/links/by-user/${member}`);
check('back to no role: calls work again', r.status === 200, JSON.stringify(r.json));

// --- Call log ---------------------------------------------------------------------------
st = await connector('state', { id: cid });
const templates = new Set(st.calls.map((c) => c[2]));
check('calls logged with route templates, no ids', templates.has('/links/by-user/{wp_user_id}') && templates.has('/links/by-line/{line_user_id}') && !st.calls.some((c) => /\d{2,}|U[0-9a-f]{32}/.test(c[2])), [...templates].join(' '));
check('refusals are logged with their code', st.calls.some((c) => c[3] === 403 && c[4] === 'mofoline_scope_denied') && st.calls.some((c) => c[3] === 403 && c[4] === 'mofoline_connector_disabled'));
check('each entry is [time, method, template, status, code, ms]', st.calls.every((c) => c.length === 6 && typeof c[0] === 'number' && c[1] === 'GET' && typeof c[5] === 'number'));
check('call log is not autoloaded', st.autoload.calls === null);

// --- Rate limit -------------------------------------------------------------------------
{
	// The real limit is 60 a minute; a slow local server cannot reach that,
	// so the test lowers it through the filter and checks the mechanism.
	await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', value: '5' });
	let ok = 0;
	let limited = null;
	for (let i = 0; i < 12 && !limited; i++) {
		const x = await api(acctA, `/links/by-user/${member}`);
		if (x.status === 429) limited = x;
		else if (x.status === 200) ok++;
	}
	check('over the limit: 429 mofoline_rate_limited with Retry-After', limited && ok <= 5 && limited.json?.code === 'mofoline_rate_limited' && Number(limited.retryAfter) >= 1 && Number(limited.retryAfter) <= 60, JSON.stringify({ ok, retry: limited?.retryAfter }));
	r = await api(acctB, `/links/by-user/${member}`);
	check('a refused account is refused before the limit', r.status === 403);
	st = await connector('state', { id: cid });
	check('a rate-limited call is logged with its code', st.calls.some((c) => c[3] === 429 && c[4] === 'mofoline_rate_limited'));
	await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', delete: true });
}

// --- Webhook: created ------------------------------------------------------------------
// Bindings made above queued their own events; start from an empty queue.
await bind('clear-cron');
await hooks({ reset: true, status: 200 });
const y = await user();
const yLine = lineId();
await bind('link', { wp_user_id: y, line_user_id: yLine });
let jobs = await cron();
check('binding queues one delivery', jobs.length === 1 && jobs[0].args[0] === cid && jobs[0].args[2] === 1, JSON.stringify(jobs.map((j) => j.args[2])));
await cron(true);
let got = await hooks({ reset: true });
{
	const h = got[0];
	const body = h?.body || '';
	const ev = JSON.parse(body || '{}');
	check('created: one request to the connector address', got.length === 1 && h.url === 'https://hooks.example.test/a');
	check('created: envelope fields', Object.keys(ev).sort().join(',') === 'api_version,data,event_id,occurred_at,site,type' && ev.type === 'mofoline.link.created' && ev.api_version === 1 && /^[0-9a-f-]{36}$/.test(ev.event_id) && /Z$/.test(ev.occurred_at), body);
	check('created: data is the two ids only', JSON.stringify(ev.data) === JSON.stringify({ wp_user_id: y, line_user_id: yLine }), JSON.stringify(ev.data));
	check('created: X-Moksa-Event and X-Moksa-Event-Id', h.headers['X-Moksa-Event'] === 'mofoline.link.created' && h.headers['X-Moksa-Event-Id'] === ev.event_id);
	const v = verify(h.headers['X-Moksa-Signature'], body, secret);
	check('created: signature t=,v1= verifies over t.body', v.sigs.length === 1 && v.sigs[0] === v.want && Math.abs(v.t - Date.now() / 1000) < 300, h.headers['X-Moksa-Signature']);
	check('created: 5 s timeout, no redirects, user agent', h.timeout === 5 && h.redirection === 0 && /^Moksa-Webhook\/1 \(moksa-for-line\/\d+\.\d+\.\d+\)$/.test(h['user-agent']), h['user-agent']);
	check('created: no email or name in the body', !/@|display_name|email/.test(body));
}

// --- Webhook: removed, with each reason ------------------------------------------------
const removedReason = async () => {
	await cron(true);
	const g = await hooks({ reset: true });
	const evs = g.map((x) => JSON.parse(x.body)).filter((e) => e.type === 'mofoline.link.removed');
	return evs.length === 1 ? evs[0].data : { count: evs.length, reasons: evs.map((e) => e.data.reason) };
};
await bind('unlink', { wp_user_id: y, reason: 'user' });
let data = await removedReason();
check('removed: reason user', data.reason === 'user' && data.wp_user_id === y && data.line_user_id === yLine && Object.keys(data).length === 3, JSON.stringify(data));

{
	const z = await user();
	await bind('link', { wp_user_id: z, line_user_id: lineId() });
	await cron(true);
	await hooks({ reset: true });
	const n = await admin.rest('GET', '/g3/v1/link-nonce');
	const res = await admin.form('/wp-admin/admin-ajax.php', [['action', 'mofoline_unlink'], ['nonce', n.json.nonce], ['user_id', String(z)]]);
	data = await removedReason();
	check('removed: an administrator unlinking someone else is reason admin', res.status === 200 && data.reason === 'admin', JSON.stringify(data));
}
{
	const z = await user();
	await bind('link', { wp_user_id: z, line_user_id: lineId() });
	await cron(true);
	await hooks({ reset: true });
	await bind('delete-user', { wp_user_id: z });
	data = await removedReason();
	check('removed: account deleted', data.reason === 'account_deleted', JSON.stringify(data));
}
{
	const z = await user();
	await bind('link', { wp_user_id: z, line_user_id: lineId() });
	await cron(true);
	await hooks({ reset: true });
	await bind('erase', { wp_user_id: z });
	data = await removedReason();
	r = await api(acctA, `/links/by-user/${z}`);
	check('removed: privacy erasure', data.reason === 'privacy_erasure', JSON.stringify(data));
}

// --- Retries --------------------------------------------------------------------------
await hooks({ reset: true, status: 500 });
await connector('ping', { id: cid });
await cron(true);
jobs = await cron();
st = await connector('state', { id: cid });
let f = st.failures[0];
check('500: retried, attempt 2 queued about a minute out', jobs.length === 1 && jobs[0].args[2] === 2 && Math.abs(jobs[0].time - Date.now() / 1000 - 60) < 15, JSON.stringify(jobs.map((j) => [j.args[2], j.time])));
check('500: failure logged [time, event id, type, status, attempt, next]', f && f[2] === 'ping' && f[3] === 500 && f[4] === 1 && f[5] === jobs[0].time, JSON.stringify(f));
{
	const first = await hooks({});
	await cron(true);
	const all = await hooks({});
	const s1 = first[0].headers['X-Moksa-Signature'].match(/t=(\d+)/)[1];
	const s2 = all[all.length - 1].headers['X-Moksa-Signature'].match(/t=(\d+)/)[1];
	check('a retry keeps the event id and body', all[all.length - 1].headers['X-Moksa-Event-Id'] === first[0].headers['X-Moksa-Event-Id'] && all[all.length - 1].body === first[0].body);
	check('a retry is signed again', Number(s2) >= Number(s1));
}
for (let i = 0; i < 10; i++) {
	const left = await cron();
	if (!left.length) break;
	await cron(true);
}
st = await connector('state', { id: cid });
jobs = await cron();
check('given up after 8 attempts', jobs.length === 0 && st.failures[0][4] === 8 && st.failures[0][5] === 0, JSON.stringify(st.failures[0]));
check('retry schedule 1m,5m,30m,2h,6h,12h,24h', (() => {
	const fs = st.failures.slice(0, 8).reverse();
	const gaps = fs.slice(0, 7).map((x) => x[5] - x[0]);
	return JSON.stringify(gaps.map((g) => Math.round(g / 60))) === JSON.stringify([1, 5, 30, 120, 360, 720, 1440]);
})(), JSON.stringify(st.failures.slice(0, 8).map((x) => x[5] - x[0])));

await hooks({ reset: true, status: 0 });
await connector('ping', { id: cid });
await cron(true);
jobs = await cron();
check('network error: retried', jobs.length === 1 && (await connector('state', { id: cid })).failures[0][3] === 'network');
await bind('clear-cron');

await hooks({ reset: true, status: 410 });
await connector('ping', { id: cid });
await cron(true);
jobs = await cron();
st = await connector('state', { id: cid });
check('other 4xx: refused, not retried', jobs.length === 0 && st.failures[0][3] === 410 && st.failures[0][5] === 0, JSON.stringify(st.failures[0]));

await hooks({ reset: true, status: 200 });
await connector('ping', { id: cid });
await connector('update', { id: cid, input: { enabled: false } });
await cron(true);
st = await connector('state', { id: cid });
got = await hooks({ reset: true });
check('switched off with an event waiting: not sent, logged as disabled', got.length === 0 && st.failures[0][3] === 'disabled' && st.failures[0][5] === 0, JSON.stringify(st.failures[0]));
await connector('update', { id: cid, input: { enabled: true } });

// --- Ping and subscriptions -------------------------------------------------------
await connector('ping', { id: cid });
await cron(true);
got = await hooks({ reset: true });
{
	const ev = JSON.parse(got[0]?.body || '{}');
	check('ping: type ping, data {}', got.length === 1 && ev.type === 'ping' && JSON.stringify(ev.data) === '{}' && got[0].headers['X-Moksa-Event'] === 'ping', got[0]?.body);
}
await connector('update', { id: cid, input: { events: ['mofoline.link.created'] } });
{
	const z = await user();
	await bind('link', { wp_user_id: z, line_user_id: lineId() });
	await bind('unlink', { wp_user_id: z, reason: 'user' });
	jobs = await cron();
	const types = jobs.map((j) => JSON.parse(j.args[1]).type);
	check('only subscribed events are queued', JSON.stringify(types) === '["mofoline.link.created"]', JSON.stringify(types));
	await cron(true);
	await hooks({ reset: true });
}
await connector('update', { id: cid, input: { events: ['mofoline.link.created', 'mofoline.link.removed'] } });

// --- Secret rotation ----------------------------------------------------------------------
{
	const old = secret;
	secret = (await connector('rotate', { id: cid, immediate: false })).secret;
	await connector('ping', { id: cid });
	await cron(true);
	got = await hooks({ reset: true });
	const v1 = verify(got[0].headers['X-Moksa-Signature'], got[0].body, secret);
	const v2 = verify(got[0].headers['X-Moksa-Signature'], got[0].body, old);
	check('normal rotation: two v1, new first, old still valid', v1.sigs.length === 2 && v1.sigs[0] === v1.want && v2.sigs[1] === v2.want);
	st = await connector('state', { id: cid });
	const hours = (st.connector.previous_expires - Date.now() / 1000) / 3600;
	check('old secret kept for 24 hours by default', hours > 23.9 && hours <= 24.01, String(hours));
	secret = (await connector('rotate', { id: cid, immediate: true })).secret;
	await connector('ping', { id: cid });
	await cron(true);
	got = await hooks({ reset: true });
	const v3 = verify(got[0].headers['X-Moksa-Signature'], got[0].body, secret);
	check('immediate rotation: only the new secret signs', v3.sigs.length === 1 && v3.sigs[0] === v3.want);
}

// --- A secret that cannot be decrypted is never used unsigned ---------------------
{
	const acctD = await H('account', { login: `g3id-${run}` });
	const c3 = (await connector('create', { input: { name: 'Broken', user_id: acctD.id, webhook_url: 'https://hooks.example.test/d' } })).id;
	await bind('corrupt-secret', { connector: c3 });
	await hooks({ reset: true, status: 200 });
	await connector('ping', { id: c3 });
	await cron(true);
	got = await hooks({ reset: true });
	st = await connector('state', { id: c3 });
	check('unreadable secret: nothing sent, logged as no_secret', got.length === 0 && st.failures[0]?.[3] === 'no_secret', JSON.stringify(st.failures[0]));
	await connector('ping', { id: c3 });
	await connector('delete', { id: c3 });
	jobs = await cron();
	check('deleting a connector drops its waiting events', !jobs.some((j) => j.args[0] === c3), JSON.stringify(jobs.length));
}

// --- Queue limit -----------------------------------------------------------------------
await bind('flood', { connector: cid, count: 200 });
{
	const p = await connector('ping', { id: cid });
	st = await connector('state', { id: cid });
	check('200 waiting: a new event is refused and logged as queue_full', p.event_id?.errors?.mofoline_queue_full && st.pending === 200 && st.failures[0][3] === 'queue_full', JSON.stringify({ pending: st.pending, f: st.failures[0] }));
}
await bind('clear-cron');

// --- Import --------------------------------------------------------------------------
await hooks({ reset: true });
{
	const u1 = await user();
	const u2 = await user();
	const u3 = await user();
	const l1 = lineId();
	const l2 = lineId();
	const u4 = await user();
	const l4 = lineId();
	await bind('link', { wp_user_id: u4, line_user_id: l4 });
	await bind('clear-cron');
	const csv = [
		'wp_user_id,line_user_id',
		`${u1},${l1}`,
		`${u2},${l2}`,
		`${member},${memberLine}`,
		`${u3},${l4}`,
		`999999,${lineId()}`,
		`${u3},nope`,
	].join('\n');
	let out = await H('import', { csv });
	const text = out.out.join('\n');
	check('import dry run: counts', out.exit === 0 && /To link: 2/.test(text) && /Already linked the same way: 1/.test(text) && /Invalid, skipped: 2/.test(text) && /Conflicts, skipped: 1/.test(text), text);
	r = await api(acctA, `/links/by-user/${u1}`);
	check('import dry run: nothing written', r.status === 404);
	out = await H('import', { csv, yes: true });
	check('import --yes: read back 2 of 2', out.exit === 0 && out.out.some((l) => /Expected 2, read back 2, mismatched 0/.test(l)), out.out.join(' | '));
	r = await api(acctA, `/links/by-user/${u1}`);
	check('import: linked, with linked_at set to the import time', r.status === 200 && r.json.line_user_id === l1 && r.json.linked_at !== null);
	r = await api(acctA, `/links/by-line/${memberLine}`);
	check('import: the site\'s own binding wins over the list', r.json?.wp_user_id === member);
	jobs = await cron();
	check('import sends no events', jobs.length === 0, JSON.stringify(jobs.length));

	const dup = await H('import', { csv: `${u3},${l1}\n` });
	check('import: LINE id already bound elsewhere is a conflict', /Conflicts, skipped: 1/.test(dup.out.join('\n')), dup.out.join(' | '));
	const twice = await H('import', { csv: `${u3},${lineId()}\n${u3},${lineId()}\n` });
	check('import: two ids for one account in the source are conflicts', /Conflicts, skipped: 2/.test(twice.out.join('\n')));

	const m1 = await user();
	const ml = lineId();
	await bind('meta', { wp_user_id: m1, key: 'g3_old_line_id', value: ml });
	out = await H('import', { meta_key: 'g3_old_line_id', yes: true });
	r = await api(acctA, `/links/by-user/${m1}`);
	check('import from meta key', out.exit === 0 && r.json?.line_user_id === ml, out.out.join(' | '));
	out = await H('import', {});
	check('import: needs exactly one source', out.exit === 1);
}

// --- Account deleted, connector deleted --------------------------------------------
{
	const acctC = await H('account', { login: `g3ic-${run}` });
	const c2 = (await connector('create', { input: { name: 'Temp', user_id: acctC.id } })).id;
	await bind('delete-user', { wp_user_id: acctC.id });
	st = await connector('state', { id: c2 });
	check('integration account deleted: connector switched off, account cleared', st.connector.enabled === false && st.connector.user_id === 0, JSON.stringify(st.connector));
	await connector('delete', { id: c2 });
	st = await connector('state', { id: c2 });
	check('connector deleted', st.connector === null);
}
{
	const before = await connector('state', { id: cid });
	await connector('delete', { id: cid });
	const after = await H('connector', { op: 'state', id: cid });
	const caps = (await admin.rest('POST', '/g3/v1/integration/connector', { op: 'state', id: cid })).json;
	check('deleting removes its capability and logs', before.caps.mofoline_links_read === true && after.connector === null && after.calls.length === 0 && after.failures.length === 0, JSON.stringify(caps.calls.length));
	r = await api(acctA, `/links/by-user/${member}`);
	check('after the last connector is gone the routes are gone too', r.status === 404 && r.json?.code === 'rest_no_route', JSON.stringify(r.json));
}

process.exit(summary() ? 1 : 0);
