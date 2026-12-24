/**
 * Foundation UI check (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8800 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ui0 node tests/e2e/foundation.mjs
 *
 * Needs: `php artisan serve` on the dev DB (local env, DemoSeeder data), `npm run build` done, `npx playwright` browsers or CHROME_PATH.
 * Asserts for 375 / 768 / 1024 / 1440: no console errors/warnings, no failed requests, no horizontal overflow, axe (WCAG 2.1 AA) clean;
 * exercises filters, chips, saved views, columns, keyboard nav, async select, confirm dialog, bell, RTL and the A4 print output.
 * Screenshots + rasterised print pages land in docs/screenshots/ui/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ui');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8800';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ui0';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const WIDTHS = [375, 768, 1024, 1440];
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

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();

// ---- noise collectors ----
// intentional failures: kit 422 demo, kit error-page previews, and POST /lab/patients with an empty body (real backend 422)
const EXPECTED_STATUS = [/\/ui-kit\/demo-422/, /\/ui-kit\/errors\//, /\/lab\/patients$/];
page.on('console', (m) => {
    // the browser logs every 4xx/5xx as "Failed to load resource": skip the ones this script provokes on purpose
    if (/Failed to load resource/.test(m.text()) && EXPECTED_STATUS.some((re) => re.test(m.location().url))) return;
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => {
    if (r.failure()?.errorText === 'net::ERR_ABORTED') return; // cancelled stale fetches / navigations are fine
    log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
});
page.on('response', (r) => {
    if (r.status() >= 400 && !EXPECTED_STATUS.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
});

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn) => {
    if (ONLY && name !== 'login' && !ONLY.test(name)) return;
    current = name;
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 4).join(' | '));
    }
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};

const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: opts.full ?? true });
const overflow = async () => page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const axe = async (name, extra = {}) => {
    let b = new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']);
    if (extra.exclude) b = b.exclude(extra.exclude);
    const res = await b.analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const openFilters = async () => {
    const t = page.getByTestId('filters-toggle');
    if ((await t.getAttribute('aria-expanded')) !== 'true') await t.click();
};
const noOverflow = async (name) => {
    const { sw, cw } = await overflow();
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};

// ---- seed two notifications for the owner (dev DB only) ----
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const seedNotifications = () => {
    const uid = psql("select id from users where email='owner@demo-lab.test'");
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    psql(`delete from notifications where notifiable_id='${uid}'`);
    const row = (event, title, read) =>
        `(gen_random_uuid(),'${cid}','App\\Notifications\\Seed','App\\Models\\User','${uid}','${JSON.stringify({ event, title }).replace(/'/g, "''")}',${read ? 'now()' : 'null'},now() - interval '${read ? 3 : 1} hour',now())`;
    psql(`insert into notifications (id,company_id,type,notifiable_type,notifiable_id,data,read_at,created_at,updated_at) values ${row('critical_result', 'Critical value needs a phone call', false)},${row('stock_alert', 'Low stock: EDTA tubes', false)},${row('invoice_due', 'Invoice overdue', true)}`);
};

// ================= login =================
await step('login', async () => {
    seedNotifications();
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill('owner@demo-lab.test');
    await page.getByLabel('Password').fill('demo-password-123');
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL(/\/dashboard|\/orders|\/patients|\//);
    await settle();
    record(!page.url().includes('/login'), 'login succeeds', page.url());
});

// ================= per width: dashboard + kit =================
for (const w of WIDTHS) {
    await page.setViewportSize({ width: w, height: 900 });
    await step(`dashboard @${w}`, async () => {
        await page.goto(`${BASE}/dashboard`);
        await settle();
        await shot(`dashboard-${w}`);
        await noOverflow(`dashboard @${w}`);
        await axe(`dashboard @${w}`);
    });

    await step(`ui-kit @${w}`, async () => {
        await page.goto(`${BASE}/ui-kit`);
        await settle();
        await shot(`ui-kit-${w}`);
        await noOverflow(`ui-kit @${w}`);
        await axe(`ui-kit @${w}`);
        // filters: hidden by default -> open -> close
        const toggle = page.getByTestId('filters-toggle');
        const hiddenAtStart = (await page.getByTestId('filters-panel').count()) === 0 || !(await page.getByTestId('filters-panel').isVisible());
        record(hiddenAtStart && (await toggle.getAttribute('aria-expanded')) === 'false', `filters hidden by default @${w}`);
        await toggle.click();
        await page.waitForTimeout(300);
        const dialog = w < 768 ? page.getByRole('dialog', { name: 'Filters' }) : page.getByTestId('filters-panel');
        record(await dialog.isVisible(), `filters open on click @${w}`);
        await shot(`ui-kit-filters-open-${w}`, { full: false });
        await noOverflow(`ui-kit filters open @${w}`);
        await axe(`ui-kit filters open @${w}`);
        if (w < 768) await page.keyboard.press('Escape');
        else await toggle.click();
        await page.waitForTimeout(250);
        record(!(await page.getByTestId('filters-panel').isVisible().catch(() => false)) && (await page.getByRole('dialog', { name: 'Filters' }).count()) === 0, `filters close @${w}`);
        const body = await page.getByTestId('list-body').getAttribute('data-viewport');
        record(body === (w < 768 ? 'phone' : w < 1024 ? 'tablet' : 'desktop'), `responsive layout @${w}`, body);
    });
}

// ================= behaviour at 1440 =================
await page.setViewportSize({ width: 1440, height: 900 });

await step('datalist behaviour', async () => {
    await page.goto(`${BASE}/ui-kit`);
    await settle();
    await openFilters();
    await choose(page.getByTestId('filters-panel').getByLabel('Status', { exact: true }), 'completed');
    await page.getByLabel('Unpaid only').check();
    // the first time a dropdown opens, typing searches at once and Escape closes only the list
    const priority = page.getByTestId('filters-panel').getByRole('combobox', { name: 'Priority' });
    await priority.click();
    await page.keyboard.type('stat');
    record((await page.locator('[data-select-panel] [role=option]').count()) === 1, 'typing in a freshly opened dropdown searches');
    await page.keyboard.press('Escape');
    record((await page.locator('[data-select-panel]').count()) === 0, 'Escape closes the dropdown');
    // several values: the list stays open until Escape
    await page.getByTestId('filters-panel').getByRole('combobox', { name: 'Priority' }).click();
    await page.getByRole('option', { name: 'Urgent' }).click();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Apply filters' }).click();
    await settle();
    const url = decodeURIComponent(page.url());
    record(/filter\[status\]=completed/.test(url) && /filter\[unpaid\]=1/.test(url) && /filter\[priority\]=urgent/.test(url), 'filters are URL-synced', url.split('?')[1]);
    record((await page.getByTestId('filters-count').innerText()) === '3', 'active-filter count badge = 3');
    record((await page.getByTestId('chips').getByRole('button', { name: /^Remove filter/ }).count()) === 3, '3 removable chips');
    await shot('ui-kit-filters-applied-1440', { full: false });
    await page.getByRole('button', { name: 'Remove filter Status' }).click();
    await settle();
    record(!/filter\[status\]/.test(decodeURIComponent(page.url())), 'chip removal removes the filter');
    await page.getByTestId('chips').getByRole('button', { name: 'Clear all' }).click();
    await settle();
    record(!decodeURIComponent(page.url()).includes('filter['), 'Clear all removes every filter');

    // async select filter + label chip
    await openFilters();
    const patientBox = page.getByTestId('filters-panel').getByRole('combobox', { name: 'Patient' });
    await patientBox.fill('ay');
    await page.getByRole('option', { name: /Ayesha Khan/ }).click();
    await page.getByRole('button', { name: 'Apply filters' }).click();
    await settle();
    record((await page.getByTestId('chips').innerText()).includes('Ayesha Khan'), 'async-select filter shows its label in the chip');
    await page.getByTestId('chips').getByRole('button', { name: 'Clear all' }).click();
    await settle();

    // sort + paging
    await page.getByRole('button', { name: /Amount: sort/ }).click();
    await settle();
    record(/sort=amount/.test(page.url()), 'sort is URL-synced');
    await page.getByRole('button', { name: 'Next page' }).click();
    await settle();
    record(/page=2/.test(page.url()), 'pagination is URL-synced');
    await page.getByRole('button', { name: 'First page' }).click();
    await settle();

    // quick search
    await page.getByRole('searchbox', { name: 'Search patient name' }).fill('zain');
    await page.waitForTimeout(700);
    await settle();
    record(/filter\[patient_name\]=zain/.test(decodeURIComponent(page.url())), 'quick search is debounced into the URL');
    await page.getByRole('searchbox', { name: 'Search patient name' }).fill('');
    await page.waitForTimeout(700);
    await settle();

    // column chooser
    await page.getByRole('button', { name: 'Columns' }).click();
    await page.getByRole('checkbox', { name: 'Paid', exact: true }).check();
    await page.keyboard.press('Escape');
    record((await page.getByRole('columnheader', { name: 'Paid' }).count()) === 1, 'column chooser shows an extra column');

    // density
    await page.getByRole('button', { name: 'Toggle compact rows' }).click();
    record((await page.getByRole('button', { name: 'Toggle compact rows' }).getAttribute('aria-pressed')) === 'true', 'density toggle');
    await page.getByRole('button', { name: 'Toggle compact rows' }).click();

    // saved view
    await openFilters();
    await choose(page.getByTestId('filters-panel').getByLabel('Status', { exact: true }), 'in_progress');
    await page.getByRole('button', { name: 'Apply filters' }).click();
    await settle();
    await page.getByRole('button', { name: 'Views' }).click();
    await page.getByPlaceholder('View name').fill('In progress');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.keyboard.press('Escape');
    await page.getByTestId('chips').getByRole('button', { name: 'Clear all' }).click();
    await settle();
    await page.getByRole('button', { name: 'Views' }).click();
    await page.getByRole('button', { name: 'In progress', exact: true }).click();
    await settle();
    record(/filter\[status\]=in_progress/.test(decodeURIComponent(page.url())), 'saved view re-applies filters');
    await page.getByTestId('chips').getByRole('button', { name: 'Clear all' }).click();
    await settle();

    // keyboard navigation
    const first = page.locator('tr[data-row]').first();
    await first.focus();
    await page.keyboard.press('ArrowDown');
    const idx = await page.evaluate(() => [...document.querySelectorAll('tr[data-row]')].indexOf(document.activeElement));
    record(idx === 1, 'ArrowDown moves row focus', `index=${idx}`);
    await page.keyboard.press('End');
    const last = await page.evaluate(() => [...document.querySelectorAll('tr[data-row]')].indexOf(document.activeElement));
    record(last === 9, 'End jumps to the last row', `index=${last}`);

    // states
    for (const [mode, probe] of [['Empty', /No orders yet/], ['Error', /Could not load this list/]]) {
        await page.getByRole('tab', { name: mode }).click();
        await settle();
        await page.getByText(probe).first().waitFor({ timeout: 4000 });
        await shot(`ui-kit-state-${mode.toLowerCase()}-1440`, { full: false });
        record(true, `${mode} state renders`);
    }
    await page.getByRole('tab', { name: 'Normal' }).click();
    await settle();
});

await step('forms and overlays', async () => {
    await page.goto(`${BASE}/ui-kit`);
    await settle();
    await page.getByRole('button', { name: 'Submit (expect 422)' }).click();
    await page.getByText('The email field must be a valid email address.').first().waitFor();
    await shot('ui-kit-422-1440', { full: false });
    record((await page.getByText('The note field is required.').count()) >= 1, '422 errors render under their fields');

    const money = page.getByLabel('Amount', { exact: true });
    await money.fill('1,250.5x');
    await money.blur();
    record((await money.inputValue()) === '1250.50', 'money input sanitises + pads', await money.inputValue());
    const phone = page.getByLabel('Phone', { exact: true });
    await phone.fill('03001234567');
    record((await phone.inputValue()) === '0300-1234567', 'phone input groups digits', await phone.inputValue());

    await page.getByRole('button', { name: 'Confirm with reason' }).click();
    await page.getByTestId('confirm-ok').click();
    record((await page.getByText(/at least 3 characters/).count()) === 1, 'confirm dialog requires a reason');
    await page.getByLabel(/Reason for cancelling/).fill('Duplicate order');
    await page.getByTestId('confirm-ok').click();
    await page.getByText('Cancelled: Duplicate order').waitFor();
    record(true, 'confirm dialog returns the reason + toast shown');

    await page.getByRole('button', { name: 'Optimistic toast' }).click();
    await page.getByText('Saving…').waitFor();
    await page.getByText('Saved', { exact: true }).waitFor();
    record(true, 'optimistic toast loading -> success');

    // quick create: 422 errors from the real backend
    await page.getByRole('button', { name: 'Quick-create patient' }).click();
    await page.getByRole('button', { name: 'Register', exact: true }).click();
    await page.getByRole('dialog').getByText(/required|field/i).first().waitFor({ timeout: 5000 });
    await shot('ui-kit-quick-create-errors-1440', { full: false });
    record(true, 'patient quick-create surfaces real backend 422 errors');
    await page.keyboard.press('Escape');
});

await step('shell: bell, user menu, branch, palette', async () => {
    await page.goto(`${BASE}/dashboard`);
    await settle();
    const badge = page.getByTestId('bell-badge');
    await badge.waitFor({ timeout: 5000 });
    record((await badge.innerText()) === '2', 'bell shows unread count from /lab/notifications/unread-count', await badge.innerText());
    await page.getByRole('button', { name: /Notifications, 2 unread/ }).click();
    await page.getByText('Critical value needs a phone call').waitFor();
    await shot('bell-open-1440', { full: false });
    await axe('bell open');
    await page.getByRole('button', { name: 'Mark all read' }).click();
    await page.waitForTimeout(400);
    record((await page.getByTestId('bell-badge').count()) === 0, 'mark all read clears the badge');
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Account menu' }).click();
    await page.getByRole('menuitem', { name: 'Sign out' }).waitFor();
    await shot('user-menu-1440', { full: false });
    await axe('user menu open');
    await page.keyboard.press('Escape');

    await page.keyboard.press('Control+k');
    await page.getByRole('dialog', { name: 'Command palette' }).waitFor();
    await shot('palette-1440', { full: false });
    await axe('command palette open');
    await page.keyboard.press('Escape');

    const nav = await page.getByRole('navigation', { name: 'Main navigation' }).innerText();
    record(/Dashboard/.test(nav) && /FRONT DESK/i.test(nav), 'sidebar is built from server nav', nav.replace(/\n/g, ' | '));
    const sw = page.getByRole('button', { name: 'Switch branch' });
    record((await sw.count()) + (await page.getByTitle('Main Branch').count()) >= 1, 'branch switcher present');
});

await step('error pages', async () => {
    for (const s of ['403', '404', '419', '500']) {
        const res = await page.goto(`${BASE}/ui-kit/errors/${s}`);
        await settle();
        record(res.status() === Number(s), `error page ${s} status`, String(res.status()));
        await page.getByRole('alert').waitFor();
        record(await page.getByRole('main').getByText(s, { exact: true }).count() > 0, `error page ${s} names its code`);
        await shot(`error-${s}-1440`, { full: false });
        await axe(`error ${s}`);
    }
});

await step('dark + RTL (Urdu)', async () => {
    for (const w of [375, 1440]) {
        await page.setViewportSize({ width: w, height: 900 });
        await page.goto(`${BASE}/ui-kit`);
        await settle();
        await page.evaluate(() => { localStorage.setItem('theme', 'dark'); document.documentElement.classList.add('dark'); });
        await page.waitForTimeout(150);
        await shot(`ui-kit-dark-${w}`);
        await noOverflow(`dark @${w}`);
        await axe(`dark @${w}`);
        await page.evaluate(() => { localStorage.setItem('theme', 'light'); document.documentElement.classList.remove('dark'); localStorage.setItem('locale', 'ur'); });
        await page.reload();
        await settle();
        record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', `dir=rtl in Urdu @${w}`);
        await shot(`ui-kit-urdu-${w}`);
        await noOverflow(`urdu @${w}`);
        await axe(`urdu @${w}`);
        await page.evaluate(() => localStorage.setItem('locale', 'en'));
    }
    await page.reload();
});

// ================= print =================
await step('print A4', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    for (const [label, query, cols] of [['portrait', '?per_page=100', null], ['landscape', '?per_page=100', 'landscape']]) {
        await page.goto(`${BASE}/ui-kit${query}&filter[priority]=urgent,stat,routine&filter[status]=completed`);
        await settle();
        await page.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed += 1; }; });
        await page.getByRole('button', { name: 'Print', exact: true }).first().click();
        await page.getByRole('radio', { name: cols ? 'Landscape' : 'Portrait' }).click();
        await page.getByRole('menuitem', { name: 'Print this view' }).click();
        await page.waitForTimeout(400);
        record((await page.evaluate(() => window.__printed)) === 1, `usePrint calls window.print (${label})`);
        const rule = await page.evaluate(() => [...document.adoptedStyleSheets].map((s) => [...s.cssRules].map((r) => r.cssText).join(' ')).join(' '));
        record(label === 'portrait' ? /size: a4(;| portrait)/i.test(rule) : /size: a4 landscape/i.test(rule), `@page size set (${label})`, rule);
        await page.emulateMedia({ media: 'print' });
        const pdfPath = join(OUT, `print-${label}.pdf`);
        await page.pdf({ path: pdfPath, preferCSSPageSize: true, printBackground: true });
        await page.emulateMedia({ media: 'screen' });
        const info = execFileSync('pdfinfo', [pdfPath]).toString();
        const pages = Number(/Pages:\s+(\d+)/.exec(info)?.[1] ?? 0);
        const size = /Page size:\s+([\d.]+) x ([\d.]+)/.exec(info);
        const [pw, ph] = [Number(size?.[1]), Number(size?.[2])];
        const a4 = label === 'portrait' ? Math.abs(pw - 595) < 3 && Math.abs(ph - 842) < 3 : Math.abs(pw - 842) < 3 && Math.abs(ph - 595) < 3;
        record(a4, `PDF is A4 ${label}`, `${pw}x${ph}pt`);
        record(pages >= 2, `print spans multiple pages (${label})`, `pages=${pages}`);
        execFileSync('pdftoppm', ['-png', '-r', '60', '-f', '1', '-l', '2', pdfPath, join(OUT, `print-${label}`)]);
        const text = execFileSync('pdftotext', ['-layout', pdfPath, '-']).toString();
        const headerCount = (text.match(/Patient/gi) ?? []).length;
        record(headerCount >= pages, `table header repeats on every page (${label})`, `"Patient" x${headerCount} on ${pages} pages`);
        record(/Page 1 of \d+/.test(text) && new RegExp(`Page ${pages} of ${pages}`).test(text), `page X of Y footer (${label})`);
        record(/Status\s+Completed/.test(text), `filter summary line (${label})`);
        // margins >= 10 mm (28 pt): find ink bounding box on page 1
        const bbox = execFileSync('pdftotext', ['-bbox', '-f', '1', '-l', '1', pdfPath, '-']).toString();
        const footerY = ph - 34; // the "Page X of Y" margin box legitimately sits inside the bottom margin
        const xs = [...bbox.matchAll(/xMin="([\d.]+)"[^>]*xMax="([\d.]+)"/g)].map((m) => [Number(m[1]), Number(m[2])]);
        const ys = [...bbox.matchAll(/yMin="([\d.]+)"[^>]*yMax="([\d.]+)"/g)].map((m) => [Number(m[1]), Number(m[2])]).filter((y) => y[1] < footerY);
        const minX = Math.min(...xs.map((x) => x[0])), maxX = Math.max(...xs.map((x) => x[1]));
        const minY = Math.min(...ys.map((y) => y[0])), maxY = Math.max(...ys.map((y) => y[1]));
        record(minX >= 27 && minY >= 20 /* the text box starts above the letters; the page margin is 12 mm */ && pw - maxX >= 27 && ph - maxY >= 28, `text stays inside >=10 mm margins (${label})`, `L${minX.toFixed(0)} T${minY.toFixed(0)} R${(pw - maxX).toFixed(0)} B${(ph - maxY).toFixed(0)} pt`);
    }
});

await browser.close();
writeFileSync(join(OUT, 'report.json'), JSON.stringify({ results, problems, log }, null, 2));
console.log(`\n${results.filter((r) => r.ok).length} passed, ${problems.length} failed`);
if (log.length) console.log(`\nconsole/network noise (${log.length}):\n${log.join('\n')}`);
if (problems.length) {
    console.log('\nFAILURES:\n' + problems.join('\n'));
    process.exit(1);
}
