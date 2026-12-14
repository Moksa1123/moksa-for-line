// The grouped admin menu and the feature switches, on the local Playground site.
//
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... node tests/menu/menu.mjs
//
// Needs tests/settings-kit/g3-helper.php and tests/menu/helper.php as
// mu-plugins. Checks, with every feature off and with every feature on:
//   - every screen address that ever existed answers 200 for an admin: the
//     screen itself, or (feature off) the "switched off" notice; never a 403
//     or an empty page;
//   - a subscriber gets WordPress's "not allowed" for every one of them;
//   - the sidebar entries, the highlighted entry and the group tabs;
//   - AJAX actions and REST routes of switched-off features are not registered.
// Then the upgrade detection from db_version 1.0.4. Every option it changes
// is put back at the end.
import { Client, BASE, adminLogin, formFields, check, summary } from '../settings-kit/lib.mjs';

const SLUG = 'moksa-for-line';
const CPT = 'edit.php?post_type=moksa-order-notify';
const OLD = ['', '-inbox', '-replies', '-flows', '-flex', '-richmenus', '-imagemaps', '-templates', '-broadcast', '-users', '-notifications', '-payments', '-logs', '-settings', '-connectors'];
const url = (s) => (s === CPT ? '/wp-admin/' + CPT : '/wp-admin/admin.php?page=' + SLUG + s);
const OPTIONS = {
	inbox: 'inbox_enabled', autoreply: 'feature_autoreply', ai: 'ai_enabled', broadcast: 'feature_broadcast', richmenu: 'feature_richmenu',
	ordernotify: 'feature_ordernotify', pay: 'feature_pay', membercard: 'member_card', liff: 'feature_liff', connectors: 'feature_connectors',
};

const admin = await new Client().login(...adminLogin());
const raw = async () => Object.fromEntries((await admin.rest('GET', '/g3/v1/options')).json.map((r) => [r.option_name, r.option_value]));
const saved = await raw();
const set = (name, value) => admin.rest('POST', '/g3/v1/set', value === null ? { name, delete: true } : { name, value });
const setAll = async (on) => { for (const o of Object.values(OPTIONS)) await set('mofoline_' + o, on ? '1' : '0'); };

const sub = await admin.rest('POST', '/g3/v1/user', { login: 'menu-sub', role: 'subscriber' });
const subscriber = await new Client().login('menu-sub', sub.json.password);

// Sidebar entries under LINE: [ [href, text, current] ].
const sidebar = (html) => {
	const m = html.match(/<li[^>]*id="toplevel_page_moksa-for-line"[\s\S]*?<\/ul>/);
	if (!m) return [];
	return [...m[0].matchAll(/<li([^>]*)><a href=['"]([^'"]+)['"][^>]*>([\s\S]*?)<\/a>/g)]
		.slice(1)
		.filter((x) => !/wp-submenu-head/.test(x[1]))
		.map((x) => [x[2].replace(/&amp;/g, '&'), x[3].replace(/<span[\s\S]*<\/span>/, '').replace(/<[^>]+>/g, '').trim(), /current/.test(x[1])]);
};
const tabs = (html) => {
	const m = html.match(/<nav class="nav-tab-wrapper mofoline-group-tabs"[\s\S]*?<\/nav>/);
	return m ? [...m[0].matchAll(/href="([^"]+)"/g)].map((x) => x[1].replace(/&#038;|&amp;/g, '&').replace(/^.*\/wp-admin\//, '')) : [];
};
const OFF = 'This feature is switched off';

const ajax = async (action) => (await admin.form('/wp-admin/admin-ajax.php', [['action', action]])).text.trim();
// Whether a REST route is registered: OPTIONS lists the methods of a known one.
const route = async (path) => {
	const r = await fetch(BASE + '/wp-json' + path, { method: 'OPTIONS' });
	const j = await r.json().catch(() => ({}));
	return Array.isArray(j.methods);
};

const SUFFIX_FEATURE = {
	'-inbox': 'inbox', '-replies': 'autoreply', '-flows': 'autoreply', '-broadcast': 'broadcast', '-richmenus': 'richmenu',
	'-flex': 'content', '-templates': 'content', '-imagemaps': 'content', '-notifications': 'ordernotify', '-payments': 'payments', '-connectors': 'connectors',
};

try {
	const st0 = (await admin.rest('GET', '/g3/v1/menu/state')).json;
	const woo = st0.woo;
	const payRows = st0.rows.payments;

	for (const on of [false, true]) {
		await setAll(on);
		const label = on ? 'all on' : 'all off';
		const expectOn = (s) => {
			const f = SUFFIX_FEATURE[s];
			if (!f) return true;
			if (f === 'content') return on;
			if (f === 'payments') return on ? woo : woo && payRows;
			if (f === 'ordernotify') return on && woo;
			return on;
		};

		const pages = woo ? [...OLD, CPT] : OLD;
		for (const s of pages) {
			const r = await admin.req(url(s));
			const body = r.text;
			const off = body.includes(OFF);
			const ok = r.status === 200 && body.includes('id="wpbody-content"') && !/not allowed to access this page/.test(body);
			const want = s === CPT ? true : expectOn(s);
			check(`${label}: admin ${s || '(overview)'} answers 200`, ok, `status ${r.status}`);
			check(`${label}: admin ${s || '(overview)'} ${want ? 'shows the screen' : 'says the feature is off'}`, off === !want, off ? 'off notice' : 'screen');
			const sr = await subscriber.req(url(s));
			check(`${label}: subscriber refused ${s || '(overview)'}`, sr.status === 403 || /not allowed/.test(sr.text), `status ${sr.status}`);
		}

		const home = (await admin.req(url(''))).text;
		const entries = sidebar(home).map((e) => e[1]);
		const want = on
			? ['Dashboard', 'Inbox', 'Messages', ...(woo ? ['Orders'] : []), 'Settings']
			: ['Dashboard', ...(woo && payRows ? ['Orders'] : []), 'Settings'];
		check(`${label}: sidebar is ${want.join(', ')}`, JSON.stringify(entries) === JSON.stringify(want), JSON.stringify(entries));

		if (on) {
			const flows = (await admin.req(url('-flows'))).text;
			const cur = sidebar(flows).filter((e) => e[2]).map((e) => e[1]);
			check('all on: Messages highlighted on the flows screen', JSON.stringify(cur) === '["Messages"]', JSON.stringify(cur));
			check('all on: messages tabs in order', JSON.stringify(tabs(flows)) === JSON.stringify(['-broadcast', '-replies', '-flows', '-richmenus', '-flex', '-templates', '-imagemaps'].map((x) => 'admin.php?page=' + SLUG + x)), JSON.stringify(tabs(flows)));
			const conn = (await admin.req(url('-connectors'))).text;
			check('all on: connectors screen has the settings tabs', JSON.stringify(tabs(conn)) === JSON.stringify(['-settings', '-connectors', '-logs'].map((x) => 'admin.php?page=' + SLUG + x)), JSON.stringify(tabs(conn)));
			check('all on: Settings highlighted on the connectors screen', JSON.stringify(sidebar(conn).filter((e) => e[2]).map((e) => e[1])) === '["Settings"]');
			const users = (await admin.req(url('-users'))).text;
			check('all on: overview tabs on the LINE users screen', JSON.stringify(tabs(users)) === JSON.stringify(['', '-users'].map((x) => 'admin.php?page=' + SLUG + x)), JSON.stringify(tabs(users)));
			if (woo) {
				const cpt = (await admin.req(url(CPT))).text;
				check('all on: orders tabs on the notification template list', tabs(cpt).includes(CPT), JSON.stringify(tabs(cpt)));
				check('all on: Orders highlighted on the template list', JSON.stringify(sidebar(cpt).filter((e) => e[2]).map((e) => e[1])) === '["Orders"]');
			}
		} else {
			const settings = (await admin.req(url('-settings'))).text;
			check('all off: settings has no connectors tab', JSON.stringify(tabs(settings)) === JSON.stringify(['-settings', '-logs'].map((x) => 'admin.php?page=' + SLUG + x)), JSON.stringify(tabs(settings)));
			check('all off: off notice links to Settings › Features', /page=moksa-for-line-settings&(amp;|#038;)tab=features/.test((await admin.req(url('-flows'))).text));
		}

		const settings = (await admin.req(url('-settings'))).text;
		const settingTabs = [...settings.matchAll(/data-tab="([a-z]+)"/g)].map((x) => x[1]);
		const wantTabs = ['general', 'features', 'messaging', ...(on ? ['ai', 'liff'] : []), ...(woo ? ['woo'] : []), ...(on && woo ? ['pay'] : []), 'advanced'];
		check(`${label}: settings tabs ${wantTabs.join(',')}`, JSON.stringify(settingTabs) === JSON.stringify(wantTabs), JSON.stringify(settingTabs));
		check(`${label}: order notification card ${on && woo ? 'shown' : 'hidden'}`, settings.includes('name="mofoline_woo_notify"') === (on && woo));

		// AJAX: an unregistered action answers "0"; a registered one checks its nonce first ("-1" or a JSON error).
		for (const [action, feature] of [
			['mofoline_rule_save', 'autoreply'], ['mofoline_flow_save', 'autoreply'], ['mofoline_broadcast', 'broadcast'],
			['mofoline_richmenu_save', 'richmenu'], ['mofoline_imagemap_save', 'content'], ['mofoline_inbox_send', 'inbox'],
			['mofoline_liff_create_page', 'liff'], ['mofoline_member_reissue', 'membercard'],
		]) {
			const res = await ajax(action);
			const registered = res !== '0';
			const want = feature === 'membercard' ? on && woo : on;
			check(`${label}: AJAX ${action} ${want ? 'registered' : 'not registered'}`, registered === want, res.slice(0, 60));
		}
		check(`${label}: REST liff/session ${on ? 'exists' : 'absent'}`, (await route('/mofoline/v1/liff/session')) === on);
		check(`${label}: REST imagemap image route always there`, await route('/mofoline/v1/imagemap/999999/240'));
		check(`${label}: REST connector routes ${on ? 'exist' : 'absent'} (connectors: ${st0.connectors})`, (await route('/mofoline/v1/health')) === (on && st0.connectors > 0));
	}

	// --- A form drawn before a feature was switched on ---------------------------
	if (woo) {
		await setAll(false);
		await set('mofoline_woo_notify', '1');
		const drawn = (await admin.req(url('-settings'))).text;
		check('notification switch not drawn while order notifications are off', !drawn.includes('name="mofoline_woo_notify"'));
		await set('mofoline_feature_ordernotify', '1');
		const res = await admin.form('/wp-admin/admin-post.php', formFields(drawn));
		const after = await raw();
		check('saving that older form leaves the undrawn notification switch on', after.mofoline_woo_notify === '1', `status ${res.status}, woo_notify=${after.mofoline_woo_notify}`);

		// Sending and resending refuse while the feature is off, before touching the order.
		await set('mofoline_feature_ordernotify', '0');
		const nonce = ((await admin.req(url(''))).text.match(/var mofoline = {[^;]*?"nonce":"([a-f0-9]+)"/) || [])[1] || '';
		const resend = await admin.form('/wp-admin/admin-ajax.php', [['action', 'mofoline_resend_notification'], ['nonce', nonce], ['order_id', '1'], ['status', 'processing']]);
		check('resend refused while order notifications are off', resend.json?.success === false && /switched off/.test(resend.json?.data?.message || ''), resend.text.slice(0, 120));
		const test = await admin.form('/wp-admin/admin-ajax.php', [['action', 'mofoline_notify_test'], ['nonce', nonce], ['template_id', '1'], ['line_user_id', 'U0']]);
		check('test send refused while order notifications are off', test.json?.success === false && /switched off/.test(test.json?.data?.message || ''), test.text.slice(0, 120));
		await set('mofoline_woo_notify', saved.mofoline_woo_notify ?? null);
	}

	// --- Upgrade detection from db_version 1.0.4 ---------------------------------
	for (const rawDefaults of [false, true]) {
		const r = (await admin.rest('POST', '/g3/v1/menu/upgrade', { raw_defaults: rawDefaults })).json;
		const b = r.before;
		const a = r.after;
		const was = (k, def) => (r.raw_before[k] === null || r.raw_before[k] === '' ? def : r.raw_before[k] === '1');
		const want = {
			inbox: was('inbox_enabled', true) && (b.rows.messages || b.rows.conversations),
			autoreply: b.rows.auto_replies || b.rows.quick_replies || b.rows.flows || (b.raw.greeting_message || '').trim() !== '',
			broadcast: b.messaging,
			richmenu: b.rows.richmenus,
			ordernotify: b.raw.woo_notify === '1' || b.rows.notify_history || b.templates,
			pay: b.raw.pay_enabled === '1' || b.rows.payments,
			membercard: was('member_card', true),
			liff: ['liff_id', 'liff_chat_id', 'liff_pay_id'].some((k) => (b.raw[k] || '') !== ''),
			connectors: b.connectors > 0,
		};
		const tag = rawDefaults ? 'upgrade (inbox/member card never saved)' : 'upgrade';
		check(`${tag}: db_version now 1.0.5`, a.raw.db_version === '1.0.5', a.raw.db_version);
		for (const [f, v] of Object.entries(want)) {
			check(`${tag}: ${f} stored ${v ? 'on' : 'off'}`, a.stored[f] === (v ? '1' : '0'), String(a.stored[f]));
		}
		check(`${tag}: AI left as it was`, a.raw.ai_enabled === b.raw.ai_enabled);
		check(`${tag}: woo_notify and pay_enabled left as they were`, a.raw.woo_notify === b.raw.woo_notify && a.raw.pay_enabled === b.raw.pay_enabled);
		const hidden = Object.entries(want).filter(([f, v]) => !v && ['inbox', 'autoreply', 'broadcast', 'richmenu', 'ordernotify', 'pay', 'liff'].includes(f) && (f !== 'inbox' || was('inbox_enabled', true)) && (f !== 'ordernotify' || b.woo)).map(([f]) => f);
		check(`${tag}: card lists ${hidden.join(',') || '(nothing)'}`, hidden.length ? JSON.stringify(a.hidden?.features) === JSON.stringify(hidden) && a.hidden.state === 'new' : a.hidden === null, JSON.stringify(a.hidden));
		console.log('   detection facts:', JSON.stringify({ rows: b.rows, messaging: b.messaging, templates: b.templates, connectors: b.connectors, raw: r.raw_before }));
	}

	// The card and its two buttons.
	const dash = (await admin.req(url(''))).text;
	const hiddenNow = (await admin.rest('GET', '/g3/v1/menu/state')).json.hidden;
	if (hiddenNow && hiddenNow.features.length) {
		check('card shown on the overview', dash.includes('mofoline-upgraded'));
		const restore = dash.match(/href="([^"]*action=mofoline_features_upgraded[^"]*choice=restore[^"]*)"/);
		check('card has a restore link with a nonce', !!restore && /_wpnonce=/.test(restore[1]));
		const bad = await admin.req('/wp-admin/admin-post.php?action=mofoline_features_upgraded&choice=restore&_wpnonce=bad');
		check('restore with a wrong nonce is refused', bad.status === 403 || /link you followed has expired/.test(bad.text), `status ${bad.status}`);
		const subTry = await subscriber.req(restore[1].replace(/&amp;|&#038;/g, '&').replace(/^.*\/wp-admin\//, '/wp-admin/'));
		check('restore by a subscriber is refused', subTry.status === 403, `status ${subTry.status}`);
		const go = await admin.req(restore[1].replace(/&amp;|&#038;/g, '&').replace(/^.*\/wp-admin\//, '/wp-admin/'));
		const after = (await admin.rest('GET', '/g3/v1/menu/state')).json;
		check('restore redirects to Settings › Features', go.status === 302 && go.location.includes('tab=features'), go.location);
		check('restore switched every listed feature on', hiddenNow.features.every((f) => after.stored[f] === '1'), JSON.stringify(after.stored));
		check('card gone after restore', !(await admin.req(url(''))).text.includes('mofoline-upgraded') && after.hidden.state === 'restored');
	} else {
		console.log('   (this site uses every feature; card not shown)');
	}

	// LINE Pay switched on but never used: no payments yet. The upgrade keeps
	// it on, and checkout still offers it on the next request.
	const up = await admin.rest('POST', '/g3/v1/menu/upgrade', { pay: true });
	if (up.status === 409) {
		console.log('   (payments table has rows; pay-without-payments case skipped)');
	} else {
		const pa = up.json;
		check('pay case: set up with pay_enabled 1 and no payments', pa.before.raw.pay_enabled === '1' && !pa.before.rows.payments, JSON.stringify([pa.before.raw.pay_enabled, pa.before.rows.payments]));
		check('pay case: upgrade stores LINE Pay on', pa.after.stored.pay === '1', String(pa.after.stored.pay));
		check('pay case: LINE Pay not on the switched-off card', !(pa.after.hidden?.features || []).includes('pay'), JSON.stringify(pa.after.hidden));
		const co = (await admin.rest('POST', '/g3/v1/menu/pay-checkout')).json;
		check('pay case: LINE Pay gateway registered and offered at checkout', co.registered && co.available, JSON.stringify(co));
	}
} finally {
	await admin.rest('POST', '/g3/v1/menu/pay-restore');
	// Put back every option this run touched.
	const now = await raw();
	for (const name of new Set([...Object.keys(now), ...Object.keys(saved)])) {
		if (!/^mofoline_(inbox_enabled|member_card|woo_notify|ai_enabled|feature_|features_hidden|db_version)/.test(name)) continue;
		if (!(name in saved)) await set(name, null);
		else if (saved[name] !== now[name]) await set(name, saved[name]);
	}
}

summary();
