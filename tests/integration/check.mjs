// Connectors: API keys and the checks every call passes, binding lookups,
// the full listing, the event log, health, the call log, binding events sent
// to a webhook, and the import command.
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
const events = (more = {}) => connector('events', more);
const user = async (role = 'customer') => (await admin.rest('POST', '/g3/v1/user', { login: `g3i-${role}-${run}-${Math.random().toString(36).slice(2, 7)}`, role })).json.id;
const clearFailures = () => connector('clear-auth-failures');

// headers: { bearer } | { xkey } | raw header object
async function api(key, path, { headers = null, xkey = false } = {}) {
	const h = headers || (key ? (xkey ? { 'X-Moksa-Key': key } : { Authorization: 'Bearer ' + key }) : {});
	const res = await fetch(BASE + '/wp-json/mofoline/v1' + path, { headers: h });
	const text = await res.text();
	let json = null;
	try { json = JSON.parse(text); } catch { /* not json */ }
	return { status: res.status, json, retryAfter: res.headers.get('retry-after'), cache: res.headers.get('cache-control') || '' };
}

const verify = (header, body, secret) => {
	const parts = header.split(',');
	const t = parts.find((p) => p.startsWith('t=')).slice(2);
	const want = crypto.createHmac('sha256', secret).update(t + '.' + body).digest('hex');
	return { t: Number(t), sigs: parts.filter((p) => p.startsWith('v1=')).map((p) => p.slice(3)), want };
};

await bind('clear-cron');
await hooks({ reset: true, status: 200 });
await clearFailures();
// A high limit while testing everything else; the limit itself is tested on its own.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', value: '1000' });
// Start from no connectors, whatever an earlier run left behind.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_connectors', delete: true });
// Connectors are a feature that has to be switched on.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_feature_connectors', value: '1' });

// --- Nothing exists until a connector is added -------------------------------------
{
	const r = await api(null, '/links/by-user/1');
	check('no connector: the route does not exist', r.status === 404 && r.json?.code === 'rest_no_route', JSON.stringify(r.json));
}

// --- Connectors and keys ---------------------------------------------------------------
let made = await connector('create', { input: { name: 'ERP', webhook_url: 'https://hooks.example.test/a' } });
const cid = made.id;
let key = made.key_plain;
let secret = made.secret_plain;
check('connector created with a key and a secret shown once', /^c\d+$/.test(cid) && /^mofoline_[0-9a-f]{12}_[0-9a-f]{64}$/.test(key || '') && /^[0-9a-f]{64}$/.test(secret || ''), JSON.stringify({ id: cid, code: made.code }));
let st = await connector('state', { id: cid });
{
	const k = st.connector.keys[0];
	const [, keyId, keySecret] = key.split('_');
	check('stored: one key, hashed, last 4 kept, no plain text anywhere', st.connector.keys.length === 1 && k.key_id === keyId && k.key_hint === keySecret.slice(-4) && /^[0-9a-f]{64}$/.test(k.key_hash) && !JSON.stringify(st.connector).includes(keySecret), JSON.stringify(k));
	check('salt made, connectors option not autoloaded, no account fields', st.salt_set && st.autoload.connectors === null && !('user_id' in st.connector) && !('granted' in st.connector));
	check('stored secret is not the plain secret, last 4 kept', st.connector.secret !== secret && st.connector.secret_last4 === secret.slice(-4));
	check('default scopes and events', JSON.stringify(st.connector.scopes) === '["line:links:read"]' && st.connector.events.length === 2);
}
made = await connector('create', { input: { name: 'Plain', webhook_url: 'http://hooks.example.test/b' } });
check('webhook address must be https', made.code === 'mofoline_invalid_webhook_url', JSON.stringify(made));
{
	const e = await events();
	check('event table made with the first connector', e.ready === true && Array.isArray(e.rows), JSON.stringify(e).slice(0, 200));
}

// --- Lookups ----------------------------------------------------------------------------
const member = await user();
const memberLine = lineId();
let r = await api(key, `/links/by-user/${member}`);
check('unbound account: 404 mofoline_not_found', r.status === 404 && r.json?.code === 'mofoline_not_found', JSON.stringify(r.json));
await bind('link', { wp_user_id: member, line_user_id: memberLine });
r = await api(key, `/links/by-user/${member}`);
const fields = r.json ? Object.keys(r.json).sort().join(',') : '';
check('by-user: 200 with only the ids, linked_at and schema_version', r.status === 200 && fields === 'line_user_id,linked_at,schema_version,wp_user_id', fields);
check('by-user: values', r.json?.wp_user_id === member && r.json?.line_user_id === memberLine && r.json?.schema_version === 1, JSON.stringify(r.json));
check('linked_at is ISO 8601 UTC and recent', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(r.json?.linked_at || '') && Math.abs(Date.parse(r.json.linked_at) - Date.now()) < 300000, r.json?.linked_at);
check('every answer is Cache-Control: no-store, private', /no-store/.test(r.cache) && /private/.test(r.cache), r.cache);
r = await api(key, `/links/by-line/${memberLine}`);
check('by-line: same answer', r.status === 200 && r.json?.wp_user_id === member, JSON.stringify(r.json));
r = await api(key, '/links/by-line/not-a-line-id');
check('by-line: malformed id is 400', r.status === 400 && r.json?.code === 'mofoline_invalid_line_user_id', JSON.stringify(r.json));
r = await api(key, `/links/by-line/${lineId()}`);
check('by-line: unknown id is 404', r.status === 404 && r.json?.code === 'mofoline_not_found');
{
	const old = await user();
	const oldLine = lineId();
	await bind('link', { wp_user_id: old, line_user_id: oldLine });
	await bind('meta', { wp_user_id: old, key: '_mofoline_linked_at', value: '' });
	r = await api(key, `/links/by-user/${old}`);
	check('a binding with no recorded time: linked_at is null', r.status === 200 && r.json?.linked_at === null, JSON.stringify(r.json));
}
r = await api(key, '/links/by-user/1', { xkey: true });
check('X-Moksa-Key works as well as Bearer', r.status === 200 || r.status === 404, JSON.stringify(r.json));

// --- Health -----------------------------------------------------------------------------
r = await api(key, '/health');
check('health: 200 with plugin version, connector and time', r.status === 200 && r.json?.ok === true && /^\d+\.\d+\.\d+(-rc\d+)?$/.test(r.json.plugin_version) && r.json.api_version === 1 && r.json.connector?.id === cid && r.json.connector.enabled === true && JSON.stringify(r.json.connector.scopes) === '["line:links:read"]' && /Z$/.test(r.json.time), JSON.stringify(r.json));

// --- The checks, in order ---------------------------------------------------------------
r = await api(null, `/links/by-user/${member}`);
check('no key: 401 mofoline_unauthorized, reason missing_credentials', r.status === 401 && r.json?.code === 'mofoline_unauthorized' && r.json?.data?.reason === 'missing_credentials' && /no-store/.test(r.cache), JSON.stringify(r.json));
r = await api(key.slice(0, -1) + (key.endsWith('0') ? '1' : '0'), `/links/by-user/${member}`);
check('wrong secret: 401 invalid_key, and the key is not echoed', r.status === 401 && r.json?.data?.reason === 'invalid_key' && !JSON.stringify(r.json).includes(key.slice(-20)), JSON.stringify(r.json));
r = await api('mofoline_' + 'ab'.repeat(6) + '_' + '0'.repeat(64), `/links/by-user/${member}`);
check('unknown key id: 401 invalid_key', r.status === 401 && r.json?.data?.reason === 'invalid_key');
r = await api(null, `/links/by-user/${member}`, { headers: { Authorization: 'Bearer ' + key, 'X-Moksa-Key': 'mofoline_' + 'cd'.repeat(6) + '_' + '1'.repeat(64) } });
check('the two headers disagree: 401 invalid_key', r.status === 401 && r.json?.data?.reason === 'invalid_key', JSON.stringify(r.json));
r = await api(null, `/links/by-user/${member}`, { headers: { Authorization: 'Basic ' + Buffer.from('admin:x').toString('base64') } });
check('an application password is not a key: 401', r.status === 401, JSON.stringify(r.json));
r = await admin.rest('GET', `/mofoline/v1/links/by-user/${member}`);
check('a signed-in browser session is not enough: 401', r.status === 401 && r.json?.code === 'mofoline_unauthorized', JSON.stringify(r.json));
{
	const res = await fetch(BASE + `/wp-json/mofoline/v1/links/by-user/${member}?api_key=${encodeURIComponent(key)}`);
	check('a key in the query string is ignored: 401', res.status === 401);
}
{
	const res = await fetch(BASE + '/wp-json/wp/v2/users/me', { headers: { Authorization: 'Bearer ' + key } });
	check('the key signs nobody in elsewhere on the site', res.status === 401, String(res.status));
}

await connector('update', { id: cid, input: { enabled: false } });
r = await api(key, `/links/by-user/${member}`);
check('switched off: 403 mofoline_connector_disabled', r.status === 403 && r.json?.code === 'mofoline_connector_disabled', JSON.stringify(r.json));
await connector('update', { id: cid, input: { enabled: true } });
await connector('update', { id: cid, input: { scopes: [] } });
r = await api(key, `/links/by-user/${member}`);
check('scope not ticked: 403 mofoline_scope_denied', r.status === 403 && r.json?.code === 'mofoline_scope_denied', JSON.stringify(r.json));
r = await api(key, '/health');
check('health checks the scope too', r.status === 403);
await connector('update', { id: cid, input: { scopes: ['line:links:read'] } });

await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_require_https', value: '1' });
r = await api(key, `/links/by-user/${member}`);
check('over plain http when HTTPS is required: 403 mofoline_https_required', r.status === 403 && r.json?.code === 'mofoline_https_required', JSON.stringify(r.json));
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_require_https', delete: true });

// --- Guessing -------------------------------------------------------------------------
{
	// All inside one minute window: start at the top of a minute.
	await new Promise((res) => setTimeout(res, (61 - new Date().getSeconds()) * 1000));
	await clearFailures();
	const seen = [];
	let last = null;
	const started = Date.now();
	for (let i = 0; i < 25 && last?.status !== 429; i++) {
		last = await api('mofoline_' + 'ef'.repeat(6) + '_' + '2'.repeat(64), '/health');
		seen.push(last.status);
	}
	if (last.status !== 429 && Date.now() - started > 55000) {
		// The site took longer than the one-minute window to answer twenty requests,
		// so the count started over; check the tally itself instead.
		const t = await connector('tally-direct', { run });
		check('repeated failures (site too slow for one minute over HTTP, tally checked directly): limited from the 21st', t.limited.slice(0, 20).every((x) => x === false) && t.limited[20] === true && t.limited[21] === true, `${Math.round((Date.now() - started) / 1000)} s for ${seen.length} requests; ` + JSON.stringify(t.limited));
	} else {
		check('repeated failures from one address: 401s, then 429 with Retry-After after about 20', seen.slice(0, 19).every((s) => s === 401) && last.status === 429 && seen.length >= 21 && last.json?.code === 'mofoline_rate_limited' && Number(last.retryAfter) >= 1, seen.join(','));
	}
	r = await api(key, `/links/by-user/${member}`);
	check('a valid key from the same address still gets in', r.status === 200, JSON.stringify(r.json));
	await clearFailures();
}

// --- Key replacement --------------------------------------------------------------------
{
	const oldKey = key;
	key = (await connector('issue-key', { id: cid, immediate: false })).key;
	st = await connector('state', { id: cid });
	const exp = st.connector.keys[0].expires - Date.now() / 1000;
	check('normal replacement: two keys, the old one ends in 24 hours', st.connector.keys.length === 2 && exp > 86000 && exp <= 86401 && !st.connector.keys[1].expires, JSON.stringify(st.connector.keys.map((k) => k.expires)));
	r = await api(oldKey, '/health');
	const r2 = await api(key, '/health');
	check('both keys work during the overlap', r.status === 200 && r2.status === 200);
	made = await connector('issue-key', { id: cid, immediate: false });
	check('a third key needs one revoked first', made.key?.code === 'mofoline_too_many_keys' || made.key?.errors?.mofoline_too_many_keys, JSON.stringify(made));
	await connector('expire-keys', { id: cid });
	r = await api(oldKey, '/health');
	check('after the overlap the old key is 401 expired_key', r.status === 401 && r.json?.data?.reason === 'expired_key', JSON.stringify(r.json));
	r = await api(key, '/health');
	check('the new key still works', r.status === 200);
	await connector('update', { id: cid, input: { name: 'ERP' } });
	st = await connector('state', { id: cid });
	check('an expired key is dropped on the next save', st.connector.keys.length === 1);
	const before = key;
	key = (await connector('issue-key', { id: cid, immediate: true })).key;
	r = await api(before, '/health');
	st = await connector('state', { id: cid });
	check('replace now: the old key stops at once', r.status === 401 && st.connector.keys.length === 1, JSON.stringify(r.json));
	const spare = (await connector('issue-key', { id: cid, immediate: false })).key;
	st = await connector('state', { id: cid });
	await connector('revoke-key', { id: cid, key_id: spare.split('_')[1] });
	r = await api(spare, '/health');
	check('a revoked key stops at once', r.status === 401, JSON.stringify(r.json));
	r = await api(key, '/health');
	check('the other key is untouched by the revoke', r.status === 200, JSON.stringify(r.json));
	await clearFailures();
}

// --- Call log ---------------------------------------------------------------------------
st = await connector('state', { id: cid });
{
	const all = [...st.ok, ...st.calls];
	const templates = new Set(all.map((c) => c[2]));
	check('calls logged with route templates, no ids', templates.has('/links/by-user/{wp_user_id}') && templates.has('/links/by-line/{line_user_id}') && templates.has('/health') && !all.some((c) => /\d{2,}|U[0-9a-f]{32}/.test(c[2])), [...templates].join(' '));
	check('failed-call list holds only failures', st.calls.length > 0 && st.calls.every((c) => c[3] >= 400), JSON.stringify(st.calls.map((c) => c[3])));
	const reqs = st.ok.map((c) => c[1] + ' ' + c[2]);
	check('successes: one entry per request', st.ok.length > 0 && new Set(reqs).size === reqs.length && st.ok.every((c) => c[3] < 400), JSON.stringify(reqs));
	check('refusals are logged with their code', st.calls.some((c) => c[3] === 403 && c[4] === 'mofoline_scope_denied') && st.calls.some((c) => c[3] === 403 && c[4] === 'mofoline_connector_disabled'));
	check('each entry is [time, method, template, status, code, ms, key hint]', all.every((c) => c.length === 7 && typeof c[0] === 'number' && c[1] === 'GET' && typeof c[5] === 'number' && /^[0-9a-f]{4}$/.test(c[6])), JSON.stringify(st.calls[0]));
	check('401s are not logged against any connector', !st.calls.some((c) => c[3] === 401));
	check('call logs are not autoloaded; last used kept apart from the keys', st.autoload.calls === null && st.autoload.ok === null && Object.keys(st.used).length >= 1 && !('last_used' in st.connector.keys[0]), JSON.stringify(st.used));
}
{
	// A success is written again only after a minute, or when its status changes.
	// Clear the stored success first, so the first call below writes it.
	await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_connector_ok_' + cid, delete: true });
	await api(key, '/health');
	const before = (await connector('state', { id: cid })).ok.find((c) => c[2] === '/health');
	await api(key, '/health');
	await api(key, '/health');
	const after = (await connector('state', { id: cid })).ok.filter((c) => c[2] === '/health');
	check('repeated successes within a minute: still one entry, time unchanged', after.length === 1 && before && after[0][0] === before[0], JSON.stringify([before, after]));

	// Upgrading from the one-by-one log.
	const conv = await connector('old-log', { id: cid });
	const ok = conv.first.ok.map((c) => [c[1] + ' ' + c[2], conv.now - c[0]]);
	check('old log: last success of each request kept', JSON.stringify(ok) === JSON.stringify([['GET /links', 50], ['GET /health', 100]]), JSON.stringify(ok));
	check('old log: failures moved to the failed-call list', conv.first.calls.length === 1 && conv.first.calls[0][3] === 403, JSON.stringify(conv.first.calls));
	check('old log: splitting again changes nothing', JSON.stringify(conv.first) === JSON.stringify(conv.second));
}

// --- Rate limit -------------------------------------------------------------------------
{
	// The real limit is 60 a minute; a slow local server cannot reach that,
	// so the test lowers it through the filter and checks the mechanism.
	await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', value: '5' });
	// A fresh minute, so exactly five calls fit if each is counted once.
	await new Promise((res) => setTimeout(res, (61 - new Date().getSeconds()) * 1000));
	let ok = 0;
	let limited = null;
	for (let i = 0; i < 12 && !limited; i++) {
		const x = await api(key, `/links/by-user/${member}`);
		if (x.status === 429) limited = x;
		else if (x.status === 200) ok++;
	}
	check('over the limit: five calls, then 429 mofoline_rate_limited with Retry-After', limited && ok === 5 && limited.json?.code === 'mofoline_rate_limited' && Number(limited.retryAfter) >= 1 && Number(limited.retryAfter) <= 60, JSON.stringify({ ok, retry: limited?.retryAfter }));
	st = await connector('state', { id: cid });
	check('a rate-limited call is logged with its code', st.calls.some((c) => c[3] === 429 && c[4] === 'mofoline_rate_limited'));
	await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', value: '1000' });
}

// --- Full listing -----------------------------------------------------------------------
{
	const all = [];
	let after = 0;
	let page;
	let first = null;
	for (let i = 0; i < 50; i++) {
		page = await api(key, `/links?after_user_id=${after}&per_page=2`);
		if (page.status !== 200) break;
		if (first === null) first = page.json;
		all.push(...page.json.items);
		after = page.json.next_after_user_id;
		if (!page.json.has_more) break;
	}
	const ids = all.map((x) => x.wp_user_id);
	check('links: pages of items in user id order, ending with has_more false', page.status === 200 && page.json.has_more === false && ids.length >= 2 && ids.every((v, i) => i === 0 || v > ids[i - 1]), JSON.stringify({ s: page.status, n: ids.length }));
	check('links: each item is wp_user_id, line_user_id, linked_at', all.every((x) => Object.keys(x).sort().join(',') === 'line_user_id,linked_at,wp_user_id'), JSON.stringify(all[0]));
	check('links: includes the member, with events_cursor a number', all.some((x) => x.wp_user_id === member && x.line_user_id === memberLine) && Number.isInteger(first.events_cursor), JSON.stringify(first.events_cursor));
	r = await api(key, '/links?per_page=501');
	check('links: per_page over 500 is a 400', r.status === 400, JSON.stringify(r.json?.code));
}

// --- Event log ------------------------------------------------------------------------
{
	const startCursor = (await api(key, '/links?per_page=1')).json.events_cursor;
	const e1 = await user();
	const e1Line = lineId();
	await bind('link', { wp_user_id: e1, line_user_id: e1Line });
	await events({ future: 2 });
	r = await api(key, `/links/events?since_id=${startCursor}`);
	check('events: an entry under 5 seconds old is held back', r.status === 200 && r.json.items.length === 0 && r.json.next_since_id === startCursor, JSON.stringify(r.json));
	await events({ age: 10 });
	r = await api(key, `/links/events?since_id=${startCursor}`);
	const it = r.json?.items?.[0];
	check('events: then handed out with id and the webhook envelope fields', r.status === 200 && r.json.items.length === 1 && Object.keys(it).sort().join(',') === 'api_version,data,event_id,id,occurred_at,site,type' && it.type === 'mofoline.link.created' && JSON.stringify(it.data) === JSON.stringify({ wp_user_id: e1, line_user_id: e1Line }) && it.id > startCursor && r.json.next_since_id === it.id, JSON.stringify(r.json));
	await cron(true);
	const sent = (await hooks({ reset: true })).map((x) => JSON.parse(x.body)).find((x) => x.data?.wp_user_id === e1);
	check('events: same event id as the webhook', sent && sent.event_id === it.event_id, JSON.stringify(sent));
	await bind('delete-user', { wp_user_id: e1 });
	await events({ age: 10 });
	r = await api(key, `/links/events?since_id=${it.id}`);
	check('events: deleting a member records link.removed with account_deleted', r.json?.items?.[0]?.type === 'mofoline.link.removed' && r.json.items[0].data.reason === 'account_deleted', JSON.stringify(r.json));
	r = await api(key, '/links/events');
	check('events: no since_id starts from the oldest kept, never 410', r.status === 200 && r.json.items.length >= 2, JSON.stringify(r.json?.code));
	r = await api(key, `/links/events?since_id=${startCursor}&limit=1`);
	check('events: limit and has_more', r.status === 200 && r.json.items.length === 1 && r.json.has_more === true);
	r = await api(key, '/links/events?since_id=99999999');
	check('events: a cursor past the newest id is 410 mofoline_events_expired', r.status === 410 && r.json?.code === 'mofoline_events_expired', JSON.stringify(r.json));
	await clearFailures();
}

// --- Event log: several at once, and pruning --------------------------------------------
{
	const before = (await events()).rows.length;
	const people = await Promise.all([1, 2, 3, 4, 5, 6].map(() => user()));
	await Promise.all(people.map((p) => bind('link', { wp_user_id: p, line_user_id: lineId() })));
	const rows = (await events()).rows;
	const ids = rows.map((x) => Number(x.id));
	const evIds = new Set(rows.map((x) => x.event_id));
	check('six bindings at once: six entries, ids and event ids all different', rows.length === before + 6 && new Set(ids).size === ids.length && evIds.size === rows.length, JSON.stringify({ before, after: rows.length }));
	// Make all but the newest look 31 days old, then let pruning run.
	await events({ age: 31 * 86400 });
	await events({ prune: true });
	await bind('link', { wp_user_id: await user(), line_user_id: lineId() });
	const after = await events();
	const maxBefore = Math.max(...ids);
	check('entries over 30 days old are removed, the newest kept, pruned point recorded', after.rows.length >= 1 && after.rows.every((x) => Number(x.id) > maxBefore - 1) && after.pruned >= maxBefore - 1, JSON.stringify({ n: after.rows.length, pruned: after.pruned, maxBefore }));
	r = await api(key, '/links/events?since_id=1');
	check('a cursor behind the removed entries is 410', r.status === 410 && r.json?.code === 'mofoline_events_expired', JSON.stringify(r.json));
	await bind('clear-cron');
	await hooks({ reset: true });
}

// --- Webhook: created ------------------------------------------------------------------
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
	check('created: 5 s timeout, no redirects, user agent', h.timeout === 5 && h.redirection === 0 && /^Moksa-Webhook\/1 \(moksa-for-line\/\d+\.\d+\.\d+(-rc\d+)?\)$/.test(h['user-agent']), h['user-agent']);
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
	check('removed: privacy erasure', data.reason === 'privacy_erasure', JSON.stringify(data));
}

// --- Retries --------------------------------------------------------------------------
await hooks({ reset: true, status: 500 });
await connector('ping', { id: cid });
await cron(true);
jobs = await cron();
st = await connector('state', { id: cid });
const f = st.failures[0];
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
	const c3 = (await connector('create', { input: { name: 'Broken', webhook_url: 'https://hooks.example.test/d' } })).id;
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
	const eventsBefore = (await events()).rows.length;
	let out = await H('import', { csv });
	const text = (out.out || []).join('\n');
	check('import dry run: counts', out.exit === 0 && /To link: 2/.test(text) && /Already linked the same way: 1/.test(text) && /Invalid, skipped: 2/.test(text) && /Conflicts, skipped: 1/.test(text), text || JSON.stringify(out));
	r = await api(key, `/links/by-user/${u1}`);
	check('import dry run: nothing written', r.status === 404);
	out = await H('import', { csv, yes: true });
	check('import --yes: read back 2 of 2', out.exit === 0 && out.out.some((l) => /Expected 2, read back 2, mismatched 0/.test(l)), (out.out || []).join(' | '));
	r = await api(key, `/links/by-user/${u1}`);
	check('import: linked, with linked_at set to the import time', r.status === 200 && r.json.line_user_id === l1 && r.json.linked_at !== null);
	r = await api(key, `/links/by-line/${memberLine}`);
	check('import: the site\'s own binding wins over the list', r.json?.wp_user_id === member);
	jobs = await cron();
	check('import sends no events and writes none to the event log', jobs.length === 0 && (await events()).rows.length === eventsBefore, JSON.stringify(jobs.length));

	const dup = await H('import', { csv: `${u3},${l1}\n` });
	check('import: LINE id already bound elsewhere is a conflict', /Conflicts, skipped: 1/.test(dup.out.join('\n')), dup.out.join(' | '));
	const twice = await H('import', { csv: `${u3},${lineId()}\n${u3},${lineId()}\n` });
	check('import: two ids for one account in the source are conflicts', /Conflicts, skipped: 2/.test(twice.out.join('\n')));

	const m1 = await user();
	const ml = lineId();
	await bind('meta', { wp_user_id: m1, key: 'g3_old_line_id', value: ml });
	out = await H('import', { meta_key: 'g3_old_line_id', yes: true });
	r = await api(key, `/links/by-user/${m1}`);
	check('import from meta key', out.exit === 0 && r.json?.line_user_id === ml, out.out.join(' | '));
	out = await H('import', {});
	check('import: needs exactly one source', out.exit === 1);
}

// --- Connector deleted ------------------------------------------------------------------
{
	const before = await connector('state', { id: cid });
	await connector('delete', { id: cid });
	const after = await connector('state', { id: cid });
	check('deleting removes the connector, its keys, last-used times and logs', before.connector !== null && after.connector === null && after.calls.length === 0 && after.failures.length === 0 && Object.keys(after.used).length === 0);
	check('deleting removes both call-log options (successes and failed calls)', before.stored.ok && before.stored.calls && !after.stored.ok && !after.stored.calls && !after.stored.failures, JSON.stringify([before.stored, after.stored]));
	r = await api(key, `/links/by-user/${member}`);
	check('after the last connector is gone the routes are gone too', r.status === 404 && r.json?.code === 'rest_no_route', JSON.stringify(r.json));
}

await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_g3_rate_limit', delete: true });
process.exit(summary() ? 1 : 0);
