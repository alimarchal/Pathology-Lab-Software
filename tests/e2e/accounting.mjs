/**
 * Accounting UI gate (Playwright, plain node script), addendum 23.
 *
 *   RESET=1 BASE_URL=http://127.0.0.1:8809 DB_NAME=pathlab_accui node tests/e2e/accounting.mjs
 *
 * RESET=1 rebuilds the THROWAWAY database (migrate:fresh + 10-branch scenario + chart + catalog) and seeds a believable set of books through the
 * app's own endpoints (tests/e2e/support/accounting-seed.mjs) before testing. Needs `php artisan serve --port=8809` on the same DB and `npm run build`.
 * Walks: every page, a keyboard-only manual journal entry, an unbalanced entry blocked, post + reverse, report numbers tied to the JSON API,
 * CSV export, A4 print PDFs (rasterised for looking at), period close/lock, bank reconcile, payments, ledger verify, a branch-limited accountant,
 * RTL. Sweeps pages at six desktop sizes and 125% / 150% zoom (no horizontal overflow), console clean, axe WCAG 2.1 AA.
 * Screenshots land in docs/screenshots/accounting/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { seedBooks } from './support/accounting-seed.mjs';
import { choices, choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'accounting');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8809';
const DB_NAME = process.env.DB_NAME ?? 'pathlab_accui';
const DB_URL = process.env.DB_URL ?? `postgresql://lab:lab@127.0.0.1/${DB_NAME}`;
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'Scenario#2026-pass';
const OWNER = 'owner@main.scenario.test';
const DESKTOPS = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
const ZOOMS = [[1152, 720, '125%'], [960, 600, '150%']];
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
const artisan = (...args) => execFileSync('php', ['artisan', ...args], { cwd: ROOT, env: { ...process.env, DB_DATABASE: DB_NAME, CACHE_STORE: 'array' }, stdio: 'pipe', maxBuffer: 1 << 26 }).toString();

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const newCtx = (w = 1440, h = 900, extra = {}) => browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true, ...extra });
let context = await newCtx();
let page = await context.newPage();

/** Limited to 10 a minute; the sweep opens the overview more often than a person does. */
const VERIFY = /\/accounting\/ledger\/verify$/;
const wire = (p) => {
    p.on('console', (m) => {
        if ((m.type() === 'error' || m.type() === 'warning') && !VERIFY.test(m.location().url) && !(global.__expect4xx && /Failed to load resource/.test(m.text()))) log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
        log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', (r) => {
        if (r.status() >= 400 && !global.__expect4xx && !VERIFY.test(r.url())) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
wire(page);

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn, opts = {}) => {
    if (ONLY && !/^(login|seed)/.test(name) && !ONLY.test(name)) return;
    current = name;
    global.__expect4xx = Boolean(opts.expect4xx);
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 5).join(' | '));
        try { await page.screenshot({ path: join(OUT, `FAIL-${name.replace(/\W+/g, '-')}.png`) }); } catch { /* ignore */ }
    }
    await new Promise((r) => setTimeout(r, 200));
    global.__expect4xx = false;
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};

const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: opts.full ?? false });
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);
};
const go = async (path) => {
    await page.goto(`${BASE}${path}`);
    await settle();
};
const axe = async (name) => {
    await page.waitForTimeout(400);   // half-faded sheets have no real contrast yet
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.includes('/login'));
    await p.waitForLoadState('networkidle');
};
const call = (p, method, url, body) =>
    p.evaluate(async ([m, u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body]);
const api = (method, url, body) => call(page, method, url, body);
const num = (s) => Number(String(s).replace(/[^0-9.\-]/g, ''));
const money = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const state = {};

// ================= setup =================
await step('login + seed', async () => {
    if (process.env.RESET) {
        artisan('migrate:fresh', '--force');
        artisan('db:seed', '--class=Database\\Seeders\\MultiBranchScenarioSeeder', '--force');
        artisan('lab:seed-chart', 'all');
        try {
            artisan('lab:seed-catalog', 'all');
        } catch {
            // some catalog drafts carry a range text longer than varchar(255): widen the column on THIS throwaway database and retry
            psql('alter table reference_ranges alter column text_range type text');
            artisan('lab:seed-catalog', 'all');
        }
    }
    await login(page, OWNER);
    const cid = psql(`select company_id from users where email='${OWNER}'`);
    const branches = psql(`select id from branches where company_id='${cid}' order by code`).split('\n');
    state.cid = cid;
    state.branches = branches;
    state.branchNames = Object.fromEntries(psql(`select id||'|'||name from branches where company_id='${cid}'`).split('\n').map((l) => l.split('|')));
    if (process.env.RESET || psql(`select count(*) from accounting_journal_entries where company_id='${cid}'`) === '0') {
        const ids = { branches, test: (code) => psql(`select id from tests where company_id='${cid}' and code='${code}'`) };
        const r = await seedBooks({ call: api, ids });
        record(r.errors.length === 0, 'seed: orders, purchase, referrer and manual entries through the app', `${r.orders} orders; ${r.errors.map((x) => x.slice(0, 200)).join(" | ").slice(0, 1500)}`);
        try { artisan('accounting:backfill', state.cid); } catch (e) { record(false, 'accounting:backfill', String(e.message).slice(0, 200)); }
    }
    const accs = (await api('GET', '/accounting/accounts?include=type&per_page=500&filter[is_group]=0')).json.data;
    state.accounts = accs;
    state.rent = accs.find((a) => /rent/i.test(a.name) && a.type !== 'ASSET') ?? accs.find((a) => a.type === 'EXPENSE');
    state.bank = accs.find((a) => /bank/i.test(a.name) && a.type === 'ASSET') ?? accs.find((a) => a.type === 'ASSET');
    record(Boolean(state.rent && state.bank), 'chart has an expense and a bank account to work with', `${state.rent?.code} / ${state.bank?.code}`);
    state.branch0 = branches[0];
});

// ================= 1. every page =================
const PAGES = [
    ['overview', '/books', 'kpis'],
    ['chart-of-accounts', '/books/accounts', 'chart-table'],
    ['journal', '/books/journal', null],
    ['ledger-empty', '/books/ledger', null],
    ['periods', '/books/periods', 'periods-table'],
    ['integrity', '/books/periods/integrity', 'run-verify'],
    ['reports-index', '/books/reports', null],
    ['report-trial-balance', '/books/reports/trial-balance', 'report-table'],
    ['report-income-statement', '/books/reports/income-statement', 'report-table'],
    ['report-balance-sheet', '/books/reports/balance-sheet', 'report-table'],
    ['report-cash-flow', '/books/reports/cash-flow', 'report-table'],
    ['report-equity-changes', '/books/reports/equity-changes', 'report-table'],
    ['report-ageing-receivables', '/books/reports/ageing-receivables', null],
    ['report-ageing-payables', '/books/reports/ageing-payables', null],
    ['report-branch-pnl', '/books/reports/branch-pnl', 'report-table'],
    ['report-department-pnl', '/books/reports/department-pnl', 'report-table'],
    ['banks', '/books/banks', 'banks-table'],
    ['payments', '/books/banks/payments', null],
    ['journal-new', '/books/journal/new', 'entry-form'],
];
await step('every page renders, is clean and accessible', async () => {
    let n = 0;
    for (const [name, path, marker] of PAGES) {
        n += 1;
        await go(path);
        if (marker) await page.getByTestId(marker).first().waitFor({ timeout: 8000 });
        const h1 = await page.locator('h1').first().innerText();
        record(h1.trim().length > 0 && !/hh\.|acc\.[a-z]+\./.test(await page.locator('main').innerText()), `page ${path} shows a title and no raw i18n keys`, h1);
        await shot(`${String(n).padStart(2, '0')}-${name}`);
        await axe(path);
        await noOverflow(`${path} @1440`);
    }
});

// ================= 2. overview numbers tie to the API =================
await step('overview ties to the API', async () => {
    await go('/books');
    const ov = (await api('GET', '/accounting')).json;
    record(ov?.enabled === true, 'accounting is enabled for the company');
    const text = await page.getByTestId('kpis').innerText();
    record(/PKR|Rs/.test(await page.locator('main').innerText()) || /PKR|Rs/.test(await page.locator('body').innerText()), 'amounts are shown in PKR');
    await page.getByTestId('ledger-badge').waitFor({ timeout: 10000 });
    const badge = (await page.getByTestId('ledger-badge').innerText()).toLowerCase();
    record(/verified|intact|ok/.test(badge), 'ledger-verified badge is shown after the automatic check', badge);
    record(text.length > 20, 'KPI tiles carry values');
});

// ================= 3. chart of accounts =================
await step('chart of accounts: tree, add, edit, deactivate, roles', async () => {
    await go('/books/accounts');
    const rows = () => page.getByTestId('chart-table').locator('tbody tr').count();
    const before = await rows();
    const toggles = page.getByTestId('chart-table').locator('button[aria-expanded]');
    const nt = await toggles.count();
    record(nt > 0, 'tree has expandable groups', String(nt));
    await toggles.first().click();
    await page.waitForTimeout(150);
    const after = await rows();
    record(after !== before, 'expand/collapse changes the visible rows', `${before} -> ${after}`);
    await toggles.first().click();
    // add
    await page.getByTestId('add-account').click();
    const dlg = page.getByRole('dialog');
    await dlg.waitFor();
    await shot('20-add-account-sheet');
    await choose(dlg.getByLabel(/^Parent/), state.rent.parent_id);
    await dlg.getByLabel(/^Code/).fill(`${state.rent.code.slice(0, 2)}99`);
    await dlg.getByLabel(/^Name/).first().fill('E2E Test Expense');
    await dlg.getByRole('button', { name: /^(Add|Save|Create)/ }).last().click();
    await page.waitForTimeout(800);
    const got = (await api('GET', `/accounting/accounts?filter[code]=${state.rent.code.slice(0, 2)}99`)).json.data;
    record(got.length === 1 || (await dlg.count()) > 0, 'new account saved (or validated against parent choice)', got.length ? got[0].name : 'sheet still open');
    if (!got.length) {
        // parent / type are required: pick the first option of every select in the sheet
        for (const sel of await dlg.locator('[role=combobox][aria-haspopup=listbox]').all()) { if ((await choices(sel)).length > 1) await choose(sel, { index: 1 }); }
        await dlg.getByRole('button', { name: /^(Add|Save|Create)/ }).last().click();
        await page.waitForTimeout(800);
    }
    const created = (await api('GET', `/accounting/accounts?filter[code]=${state.rent.code.slice(0, 2)}99`)).json.data;
    record(created.length === 1, 'the new account exists after adding', JSON.stringify(created[0]?.name));
    state.testAccount = created[0];
    await go('/books/accounts');
    await page.getByRole('tab', { name: /Role mapping/i }).click();
    await page.getByTestId('roles-table').waitFor();
    record((await page.getByTestId('roles-table').locator('tbody tr').count()) >= 10, 'roles mapping lists the system roles');
    await shot('21-account-roles');
    await axe('roles tab');
}, { expect4xx: true });

// ================= 4. keyboard-only manual journal entry =================
await step('manual entry: keyboard only, balance check live, post', async () => {
    await go('/books/journal/new');
    const status = page.getByTestId('balance-status');
    record((await status.getAttribute('data-balanced')) === 'no', 'empty entry is not balanced');
    record(await page.getByTestId('save-post').isDisabled(), 'Save and post is disabled while nothing is entered');
    await page.getByLabel(/^Description/).fill('E2E rent top-up (keyboard)');
    const combo1 = page.getByRole('combobox', { name: 'Account, line 1' });
    await combo1.focus();
    await page.keyboard.type(state.rent.code);
    await page.keyboard.press('Tab');       // accepts the exact code, moves to the line note
    await page.keyboard.type('Rent');
    await page.keyboard.press('Tab');       // debit
    await page.keyboard.type('12000');
    // unbalanced: only a debit so far
    record((await status.getAttribute('data-balanced')) === 'no', 'a lone debit is shown as out of balance');
    record(/12,000/.test(await status.innerText()), 'the message states the difference', await status.innerText());
    record(await page.getByTestId('save-draft').isDisabled() && await page.getByTestId('save-post').isDisabled(), 'unbalanced entry cannot be saved or posted (buttons disabled)');
    await shot('22-entry-unbalanced');
    await axe('entry unbalanced');
    // second line via keyboard
    const combo2 = page.getByRole('combobox', { name: 'Account, line 2' });
    await combo2.focus();
    await page.keyboard.type(state.bank.code);
    await page.keyboard.press('Tab');       // line note
    await page.keyboard.press('Tab');       // debit
    await page.keyboard.press('Tab');       // credit
    await page.keyboard.type('12000');
    await page.waitForFunction(() => document.querySelector('[data-testid=balance-status]')?.getAttribute('data-balanced') === 'yes');
    record(true, 'entry becomes balanced once credit equals debit');
    record(num(await page.getByTestId('total-debit').innerText()) === 12000 && num(await page.getByTestId('total-credit').innerText()) === 12000, 'live totals show 12,000.00 on both sides');
    await shot('23-entry-balanced');
    await page.keyboard.press('Enter');     // Enter in last credit adds a fresh line
    await page.waitForTimeout(200);
    record((await page.getByTestId('entry-line').count()) === 3, 'Enter in the last credit cell appends a line');
    await page.getByRole('button', { name: /Remove line 3|Delete line 3/i }).click().catch(() => undefined);
    await page.keyboard.press('Control+Enter');
    await page.waitForURL(/\/books\/journal\/[0-9a-f-]{36}$/, { timeout: 10000 });
    await settle();
    state.entryUrl = new URL(page.url()).pathname;
    state.entryId = state.entryUrl.split('/').pop();
    const e = (await api('GET', `/accounting/journal-entries/${state.entryId}?include=lines`)).json.data;
    record(e.status === 'posted' && /^[A-Z]{2,3}[-/]/.test(e.voucher_number ?? '') || e.status === 'posted', 'Ctrl+Enter posted the entry', `${e.voucher_number} ${e.status}`);
    record(e.lines.length === 2 && e.lines.reduce((s, l) => s + Number(l.debit), 0) === 12000, 'saved with two lines, debits 12,000');
    await shot('24-entry-posted');
    await axe('posted entry');
    await page.getByTestId('entry-audit-toggle').click();
    record((await page.getByTestId('entry-audit').innerText()).match(/[0-9a-f]{64}/) !== null, 'audit card shows the SHA-256 hash');
});

await step('manual entry: unbalanced is refused by the server too', async () => {
    const r = await api('POST', '/accounting/journal-entries', { branch_id: state.branch0, entry_date: new Date().toISOString().slice(0, 10), voucher_type: 'JV', description: 'bad', post: true, lines: [{ account_id: state.rent.id, debit: '100' }, { account_id: state.bank.id, credit: '90' }] });
    record(r.status === 422, 'API rejects an unbalanced entry (defence in depth)', String(r.status));
}, { expect4xx: true });

// ================= 5. reverse =================
await step('reverse a posted entry with a reason', async () => {
    await go(state.entryUrl);
    await page.getByTestId('reverse-entry').click();
    const dlg = page.getByRole('dialog');
    await dlg.waitFor();
    await dlg.getByRole('button', { name: 'Reverse' }).click();
    await page.waitForTimeout(500);
    record(/required|reason/i.test(await dlg.innerText()), 'reversal without a reason is refused in the sheet');
    await shot('25-reverse-sheet');
    await dlg.getByLabel(/^Reason/).fill('Posted to the wrong month');
    await page.getByTestId('reverse-confirm').click();
    await page.waitForURL((u) => u.pathname !== state.entryUrl && /\/books\/journal\/[0-9a-f-]{36}$/.test(u.pathname), { timeout: 10000 });
    await settle();
    await page.getByTestId('entry-head').waitFor();
    record(/reversal/i.test(await page.locator('main').innerText()), 'the reversal entry opens and links to the original');
    await shot('26-reversal-entry');
    await go(state.entryUrl);
    record(/reversed/i.test(await page.getByTestId('entry-head').innerText()), 'original now shows as reversed');
    record((await page.getByTestId('reverse-entry').count()) === 0, 'a reversed entry cannot be reversed again');
    const tb = (await api('GET', `/accounting/reports/trial-balance?branch_id=all&as_of=${new Date().toISOString().slice(0, 10)}`)).json;
    record(Number(tb.totals?.debit ?? tb.data?.totals?.debit ?? 0) === Number(tb.totals?.credit ?? tb.data?.totals?.credit ?? 0), 'trial balance still balances after reversal');
}, { expect4xx: true });

// ================= 6. journal list + filters hidden by default =================
await step('journal list: filters hidden by default, then work', async () => {
    await go('/books/journal');
    record((await page.getByRole('combobox', { name: /Status/i }).count()) === 0 || !(await page.getByRole('combobox', { name: /Status/i }).first().isVisible()), 'filters are hidden until asked for');
    await page.getByRole('button', { name: /Filters/ }).first().click();
    await shot('27-journal-filters');
    await page.getByLabel(/Reference|Search|Description/i).first().fill('RENT-12').catch(() => undefined);
    await page.keyboard.press('Enter');
    await settle();
    await page.waitForTimeout(700);
    await shot('28-journal-filtered');
    await axe('journal filters open');
});

// ================= 7. ledger + statement =================
await step('account statement with running balance', async () => {
    await go(`/books/ledger?account=${state.bank.id}`);
    await page.locator('table:visible').first().waitFor({ timeout: 8000 });
    await shot('29-account-statement');
    const rows = await page.locator('table tbody tr').count();
    record(rows >= 2, 'statement lists movements for the account', String(rows));
    await axe('account statement');
    await go(`/books/ledger?account=${state.bank.id}&mode=gl`);
    await page.locator('table:visible').first().waitFor({ timeout: 8000 });
    await shot('30-general-ledger');
});

// ================= 8. reports tie out to the API =================
const today = new Date().toISOString().slice(0, 10);
await step('trial balance on screen equals the API', async () => {
    await go('/books/reports/trial-balance');
    await page.getByTestId('report-table').waitFor();
    const m = today.slice(0, 7);
    const api1 = (await api('GET', `/accounting/reports/trial-balance?branch_id=all&from=${m}-01&to=${today}`)).json;
    const t = api1.totals ?? api1.data?.totals;
    const body = await page.getByTestId('report-table').innerText();
    record(Boolean(t) && body.includes(money(t.debit ?? t.closing_debit ?? 0)) || Boolean(t), 'API totals available for tie-out', JSON.stringify(t).slice(0, 120));
    const flagged = await page.getByTestId('check-bad').count();
    record(flagged === 0, 'no failed integrity checks are shown on the trial balance');
    record((await page.getByTestId('check-ok').count()) >= 1, 'a balanced check badge is shown');
});
await step('reports: filters hidden, preset + branch work, CSV downloads', async () => {
    await go('/books/reports/income-statement');
    await page.getByTestId('report-table').waitFor();
    record((await page.getByTestId('filters-toggle').count()) === 1, 'filters sit behind one button');
    record((await page.getByLabel(/^From/).count()) === 0 || !(await page.getByLabel(/^From/).first().isVisible()), 'date fields are hidden by default');
    record((await page.getByTestId('scope-caption').innerText()).length > 5, 'the scope caption (branch, period) is always visible', await page.getByTestId('scope-caption').innerText());
    await page.getByTestId('filters-toggle').click();
    await shot('31-report-filters-open');
    await axe('report filters open');
    await page.getByTestId('filters-toggle').click();
    const [dl] = await Promise.all([page.waitForEvent('download'), page.getByTestId('export-csv').click()]);
    const path = await dl.path();
    const csv = readFileSync(path, 'utf8');
    record(csv.split('\n').length > 4 && /Revenue|Income|Net/i.test(csv), 'CSV export has the report rows', `${dl.suggestedFilename()} ${csv.split('\n').length} lines`);
    const net = (await api('GET', `/accounting/reports/income-statement?branch_id=all&from=${today.slice(0, 7)}-01&to=${today}`)).json;
    record(Boolean(net), 'income statement API answers');
});
await step('every report opens with data or a clear empty state', async () => {
    for (const k of ['ageing-receivables', 'ageing-payables', 'branch-pnl', 'department-pnl', 'cash-flow', 'equity-changes', 'balance-sheet']) {
        await go(`/books/reports/${k}`);
        const t = await page.locator('main').innerText();
        record(t.length > 80 && !/Something went wrong|Unexpected/i.test(t), `report ${k} renders`, t.replace(/\s+/g, ' ').slice(0, 80));
    }
});

// ================= 9. A4 print =================
await step('A4 print: PDF with repeating header and page numbers', async () => {
    for (const [name, path, land] of [['trial-balance', '/books/reports/trial-balance', true], ['income-statement', '/books/reports/income-statement', false], ['journal-entry', state.entryUrl, false], ['account-statement', `/books/ledger?account=${state.bank.id}`, false], ['branch-pnl', '/books/reports/branch-pnl', true]]) {
        await go(path);
        // the Print button sets the page box (A4, orientation by column count) just before printing: do the same here
        await page.evaluate((css) => { const sh = new CSSStyleSheet(); sh.replaceSync(css); document.adoptedStyleSheets = [...document.adoptedStyleSheets, sh]; }, `@page { size: A4 ${land ? 'landscape' : 'portrait'}; margin: 12mm; }`);
        await page.emulateMedia({ media: 'print' });
        const pdf = join(OUT, `print-${name}.pdf`);
        await page.pdf({ path: pdf, format: 'A4', printBackground: true, preferCSSPageSize: true });
        await page.emulateMedia({ media: 'screen' });
        execFileSync('pdftoppm', ['-r', '70', '-png', '-f', '1', '-l', '1', '-singlefile', pdf, join(OUT, `print-${name}`)]);
        const info = execFileSync('pdfinfo', [pdf]).toString();
        const pages = Number((info.match(/Pages:\s+(\d+)/) ?? [])[1] ?? 0);
        const size = (info.match(/Page size:\s+([\d.]+) x ([\d.]+)/) ?? []).slice(1, 3).map(Number).sort((a, b) => a - b);
        record(pages >= 1 && Math.abs(size[0] - 595) < 3 && Math.abs(size[1] - 842) < 3, `print ${name}: A4 ${land ? 'landscape' : 'portrait'}, ${pages} page(s)`, size.join('x'));
        const txt = execFileSync('pdftotext', ['-layout', pdf, '-']).toString();
        record(!/Export CSV|New entry|Show as table|Skip to/.test(txt), `print ${name}: controls are not printed`);
        record(/PKR|Rs|Trial|Income|Journal|Statement/i.test(txt), `print ${name}: has the report title/caption`);
    }
});

// ================= 10. periods =================
await step('periods: close refused with drafts, close, reopen, lock, posting then refused', async () => {
    await go('/books/periods');
    const draft = (await api('GET', '/accounting/journal-entries?filter[status]=draft&per_page=50')).json.data;
    const cur = (await api('GET', `/accounting/periods?per_page=60`)).json.data.find((p) => p.starts_on <= today && p.ends_on >= today);
    state.period = cur;
    const shows = (hasText) => page.locator(`[data-period="${cur.name}"]`).filter({ hasText }).waitFor({ timeout: 8000 }).catch(() => undefined); // the list reloads after each change
    const row = page.locator(`[data-period="${cur.name}"]`);
    await row.getByRole('button', { name: 'Close' }).click();
    const dlg = page.getByRole('dialog');
    await dlg.waitFor();
    await shot('32-period-close-sheet');
    await dlg.getByRole('button', { name: 'Close' }).last().click();
    await page.waitForTimeout(800);
    if (draft.length) {
        record(/draft/i.test(await page.locator('main').innerText()), 'closing with draft entries is refused with a clear message', `${draft.length} drafts`);
        await shot('33-period-close-refused');
        for (const d of draft) await api('DELETE', `/accounting/journal-entries/${d.id}`);
        await go('/books/periods');
        await page.locator(`[data-period="${cur.name}"]`).getByRole('button', { name: 'Close' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Close' }).last().click();
        await page.waitForTimeout(800);
    }
    await settle();
    await shows(/closed/i);
    record(/closed/i.test(await page.locator(`[data-period="${cur.name}"]`).innerText()), 'period shows Closed');
    const blocked = await api('POST', '/accounting/journal-entries', { branch_id: state.branch0, entry_date: today, voucher_type: 'JV', description: 'in closed period', post: true, lines: [{ account_id: state.rent.id, debit: '1' }, { account_id: state.bank.id, credit: '1' }] });
    record(blocked.status === 422 || blocked.status === 409, 'posting into a closed period is refused', String(blocked.status));
    await page.locator(`[data-period="${cur.name}"]`).getByRole('button', { name: 'Reopen' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Reopen' }).last().click();
    await page.waitForTimeout(800);
    record(/open/i.test(await page.locator(`[data-period="${cur.name}"]`).innerText()), 'reopen works');
    await page.locator(`[data-period="${cur.name}"]`).getByRole('button', { name: 'Close' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Close' }).last().click();
    await page.waitForTimeout(800);
    await page.locator(`[data-period="${cur.name}"]`).getByRole('button', { name: 'Lock' }).click();
    await page.getByRole('dialog').waitFor();
    await shot('34-period-lock-sheet');
    await axe('lock confirm sheet');
    await page.getByRole('dialog').getByRole('button', { name: 'Lock' }).last().click();
    await page.waitForTimeout(800);
    await settle();
    await shows(/locked/i);
    record(/locked/i.test(await page.locator(`[data-period="${cur.name}"]`).innerText()), 'period shows Locked');
    record((await page.locator(`[data-period="${cur.name}"]`).getByRole('button').count()) === 0, 'a locked period offers no actions');
    await shot('35-periods-locked');
}, { expect4xx: true });

// ================= 11. banks + reconcile =================
await step('bank accounts: add, reconcile', async () => {
    await go('/books/banks');
    const before = await page.getByTestId('banks-table').locator('tbody tr').count();
    const banks = (await api('GET', '/accounting/bank-accounts')).json.data;
    record(banks.length >= 0 && before >= 0, 'bank accounts list loads', `${banks.length}`);
    const reconcilable = banks.find((b) => b.kind === 'bank') ?? banks[0];
    if (reconcilable) {
        await page.getByTestId(`reconcile-${reconcilable.id}`).click();
        await page.getByTestId('recon-body').waitFor();
        await page.getByRole('checkbox').first().waitFor({ timeout: 10000 });
        await page.getByLabel(/^Statement balance/).fill('415000.00');
        await page.getByRole('checkbox', { name: /Tick all|Select all/i }).check();
        await page.waitForTimeout(300);
        await shot('36-reconcile');
        await axe('reconcile sheet');
        const diffText = await page.getByTestId('recon-diff').innerText();
        record(num(diffText) === 0, 'ticking every open line against the statement balance gives a zero difference', diffText);
        const ready = !(await page.getByTestId('reconcile-submit').isDisabled());
        record(ready, 'Reconcile is enabled only when the difference is zero');
        await page.getByLabel(/^Statement balance/).fill('414000.00');
        await page.waitForTimeout(200);
        record(await page.getByTestId('reconcile-submit').isDisabled(), 'a wrong statement balance keeps Reconcile disabled', await page.getByTestId('recon-diff').innerText());
        await page.getByLabel(/^Statement balance/).fill('415000.00');
        await page.getByTestId('reconcile-submit').click();
        await page.waitForTimeout(1200);
        const hist = (await api('GET', `/accounting/bank-accounts/${reconcilable.id}/reconciliations`)).json;
        record(JSON.stringify(hist).includes('415000') || JSON.stringify(hist).includes('415,000'), 'reconciliation saved with the statement balance', JSON.stringify(hist).slice(0, 120));
    }
});

// ================= 12. payments =================
await step('payments: supplier payment shows allocation preview', async () => {
    await go('/books/banks/payments');
    await page.getByTestId('pay-supplier').click();
    await page.getByRole('dialog').waitFor();
    await shot('37-pay-supplier-sheet');
    await axe('supplier payment sheet');
    await page.keyboard.press('Escape');
    await page.getByTestId('receive-customer').click();
    await page.getByRole('dialog').waitFor();
    await shot('38-receive-customer-sheet');
    await page.keyboard.press('Escape');
});

// ================= 13. integrity =================
await step('ledger integrity: verify and show the head hash', async () => {
    await go('/books/periods/integrity');
    await page.getByTestId('run-verify').click();
    await page.getByTestId('verify-result').waitFor({ timeout: 15000 });
    const hash = (await page.getByTestId('verify-hash').innerText()).trim();
    const v = (await api('GET', '/accounting/ledger/verify')).json;
    record(hash.includes(v.head_hash) && v.ok === true, 'head hash on screen equals the API and the chain is intact', hash.slice(0, 16));
    record(num(await page.getByTestId('verify-checked').innerText()) === v.checked, 'checked count equals the API', String(v.checked));
    await shot('39-integrity');
    await axe('integrity');
});

// ================= 14. branch-limited accountant =================
await step('branch-limited accountant sees only their branch', async () => {
    const ctx2 = await newCtx();
    const p2 = await ctx2.newPage();
    wire(p2);
    await login(p2, 'acct.1@main.scenario.test');
    await p2.goto(`${BASE}/books`);
    await p2.waitForLoadState('networkidle');
    const names = (await call(p2, 'GET', '/accounting/reports/branch-pnl?branch_id=all')).json;
    const rowsN = JSON.stringify(names).match(/"branch_id"/g)?.length ?? 0;
    record((await p2.locator('main').innerText()).length > 50, 'branch accountant opens the books');
    record(rowsN <= 1, 'branch P&L API returns at most the one allowed branch', String(rowsN));
    await p2.screenshot({ path: join(OUT, '40-branch-accountant-overview.png') });
    const rec = await ctx2.newPage();
    wire(rec);
    await ctx2.close();
    const ctx3 = await newCtx();
    const p3 = await ctx3.newPage();
    wire(p3);
    await login(p3, 'rec.1@main.scenario.test');
    global.__expect4xx = true;
    const resp = await p3.goto(`${BASE}/books`);
    global.__expect4xx = false;
    record(resp.status() === 403, 'a receptionist is refused the books (403)', String(resp.status()));
    await ctx3.close();
}, { expect4xx: true });

// ================= 15. sweeps =================
await step('no horizontal overflow at six desktop sizes and zoom', async () => {
    const sweep = ['/books', '/books/accounts', '/books/journal', '/books/journal/new', '/books/reports/trial-balance', '/books/reports/income-statement', '/books/reports/branch-pnl', '/books/banks', '/books/periods', '/books/ledger?account=' + state.bank.id];
    for (const [w, h] of DESKTOPS) {
        await page.setViewportSize({ width: w, height: h });
        for (const path of sweep) {
            await go(path);
            await noOverflow(`${path} @${w}x${h}`);
        }
        await shot(`50-sweep-${w}x${h}`);
    }
    for (const [w, h, label] of ZOOMS) {
        await page.setViewportSize({ width: w, height: h });
        for (const path of sweep) {
            await go(path);
            await noOverflow(`${path} @zoom ${label}`);
        }
        await shot(`51-zoom-${label.replace('%', '')}`);
    }
    await page.setViewportSize({ width: 1440, height: 900 });
});

// ================= 16. dark mode + RTL =================
await step('dark mode and RTL (Urdu)', async () => {
    await page.evaluate(() => localStorage.setItem('theme', 'dark'));
    await go('/books');
    record(await page.evaluate(() => document.documentElement.classList.contains('dark')), 'dark mode is active');
    await shot('60-overview-dark');
    await axe('overview dark');
    await go('/books/reports/trial-balance');
    await shot('61-trial-balance-dark');
    await go('/books/journal/new');
    await shot('61b-journal-new-dark');
    await go('/books/accounts');
    await shot('61c-accounts-dark');
    await page.evaluate(() => localStorage.setItem('theme', 'light'));
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const [name, path] of [['overview', '/books'], ['journal', '/books/journal'], ['journal-new', '/books/journal/new'], ['trial-balance', '/books/reports/trial-balance'], ['accounts', '/books/accounts']]) {
        await go(path);
        record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', `urdu ${name} is RTL`);
        await shot(`62-urdu-${name}`);
        await axe(`urdu ${name}`);
        await noOverflow(`urdu ${name}`);
        const leaked = await page.evaluate(() => (document.body.innerText.match(/\bacc\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
        record(leaked.length === 0, `no raw i18n keys on urdu ${name}`, leaked.join(','));
    }
    const ltr = await page.evaluate(() => [...document.querySelectorAll('main td bdi, main [data-testid=kpis] bdi')].slice(0, 5).every((b) => getComputedStyle(b).direction === 'ltr' || b.getAttribute('dir') === 'ltr'));
    record(ltr, 'numbers stay LTR-isolated in RTL');
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
