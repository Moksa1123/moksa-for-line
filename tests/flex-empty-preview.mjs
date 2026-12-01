// Regression check: the Flex editor's preview with a blank editor.
//
// A blank editor is a template not written yet. The preview must show the
// "paste the JSON" hint, not a JSON parse error ("Unexpected end of JSON
// input"), and must still show an error for JSON that does not parse.
//
// Runs in a real browser against a site with this plugin active. It only
// types into the editor and never saves, so it changes nothing on the site.
//
//   MOFOLINE_G3_USER=... MOFOLINE_G3_PASS=... \
//     PLAYWRIGHT=path/to/playwright-core node tests/flex-empty-preview.mjs [base]
//
// The login comes from the environment, never from this repository.
// PLAYWRIGHT defaults to the copy in mowp/mowp/node_modules.

import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pw = require(process.env.PLAYWRIGHT || path.resolve(here, '../../mowp/mowp/node_modules/playwright-core'));

const [base = 'http://127.0.0.1:9400'] = process.argv.slice(2);
const user = process.env.MOFOLINE_G3_USER;
const pass = process.env.MOFOLINE_G3_PASS;
if (!user || !pass) {
	throw new Error('Set MOFOLINE_G3_USER and MOFOLINE_G3_PASS to the test site\'s admin login.');
}
let failed = 0;
const check = (name, ok, detail = '') => {
	if (!ok) failed++;
	console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ' — ' + detail : ''}`);
};

const browser = await pw.chromium.launch();
try {
	const page = await browser.newPage();
	await page.goto(base + '/wp-login.php');
	await page.fill('#user_login', user);
	await page.fill('#user_pass', pass);
	await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);

	await page.goto(base + '/wp-admin/admin.php?page=moksa-for-line-flex');
	const preview = page.locator('[data-moksa-flex-preview]');
	await page.locator('[data-moksa-flex-json]').waitFor({ state: 'attached' });
	// The JSON box is behind the visual editor by default; set it the way the
	// editor does and let the preview react to the input event.
	const type = (value) => page.evaluate((v) => {
		const el = document.querySelector('[data-moksa-flex-json]');
		el.value = v;
		el.dispatchEvent(new Event('input', { bubbles: true }));
	}, value);

	// Freshly opened screen with nothing loaded yet.
	const opened = await preview.innerText();
	check('screen opens without a parse error', !/Unexpected end of JSON/i.test(opened), opened.trim().slice(0, 80));

	await type('');
	await page.waitForTimeout(700);
	const blank = await preview.innerText();
	check('blank editor shows the hint', (await preview.locator('.moksa-flex-preview__empty').count()) === 1 && blank.trim() !== '', blank.trim());
	check('blank editor shows no parse error', (await preview.locator('.moksa-flex-preview__error').count()) === 0 && !/Unexpected end of JSON/i.test(blank));

	await type('   \n  ');
	await page.waitForTimeout(700);
	check('whitespace-only editor counts as blank', (await preview.locator('.moksa-flex-preview__empty').count()) === 1);

	await type('{"type":');
	await page.waitForTimeout(700);
	check('broken JSON still shows an error', (await preview.locator('.moksa-flex-preview__error').count()) === 1);

	await type('{"type":"bubble","body":{"type":"box","layout":"vertical","contents":[{"type":"text","text":"Hello"}]}}');
	await page.waitForTimeout(700);
	check('valid JSON draws the card', (await preview.innerText()).includes('Hello') && (await preview.locator('.moksa-flex-preview__error, .moksa-flex-preview__empty').count()) === 0);
} finally {
	await browser.close();
}

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exitCode = failed ? 1 : 0;
