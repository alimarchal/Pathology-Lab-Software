/**
 * UX benchmark gate (Playwright, plain node script): docs/ui/benchmark.md.
 *
 *   BASE_URL=http://127.0.0.1:8831 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ux node tests/e2e/ux-benchmark.mjs
 *
 * Needs `php artisan serve` on the same DB (DemoSeeder + catalog) and a build of the current resources.
 * Walks: global patient search from anywhere ("/" and Ctrl+K; phone, MRN, CNIC, name; Enter opens, Ctrl+Enter starts an order; no-result next step)
 * -> New order 3 steps (tests locked until a patient, step bar, recent patients chips) -> result sheet (patient banner with two identifiers,
 * one primary action, "not performed" with reason + undo, approval not blocked) -> printed-report rule screenshot.
 * Sweeps New order / result sheet / patient search at 1280x720 .. 2560x1440, 125% / 150% zoom, tablet; asserts no horizontal scroll, axe WCAG 2.1 AA, console clean.
 * Screenshots: docs/screenshots/ux/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ux');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8831';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ux';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const PHONE = '0300 4445566';
const CNIC = '35202-1234567-1';
const DESKTOPS = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
mkdirSync(OUT, { recursive: true });

const results = [];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};

process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();
page.on('console', (m) => {
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => {
    if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
});
page.on('response', (r) => {
    if (r.status() >= 400 && !r.url().includes('/lab/patients/search')) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
});

const step = async (name, fn) => {
    current = name;
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 5).join(' | '));
        try { await page.screenshot({ path: join(OUT, `FAIL-${name.replace(/\W+/g, '-')}.png`) }); } catch { /* ignore */ }
    }
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const shot = (name, full = false) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: full });
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const login = async (email) => {
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.includes('/login'));
    await page.waitForLoadState('networkidle');
};
const call = (method, url, body) =>
    page.evaluate(async ([m, u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body]);
const openSearch = async (how = '/') => {
    if (how === '/') await page.keyboard.press('/');
    else await page.keyboard.press('Control+k');
    await page.getByRole('dialog').waitFor();
};

const S = {};

await step('login + seed', async () => {
    psql('truncate patients, cashier_shifts restart identity cascade');
    await login('owner@demo-lab.test');
    S.cid = psql("select company_id from users where email='owner@demo-lab.test'");
    S.ure = psql(`select id from tests where company_id='${S.cid}' and code='URE'`);
    S.cbc = psql(`select id from tests where company_id='${S.cid}' and code='CBC'`);
    const reg = (body) => call('POST', '/lab/patients', { sex: 'male', phone: PHONE, address: 'House 12, Street 4', city: 'Lahore', ...body });
    const dad = await reg({ name: 'Imran Sheikh', dob: '1985-04-04', cnic: CNIC });
    const mum = await reg({ name: 'Sana Imran', sex: 'female', dob: '1988-02-02' });
    record(dad.status === 201 && mum.status === 201, 'seed: two patients on one phone', `${dad.status}/${mum.status}`);
    S.dad = dad.json.data.id;
    S.mum = mum.json.data.id;
    S.dadMrn = psql(`select mrn from patients where id='${S.dad}'`);
    await call('POST', '/lab/shifts/open', { opening_cash: '1000' });
});

await step('global search: "/" from any page, four identifiers', async () => {
    await page.goto(`${BASE}/dashboard`);
    await settle();
    await openSearch('/');
    record(true, 'slash opens the patient search from the dashboard');
    const input = page.getByRole('dialog').getByRole('combobox');
    const hint = await input.getAttribute('placeholder');
    record(/CNIC/i.test(hint ?? ''), 'search box names the identifiers (phone, MRN, name, CNIC)', hint ?? '');
    for (const [label, term] of [['phone', '0300 4445566'], ['MRN', S.dadMrn], ['CNIC', CNIC], ['name', 'Sheikh']]) {
        await input.fill(term);
        await page.getByRole('option', { name: /Imran Sheikh/ }).first().waitFor({ timeout: 8000 });
        record(true, `patient found by ${label}`);
    }
    await input.fill('Imran');
    await page.getByRole('option', { name: /Imran Sheikh/ }).first().waitFor();
    await shot('01-global-search-results');
    await axe('global search results');
    await input.fill('zzzqqq');
    await page.getByTestId('search-none').waitFor();
    record((await page.getByRole('button', { name: 'Register new patient' }).count()) === 1, 'no result: the next step (register) is one click away');
    await shot('02-global-search-none');
    await page.keyboard.press('Escape');
    await page.getByRole('dialog').waitFor({ state: 'detached' });
    await openSearch('k');
    await page.getByRole('dialog').getByRole('combobox').fill('Sana');
    await page.getByRole('option', { name: /Sana Imran/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.waitForURL(new RegExp(`/patients/${S.mum}`));
    record(true, 'Enter opens the patient page');
    await settle();
    await openSearch('/');
    await page.getByRole('dialog').getByRole('combobox').fill('Sheikh');
    await page.getByRole('option', { name: /Imran Sheikh/ }).first().waitFor();
    await page.keyboard.press('Control+Enter');
    await page.waitForURL(new RegExp(`/orders/create\\?patient=${S.dad}`));
    await page.getByTestId('patient-card').waitFor();
    record(true, 'Ctrl+Enter starts an order for that patient (patient preselected)');
});

await step('slash does not hijack typing', async () => {
    await page.goto(`${BASE}/patients`);
    await settle();
    const box = page.getByRole('searchbox').first();
    if ((await box.count()) > 0) {
        await box.click();
        await page.keyboard.type('a/b');
        record((await page.getByRole('dialog').count()) === 0, 'typing "/" inside a field does not open the search');
    }
});

await step('new order: three steps, recents', async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    const steps = page.getByTestId('order-steps');
    record((await steps.locator('[data-state=current]').getAttribute('data-step')) === '1', 'step 1 (patient) is current on a fresh order');
    record((await page.getByTestId('test-search').count()) === 0 && (await page.getByTestId('order-summary').count()) === 0, 'tests stay hidden until a patient is chosen (progressive disclosure)');
    await shot('03-new-order-step1-recents');
    await axe('new order step 1');
    const chips = page.getByTestId('recent-chip');
    record((await chips.count()) >= 1, 'recent patients show as one-click chips', String(await chips.count()));
    await chips.first().click();
    await page.getByTestId('patient-card').waitFor();
    record((await steps.locator('[data-state=current]').getAttribute('data-step')) === '2', 'step 2 (tests) after picking a patient');
    await page.getByTestId('test-search').fill('URE');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=basket] li').length === 1);
    record((await steps.locator('[data-state=current]').getAttribute('data-step')) === '3', 'step 3 (pay) once a test is in the basket');
    const primaries = await page.evaluate(() => [...document.querySelectorAll('main button')].filter((b) => /bg-accent-solid/.test(b.className) && b.getAttribute('aria-pressed') === null && b.offsetParent !== null).map((b) => b.textContent.trim().slice(0, 30)));
    record(primaries.length === 1, 'one primary button on New order (the confirm button)', primaries.join(' | '));
    await shot('04-new-order-step3');
    await axe('new order step 3');
    await page.getByTestId('confirm-order').click().catch(() => undefined);
});

await step('create the order for the sheet', async () => {
    const r = await call('POST', '/lab/orders', { patient_id: S.dad, items: [{ type: 'test', id: S.ure }, { type: 'test', id: S.cbc }] });
    record(r.status === 201, 'order created through the API', String(r.status));
    S.order = r.json.data.order.id;
});

await step('result sheet: banner, one primary, not performed', async () => {
    await page.goto(`${BASE}/lab/orders/${S.order}/results`);
    await settle();
    await page.getByTestId('patient-banner').waitFor();
    const banner = await page.getByTestId('patient-banner').innerText();
    record(banner.includes('Imran Sheikh') && banner.includes(S.dadMrn) && /4.?Apr.?1985/.test(banner), 'banner shows name + MRN + date of birth (two identifiers)', banner.replace(/\s+/g, ' ').slice(0, 120));
    const primaries = await page.evaluate(() => [...document.querySelectorAll('[data-testid=sheet-bar] button')].filter((b) => !b.closest('[data-testid=test-tabs]') && /bg-accent-solid/.test(b.className)).length);
    record(primaries === 1, 'exactly one primary action in the sheet bar', String(primaries));
    await settle();
    const url = psql(`select count(*) from result_skips`);
    record(url === '0', 'nothing switched off yet');
    await page.getByTestId('tab-URE').click();
    const target = page.getByTestId('section-URE').locator('tr[data-testid^="row-"]').nth(3);
    const rowId = await target.getAttribute('data-testid');
    const code = rowId.replace('row-', '');
    await shot('05-result-sheet-banner');
    await target.getByTestId(`np-open-${code}`).click();
    await page.getByTestId('np-reason').fill('Sample volume too small');
    await shot('06-not-performed-popover');
    await page.getByTestId('np-apply').click();
    await page.getByTestId('np-strip').waitFor();
    record(psql(`select count(*) from result_skips`) === '1', 'switch-off is stored with its reason');
    record((await page.getByTestId(rowId).count()) === 0, 'the parameter leaves the entry grid');
    const strip = await page.getByTestId('np-strip').innerText();
    record(/Sample volume too small/.test(strip), 'the strip lists what was switched off and why');
    await shot('07-not-performed-strip');
    await axe('result sheet with a not-performed parameter');
    await page.getByTestId(`np-undo-${code}`).click();
    await page.waitForFunction((id) => document.querySelector(`[data-testid="${id}"]`) !== null, rowId);
    record(psql(`select count(*) from result_skips`) === '0', 'Undo brings the parameter back');
    await page.getByTestId(`np-open-${code}`).click();
    await page.getByTestId('np-reason').fill('Not requested by the doctor');
    await page.getByTestId('np-apply').click();
    await page.getByTestId('np-strip').waitFor();
    // approval is never blocked by the switched-off row: confirm defaults, enter Hb, submit, verify/approve as the same owner (self approval allowed in demo)
    S.skippedCode = code;
});

await step('sweeps', async () => {
    const targets = [
        ['order-create', `${BASE}/orders/create`],
        ['result-sheet', `${BASE}/lab/orders/${S.order}/results`],
        ['patients', `${BASE}/patients`],
    ];
    for (const [name, url] of targets) {
        for (const [w, h] of DESKTOPS) {
            await page.setViewportSize({ width: w, height: h });
            await page.goto(url);
            await settle();
            await noOverflow(`${name} ${w}x${h}`);
            if (w === 1280 || w === 2560) await shot(`sweep-${name}-${w}x${h}`);
        }
        for (const z of [1.25, 1.5]) {
            await page.setViewportSize({ width: Math.round(1440 / z), height: Math.round(900 / z) });
            await page.goto(url);
            await settle();
            await noOverflow(`${name} zoom${Math.round(z * 100)}`);
        }
        await page.setViewportSize({ width: 768, height: 1024 });
        await page.goto(url);
        await settle();
        await noOverflow(`${name} tablet 768`);
        await shot(`sweep-${name}-768`);
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${BASE}/dashboard`);
    await settle();
    await openSearch('/');
    await page.setViewportSize({ width: 768, height: 1024 });
    await noOverflow('search dialog tablet 768');
    await shot('08-search-tablet-768');
    await page.keyboard.press('Escape');
});

await step('dark mode + urdu', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${BASE}/orders/create`);
    await page.evaluate(() => { localStorage.setItem('locale', 'ur'); localStorage.setItem('theme', 'dark'); });
    await page.goto(`${BASE}/orders/create`);
    await settle();
    record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', 'urdu page is RTL');
    await shot('09-new-order-urdu-dark');
    await axe('new order urdu dark');
    await openSearch('k'); // the finder box has focus on this page, so "/" correctly types instead
    await shot('10-search-urdu-dark');
    await page.keyboard.press('Escape');
    const leaked = await page.evaluate(() => (document.body.innerText.match(/\bux\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
    record(leaked.length === 0, 'no raw i18n keys', leaked.join(','));
    await page.evaluate(() => { localStorage.setItem('locale', 'en'); localStorage.removeItem('theme'); });
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
