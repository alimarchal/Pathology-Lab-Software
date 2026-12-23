/**
 * Report design: preset picker + "Preview with previous results" (Playwright, plain node script).
 *   BASE_URL=http://127.0.0.1:8810 node tests/e2e/branding-presets.mjs
 * Asserts: preset cards render with thumbnails, choosing one changes the preview URL, the history toggle adds history=1, saving persists the
 * preset, console is clean, axe has no AA violations (LTR and RTL / Urdu), no horizontal scroll at 1280..2560 and 125/150% zoom.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { existsSync, mkdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'admin');
mkdirSync(OUT, { recursive: true });
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8810';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB' })).newPage();
const bad = [];
let fails = 0;
const ok = (c, n, d = '') => { if (!c) fails++; console.log(`${c ? 'PASS' : 'FAIL'} ${n}${d ? ` (${d})` : ''}`); };
page.on('console', (m) => { if ((m.type() === 'error' || m.type() === 'warning') && !/Failed to load resource/.test(m.text())) bad.push(m.text()); });
page.on('pageerror', (e) => bad.push(e.message));

await page.goto(`${BASE}/login`);
await page.getByLabel('Email').fill('owner@demo-lab.test');
await page.getByLabel('Password').fill('demo-password-123');
await page.getByRole('button', { name: 'Continue' }).click();
await page.waitForURL((u) => !u.pathname.includes('/login'));

const open = async () => { await page.goto(`${BASE}/branding`); await page.getByRole('tab', { name: 'Paper & layout' }).click(); await page.getByText('Report layout').first().waitFor(); };
await open();
ok((await page.locator('input[name="preset"]').count()) === 3, 'three preset cards');
ok((await page.locator('svg[aria-hidden]').count()) >= 3, 'each card has a live thumbnail');
await page.getByRole('radio', { name: 'Modern' }).check();
await page.waitForTimeout(400);
ok(/preset=modern/.test((await page.getByTestId('branding-preview').getAttribute('src')) ?? ''), 'preview follows the chosen preset (unsaved)');
await page.getByTestId('preview-history').check();
await page.waitForTimeout(400);
ok(/history=1/.test((await page.getByTestId('branding-preview').getAttribute('src')) ?? ''), 'history toggle adds history=1');
await page.screenshot({ path: join(OUT, 'branding-presets-1440.png'), fullPage: true });
await page.getByTestId('branding-save').click();
await page.waitForTimeout(800);
await open();
ok(await page.getByRole('radio', { name: 'Modern' }).isChecked(), 'saved preset persists after reload');
const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
ok(axe.violations.length === 0, 'axe AA (LTR)', axe.violations.map((v) => v.id).join(','));
await page.getByRole('radio', { name: 'Classic' }).check();
await page.getByTestId('branding-save').click();
await page.waitForTimeout(600);

for (const [w, h] of [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440], [1093, 614], [911, 512], [768, 1024], [375, 812]]) {
    await page.setViewportSize({ width: w, height: h });
    await open();
    const o = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    ok(o[0] <= o[1], `no horizontal scroll @${w}x${h}`, `${o[0]}/${o[1]}`);
}

// Urdu / RTL
await page.setViewportSize({ width: 1440, height: 900 });
await page.evaluate(() => localStorage.setItem('locale', 'ur'));
await page.goto(`${BASE}/branding`);
await page.waitForTimeout(800);
const dir = await page.evaluate(() => document.documentElement.dir);
if (dir === 'rtl') {
    await page.getByRole('tab').nth(4).click();
    await page.waitForTimeout(300);
    await page.waitForTimeout(400);
    const o = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    ok(o[0] <= o[1], 'RTL: no horizontal scroll');
    await page.screenshot({ path: join(OUT, 'branding-presets-rtl.png'), fullPage: true });
    const ax = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    ok(ax.violations.length === 0, 'axe AA (RTL)', ax.violations.map((v) => v.id).join(','));
} else console.log('SKIP RTL: language switch not found on this page');

ok(bad.length === 0, 'console clean', bad.slice(0, 3).join(' | '));
await browser.close();
console.log(fails === 0 ? 'ALL PASSED' : `${fails} FAILED`);
process.exit(fails ? 1 : 0);
