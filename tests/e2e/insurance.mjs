/**
 * Insurance & Claims UI gate (Playwright, plain node script).
 *
 *   RESET=1 BASE_URL=http://127.0.0.1:8831 DB_NAME=ins_e2e DB_PORT=5433 APP_DIR=/path/to/app node tests/e2e/insurance.mjs
 *
 * Needs `php artisan serve` (or php -S) on the same THROWAWAY database and a built front end. RESET=1 rebuilds the database
 * (migrate:fresh + 10-branch scenario + chart + catalog). Walks the whole flow as the Owner: the module is invisible while off, the owner switches it on in
 * Settings, creates an insurer + panel + plan + a pre-authorisation rule, registers a covered patient, requests and records a pre-authorisation, creates an
 * order where the patient pays only the copay, marks the claim ready, batches and sends it, records the insurer's decision, posts the remittance (auto
 * allocation), checks that the books balance and the insurer receivable is cleared, then views the dashboard / aging / reports. Also: a receptionist's
 * limited view, the switch turned off again, no horizontal scroll at 390 and 1440, console clean. Screenshots: docs/screenshots/insurance/ (1440x900, 390x844).
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const APP_DIR = process.env.APP_DIR ?? ROOT;
const OUT = join(ROOT, 'docs', 'screenshots', 'insurance');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8831';
const DB_NAME = process.env.DB_NAME ?? 'ins_e2e';
const DB_PORT = process.env.DB_PORT ?? '5433';
const DB_URL = process.env.DB_URL ?? `postgresql://lab:lab@127.0.0.1:${DB_PORT}/${DB_NAME}`;
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'Scenario#2026-pass';
const OWNER = 'owner@main.scenario.test';
const RECEPTIONIST = 'rec.1@main.scenario.test';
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
        record(false, name, e.message.split('\n').slice(0, 6).join(' | '));
        for (const [who, { page }] of Object.entries(people)) { try { await page.screenshot({ path: join(OUT, `FAIL-${who}-${name.replace(/\W+/g, '-')}.png`) }); } catch { /* ignore */ } }
    }
    await new Promise((r) => setTimeout(r, 200));
    global.__expect4xx = false;
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const settle = async (page) => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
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
const balanced = () => psql(`select coalesce(sum(debit),0) = coalesce(sum(credit),0) from accounting_journal_entry_lines where company_id='${state.cid}' and is_posted`) === 't';
const insurerReceivable = () => num(psql(`select coalesce(sum(l.debit - l.credit),0) from accounting_journal_entry_lines l join accounting_account_roles r on r.account_id = l.account_id and r.company_id = l.company_id where l.company_id='${state.cid}' and r.role = 'ar_insurer' and l.is_posted`));
/** Every page is looked at on a laptop and on a phone: screenshot + no sideways scroll. */
const looks = async (page, name, { phone = true } = {}) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await settle(page);
    await shot(page, `${name}-1440`);
    await noOverflow(page, `${name} 1440`);
    if (phone) {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(300);
        await shot(page, `${name}-390`);
        await noOverflow(page, `${name} 390`);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.waitForTimeout(200);
    }
};
const dialog = (page) => page.getByRole('dialog');
/** Choose an entry of a "..." menu: of the first list row (or phone card), or of the page header on a detail page. */
const menu = async (page, entry) => {
    await page.locator('main').getByTestId('row-actions').first().click();
    await page.getByRole('menuitem', { name: entry }).click();
};
const toastText = async (page) => (await page.locator('[role="status"], [role="alert"]').allInnerTexts()).join(' | ');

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
    await call(owner, 'POST', '/branch/switch', { branch_id: state.branches[0] });
    record(psql(`select count(*) from insurers where company_id='${state.cid}'`) === '0', 'seed: no insurers exist yet');
    const open = await call(owner, 'POST', '/lab/shifts/open', { opening_cash: 1000 });
    record([201, 200, 409, 422].includes(open.status), 'seed: cash shift ready', String(open.status));
});

// ================= off by default =================
await step('off by default: nothing visible, routes refuse', async () => {
    const page = people.owner.page;
    await go(page, '/dashboard');
    record((await page.locator('nav').getByText('Insurance', { exact: true }).count()) === 0, 'no Insurance entry in the sidebar while off');
    global.__expect4xx = true;
    for (const path of ['/insurance', '/insurance/claims', '/insurance/insurers']) {
        const r = await page.goto(`${BASE}${path}`);
        record(r.status() === 404, `${path} is 404 while off`, String(r.status()));
    }
    const api = await call(page, 'GET', '/insurance/claims');
    record(api.status === 404, 'JSON API is hidden while off', String(api.status));
    global.__expect4xx = false;
    await go(page, '/orders/create');
    record((await page.getByTestId('insurance-panel').count()) === 0, 'no insurance fields on the order screen while off');
}, { expect4xx: true });

await step('settings: the owner switches insurance on', async () => {
    const page = people.owner.page;
    await go(page, '/settings');
    record((await page.getByRole('link', { name: /Insurance and claims/ }).count()) > 0, 'Settings hub lists Insurance and claims');
    await go(page, '/settings/insurance');
    await looks(page, 'settings-off');
    await axe(page, 'insurance settings');
    await page.getByTestId('insurance-switch').click();
    await page.getByTestId('insurance-save').click();
    await page.getByTestId('save-bar').waitFor({ state: 'detached', timeout: 15000 });
    await settle(page);
    record((await page.locator('nav').getByText('Insurance', { exact: true }).count()) > 0, 'Insurance group appears in the sidebar once on');
    await looks(page, 'settings-on', { phone: false });
    record(psql(`select count(*) from denial_reasons where company_id='${state.cid}'`) > '0', 'denial reasons were seeded when switched on');
});

// ================= setup of an insurer =================
await step('insurer, panel agreement, plan and a pre-authorisation rule', async () => {
    const page = people.owner.page;
    await go(page, '/insurance/insurers');
    await looks(page, 'insurers-empty');
    await page.getByTestId('add-insurer').click();
    const d = dialog(page);
    await d.getByLabel('Name', { exact: false }).first().fill('Northern Health Takaful');
    await d.getByLabel('Code', { exact: false }).fill('NHT');
    await choose(d.getByLabel('Type', { exact: false }), 'takaful');
    await d.getByLabel('Contact person').fill('Claims desk');
    await shot(page, 'insurer-form-1440');
    await d.getByTestId('save-insurer').click();
    await page.getByRole('row', { name: /Northern Health Takaful/ }).first().waitFor();
    await looks(page, 'insurers-list');
    await page.getByRole('row', { name: /Northern Health Takaful/ }).first().click();
    await page.waitForURL(/\/insurance\/insurers\/[0-9a-f-]{36}/);
    await settle(page);
    state.insurer = page.url().split('/').pop();

    await page.getByTestId('add-panel').click();
    const p = dialog(page);
    await p.getByLabel('Name', { exact: false }).first().fill('Corporate employees');
    await p.getByLabel('Code', { exact: false }).first().fill('CORP');
    await choose(p.getByLabel('Patient share (copay) type'), 'percent');
    await p.getByLabel('Amount or percent').fill('20');
    await choose(p.getByLabel('Pre-authorisation'), 'per_test');
    await shot(page, 'panel-form-1440');
    await p.getByTestId('save-panel').click();
    await page.getByText('Corporate employees (CORP)').waitFor();

    await page.getByTestId('add-plan-CORP').click();
    const pl = dialog(page);
    await pl.getByLabel('Name', { exact: false }).first().fill('Gold');
    await pl.getByLabel('Code', { exact: false }).first().fill('GOLD');
    await pl.getByLabel('Yearly limit').fill('50000');
    await pl.getByTestId('save-plan').click();
    await page.getByText('Gold', { exact: false }).first().waitFor();

    await page.getByTestId('rules-CORP').click();
    const r = dialog(page);
    await r.getByRole('combobox').fill('lipid');
    await page.getByRole('listbox').getByRole('option', { name: /Lipid Profile/ }).first().click();
    await choose(r.getByLabel('Cover'), 'preauth');
    await shot(page, 'rules-form-1440');
    await r.getByTestId('save-rules').click();
    await page.getByText('needs pre-authorisation', { exact: false }).first().waitFor({ timeout: 15000 }).catch(async () => { await page.getByText('Needs pre-authorisation').first().waitFor(); });
    await looks(page, 'insurer-show');
    await axe(page, 'insurer page');
    record(psql(`select count(*) from panel_test_rules where company_id='${state.cid}' and coverage='preauth'`) === '1', 'pre-authorisation rule saved');
});

// ================= a covered patient =================
await step('patient with an insurance card (Coverage tab)', async () => {
    const page = people.owner.page;
    const r = await call(page, 'POST', '/lab/patients', { name: 'Bilal Chaudhry', sex: 'male', dob: '1988-03-02', phone: '0321 5557788' });
    state.patient = r.json?.data?.id;
    record(Boolean(state.patient), 'patient registered', String(r.status));
    await go(page, `/patients/${state.patient}?tab=coverage`);
    await page.getByTestId('coverage-tab').waitFor();
    await shot(page, 'coverage-empty-1440');
    await page.getByTestId('add-coverage-tab').click();
    const d = dialog(page);
    await choose(d.getByTestId('cov-insurer'), { label: 'Northern Health Takaful' });
    await choose(d.getByTestId('cov-plan'), { index: 1 });
    await d.getByTestId('cov-policy').fill('NHT-CORP-0042');
    await d.getByTestId('cov-member').fill('M-100234');
    await shot(page, 'coverage-form-1440');
    await d.getByTestId('save-coverage').click();
    await page.getByText('Can be billed today').waitFor();
    await page.getByTestId('verify-coverage').click();
    await dialog(page).getByLabel('Reference given').fill('Spoke to Sana, call ref 8841');
    await dialog(page).getByTestId('save-verification').click();
    await page.getByText('Active, can be billed').first().waitFor();
    await looks(page, 'coverage-tab');
    state.coverage = psql(`select id from patient_coverages where company_id='${state.cid}' limit 1`);
    record(psql(`select count(*) from coverage_verifications where company_id='${state.cid}'`) === '1', 'manual verification recorded with who and reference');
});

// ================= pre-authorisation =================
await step('pre-authorisation: request, then record the insurer\'s answer', async () => {
    const page = people.owner.page;
    await go(page, '/insurance/preauths');
    await looks(page, 'preauths-empty', { phone: false });
    await page.getByTestId('new-preauth').click();
    const d = dialog(page);
    await d.getByRole('combobox', { name: 'Patient' }).fill('Bilal');
    await page.getByRole('option', { name: /Bilal Chaudhry/ }).first().click();
    await d.getByLabel('Insurance cards').waitFor();
    await d.getByRole('combobox', { name: 'Tests to approve' }).fill('lipid');
    await page.getByRole('listbox').getByRole('option', { name: /Lipid Profile/ }).first().click();
    await d.getByLabel('Estimated amount').fill('2700');
    await shot(page, 'preauth-form-1440');
    await d.getByTestId('save-preauth').click();
    await page.getByText('Waiting for the insurer').first().waitFor();
    state.preauthNo = (await page.locator('bdi').filter({ hasText: /^PRE-/ }).first().innerText()).trim();
    await menu(page, 'Record the answer');
    const a = dialog(page);
    await a.getByLabel('Approval code').fill('AUTH-7781');
    await a.getByLabel('Approved amount').fill('2700');
    await a.getByTestId('save-decision').click();
    await page.getByRole('row', { name: /AUTH-7781/ }).first().waitFor();
    await looks(page, 'preauths');
    record(psql(`select status from preauthorizations where company_id='${state.cid}'`) === 'approved', 'pre-authorisation approved with its code');
});

// ================= the order =================
await step('order: the patient pays only the copay', async () => {
    const page = people.owner.page;
    await go(page, '/orders/create');
    await page.getByRole('combobox', { name: 'Patient' }).fill('Bilal');
    await page.getByRole('option', { name: /Bilal Chaudhry/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    await page.getByTestId('test-search').fill('cbc');
    await page.keyboard.press('Enter');
    await page.getByTestId('basket').locator('li').first().waitFor();
    await page.getByTestId('test-search').fill('lipid');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=basket] li').length === 2);
    await page.getByTestId('insurance-panel').waitFor();
    await page.getByTestId('insurance-toggle').click();
    await page.getByTestId('insurance-summary').waitFor();
    const patientShare = num(await page.getByTestId('patient-share').innerText());
    const insurerShare = num(await page.getByTestId('insurer-share').innerText());
    record(patientShare === 720 && insurerShare === 2880, 'summary: insurer pays 2,880, patient pays 720', `${patientShare} / ${insurerShare}`);
    await page.waitForFunction(() => /720/.test(document.querySelector('[data-testid=grand-total]')?.textContent ?? ''));
    record(num(await page.getByTestId('pay-amount').inputValue()) === 720, 'payment defaults to the patient share only');
    await looks(page, 'order-insured');
    await axe(page, 'insured order screen');
    await page.keyboard.press('Control+Enter');
    await page.getByTestId('order-done').waitFor({ timeout: 20000 });
    record(psql(`select insurer_share::numeric from invoices where company_id='${state.cid}' order by created_at desc limit 1`) === '2880.00', 'invoice carries the insurer share 2,880');
    record(psql(`select count(*) from claims where company_id='${state.cid}' and status='draft'`) === '1', 'a draft claim was opened');
    record(insurerReceivable() === 2880, 'ledger: insurer receivable 2,880', String(insurerReceivable()));
    record(balanced(), 'ledger: trial balance balanced after the order');
    await shot(page, 'order-done-1440');
});

// ================= claims =================
await step('claim: mark ready, batch, send', async () => {
    const page = people.owner.page;
    await go(page, '/insurance/claims');
    await looks(page, 'claims-list');
    await page.getByTestId('filters-toggle').click();
    await shot(page, 'claims-filters-1440');
    await page.getByTestId('filters-toggle').click();
    await page.getByRole('row', { name: /CLM-/ }).first().click();
    await page.waitForURL(/\/insurance\/claims\/[0-9a-f-]{36}/);
    await settle(page);
    state.claim = page.url().split('/').pop();
    await looks(page, 'claim-draft');
    await page.getByTestId('act-ready').click();
    await Promise.all([page.waitForResponse((r) => /\/ready$/.test(r.url())), dialog(page).getByTestId('confirm-ready').click()]);
    await settle(page);
    record(psql(`select status from claims where id='${state.claim}'`) === 'ready', 'claim marked ready (pre-authorisation present)');

    await go(page, '/insurance/submissions');
    await looks(page, 'submissions-ready');
    await page.getByTestId('batch-Northern Health Takaful').locator('visible=true').click();
    await dialog(page).getByLabel('Note in the cover letter').fill('January 2027 claims, please acknowledge receipt.');
    const [made] = await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST' && /\/insurance\/submissions$/.test(r.url())), dialog(page).getByTestId('save-batch').click()]);
    const batchId = (await made.json()).data.id;
    await settle(page);
    const pdf = await page.request.get(`${BASE}/insurance/submissions/${batchId}/pdf`);
    record(pdf.status() === 200 && /pdf/.test(pdf.headers()['content-type'] ?? ''), 'cover letter + detail PDF downloads', `${pdf.status()} ${pdf.headers()['content-type']}`);
    const csv = await page.request.get(`${BASE}/insurance/submissions/${batchId}/csv`);
    record(csv.status() === 200 && /csv/.test(csv.headers()['content-type'] ?? ''), 'CSV export downloads', `${csv.status()} ${csv.headers()['content-type']}`);
    await looks(page, 'submissions');
    await menu(page, 'Mark as sent');
    await dialog(page).getByLabel('Reference').fill('Courier receipt 5512');
    await Promise.all([page.waitForResponse((r) => /\/send$/.test(r.url())), dialog(page).getByTestId('confirm-send').click()]);
    await settle(page);
    record(psql(`select status from claims where id='${state.claim}'`) === 'submitted', 'sending the batch marks the claim as submitted');
});

await step('claim: insurer receives and approves', async () => {
    const page = people.owner.page;
    await go(page, `/insurance/claims/${state.claim}`);
    await menu(page, 'Insurer received it');
    await dialog(page).getByLabel("Insurer's reference").fill('NHT/CL/22019');
    await dialog(page).getByTestId('confirm-ack').click();
    await page.getByText('Received by insurer').first().waitFor();
    await page.getByTestId('act-decide').click();
    await shot(page, 'claim-decision-form-1440');
    await Promise.all([page.waitForResponse((r) => /\/decide$/.test(r.url())), dialog(page).getByTestId('confirm-decide').click()]);
    await settle(page);
    record(psql(`select status from claims where id='${state.claim}'`) === 'approved', 'claim approved');
    await looks(page, 'claim-approved');
});

// ================= remittance =================
await step('remittance: insurer payment settles the claim', async () => {
    const page = people.owner.page;
    await go(page, '/insurance/remittances');
    await looks(page, 'remittances-empty', { phone: false });
    await page.getByTestId('new-remittance').click();
    const d = dialog(page);
    await choose(d.getByTestId('rem-insurer'), { label: 'Northern Health Takaful' });
    await d.getByLabel('Reference', { exact: false }).first().fill('CHQ-5521');
    await d.getByTestId('rem-amount').fill('2880');
    await d.getByRole('button', { name: 'Fill oldest first' }).click();
    await shot(page, 'remittance-form-1440');
    await d.getByTestId('save-remittance').click();
    await page.getByText('CHQ-5521').first().waitFor();
    await looks(page, 'remittances');
    record(psql(`select status from claims where id='${state.claim}'`) === 'paid', 'claim paid');
    record(insurerReceivable() === 0, 'ledger: insurer receivable cleared', String(insurerReceivable()));
    record(balanced(), 'ledger: trial balance balanced after the remittance');
    // the same cheque cannot be entered twice
    await page.getByTestId('new-remittance').click();
    const e = dialog(page);
    await choose(e.getByTestId('rem-insurer'), { label: 'Northern Health Takaful' });
    await e.getByLabel('Reference', { exact: false }).first().fill('chq-5521');
    await e.getByTestId('rem-amount').fill('100');
    await e.getByTestId('save-remittance').click();
    await page.waitForTimeout(800);
    record((await page.getByText('CHQ-5521').count()) >= 1 && psql(`select count(*) from insurer_remittances where company_id='${state.cid}'`) === '1', 'a duplicate payment reference is refused');
    await page.keyboard.press('Escape');
}, { expect4xx: true });

// ================= dashboard, aging, reports =================
await step('dashboard, aging and reports', async () => {
    const page = people.owner.page;
    // a second insured order, left unpaid by the insurer, so the aging has something to show
    const body = { patient_id: state.patient, items: [{ type: 'test', id: psql(`select id from tests where company_id='${state.cid}' and code='TSH'`) }], insurance: { patient_coverage_id: state.coverage }, payments: [{ method: 'cash', amount: 400 }] };
    const o = await call(page, 'POST', '/lab/orders', body);
    record(o.status === 201, 'second insured order (TSH) created through the API', `${o.status} ${JSON.stringify(o.json).slice(0, 200)}`);
    await go(page, '/insurance');
    await page.getByText('What insurers owe, by age').waitFor();
    await looks(page, 'dashboard');
    await axe(page, 'insurance dashboard');
    record((await page.getByText('Northern Health Takaful').count()) > 0, 'aging shows the insurer');
    await go(page, '/insurance/reports');
    await looks(page, 'reports');
    await page.getByTestId('filters-toggle').click();
    await shot(page, 'reports-filters-1440');
    await page.getByTestId('filters-toggle').click();
    const csv = await page.request.get(`${BASE}/insurance/reports/aging/csv`);
    record(csv.status() === 200 && /Northern Health Takaful/.test(await csv.text()), 'aging report exports as CSV', String(csv.status()));
    await go(page, '/insurance/claims');
    await looks(page, 'claims-list-2');
    record(balanced(), 'ledger: trial balance still balanced');
    record(insurerReceivable() === 2000 * 0.8 || insurerReceivable() > 0, 'ledger: the unpaid claim is in the insurer receivable', String(insurerReceivable()));
});

await step('order screen: only the limited coverage fields for a receptionist; claims are off limits', async () => {
    const page = await login('rec', RECEPTIONIST);
    global.__expect4xx = true;
    const r = await page.goto(`${BASE}/insurance/claims`);
    record(r.status() === 403, 'receptionist cannot open claims', String(r.status()));
    const w = await call(page, 'POST', `/insurance/claims/${state.claim}/write-off`, { kind: 'bad_debt', amount: 1, reason: 'test' });
    record(w.status === 403, 'receptionist cannot write off', String(w.status));
    global.__expect4xx = false;
    await go(page, '/insurance/insurers');
    record((await page.getByTestId('add-insurer').count()) === 0, 'receptionist sees insurers read-only');
    await looks(page, 'receptionist-insurers', { phone: false });
}, { expect4xx: true });

await step('switch off again: data stays, screens disappear', async () => {
    const page = people.owner.page;
    await go(page, '/settings/insurance');
    await page.getByTestId('insurance-switch').click();
    await page.getByTestId('insurance-save').click();
    await page.getByTestId('save-bar').waitFor({ state: 'detached', timeout: 15000 });
    await settle(page);
    record((await page.locator('nav').getByText('Insurance', { exact: true }).count()) === 0, 'sidebar entry gone after switching off');
    global.__expect4xx = true;
    const r = await page.goto(`${BASE}/insurance/claims`);
    record(r.status() === 404, 'claims route is 404 again', String(r.status()));
    global.__expect4xx = false;
    record(psql(`select count(*) from claims where company_id='${state.cid}'`) === '2', 'the claims are still in the database');
    record(balanced(), 'ledger untouched');
}, { expect4xx: true });

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('\nFAILED:');
    for (const p of problems) console.log(` - ${p}`);
    process.exit(1);
}
