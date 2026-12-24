/**
 * Left menu check (Playwright, plain node script): open/close by mouse and keyboard, memory, icon rail with fly-outs, drawer.
 *   BASE_URL=http://127.0.0.1:8841 node tests/e2e/menu.mjs
 * Needs a server on a DB seeded with DemoSeeder. Personal settings are answered here, so nothing is saved for the demo login. Exit code 1 on a failure.
 */
import { chromium } from 'playwright';
import { existsSync } from 'node:fs';

const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8841';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const browser = await chromium.launch(CHROME ? { executablePath: CHROME, args: ['--no-sandbox'] } : { channel: 'chrome' });
let failed = 0;
const record = (ok, name) => {
    if (!ok) failed += 1;
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}`);
};
const settle = async (p) => {
    await p.waitForLoadState('networkidle').catch(() => undefined);
    await p.waitForTimeout(350);
};

async function open(width, height, locale) {
    const ctx = await browser.newContext({ viewport: { width, height }, ignoreHTTPSErrors: true });
    await ctx.addInitScript((l) => localStorage.setItem('locale', l), locale);
    await ctx.route('**/account/preferences', (r) => r.fulfill({ json: { data: { locale: null, theme: null, sidebar: {}, saved_views: [] } } }));
    const p = await ctx.newPage();
    p.on('pageerror', (e) => record(false, `no script error (${e.message})`));
    await p.goto(`${BASE}/login`);
    await settle(p);
    await p.locator('input[type=email], input[name=email]').first().fill('owner@demo-lab.test');
    await p.locator('input[type=password]').first().fill('demo-password-123');
    await p.locator('button[type=submit]').first().click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.goto(`${BASE}/samples`);
    await settle(p);
    return p;
}

const toggle = (p, group) => p.locator(`[data-testid=sidebar] button[data-nav-toggle="${group}"]`);
const expanded = async (p, group) => (await toggle(p, group).getAttribute('aria-expanded')) === 'true';
const link = (root, key) => root.locator(`a[data-nav-key="${key}"]`);

for (const locale of ['en', 'ur']) {
    const p = await open(1440, 900, locale);
    const side = p.getByTestId('sidebar');

    // groups
    record(await expanded(p, 'lab') && !(await expanded(p, 'money')), `${locale}: the group of the current page is open`);
    record(await side.locator('a[aria-current=page]').count() === 1, `${locale}: one entry is highlighted`);
    await toggle(p, 'money').focus();
    await p.keyboard.press('Enter');
    await p.waitForTimeout(300);
    record(await expanded(p, 'money') && await link(side, 'billing').isVisible(), `${locale}: Enter opens a group`);
    await p.reload();
    await settle(p);
    record(await expanded(p, 'money'), `${locale}: an open group is remembered`);
    await toggle(p, 'money').click();
    await p.waitForTimeout(300);
    record(!(await expanded(p, 'money')) && !(await link(side, 'billing').isVisible()), `${locale}: a click closes it`);

    // settings screen without an entry of its own
    await p.goto(`${BASE}/masters`);
    await settle(p);
    record(await side.locator('a[aria-current=page]').getAttribute('data-nav-key') === 'settings', `${locale}: Masters belongs to All settings`);

    // icon rail
    await p.getByTestId('sidebar-trigger').click();
    await p.waitForTimeout(400);
    await p.reload();
    await settle(p);
    record(await side.getAttribute('data-state') === 'collapsed', `${locale}: the icon rail is remembered`);
    await side.locator('button[data-nav-group=front_desk]').focus();
    await p.keyboard.press('Enter');
    const flyout = p.getByTestId('nav-flyout');
    record(await link(flyout, 'patients').isVisible(), `${locale}: an icon opens its fly-out`);
    await p.keyboard.press('Escape');
    record(await flyout.count() === 0 && await p.evaluate(() => document.activeElement?.getAttribute('data-nav-group')) === 'front_desk', `${locale}: Escape closes it and returns the focus`);
    await p.context().close();

    // drawer
    for (const [width, height] of [[390, 844], [820, 1180]]) {
        const m = await open(width, height, locale);
        const drawer = m.getByRole('dialog');
        const show = async () => {
            await m.getByTestId('sidebar-trigger').click();
            await m.waitForTimeout(400);
        };
        await show();
        record(await m.evaluate(() => document.body.style.overflow === 'hidden' && document.getElementById('app').hasAttribute('inert')), `${locale} ${width}: the drawer locks the page behind it`);
        await m.keyboard.press('Escape');
        record(await drawer.count() === 0, `${locale} ${width}: Escape closes the drawer`);
        await show();
        await m.mouse.click(locale === 'ur' ? 20 : width - 20, 500);
        record(await drawer.count() === 0, `${locale} ${width}: the backdrop closes the drawer`);
        await show();
        await link(drawer, 'results').click();
        await m.waitForURL('**/worklist');
        await settle(m);
        record(await drawer.count() === 0, `${locale} ${width}: choosing a page closes the drawer`);
        await m.context().close();
    }
}
await browser.close();
console.log(failed === 0 ? 'All menu checks passed' : `${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
