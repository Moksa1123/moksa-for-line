// Produces two things for the connector spec review, from the running code:
//   routes.md            every REST route the plugin registers (read from the REST server)
//   webhook-fixtures/    real signed webhook deliveries, raw body and all headers
//
// Local only, same Playground setup as check.mjs. The connector, its secrets
// and the test accounts exist only on the local site and are removed at the end.
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... OUT=<dir> node tests/integration/fixtures.mjs
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { Client, adminLogin } from '../settings-kit/lib.mjs';

const OUT = process.env.OUT;
if (!OUT) {
	console.error('Set OUT to the folder to write into.');
	process.exit(1);
}
const FIX = path.join(OUT, 'webhook-fixtures');
fs.mkdirSync(FIX, { recursive: true });

const admin = await new Client().login(...adminLogin());
const run = Date.now().toString(36);
const H = (p, data) => admin.rest('POST', '/g3/v1/integration/' + p, data).then((r) => r.json);
const lineId = () => 'U' + crypto.randomBytes(16).toString('hex');
const user = async () => (await admin.rest('POST', '/g3/v1/user', { login: `fixture-${run}-${Math.random().toString(36).slice(2, 7)}`, role: 'customer' })).json.id;

await H('bind', { op: 'clear-cron' });
await H('hooks', { reset: true, status: 200 });
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_connectors', delete: true });
// Connectors are a feature that has to be switched on.
await admin.rest('POST', '/g3/v1/set', { name: 'mofoline_feature_connectors', value: '1' });

const made = await H('connector', { op: 'create', input: { name: 'Fixture ERP', webhook_url: 'https://hooks.example.test/erp' } });
const cid = made.id;
const secretA = made.secret_plain;

// --- routes.md -----------------------------------------------------------------------------
const routes = (await admin.rest('GET', '/g3/v1/integration/routes')).json;
const guardName = (g) => (g === 'Mofoline\\Integration\\Gate' ? 'API 金鑰（Gate）' : g);
let md = '# moksa-for-line：實際註冊的 REST 路由\n\n';
md += `由 \`tests/integration/fixtures.mjs\` 從 \`rest_get_server()->get_routes()\` 讀出，不是手打的。產生時間 ${new Date().toISOString()}。\n`;
md += '產生時已建立一個串接對象（沒有串接對象時，/links、/links/events、/health 不會註冊）。\n\n';
md += '| 路由 | 方法 | 權限檢查 | 參數 |\n|---|---|---|---|\n';
for (const r of routes) {
	const args = Object.entries(r.args || {}).map(([n, a]) => {
		const bits = [a.type, a.required ? '必填' : '', a.default !== undefined ? `預設 ${JSON.stringify(a.default)}` : '', a.minimum !== undefined ? `≥${a.minimum}` : '', a.maximum !== undefined ? `≤${a.maximum}` : '', a.enum ? `限 ${a.enum.join('/')}` : ''].filter(Boolean).join('，');
		return `\`${n}\`${bits ? `（${bits}）` : ''}`;
	}).join('<br>');
	md += `| \`${r.route}\` | ${r.methods.join(', ')} | ${guardName(r.guard)} | ${args || '—'} |\n`;
}
fs.writeFileSync(path.join(OUT, 'routes.md'), md);

// --- webhook fixtures --------------------------------------------------------------------------
const madeUsers = [];
async function deliverOne() {
	const uid = await user();
	madeUsers.push(uid);
	await H('hooks', { reset: true, status: 200 });
	await H('bind', { op: 'link', wp_user_id: uid, line_user_id: lineId() });
	await H('cron', { run: true });
	const log = await H('hooks', { reset: true });
	const hit = log.find((h) => h.headers['X-Moksa-Event'] === 'mofoline.link.created');
	return { uid, hit };
}

function save(name, hit, meta) {
	const body = hit.body;
	const headers = {
		'Content-Type': hit.headers['Content-Type'],
		'Content-Length': String(Buffer.byteLength(body, 'utf8')),
		'User-Agent': hit['user-agent'],
		'X-Moksa-Event': hit.headers['X-Moksa-Event'],
		'X-Moksa-Event-Id': hit.headers['X-Moksa-Event-Id'],
		'X-Moksa-Signature': hit.headers['X-Moksa-Signature'],
	};
	const t = Number(/t=(\d+)/.exec(headers['X-Moksa-Signature'])[1]);
	fs.writeFileSync(path.join(FIX, `${name}.body`), body);
	const doc = { name, method: 'POST', url: hit.url, headers, body_file: `${name}.body`, body, timestamp: t, ...meta(t) };
	fs.writeFileSync(path.join(FIX, `${name}.json`), JSON.stringify(doc, null, 2) + '\n');
	return doc;
}

const hmac = (secret, t, body) => crypto.createHmac('sha256', secret).update(t + '.' + body).digest('hex');
const results = [];

// 1. An ordinary delivery: one v1, signed with the current secret.
{
	const { hit } = await deliverOne();
	results.push(save('01-normal', hit, (t) => ({ verify_at: t + 5, secrets: { current: secretA }, try_secret: 'current', expect: 'accept', note: '一般投遞，只有一個 v1，用現在的密鑰簽。' })));
}

// 2. After a normal secret replacement: two v1, new first, old second. A
//    receiver that still holds only the old secret must accept it.
let secretB;
{
	secretB = (await H('connector', { op: 'rotate', id: cid, immediate: false })).secret;
	const { hit } = await deliverOne();
	results.push(save('02-rotation-old-secret', hit, (t) => ({ verify_at: t + 5, secrets: { new: secretB, old: secretA }, try_secret: 'old', expect: 'accept', note: '一般換密鑰後的重疊期：有兩個 v1（新密鑰在前、舊密鑰在後）。收方還沒換、只有舊密鑰，也要通過。' })));
}

// 3. A delivery received too late: same real signature, checked 400 seconds
//    after it was signed, beyond the 300-second window.
{
	const { hit } = await deliverOne();
	results.push(save('03-expired-timestamp', hit, (t) => ({ verify_at: t + 400, secrets: { new: secretB, old: secretA }, try_secret: 'new', expect: 'reject', note: '簽章本身正確，但用 verify_at（簽章後 400 秒）當現在時間來驗：超過 300 秒，要拒收。' })));
}

// 4. The first delivery with one character of the body changed.
{
	const src = results[0];
	const i = src.body.indexOf('"type"');
	const tampered = src.body.slice(0, i + 1) + 'T' + src.body.slice(i + 2);
	fs.writeFileSync(path.join(FIX, '04-tampered-body.body'), tampered);
	const doc = { ...src, name: '04-tampered-body', body_file: '04-tampered-body.body', body: tampered, headers: { ...src.headers, 'Content-Length': String(Buffer.byteLength(tampered, 'utf8')) }, expect: 'reject', note: '01 的內文改一個字（"type" 的 t 改成 T），標頭不變：要拒收。' };
	fs.writeFileSync(path.join(FIX, '04-tampered-body.json'), JSON.stringify(doc, null, 2) + '\n');
	results.push(doc);
}

// Self-check with the spec's rules, so the files are known to be right.
const report = results.map((d) => {
	const parts = d.headers['X-Moksa-Signature'].split(',');
	const t = Number(parts[0].slice(2));
	const sigs = parts.filter((p) => p.startsWith('v1=')).map((p) => p.slice(3));
	const secret = d.secrets[d.try_secret];
	const fresh = Math.abs(d.verify_at - t) <= 300;
	const match = sigs.includes(hmac(secret, t, d.body));
	const got = fresh && match ? 'accept' : 'reject';
	return { name: d.name, v1_count: sigs.length, fresh, match, expect: d.expect, got, ok: got === d.expect };
});
fs.writeFileSync(path.join(FIX, 'selfcheck.json'), JSON.stringify(report, null, 2) + '\n');

await H('connector', { op: 'delete', id: cid });
for (const uid of madeUsers) {
	await H('bind', { op: 'delete-user', wp_user_id: uid });
}
console.log(JSON.stringify({ routes: routes.length, fixtures: report }, null, 1));
process.exit(report.every((r) => r.ok) ? 0 : 1);
