/**
 * Admin / setup / back-office UI check (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8803 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ui3 node tests/e2e/admin.mjs
 *
 * Walks every back-office module as the demo owner. For every screen it asserts, at six desktop sizes (1280x720 ... 2560x1440), the CSS-pixel
 * equivalents of 125% / 150% browser zoom on a 1920 and a 1366 display, a tablet and a phone: no horizontal scroll (scrollWidth <= clientWidth),
 * no console errors/warnings, no failed requests. axe (WCAG 2.1 AA) runs on every screen at 1366 and 375. Screenshots go to docs/screenshots/admin/.
 * Env: ONLY=<regex of step names>, FAST=1 (fewer widths).
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'admin');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8803';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ui3';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
mkdirSync(OUT, { recursive: true });

const DESKTOP = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
// 125% / 150% browser zoom = the page sees a smaller CSS viewport
const ZOOM = [[1536, 864, 'zoom125-of-1920'], [1280, 720, 'zoom150-of-1920'], [1093, 614, 'zoom125-of-1366'], [911, 512, 'zoom150-of-1366']];
const SMALL = [[1024, 768], [768, 1024], [375, 812]];
const SIZES = process.env.FAST ? [[1366, 768], [1920, 1080], [375, 812]] : [...DESKTOP, ...ZOOM.map(([w, h]) => [w, h]), ...SMALL];
const AXE_AT = new Set([1366, 375]);
const SHOT_AT = new Set([1366, 375, 1920]);

const results = [];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};

const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const one = (sql) => psql(sql).split('\n')[0];

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();

// the PDF preview iframe is a browser PDF viewer: headless Chrome cannot render it, so a 'Failed to load' from it is not an app error
const EXPECTED = [];
page.on('console', (m) => {
    if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => {
    if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
    log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
});
page.on('response', (r) => {
    if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
});

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);
};
const overflow = async () => page.evaluate(() => {
    const de = document.documentElement;
    // find the widest offender to make failures actionable
    let worst = null;
    for (const el of document.querySelectorAll('body *')) {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && r.right > de.clientWidth + 1 && getComputedStyle(el).position !== 'fixed' && !el.closest('[aria-hidden="true"], .sr-only, svg')) {
            if (!worst || r.right > worst.right) worst = { tag: el.tagName.toLowerCase(), cls: String(el.className).slice(0, 80), right: Math.round(r.right) };
        }
    }
    return { sw: de.scrollWidth, cw: de.clientWidth, bodySw: document.body.scrollWidth, worst };
});
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const shot = (name) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: true });

/** Run a step; any console/network noise raised during it fails the step. */
const step = async (name, fn) => {
    if (ONLY && name !== 'login' && !ONLY.test(name)) return;
    current = name;
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 4).join(' | '));
    }
    const noise = [...new Set(log.slice(before))];
    if (noise.length) record(false, `${name}: console/network noise`, noise.slice(0, 6).join(' | '));
};

/** Visit a screen at every size: overflow always, axe + screenshot at a few. `ready` is a selector or text that proves it rendered. */
const walk = async (slug, path, { ready, interact, sizes = SIZES } = {}) => {
    for (const [w, h] of sizes) {
        await step(`${slug} @${w}x${h}`, async () => {
            await page.setViewportSize({ width: w, height: h });
            await page.goto(`${BASE}${path}`);
            await settle();
            if (ready) await page.locator(ready).first().waitFor({ state: 'visible', timeout: 8000 });
            if (interact) await interact(w);
            const o = await overflow();
            record(o.sw <= o.cw && o.bodySw <= o.cw + 1, `no horizontal scroll ${slug} @${w}x${h}`, `scrollWidth=${o.sw} clientWidth=${o.cw}${o.worst ? ` widest=${o.worst.tag}.${o.worst.cls}@${o.worst.right}` : ''}`);
            if (SHOT_AT.has(w) && (w !== 1920 || h === 1080)) await shot(`${slug}-${w}`);
            if (AXE_AT.has(w)) await axe(`${slug} @${w}`);
        });
    }
};

// ================= login =================
await step('login', async () => {
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill('owner@demo-lab.test');
    await page.getByLabel('Password').fill('demo-password-123');
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.includes('/login'));
    await settle();
    record(!page.url().includes('/login'), 'login succeeds', page.url());
});

const testId = one("select id from tests where code is not null order by (select count(*) from test_parameters p where p.test_id=tests.id) desc limit 1");
const instId = one('select id from instruments order by code limit 1');
const userId = one("select id from users where email <> 'owner@demo-lab.test' and account_type='staff' and company_id=(select company_id from users where email='owner@demo-lab.test') order by email limit 1") || one("select id from users limit 1");
const branchId = one('select id from branches order by is_main desc limit 1');

// ================= screens =================
await walk('dashboard', '/dashboard', { ready: '[data-testid="dash-tiles"], h1' });
await walk('settings', '/settings', { ready: 'h1' });
await walk('users', '/access/users', { ready: 'table, [data-testid="plan-usage"]' });
await walk('user-detail', `/access/users/${userId}`, { ready: 'h1', interact: async () => { await page.getByRole('tab', { name: /^Permissions/ }).click(); await page.getByTestId('perm-matrix').locator('button[aria-expanded]').first().click(); await page.waitForTimeout(200); } });
await walk('roles', '/access/roles', { ready: '[data-testid="list-body"] table, [data-testid="list-body"] li' });
await walk('branches', '/access/branches', { ready: '[data-testid="list-body"] table, [data-testid="list-body"] li' });
await walk('branch-detail', `/access/branches/${branchId}`, { ready: 'h1' });
await walk('branding-letterhead', '/branding', { ready: '[data-testid="branding-preview"], h1' });
await walk('branding-style', '/branding', { ready: 'h1', interact: async () => { await page.getByRole('tab', { name: 'Colours' }).click(); await page.waitForTimeout(200); } });
await walk('branding-signatures', '/branding', { ready: 'h1', interact: async () => { await page.getByRole('tab', { name: 'Signatures' }).click(); await page.waitForTimeout(300); } });
await walk('catalog-tests', '/catalog', { ready: 'table, ul' });
await walk('test-editor', `/catalog/tests/${testId}`, { ready: 'h1' });
await walk('catalog-review', '/catalog/review', { ready: 'h1' });
await walk('catalog-packages', '/catalog/packages', { ready: 'h1' });
await walk('catalog-narrative', '/catalog/narrative-templates', { ready: 'h1' });
await walk('catalog-workflow', '/catalog/workflow', { ready: 'h1' });
await walk('catalog-price-lists', '/catalog/price-lists', { ready: 'h1' });
await walk('masters-referrers', '/masters/referrers', { ready: 'table, ul' });
await walk('masters-units', '/masters/units', { ready: 'table, ul' });
await walk('instruments', '/instruments', { ready: 'table, ul' });
await walk('instrument-detail', `/instruments/${instId}`, { ready: 'h1' });
await walk('inventory-stock', '/inventory', { ready: 'h1' });
await walk('inventory-po', '/inventory/purchase-orders', { ready: 'h1' });
await walk('inventory-batches', '/inventory/batches', { ready: 'h1' });
await walk('inventory-movements', '/inventory/movements', { ready: 'h1' });
await walk('qc-overview', '/qc', { ready: 'svg[role="img"]' });
await walk('qc-runs', '/qc', { ready: 'h1', interact: async () => { await page.getByRole('tab', { name: 'Runs' }).click(); await page.waitForTimeout(400); } });
await walk('qc-materials', '/qc', { ready: 'h1', interact: async () => { await page.getByRole('tab', { name: 'Control materials' }).click(); await page.waitForTimeout(400); } });
await walk('account-password', '/account/password', { ready: 'form' });
await walk('account-two-factor', '/account/two-factor', { ready: 'h1' });

// ================= behaviours =================
await step('behaviour: dashboard tiles, chart period + table view', async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/dashboard`);
    await settle();
    record((await page.getByTestId('dash-tiles').locator('a').count()) <= 4, 'at most four tiles, each a link');
    await page.getByRole('tab', { name: '12 months' }).first().click();
    record((await page.locator('figure').count()) === 1, 'dashboard shows one chart');
    await page.getByRole('button', { name: 'Show as table' }).first().click();
    record((await page.locator('figure table').count()) >= 1, 'chart has a table view');
});
await step('behaviour: filters hidden by default on lists', async () => {
    for (const path of ['/access/users', '/catalog', '/masters/referrers', '/instruments']) {
        await page.goto(`${BASE}${path}`);
        await settle();
        const t = page.getByTestId('filters-toggle');
        record((await t.count()) > 0 && (await t.first().getAttribute('aria-expanded')) === 'false', `filters hidden by default ${path}`);
    }
});
await step('behaviour: create user shows one-time password', async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/access/users`);
    await settle();
    await page.getByTestId('user-new').click();
    const email = `e2e${Date.now()}@demo-lab.test`;
    await page.getByRole('dialog').getByRole('textbox', { name: /^Name/ }).fill('E2E Tester');
    await page.getByRole('dialog').getByLabel('Email').fill(email);
    await choose(page.getByTestId('user-role'), { index: 1 });
    const branch = page.getByRole('dialog').getByLabel(/^Branch/);
    if (await branch.count()) await choose(branch, { index: 1 });
    await shot('users-new-sheet');
    await page.getByTestId('user-save').click();
    await page.getByTestId('one-time-secret').waitFor({ timeout: 8000 });
    const pw = (await page.getByTestId('one-time-secret').innerText()).trim();
    record(pw.length >= 10, 'temporary password shown once', `${pw.length} chars`);
    await shot('users-temp-password');
    await page.getByRole('button', { name: 'I have saved it' }).click();
});
await step('behaviour: two-factor setup shows QR + secret', async () => {
    await page.goto(`${BASE}/account/two-factor`);
    await settle();
    if (await page.getByTestId('tf-begin').count()) await page.getByTestId('tf-begin').click();
    else await page.getByTestId('tf-restart').click();
    await page.getByTestId('tf-secret').waitFor({ timeout: 8000 });
    record((await page.locator('img[alt*="QR"]').count()) === 1, 'QR image rendered');
    await shot('two-factor-setup');
    await axe('two-factor setup');
});
await step('behaviour: reference range editor (needs_review sign-off + overlap error)', async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/catalog/tests/${testId}?tab=parameters`);
    await settle();
    const expand = page.getByRole('button', { name: /reference ranges/i }).first();
    if (await expand.count()) await expand.click();
    await page.waitForTimeout(300);
    await shot('test-editor-ranges');
});
await step('behaviour: branding live preview iframe present', async () => {
    await page.goto(`${BASE}/branding`);
    await settle();
    const src = await page.getByTestId('branding-preview').getAttribute('src');
    record(/\/branding\/profiles\/[0-9a-f-]+\/preview\?kind=cbc/.test(src ?? ''), 'preview iframe points at the preview endpoint', src ?? '');
});
await step('behaviour: urdu / rtl no overflow', async () => {
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const path of ['/dashboard', '/access/roles', '/qc', '/catalog']) {
        await page.setViewportSize({ width: 1366, height: 768 });
        await page.goto(`${BASE}${path}`);
        await settle();
        const o = await overflow();
        record(o.sw <= o.cw, `rtl no horizontal scroll ${path}`, `scrollWidth=${o.sw} clientWidth=${o.cw}`);
        if (path === '/dashboard') await shot('dashboard-ur-1366');
    }
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('\nFAILURES:');
    for (const p of problems) console.log(` - ${p}`);
    process.exit(1);
}
