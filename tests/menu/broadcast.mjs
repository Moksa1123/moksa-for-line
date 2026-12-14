// Fresh Playground: saving Messaging API credentials through the settings
// REST page turns broadcast on once; a switch the owner saved off stays off.
//
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/menu/broadcast.mjs
// Needs tests/settings-kit/g3-helper.php as a mu-plugin.
import { Client, adminLogin } from '../settings-kit/lib.mjs';

const NS = '/mofoline/v1/settings/main';
const a = await new Client().login(...adminLogin());
await a.req('/wp-admin/admin.php?page=moksa-for-line-settings');
const raw = async (n) => (await a.rest('GET', '/g3/v1/options')).json.find((r) => r.option_name === n)?.option_value ?? null;
const set = (name, value) => a.rest('POST', '/g3/v1/set', value === null ? { name, delete: true } : { name, value });
const save = async (changes) => {
	const g = await a.rest('GET', NS);
	const base = {};
	for (const id of Object.keys(changes)) base[id] = g.json.fields[id].base;
	return a.rest('POST', NS, { changes, base });
};
const clear = { action: 'clear' };
let fails = 0;
const ok = (label, cond, info = '') => { console.log((cond ? 'PASS ' : 'FAIL ') + label + (info ? ' — ' + info : '')); if (!cond) fails++; };

const keep = {};
for (const n of ['mofoline_feature_broadcast', 'mofoline_messaging_channel_id', 'mofoline_messaging_secret', 'mofoline_token_mode']) keep[n] = await raw(n);

try {
	await set('mofoline_feature_broadcast', null);
	ok('start: broadcast never saved', null === (await raw('mofoline_feature_broadcast')));

	let r = await save({ mofoline_messaging_channel_id: '1655000002' });
	ok('channel id alone saved', r.status === 200, String(r.status));
	ok('channel id alone: broadcast still unset', null === (await raw('mofoline_feature_broadcast')), String(await raw('mofoline_feature_broadcast')));

	r = await save({ mofoline_messaging_secret: { action: 'replace', value: 'g3-msg-secret-2222' } });
	ok('secret saved', r.status === 200, String(r.status) + ' ' + r.text.slice(0, 120));
	ok('credentials complete: broadcast on', '1' === String(await raw('mofoline_feature_broadcast')), String(await raw('mofoline_feature_broadcast')));
	const menu = (await a.req('/wp-admin/admin.php?page=moksa-for-line')).text;
	ok('broadcast screen in the menu', /page=moksa-for-line-broadcast/.test(menu));

	r = await save({ mofoline_feature_broadcast: false });
	ok('owner switches broadcast off', r.status === 200 && ['', '0'].includes(String(await raw('mofoline_feature_broadcast'))), String(await raw('mofoline_feature_broadcast')));
	r = await save({ mofoline_messaging_secret: { action: 'replace', value: 'g3-msg-secret-3333' } });
	ok('new secret: broadcast stays off', ['', '0'].includes(String(await raw('mofoline_feature_broadcast'))), String(await raw('mofoline_feature_broadcast')));
} finally {
	for (const [n, v] of Object.entries(keep)) await set(n, v);
}
console.log(fails ? `${fails} failed` : 'all passed');
process.exit(fails ? 1 : 0);
