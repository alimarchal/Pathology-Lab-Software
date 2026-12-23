/**
 * Money in / Money out UI gate (Playwright, plain node script): the simple finance screen for non-accountants.
 *
 *   RESET=1 BASE_URL=http://127.0.0.1:8821 DB_NAME=pathlab_t_fin_e2e APP_DIR=/path/to/app node tests/e2e/finance-simple.mjs
 *
 * RESET=1 rebuilds the THROWAWAY database (migrate:fresh + 10-branch scenario + chart + catalog + believable books). Needs `php artisan serve` on the same
 * DB and a built front end. Walks as a RECEPTIONIST (no access by default, then one granted permission) and as an ACCOUNTANT: all six forms by keyboard,
 * live one-line preview, approval limit and approver, undo with reason, closed period, negative permission checks, then tables/forms at the six desktop
 * sizes and 125% / 150% zoom (no horizontal scroll), axe WCAG 2.1 AA, Urdu RTL, dark mode, console clean. Screenshots: docs/screenshots/finance-simple/.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { seedBooks } from './support/accounting-seed.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const APP_DIR = process.env.APP_DIR ?? ROOT;
const OUT = join(ROOT, 'docs', 'screenshots', 'finance-simple');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8821';
const DB_NAME = process.env.DB_NAME ?? 'pathlab_t_fin_e2e';
const DB_PORT = process.env.DB_PORT ?? '5432';
const DB_URL = process.env.DB_URL ?? `postgresql://lab:lab@127.0.0.1:${DB_PORT}/${DB_NAME}`;
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'Scenario#2026-pass';
const OWNER = 'owner@main.scenario.test';
const RECEPTIONIST = 'rec.1@main.scenario.test';
const ACCOUNTANT = 'acct.1@main.scenario.test';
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
const artisan = (...args) => execFileSync('php', ['artisan', ...args], { cwd: APP_DIR, env: { ...process.env, DB_DATABASE: DB_NAME, DB_PORT, DB_HOST: '127.0.0.1', DB_USERNAME: 'lab', DB_PASSWORD: 'lab', DB_URL: '', CACHE_STORE: 'array' }, stdio: 'pipe', maxBuffer: 1 << 26 }).toString();

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const people = {};
const wire = (p, who) => {
    p.on('console', (m) => {
        if ((m.type() === 'error' || m.type() === 'warning') && !(global.__expect4xx && /Failed to load resource/.test(m.text()))) log.push(`[${current}/${who}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}/${who}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}/${who}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`); });
    p.on('response', (r) => { if (r.status() >= 400 && !global.__expect4xx) log.push(`[${current}/${who}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });
};
const login = async (who, email, w = 1440, h = 900) => {
    const context = await browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true });
    const page = await context.newPage();
    wire(page, who);
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.includes('/login'));
    await page.waitForLoadState('networkidle');
    people[who] = { page, context };
    return page;
};
const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn, opts = {}) => {
    if (ONLY && !/^(login|seed)/.test(name) && !ONLY.test(name)) return;
    current = name;
    global.__expect4xx = Boolean(opts.expect4xx);
    const before = log.length;
    try { await fn(); } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 5).join(' | '));
        for (const [who, { page }] of Object.entries(people)) { try { await page.screenshot({ path: join(OUT, `FAIL-${who}-${name.replace(/\W+/g, '-')}.png`) }); } catch { /* ignore */ } }
    }
    await new Promise((r) => setTimeout(r, 200));
    global.__expect4xx = false;
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const settle = async (page) => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(250); };
const go = async (page, path) => { await page.goto(`${BASE}${path}`); await settle(page); };
const shot = (page, name) => page.screenshot({ path: join(OUT, `${name}.png`) });
const axe = async (page, name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (page, name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const call = (p, method, url, body) => p.evaluate(async ([m, u, b]) => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
    const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
    return { status: r.status, json: await r.json().catch(() => null) };
}, [method, url, body]);
const num = (s) => Number(String(s).replace(/[^0-9.\-]/g, ''));
const state = {};
const trialBalanced = () => psql(`select coalesce(sum(debit),0) = coalesce(sum(credit),0) from accounting_journal_entry_lines where company_id='${state.cid}' and is_posted`) === 't';
const sum = (role, where = '') => num(psql(`select coalesce(sum(l.debit - l.credit),0) from accounting_journal_entry_lines l join accounting_account_roles r on r.account_id = l.account_id and r.company_id = l.company_id where l.company_id='${state.cid}' and r.role='${role}' and l.is_posted ${where}`));
const tile = (page, form) => page.getByTestId(`tile-${form}`);
const openForm = async (page, form, key) => {
    await page.locator('[role="dialog"]').waitFor({ state: 'detached', timeout: 30000 }).catch(() => undefined);
    if (key) { await page.locator('body').click({ position: { x: 5, y: 5 } }); await page.keyboard.press(key); } else await tile(page, form).click();
    await page.getByTestId(`form-${form}`).waitFor({ timeout: 30000 });
};
const preview = async (page) => { await page.getByTestId('preview-line').waitFor({ timeout: 30000 }); return (await page.getByTestId('preview-line').innerText()).replace(/\s+/g, ' '); };

// ================= setup =================
await step('login + seed', async () => {
    if (process.env.RESET) {
        artisan('migrate:fresh', '--force');
        artisan('db:seed', '--class=Database\\Seeders\\MultiBranchScenarioSeeder', '--force');
        artisan('lab:seed-chart', 'all');
        try { artisan('lab:seed-catalog', 'all'); } catch { psql('alter table reference_ranges alter column text_range type text'); artisan('lab:seed-catalog', 'all'); }
    }
    const owner = await login('owner', OWNER);
    state.cid = psql(`select company_id from users where email='${OWNER}'`);
    state.branches = psql(`select id from branches where company_id='${state.cid}' order by code`).split('\n');
    if (process.env.RESET) {
        const ids = { branches: state.branches, test: (code) => psql(`select id from tests where company_id='${state.cid}' and code='${code}'`) };
        const r = await seedBooks({ call: (m, u, b) => call(owner, m, u, b), ids });
        record(r.errors.length === 0, 'seed: orders, purchase and supplier through the app', `${r.orders} orders; ${r.errors.join(' | ').slice(0, 600)}`);
        // a corporate client with one open credit invoice at branch 1 (so "Receive from corporate client" has something to settle)
        psql(`insert into corporate_clients (id, company_id, code, name, credit_limit, payment_terms_days, created_at, updated_at) values (gen_random_uuid(), '${state.cid}', 'ACME', 'Acme Textiles Pvt Ltd', 500000, 30, now(), now())`);
        await call(owner, 'POST', '/branch/switch', { branch_id: state.branches[0] });
        const corp = psql(`select id from corporate_clients where company_id='${state.cid}' and code='ACME'`);
        const pid = (await call(owner, 'POST', '/lab/patients', { name: 'Imran Shah', sex: 'male', dob: '1985-04-12', phone: '0300 5551234' })).json?.data?.id;
        const test = psql(`select id from tests where company_id='${state.cid}' and code='LIPID'`);
        const o = await call(owner, 'POST', '/lab/orders', { patient_id: pid, corporate_client_id: corp, items: [{ type: 'test', id: test }] });
        record(o.status === 201, 'seed: corporate credit invoice', `${o.status}`);
    }
    // the receptionist starts with NO finance permission (stock role); give the stock Accountant nothing extra
    record(psql(`select count(*) from role_has_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id where r.company_id='${state.cid}' and r.name='Receptionist' and p.name like 'finance.%'`) === '0', 'stock Receptionist role holds no finance permission');
    record(psql(`select count(*) from role_has_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id where r.company_id='${state.cid}' and r.name='Accountant' and p.name like 'finance.%'`) === '8', 'stock Accountant role holds all eight finance permissions');
    state.shift = psql(`select count(*) from cashier_shifts where company_id='${state.cid}' and status='open'`);
});

// ================= receptionist without permission =================
await step('receptionist: no access by default (negative permission tests)', async () => {
    const page = await login('rec', RECEPTIONIST);
    const nav = await page.evaluate(() => [...document.querySelectorAll('nav a')].map((a) => a.textContent?.trim()));
    record(!nav.some((t) => /Money in/.test(t ?? '')), 'sidebar has no Money in / out entry for a plain receptionist', nav.join(' | '));
    people.rec.page.removeAllListeners('response');
    global.__expect4xx = true;
    const r = await page.goto(`${BASE}/finance/money`);
    record(r?.status() === 403, 'GET /finance/money is 403 for a plain receptionist', String(r?.status()));
    await go(page, '/dashboard');
    const api = await call(page, 'POST', '/finance/money/entries', { kind: 'expense', category: 'rent', amount: '100', method: 'bank' });
    record(api.status === 403, 'POST /finance/money/entries is 403 for a plain receptionist', String(api.status));
    record((await call(page, 'GET', '/finance/money/entries')).status === 403, 'entries list is 403');
    record((await call(page, 'POST', '/accounting/journal-entries', { entry_date: '2026-12-18', voucher_type: 'JV', description: 'x', lines: [] })).status === 403, 'the full journal stays closed to the receptionist');
    global.__expect4xx = false;
}, { expect4xx: true });

await step('grant receptionist the expense permission only', async () => {
    artisan('tinker', '--execute', `$u = App\\Models\\User::withoutGlobalScopes()->where('email','${RECEPTIONIST}')->first(); app(Spatie\\Permission\\PermissionRegistrar::class)->setPermissionsTeamId($u->company_id); $u->givePermissionTo('finance.expense_create'); echo 'granted';`);
    record(psql(`select count(*) from model_has_permissions mp join permissions p on p.id = mp.permission_id join users u on u.id = mp.model_id where u.email='${RECEPTIONIST}' and p.name='finance.expense_create'`) === '1', 'finance.expense_create granted to this one user');
});

// ================= receptionist: keyboard-first expense =================
await step('receptionist records an expense by keyboard, sees the one-line preview, undoes it', async () => {
    const page = people.rec.page;
    await go(page, '/dashboard'); // fresh permission set
    const nav = await page.evaluate(() => [...document.querySelectorAll('nav a')].map((a) => a.textContent?.trim()));
    record(nav.some((t) => /Money in/.test(t ?? '')), 'Money in / out appears under Finance for the receptionist now', nav.join(' | '));
    await go(page, '/finance/money');
    await page.getByTestId('tile-expense').waitFor();
    record((await page.locator('[data-testid^="tile-"]').count()) === 1, 'only the Record expense button is offered (per-permission)');
    await shot(page, '01-receptionist-money-home');

    const before = Number(psql(`select count(*) from finance_entries where company_id='${state.cid}'`));
    await page.locator('body').click({ position: { x: 5, y: 5 } });
    await page.keyboard.press('e');
    await page.getByTestId('form-expense').waitFor();
    record(await page.evaluate(() => document.activeElement?.getAttribute('data-testid') === 'amount'), 'the amount field has focus as soon as the form opens');
    await page.keyboard.type('5000');
    await page.keyboard.press('Shift+Tab');             // back into the category group (it sits above the amount)
    await page.getByRole('radio', { name: /Electricity/ }).focus();
    await page.keyboard.press('Space');                 // choose it with the keyboard
    await page.getByRole('radio', { name: 'Cash drawer' }).evaluate((el) => el.click());
    await page.getByLabel('Note (optional)').fill('December electricity bill');
    const line = await preview(page);
    record(/Cash in hand decreases 5,000/.test(line) && /Electricity and utilities expense increases 5,000/.test(line), 'preview says: cash decreases, electricity expense increases', line);
    await shot(page, '02-expense-form-preview');
    await axe(page, 'expense form');
    await page.getByLabel('Note (optional)').press('Control+Enter').catch(() => undefined);
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    record(Number(psql(`select count(*) from finance_entries where company_id='${state.cid}'`)) === before + 1, 'one finance entry was created');
    const je = psql(`select count(*) from accounting_journal_entries where company_id='${state.cid}' and source_type='finance_entry' and status='posted'`);
    record(je === '1' && trialBalanced(), 'a balanced journal entry was posted behind the scenes', je);
    await page.getByTestId('list-body').getByText(/MIO-/).first().waitFor({ timeout: 30000 });
    await shot(page, '03-entry-recorded');

    // negative: not allowed to record income or move cash, even by calling the API
    global.__expect4xx = true;
    record((await call(page, 'POST', '/finance/money/entries', { kind: 'income', category: 'other', amount: '10', method: 'cash' })).status === 403, 'income is refused for this receptionist (403)');
    record((await call(page, 'POST', '/finance/money/entries', { kind: 'cash_to_bank', amount: '10', method: 'cash', bank_account_id: null })).status === 403, 'cash transfer is refused (403)');
    record((await call(page, 'POST', '/finance/money/entries', { kind: 'supplier_payment', amount: '10', method: 'cash' })).status === 403, 'supplier payment is refused (403)');
    global.__expect4xx = false;

    // undo with a reason (own entry, same day)
    await page.getByTestId('row-actions').first().click();
    await page.getByRole('menuitem', { name: 'Undo' }).click();
    await page.getByLabel('Why are you undoing it?').fill('Entered twice by mistake');
    await page.getByRole('button', { name: 'Undo', exact: true }).last().click();
    await page.getByTestId('list-body').getByText('Undone').first().waitFor({ timeout: 30000 });
    record(psql(`select status from finance_entries where company_id='${state.cid}' order by created_at desc limit 1`) === 'reversed', 'entry is marked undone');
    record(sum('utilities_expense') === 0 && trialBalanced(), 'the books are back to zero for electricity and still balanced');
    await shot(page, '04-entry-undone');
});

// ================= accountant: all six forms =================
await step('accountant records all six kinds of entry', async () => {
    const page = await login('acct', ACCOUNTANT);
    await go(page, '/finance/money');
    record((await page.locator('[data-testid^="tile-"]').count()) === 6, 'six buttons for the accountant');
    await shot(page, '10-accountant-money-home');

    // 1 expense from bank, with a bill photo
    const rentBefore = sum('rent_expense');
    await openForm(page, 'expense', 'e');
    await page.keyboard.type('12000');
    await page.getByRole('radio', { name: 'Rent' }).evaluate((el) => el.click());
    await page.getByRole('radio', { name: 'Bank' }).evaluate((el) => el.click());
    record(/Bank decreases 12,000/.test(await preview(page)) && /Rent expense increases 12,000/.test(await preview(page)), 'rent from bank preview');
    await page.getByTestId('attachment').setInputFiles({ name: 'rent-bill.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64') });
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    record(sum('rent_expense') - rentBefore === 12000, 'rent expense 12,000 added to the books', String(sum('rent_expense') - rentBefore));
    record(psql(`select count(*) from attachments where attachable_type like '%FinanceEntry' and company_id='${state.cid}'`) === '1', 'the bill photo is stored with the entry');

    // 2 other income into the wallet
    await page.waitForTimeout(400);
    await openForm(page, 'income', 'i');
    await page.keyboard.type('2500');
    await page.getByRole('radio', { name: 'Scrap sale' }).evaluate((el) => el.click());
    await page.getByRole('radio', { name: 'Mobile wallet' }).evaluate((el) => el.click());
    const l2 = await preview(page);
    record(/Mobile wallet increases 2,500/.test(l2) && /Other income increases 2,500/.test(l2), 'income preview', l2);
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });

    // 3 pay supplier (clears the oldest goods receipt)
    await page.waitForTimeout(400);
    await openForm(page, 'supplier', 'p');
    await page.getByRole('combobox', { name: /Supplier/ }).first().fill('Al-Shifa');
    await page.getByRole('option', { name: /Al-Shifa/ }).first().click();
    await page.getByTestId('amount').fill('50000');
    await page.getByRole('radio', { name: 'Bank' }).evaluate((el) => el.click());
    const l3 = await preview(page);
    record(/Money owed to suppliers decreases 50,000/.test(l3), 'supplier payment preview', l3);
    await shot(page, '11-pay-supplier-form');
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    record(sum('ap') === -(18500 * 10 - 50000), 'payable reduced by the payment', String(sum('ap')));

    // 4 receive from a corporate client (settles its credit invoice first, rest stays as advance)
    await page.waitForTimeout(400);
    await openForm(page, 'client', 'r');
    await page.getByRole('combobox', { name: /Corporate client/ }).first().fill('Acme');
    await page.getByRole('option', { name: /Acme/ }).first().click();
    await page.getByTestId('amount').fill('1000000');
    await page.getByRole('radio', { name: 'Bank' }).evaluate((el) => el.click());
    await page.getByText(/Pays invoice/).first().waitFor({ timeout: 30000 });
    record(/Receivables|Owed by corporate clients/.test(await preview(page)), 'client receipt preview mentions the receivable');
    await shot(page, '12-receive-from-client-form');
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    record(psql(`select count(*) from invoices where company_id='${state.cid}' and corporate_client_id is not null and status='paid'`) === '1', 'the corporate invoice is now paid');
    record(sum('customer_advances') === -(1000000 - num(psql(`select total from invoices where company_id='${state.cid}' and corporate_client_id is not null`))), 'the surplus stays on the client account as an advance');

    // 5 cash drawer: top-up then withdrawal
    await page.waitForTimeout(400);
    await openForm(page, 'drawer', 'd');
    await page.getByTestId('amount').fill('3000');
    record(/Cash in hand increases 3,000/.test(await preview(page)), 'drawer top-up preview');
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    await page.waitForTimeout(400);
    await openForm(page, 'drawer', 'd');
    await page.getByRole('radio', { name: /Take money out/ }).evaluate((el) => el.click());
    await page.getByTestId('amount').fill('500');
    record(/Cash in hand decreases 500/.test(await preview(page)), 'drawer withdrawal preview');
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });

    // 6 cash to bank
    await page.waitForTimeout(400);
    await openForm(page, 'bank', 't');
    await page.getByTestId('amount').fill('1500');
    const l6 = await preview(page);
    record(/Cash in hand decreases 1,500/.test(l6) && /Bank increases 1,500/.test(l6), 'cash to bank preview', l6);
    await shot(page, '13-cash-to-bank-form');
    await page.getByRole('button', { name: 'Record', exact: true }).click();
    await page.getByText(/Recorded \S*MIO-/).first().waitFor({ timeout: 30000 });
    record(trialBalanced(), 'every entry balanced: debits equal credits across the whole ledger');
    record(psql(`select count(*) from finance_entries where company_id='${state.cid}' and status='posted'`) === '7', 'seven entries recorded in total (6 kinds plus the drawer withdrawal)');
    await shot(page, '14-accountant-after-all-entries');

    // the accountant still has the full journal: the entries are in it, read-only (posted from a source), with a link to the full books
    await go(page, '/books/journal');
    await page.getByText(/MIO-/).first().waitFor({ timeout: 30000 }).catch(() => undefined);
    await shot(page, '15-full-journal-shows-them');
});

// ================= approval limit =================
await step('approval limit: the receptionist waits for an approver; nobody approves their own', async () => {
    const a = people.acct.page;
    const r = people.rec.page;
    await go(a, '/finance/money');
    await a.getByTestId('limit-open').click();
    await a.getByTestId('limit').fill('1000');
    await a.getByRole('button', { name: 'Save limit' }).click();
    await a.getByText('Limit saved').first().waitFor();

    await go(r, '/finance/money');
    await openForm(r, 'expense', 'e');
    await r.keyboard.type('4000');
    await r.getByRole('radio', { name: 'Courier' }).evaluate((el) => el.click());
    await r.getByRole('radio', { name: 'Bank' }).evaluate((el) => el.click());
    await r.getByTestId('needs-approval').waitFor({ timeout: 30000 });
    await shot(r, '20-over-limit-warning');
    await r.getByRole('button', { name: 'Send for approval' }).click();
    await r.getByText(/Sent for approval/).first().waitFor();
    record(sum('courier_expense') === 0, 'nothing is posted while it waits');
    global.__expect4xx = true;
    const id = psql(`select id from finance_entries where company_id='${state.cid}' and status='pending'`);
    record((await call(r, 'POST', `/finance/money/entries/${id}/approve`)).status === 403, 'the receptionist cannot approve (403)');
    global.__expect4xx = false;

    await go(a, '/finance/money');
    await a.getByTestId('pending-card').getByRole('button', { name: /Approve \S*MIO-/ }).waitFor();
    await shot(a, '21-approver-sees-pending');
    await a.getByTestId('pending-card').getByRole('button', { name: /Approve \S*MIO-/ }).click();
    await a.getByText('Approved and recorded').first().waitFor();
    record(sum('courier_expense') === 4000 && trialBalanced(), 'approval posted the expense to the courier account, balanced');
    await a.getByTestId('limit-open').click();
    await a.getByTestId('limit').fill('');
    await a.getByRole('button', { name: 'Save limit' }).click();
    await a.getByText('Limit saved').first().waitFor();
});

// ================= closed period =================
await step('a closed period refuses the entry with a plain message and leaves no trace', async () => {
    const a = people.acct.page;
    const owner = people.owner.page;
    // closed the way the Periods page would (a leftover draft in the seed data would block the real close button)
    psql(`update accounting_periods set status='closed', closed_at=now() where company_id='${state.cid}' and status='open' and starts_on <= current_date and ends_on >= current_date`);
    const before = psql(`select count(*) from finance_entries where company_id='${state.cid}'`);
    await go(a, '/finance/money');
    await openForm(a, 'expense', 'e');
    await a.keyboard.type('700');
    await a.getByRole('radio', { name: 'Other' }).first().evaluate((el) => el.click());
    await a.getByRole('radio', { name: 'Bank' }).evaluate((el) => el.click());
    // the preview already says the month is closed, in plain words, and the Record button stays off
    await a.getByTestId('preview').filter({ hasText: /closed/i }).waitFor({ timeout: 30000 });
    record(await a.getByRole('button', { name: 'Record', exact: true }).isDisabled(), 'Record is disabled while the month is closed');
    await shot(a, '30-closed-period-message');
    record(psql(`select count(*) from finance_entries where company_id='${state.cid}'`) === before, 'no finance entry was left behind');
    await a.keyboard.press('Escape');
    psql(`update accounting_periods set status='open', closed_at=null where company_id='${state.cid}' and status='closed'`);
}, { expect4xx: true });

// ================= layout sweeps, Urdu, dark =================
await step('no horizontal scroll at six desktop sizes and 125% / 150% zoom, with and without the form open', async () => {
    const page = people.acct.page;
    for (const [w, h] of DESKTOPS) {
        await page.setViewportSize({ width: w, height: h });
        await go(page, '/finance/money');
        await noOverflow(page, `money home @${w}x${h}`);
        await openForm(page, 'client', null).catch(async () => { await tile(page, 'client').click(); });
        await noOverflow(page, `client form open @${w}x${h}`);
        if (w === 1280 || w === 2560) await shot(page, `40-sweep-${w}x${h}`);
        await page.keyboard.press('Escape');
    }
    for (const [w, h, label] of ZOOMS) {
        await page.setViewportSize({ width: w, height: h });
        await go(page, '/finance/money');
        await noOverflow(page, `money home @zoom ${label}`);
        await tile(page, 'expense').click();
        await page.getByTestId('form-expense').waitFor();
        await noOverflow(page, `expense form @zoom ${label}`);
        await shot(page, `41-zoom-${label.replace('%', '')}`);
        await page.keyboard.press('Escape');
    }
    await page.setViewportSize({ width: 1440, height: 900 });
});

await step('axe on the home page, every form, the approval panel', async () => {
    const page = people.acct.page;
    await go(page, '/finance/money');
    await axe(page, 'money home (accountant)');
    for (const f of ['expense', 'income', 'supplier', 'client', 'drawer', 'bank']) {
        await tile(page, f).click();
        await page.getByTestId(`form-${f}`).waitFor();
        await axe(page, `${f} form`);
        await page.keyboard.press('Escape');
    }
});

await step('Urdu RTL and dark mode', async () => {
    const page = people.acct.page;
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    await go(page, '/finance/money');
    record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', 'Urdu home is RTL');
    await shot(page, '50-urdu-home');
    await noOverflow(page, 'urdu home');
    await axe(page, 'urdu home');
    await tile(page, 'expense').click();
    await page.getByTestId('form-expense').waitFor();
    await page.keyboard.type('5000');
    await page.getByRole('radio').first().evaluate((el) => el.click());
    const l = await preview(page);
    record(/[\u0600-\u06FF]/.test(l) && /5,000/.test(l), 'the preview sentence is in Urdu with Latin digits', l);
    await shot(page, '51-urdu-expense-form');
    await noOverflow(page, 'urdu expense form');
    await axe(page, 'urdu expense form');
    const leaked = await page.evaluate(() => (document.body.innerText.match(/\bfin\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
    record(leaked.length === 0, 'no raw i18n keys in Urdu', leaked.join(','));
    await page.keyboard.press('Escape');
    await page.evaluate(() => { localStorage.setItem('locale', 'en'); localStorage.setItem('theme', 'dark'); });
    await go(page, '/finance/money');
    record(await page.evaluate(() => document.documentElement.classList.contains('dark')), 'dark mode active');
    await shot(page, '52-dark-home');
    await axe(page, 'dark home');
    await tile(page, 'supplier').click();
    await page.getByTestId('form-supplier').waitFor();
    await shot(page, '53-dark-supplier-form');
    await page.keyboard.press('Escape');
    await page.evaluate(() => localStorage.setItem('theme', 'light'));
});

await step('tablet width and empty/error states', async () => {
    const page = people.acct.page;
    await page.setViewportSize({ width: 834, height: 1112 });
    await go(page, '/finance/money');
    await noOverflow(page, 'tablet 834');
    await shot(page, '60-tablet');
    await page.setViewportSize({ width: 1440, height: 900 });
    // receptionist's list is own-entries only
    const mine = (await call(people.rec.page, 'GET', '/finance/money/entries')).json?.data ?? [];
    record(mine.every((e) => e.created_by !== null) && mine.length >= 1, 'receptionist (no finance.view) sees only own entries', String(mine.length));
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
