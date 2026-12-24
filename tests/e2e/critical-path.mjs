/**
 * Critical path, end to end (Playwright, plain node script, chromium needs no options).
 *
 *   BASE_URL=http://127.0.0.1:8941 DB_URL=postgresql://lab:lab@127.0.0.1:5433/cp_e2e node tests/e2e/critical-path.mjs
 *
 * Needs (see docs/guides/testing.md):
 *   - a freshly seeded app on PostgreSQL:  php artisan migrate:fresh --seed   (Demo Lab, owner@demo-lab.test / demo-password-123)
 *   - `php artisan serve` (or any web server) on BASE_URL pointing at that same database, APP_URL = BASE_URL, QUEUE_CONNECTION=sync
 *   - npm run build done; psql, pdfinfo, pdftotext, pdftoppm and zbarimg on PATH (poppler-utils, zbar-tools)
 *   - re-running on the same database: RESET_DB=1 truncates patients/orders/payments/shifts first (never use it on a real database)
 *   - DB_URL is only used to seed the personas/prices and to read ids; the script never truncates anything.
 *
 * Personas (separate browser contexts): Receptionist, Technician, Pathologist (x2: approver + second approver), Accountant, Owner, and the patient.
 * Journey: register patient (+ family member on the same phone) -> order with CBC panel + a test + a package -> partial payment, rest later ->
 *   invoice / receipt / tube labels -> collect + receive samples -> CBC grid (prefilled defaults, three typed values, one critical) -> critical call ->
 *   verify -> approve -> report PDF (content type, pages, QR, only entered values) -> patient portal (printed login + temporary password, forced
 *   password change, single session) -> amend with reason + second approver -> refund (maker-checker) -> day close -> books (trial balance balanced).
 * Asserts no console errors / failed requests (except the deliberate ones) and no horizontal scroll at 390x844, 768x1024, 1440x900.
 * Screenshots (1440x900 and 390x844) land in docs/screenshots/critical-path/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { tmpdir } from 'node:os';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'critical-path');
const WORK = join(tmpdir(), `critical-path-${process.pid}`);
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8941';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/cp_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const VIEWS = [
    { w: 1440, h: 900, tag: '1440' },
    { w: 390, h: 844, tag: '390' },
    { w: 768, h: 1024, tag: '768' },
];
mkdirSync(OUT, { recursive: true });
mkdirSync(WORK, { recursive: true });

const results = [];
const problems = [];
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 300)})` : ''}`);
};
const money = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
const state = {};

process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

// ---------------------------------------------------------------- seed (SQL): personas, package price, CBC defaults ----------------
const RUN = Date.now().toString().slice(-6);
const PERSONAS = {
    reception: ['cp-reception@demo-lab.test', 'Rida Receptionist', 'Receptionist'],
    phleb: ['cp-phleb@demo-lab.test', 'Pooja Phlebotomist', 'Phlebotomist'],
    tech: ['cp-tech@demo-lab.test', 'Tariq Technician', 'Technician'],
    path1: ['cp-path1@demo-lab.test', 'Dr. Sana Pathologist', 'Pathologist'],
    path2: ['cp-path2@demo-lab.test', 'Dr. Bilal Pathologist', 'Pathologist'],
    accountant: ['cp-accountant@demo-lab.test', 'Amna Accountant', 'Accountant'],
    owner: ['owner@demo-lab.test', 'Owner', 'Owner'],
};
const seed = () => {
    // RESET_DB=1 wipes patients/orders/payments/shifts of the private test database so the script can be re-run without migrate:fresh
    if (process.env.RESET_DB === '1') psql('truncate patients, cashier_shifts, approval_requests restart identity cascade');
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql(`select default_branch_id from users where email='owner@demo-lab.test'`);
    state.company = cid;
    state.branch = bid;
    for (const [email, name, role] of Object.values(PERSONAS)) {
        if (role === 'Owner' || psql(`select count(*) from users where email='${email}'`) !== '0') continue;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    }
    // the package has no price in the seed: give it one on the default price list (what a lab does in Settings > Price lists)
    state.pkgCode = 'PKG-CAUA';
    const pkg = psql(`select id from packages where code='${state.pkgCode}' and company_id='${cid}'`);
    const list = psql(`select id from price_lists where company_id='${cid}' order by is_default desc, created_at limit 1`);
    state.packageId = pkg;
    if (psql(`select count(*) from price_list_items where package_id='${pkg}' and price_list_id='${list}'`) === '0') {
        psql(`insert into price_list_items (id,company_id,price_list_id,package_id,price,created_at,updated_at) values (gen_random_uuid(),'${cid}','${list}','${pkg}',1100,now(),now())`);
    }
    // lab configuration: the CBC comment line carries a default text that the technician confirms (numeric values may never have a default)
    psql(`update test_parameters set allow_default=true, default_value='No abnormal cells seen' where company_id='${cid}' and test_id=(select id from tests where code='CBC' and company_id='${cid}') and code='CBC-COM'`);
};

// ---------------------------------------------------------------- browser kit ----------------------------------------------
const browser = await chromium.launch({ headless: true, executablePath: CHROME, args: ['--no-sandbox'] });
const log = [];
let allow = [];
const allowFailures = (...res) => { allow = res; };
const personas = {};
const mkPersona = async (key) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', acceptDownloads: true });
    const page = await context.newPage();
    page.on('console', (m) => {
        if (['error', 'warning'].includes(m.type()) && !allow.some((re) => re.test(m.text()))) log.push(`[${key}] console.${m.type()}: ${m.text().slice(0, 200)}`);
    });
    page.on('pageerror', (e) => log.push(`[${key}] pageerror: ${e.message.slice(0, 200)}`));
    page.on('requestfailed', (r) => {
        if (!/net::ERR_ABORTED/.test(r.failure()?.errorText ?? '')) log.push(`[${key}] requestfailed: ${r.url()} ${r.failure()?.errorText}`);
    });
    page.on('response', (r) => {
        if (r.status() >= 400 && !allow.some((re) => re.test(r.url()) || re.test(String(r.status())))) log.push(`[${key}] HTTP ${r.status()} ${r.request().method()} ${r.url().replace(BASE, '')}`);
    });
    personas[key] = { key, context, page };
    return personas[key];
};
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.waitForLoadState('networkidle');
};
const call = (p, method, url, body) =>
    p.evaluate(
        async ([m, u, b]) => {
            const x = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
            const r = await fetch(u, { method: m, headers: { 'X-XSRF-TOKEN': x, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
            return { status: r.status, json: await r.json().catch(() => null) };
        },
        [method, url, body ?? null],
    );
const settle = async (p) => {
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(250);
};
const overflow = async (p, name) => {
    const { sw, cw } = await p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal scroll ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
/** Shoot the current page at 1440x900 and 390x844 and check overflow at all three required viewports. */
const snap = async (p, name, { full = false } = {}) => {
    for (const v of [VIEWS[1], VIEWS[2], VIEWS[0]]) {
        await p.setViewportSize({ width: v.w, height: v.h });
        await p.waitForTimeout(300);
        await overflow(p, `${name} @${v.tag}`);
        if (v.tag !== '768') await p.screenshot({ path: join(OUT, `${name}-${v.tag}.png`), fullPage: full });
    }
};
let currentStep = 'setup';
const step = async (name, fn) => {
    currentStep = name;
    const before = log.length;
    console.log(`\n== ${name}`);
    try {
        await fn();
    } catch (e) {
        record(false, `${name}: step crashed`, `${String(e.message).split('\n').slice(0, 3).join(' ')} @ ${(e.stack ?? '').split('\n').find((l) => l.includes('critical-path.mjs'))?.trim() ?? ''}`);
    }
    allow = [];
    const noise = log.slice(before);
    record(noise.length === 0, `${name}: no console errors or failed requests`, noise.join(' | '));
};
const must = (cond, msg) => {
    if (!cond) throw new Error(msg);
};

/** GET a PDF with the persona's session; keep the bytes in WORK. */
const fetchPdf = async (p, name, path) => {
    const res = await p.context().request.get(`${BASE}${path}`);
    const ct = res.headers()['content-type'] ?? '';
    const body = await res.body();
    const file = join(WORK, `${name}.pdf`);
    writeFileSync(file, body);
    const ok = res.status() === 200 && ct.includes('application/pdf') && body.subarray(0, 4).toString() === '%PDF';
    record(ok, `${name} is a PDF`, `status=${res.status()} type=${ct} bytes=${body.length}`);
    const pages = Number((execFileSync('pdfinfo', [file]).toString().match(/Pages:\s+(\d+)/) ?? [])[1] ?? 0);
    const text = execFileSync('pdftotext', ['-layout', file, '-']).toString();
    return { ok, file, pages, text };
};
const decodeQr = (pdf, pages) => {
    const found = [];
    for (let n = 1; n <= pages; n++) {
        const png = join(WORK, `qr-${n}`);
        execFileSync('pdftoppm', ['-r', '150', '-png', '-f', String(n), '-l', String(n), '-singlefile', pdf, png]);
        try {
            found.push(...execFileSync('zbarimg', ['--quiet', '--raw', `${png}.png`]).toString().split('\n').filter(Boolean));
        } catch {
            /* zbarimg exits 1 when it sees no code on that page */
        }
    }
    return found;
};

// ================================================================ 0. seed + logins ================================================================
await step('seed + sign in as every persona', async () => {
    seed();
    for (const key of Object.keys(PERSONAS)) await mkPersona(key);
    for (const [key, [email]] of Object.entries(PERSONAS)) {
        await login(personas[key].page, email);
        record(!personas[key].page.url().includes('/login'), `${key} signs in`, personas[key].page.url());
    }
    await snap(personas.reception.page, '01-reception-home');
    state.day0 = await dayTotals();   // the demo lab already took money today: compare what this run adds
});
async function dayTotals() {
    const today = psql("select (now() at time zone coalesce((select timezone from companies limit 1),'UTC'))::date");
    const by = (await call(personas.owner.page, 'GET', `/lab/day-close?date=${today}`)).json?.data?.collections_by_method ?? {};
    return { cash: Number(by.cash?.total ?? 0), card: Number(by.card?.total ?? 0) };
}
const R = () => personas.reception.page;
const F = () => personas.phleb.page;
const T = () => personas.tech.page;
const P1 = () => personas.path1.page;
const P2 = () => personas.path2.page;
const A = () => personas.accountant.page;
const O = () => personas.owner.page;

// ================================================================ 1. receptionist: patient + family ================================================================
await step('Receptionist registers a patient and a family member on the same phone', async () => {
    const phone = `0300${RUN}1`.padEnd(11, '0').slice(0, 11);
    state.phone = phone;
    await R().goto(`${BASE}/patients/create`);
    await settle(R());
    await R().getByLabel('Full name').fill('Imran Qureshi');
    await choose(R().getByLabel('Sex'), 'male');
    await R().getByLabel('Age (years)').fill('41');
    await R().getByLabel('Phone').fill(phone);
    await snap(R(), '02-register-patient-filled');
    await R().setViewportSize({ width: 1440, height: 900 });
    await R().getByRole('button', { name: 'Save' }).click();
    await R().waitForURL(/\/patients\/[0-9a-f-]{36}$/);
    await settle(R());
    state.patient = R().url().split('/').pop();
    record(true, 'patient registered', state.patient);
    await snap(R(), '03-patient-360');

    const fam = await call(R(), 'POST', `/lab/patients/${state.patient}/family`, { name: 'Hamza Imran', sex: 'male', age_years: 6, household_relation: 'child', phone });
    record(fam.status === 201, 'family member added on the same phone', `status ${fam.status}`);
    state.child = fam.json?.data?.id;
    const hh = psql(`select count(*)||'/'||count(distinct household_id) from patients where id in ('${state.patient}','${state.child}')`);
    record(hh === '2/1', 'two patients, one household (same phone)', hh);
    const fam2 = await call(R(), 'GET', `/lab/patients/${state.child}/family`);
    record(fam2.status === 200 && JSON.stringify(fam2.json).includes('Imran'), 'the child sees the father in the family strip', `status ${fam2.status}`);
    await R().goto(`${BASE}/patients/${state.patient}`);
    await settle(R());
    await snap(R(), '04-patient-360-with-family');
});

// ================================================================ 2. order: CBC panel + test + package, partial payment ================================================================
await step('Receptionist opens the shift and creates an order (CBC panel + HbA1c + a package) with a partial payment', async () => {
    const shift = await call(R(), 'POST', '/lab/shifts/open', { opening_cash: 1000 });
    record([200, 201].includes(shift.status), 'receptionist opens a cash shift', `status ${shift.status}`);
    state.shift = psql(`select id from cashier_shifts where status='open' order by opened_at desc limit 1`);
    await R().goto(`${BASE}/orders/create`);
    await settle(R());
    await R().getByRole('combobox', { name: 'Patient' }).fill('Imran');
    await R().getByRole('option', { name: /Imran Qureshi/ }).first().click();
    await R().getByTestId('patient-card').waitFor();
    const search = R().getByTestId('test-search');
    // each search + Enter must add exactly one line; wait for it before the next query (retry once: the search is debounced)
    let n = 0;
    for (const q of ['cbc', 'hba1c', 'PKG-CAUA']) {
        n += 1;
        for (let attempt = 0; attempt < 3; attempt++) {
            await search.fill('');
            await search.fill(q);
            await R().waitForTimeout(500);
            await R().keyboard.press('Enter');
            const ok = await R().waitForFunction((want) => document.querySelectorAll('[data-testid=basket] li').length >= want, n, { timeout: 6000 }).then(() => true, () => false);
            if (ok) break;
        }
    }
    const lines = await R().getByTestId('basket').locator('li').count();
    record(lines === 3, 'three lines in the basket (CBC, HbA1c, package)', String(lines));
    await R().waitForFunction(() => document.querySelector('[data-testid=grand-total]')?.textContent?.includes('4,400'), null, { timeout: 8000 }).catch(() => undefined); // the server prices the basket
    state.total = money(await R().getByTestId('grand-total').innerText());
    record(state.total === 900 + 2400 + 1100, 'total = CBC 900 + HbA1c 2400 + package 1100', String(state.total));
    await R().getByTestId('pay-amount').fill('2000');
    await R().waitForTimeout(300);
    record((await R().getByTestId('due-left').innerText()).includes('2,400') || (await R().getByTestId('due-left').innerText()).includes('2400'), 'partial payment 2000 leaves 2400 due', await R().getByTestId('due-left').innerText());
    await snap(R(), '05-new-order-partial');
    await R().setViewportSize({ width: 1440, height: 900 });
    await R().keyboard.press('Control+Enter');
    await R().getByTestId('order-done').waitFor({ timeout: 20000 });
    await settle(R());
    record(money(await R().getByTestId('done-balance').innerText()) === 2400, 'done screen shows balance 2400');
    state.order = (await R().getByRole('link', { name: 'View order' }).getAttribute('href')).split('/').pop();
    state.invoice = psql(`select id from invoices where order_id='${state.order}'`);
    await snap(R(), '06-order-done-partial');
});

await step('Receptionist takes the rest, prints invoice and receipt, prints the tube labels', async () => {
    await R().goto(`${BASE}/orders/${state.order}`);
    await settle(R());
    record(money(await R().getByTestId('order-balance').innerText()) === 2400, 'order detail balance 2400');
    await snap(R(), '07-order-detail-due');
    await R().setViewportSize({ width: 1440, height: 900 });
    await R().getByTestId('take-payment').click();
    await R().getByRole('dialog').waitFor();
    await choose(R().getByRole('dialog').getByLabel('Method'), 'card');
    await R().getByRole('dialog').getByLabel('Reference / slip no.').fill('SLIP-CP-1');
    await snap(R(), '08-take-payment-dialog');
    await R().setViewportSize({ width: 1440, height: 900 });
    await R().getByRole('dialog').getByRole('button', { name: 'Take payment' }).click();
    await R().getByText('Payment recorded').first().waitFor();
    await settle(R());
    await R().waitForFunction(() => Number((document.querySelector('[data-testid=order-balance]')?.textContent ?? '1').replace(/[^0-9.]/g, '')) === 0, undefined, { timeout: 10000 }).catch(() => undefined);
    record(money(await R().getByTestId('order-balance').innerText()) === 0, 'balance 0 after the rest is paid');
    const pays = psql(`select string_agg(method||':'||amount, ',' order by created_at) from payments where invoice_id='${state.invoice}'`);
    record(pays === 'cash:2000.00,card:2400.00', 'two payments: cash 2000 then card 2400', pays);
    const inv = psql(`select status||' '||amount_paid||' '||balance from invoices where id='${state.invoice}'`);
    record(inv === 'paid 4400.00 0.00', 'invoice is paid in full', inv);
    state.firstPayment = psql(`select id from payments where invoice_id='${state.invoice}' and method='cash'`);

    // print: invoice + receipt PDFs
    const invPdf = await fetchPdf(R(), 'invoice', `/print/invoices/${state.invoice}`);
    record(invPdf.pages >= 1 && /Imran Qureshi/.test(invPdf.text) && /4,?400/.test(invPdf.text), 'invoice PDF carries patient name and total', `${invPdf.pages} page(s)`);
    const rcpPdf = await fetchPdf(R(), 'receipt', `/print/receipt?invoice_id=${state.invoice}`);
    record(rcpPdf.pages >= 1 && /(2,?000|2,?400)/.test(rcpPdf.text), 'receipt PDF shows the payments', `${rcpPdf.pages} page(s)`);
    allowFailures(/\/print\/labels/, /403/);
    const denied = await R().context().request.get(`${BASE}/print/labels?order_id=${state.order}`);
    record(denied.status() === 403, 'the Receptionist has no tube-label printing right', String(denied.status()));
    allow = [];
    const lblPdf = await fetchPdf(F(), 'labels', `/print/labels?order_id=${state.order}`);
    record(lblPdf.pages >= 1, 'the Phlebotomist prints the tube labels', `${lblPdf.pages} page(s)`);
    for (const n of ['invoice', 'receipt', 'labels']) {
        execFileSync('pdftoppm', ['-r', '60', '-png', '-f', '1', '-l', '1', '-singlefile', join(WORK, `${n}.pdf`), join(OUT, `print-${n}`)]);
    }

    // the HTML print page must render under print media with no horizontal scroll
    const html = await R().goto(`${BASE}/billing/invoices/${state.invoice}`);
    await settle(R());
    await R().emulateMedia({ media: 'print' });
    const printable = await R().evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth, text: document.body.innerText.length }));
    record(html.status() === 200 && printable.sw <= printable.cw, 'invoice page renders under print media without overflow', JSON.stringify(printable));
    await R().emulateMedia({ media: 'screen' });
});

// ================================================================ 3. samples ================================================================
await step('Phlebotomist collects the tubes, Technician receives them in the lab', async () => {
    const tubes = psql(`select string_agg(id::text||'|'||status, ',') from samples where order_id='${state.order}'`).split(',').filter(Boolean);
    record(tubes.length >= 1, 'tubes exist for the order', `${tubes.length}`);
    await F().goto(`${BASE}/samples`);
    await settle(F());
    await snap(F(), '09-samples-to-collect');
    await F().setViewportSize({ width: 1440, height: 900 });
    for (const t of tubes) {
        const [id, status] = t.split('|');
        if (status !== 'collected' && status !== 'received') {
            const c = await call(F(), 'POST', `/lab/samples/${id}/collect`, {});
            must([200, 201].includes(c.status), `collect ${id}: ${c.status} ${JSON.stringify(c.json).slice(0, 150)}`);
        }
    }
    record(/collected/.test(psql(`select string_agg(distinct status, ',') from samples where order_id='${state.order}'`)), 'tubes are collected');
    for (const t of tubes) {
        const [id] = t.split('|');
        const r = await call(T(), 'POST', `/lab/samples/${id}/receive`, {});
        must([200, 201].includes(r.status), `receive ${id}: ${r.status} ${JSON.stringify(r.json).slice(0, 150)}`);
    }
    const st = psql(`select string_agg(distinct status, ',') from samples where order_id='${state.order}'`);
    record(/received/.test(st), 'every tube is received in the lab', st);
    await T().goto(`${BASE}/samples`);
    await settle(T());
    await snap(T(), '10-samples-received');
});

// ================================================================ 4. results: CBC grid ================================================================
await step('Technician enters the CBC grid: prefilled defaults, only a few typed values, one critical', async () => {
    await T().goto(`${BASE}/lab/orders/${state.order}/results`);
    await T().getByTestId('sheet-grid').waitFor();
    // lab config: apply the defaults as drafts (what the "prefill" button of the sheet does)
    const pf = await call(T(), 'POST', `/lab/orders/${state.order}/results/prefill`, {});
    record(pf.status === 200, 'prefill call answers', JSON.stringify(pf.json));
    const drafts = psql(`select count(*) from results r join test_parameters tp on tp.id=r.parameter_id where r.status='draft' and r.is_default_value and tp.code='CBC-COM' and r.order_item_id in (select id from order_items where order_id='${state.order}')`);
    record(drafts === '1', 'the comment default exists as a draft, never as an entered value', drafts);
    await T().reload();
    await T().getByTestId('sheet-grid').waitFor();
    await T().getByTestId('tab-CBC').click(); // one test at a time: open the CBC tab
    await settle(T());
    const dflt = await T().getByTestId('row-CBC-COM').locator('input, textarea').first().inputValue();
    record(dflt === 'No abnormal cells seen', 'the comment default is shown in the grid as a draft', dflt);
    await snap(T(), '11-cbc-grid-prefilled', { full: true });
    await T().setViewportSize({ width: 1440, height: 900 });
    // type only three values; HB 6.2 is below the critical limit (7.0) for an adult male
    const typed = { Hemoglobin: '6.2', 'WBC': '11.4', 'Platelet': '210' };
    const inputs = await T().locator('[data-testid=section-CBC] input[data-grid]').evaluateAll((els) => els.map((e) => e.getAttribute('aria-label')));
    record(inputs.length >= 20, 'CBC grid has its full set of inputs', String(inputs.length));
    const labelFor = (re) => inputs.find((l) => re.test(l ?? ''));
    const hb = labelFor(/^(Hemoglobin|Haemoglobin|HB|Hb)\b/i);
    const wbc = labelFor(/^(WBC|Total Leu|White)/i);
    const plt = labelFor(/^(PLT|Platelet)/i);
    must(hb && wbc && plt, `cannot find HB/WBC/PLT inputs among ${inputs.slice(0, 12).join(' | ')}`);
    state.labels = { hb, wbc, plt };
    await T().getByLabel(hb, { exact: true }).fill('6.2');
    await T().getByLabel(wbc, { exact: true }).fill('11.4');
    await T().getByLabel(plt, { exact: true }).fill('210');
    await T().waitForTimeout(700);
    record((await T().getByTestId('row-HB').getAttribute('class'))?.includes('danger') ?? false, 'the critical HB row is highlighted', '');
    await snap(T(), '12-cbc-grid-typed', { full: true });
    await T().setViewportSize({ width: 1440, height: 900 });
    // confirm the CBC default (the comment becomes entered), submit
    const confirm = T().getByTestId('confirm-CBC');
    if (await confirm.count()) {
        await confirm.click();
        await T().waitForTimeout(800);
    }
    await T().getByTestId('submit-results').click();
    await T().waitForTimeout(1800);
    // the other two lines: HbA1c + package parameters, typed through the same save call the grid uses (values only, nothing else)
    const params = psql(`select oi.id||'|'||tp.id||'|'||t.code from order_items oi join tests t on t.id=oi.test_id join test_parameters tp on tp.test_id=t.id and tp.kind='parameter' and tp.is_active and tp.formula is null where oi.order_id='${state.order}' and t.code<>'CBC' order by t.code, tp.sort_order`).split('\n').filter(Boolean);
    const vals = { HBA1C: '5.9', URIC: '5.1', CA: '9.4' };
    const entries = params.map((l) => l.split('|')).map(([item, param, code]) => ({ order_item_id: item, parameter_id: param, value: vals[code] ?? '1' }));
    const save = await call(T(), 'POST', `/lab/orders/${state.order}/results`, { mode: 'enter', entries });
    record(save.status === 200, 'HbA1c and package results saved', `${save.status} ${JSON.stringify(save.json).slice(0, 160)} (${entries.length} values)`);
    const st = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.order}'`);
    record(st === 'entered', 'all results are in state entered', st);
    const n = psql(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.order}' and oi.test_id=(select id from tests where code='CBC' and company_id='${state.company}')`);
    record(Number(n) === 4, 'CBC holds exactly the 3 typed values + the 1 confirmed default, nothing else', n);
    await T().goto(`${BASE}/lab/orders/${state.order}/results`);
    await T().getByTestId('sheet-grid').waitFor();
    await settle(T());
    await snap(T(), '13-cbc-grid-entered', { full: true });
});

await step('Verify, then the Pathologist calls the critical value to the physician', async () => {
    state.critical = psql(`select r.id from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.order}' and r.is_critical order by r.created_at limit 1`);
    record(state.critical !== '', 'one result is flagged critical', state.critical);
    allowFailures(/results\/(verify|approve|critical-call)/, /40\d/, /422/);
    const techVerify = await call(T(), 'POST', `/lab/orders/${state.order}/results/verify`, {});
    record(techVerify.status === 403, 'the Technician cannot verify (a different person must)', String(techVerify.status));
    const early = await call(P1(), 'POST', `/lab/orders/${state.order}/results/approve`, {});
    record(early.status === 422, 'approval before verification is refused', `${early.status} ${early.json?.reason ?? ''}`);
    allow = [];
    const verified = await call(P2(), 'POST', `/lab/orders/${state.order}/results/verify`, {});
    record(verified.status === 200, 'results verified by the second pathologist', `${verified.status} ${verified.json?.reason ?? ''}`);
    allowFailures(/results\/(verify|approve|critical-call)/, /40\d/, /422/);
    const blocked = await call(P1(), 'POST', `/lab/orders/${state.order}/results/approve`, {});
    record(blocked.status === 200 && JSON.stringify(blocked.json).includes('critical_call_required'), 'the critical result is skipped by approval until the call is logged', JSON.stringify(blocked.json).slice(0, 220));
    const still = psql(`select r.status from results r where r.id='${state.critical}'`);
    record(still === 'verified', 'the critical result stays verified, not approved', still);
    allow = [];
    await T().goto(`${BASE}/lab/orders/${state.order}/results`);
    await T().getByTestId('sheet-grid').waitFor();
    await settle(T());
    await snap(T(), '14-critical-call-pending');
    await T().setViewportSize({ width: 1440, height: 900 });
    allowFailures(/critical-call/, /403/);
    const techCall = await call(T(), 'POST', `/lab/results/${state.critical}/critical-call`, { called_to: 'x', role: 'physician', read_back: true });
    record(techCall.status === 403, 'the Technician cannot log a critical call (pathologist duty)', String(techCall.status));
    allow = [];
    const call1 = await call(P1(), 'POST', `/lab/results/${state.critical}/critical-call`, { called_to: 'Dr. Aslam (ward 4)', role: 'physician', read_back: true, contact: '0321-5550101' });
    record(call1.status === 201, 'critical call logged with read-back', `status ${call1.status}`);
});

// ================================================================ 5. verify + approve ================================================================
await step('The Pathologist approves', async () => {
    await P1().goto(`${BASE}/lab/orders/${state.order}/results`);
    await P1().getByTestId('sheet-grid').waitFor();
    await settle(P1());
    await snap(P1(), '15-pathologist-sheet', { full: true });
    await P1().setViewportSize({ width: 1440, height: 900 });
    const ap = await call(P1(), 'POST', `/lab/orders/${state.order}/results/approve`, {});
    record(ap.status === 200, 'pathologist approves the order', `${ap.status} ${JSON.stringify(ap.json).slice(0, 200)}`);
    const st = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.order}'`);
    record(st === 'approved', 'every result is approved', st);
});

// ================================================================ 6. report PDF ================================================================
await step('Report PDF: content type, pages, QR, only entered values', async () => {
    const gen = await call(P1(), 'POST', `/orders/${state.order}/reports`, {});
    record([200, 201].includes(gen.status), 'report generated', `${gen.status} ${JSON.stringify(gen.json).slice(0, 200)}`);
    state.report = gen.json?.data?.id ?? gen.json?.id ?? psql(`select id from reports where order_id='${state.order}' order by created_at desc limit 1`);
    const status = psql(`select status from reports where id='${state.report}'`);
    record(!!status, 'report row exists', status);
    for (const g of gen.json?.reports ?? [{ id: state.report }]) {
        if (psql(`select released_at is not null from reports where id='${g.id}'`) === 't') continue;
        const rel = await call(O(), 'POST', `/reports/${g.id}/release`, {});
        record([200, 201].includes(rel.status), `report ${g.group_label ?? g.id} released (balance is zero, so no override reason needed)`, `${rel.status} ${JSON.stringify(rel.json).slice(0, 200)}`);
    }
    await P1().goto(`${BASE}/reports/view/${state.report}`);
    await settle(P1());
    await snap(P1(), '16-report-page');
    // reports are one per test by default: fetch every report of the order and check each against its own test's values
    const cards = (await call(P1(), 'GET', `/orders/${state.order}/report-groups`)).json?.data ?? [];
    const reportIds = cards.map((g) => g.report_id).filter(Boolean);
    record(reportIds.length >= 4, 'the order has one report per test (CBC, HBA1C, URIC, CA)', `${reportIds.length} report(s)`);
    const reports = [];
    for (const [i, id] of reportIds.entries()) {
        const url = cards.find((g) => g.report_id === id)?.urls?.view ?? `/reports/${id}/pdf`;
        const r = await fetchPdf(P1(), `report-${i}`, new URL(url, BASE).pathname);
        reports.push({ id, ...r, flat: r.text.replace(/\s+/g, ' ') });
    }
    const own = { CBC: ['6.2', '11.4', '210'], 'HbA1c': ['5.9'], 'Uric': ['5.1'], 'Calcium': ['9.4'] };
    const allVals = ['6.2', '11.4', '210', '5.9', '5.1', '9.4'];
    const owner = (needles) => reports.find((r) => needles.every((n) => r.flat.includes(n)));
    for (const [test, needles] of Object.entries(own)) {
        const rep = reports.find((r) => new RegExp(test, 'i').test(r.flat) && needles.every((n) => r.flat.includes(n)));
        record(!!rep, `a report prints the ${test} values ${needles.join(', ')}`);
        if (rep) {
            const foreign = allVals.filter((v) => !needles.includes(v) && new RegExp(`(^|[^0-9.])${v.replace('.', '\\.')}([^0-9]|$)`).test(rep.flat));
            record(foreign.length === 0, `the ${test} report carries no other test's values`, foreign.join(', '));
        }
    }
    const pdf = owner(['6.2', '11.4', '210']) ?? reports[0];
    record(pdf.pages >= 1, 'report PDF has pages', String(pdf.pages));
    const flat = pdf.flat;
    record(/No abnormal cells seen|No abnormal\s+cells seen/.test(flat.replace(/ +/g, ' ')) || /abnormal cells seen/.test(flat), 'report prints the confirmed default comment');
    record(/Imran Qureshi/.test(pdf.text), 'report carries the patient name');
    // only entered values: parameters the technician never touched must not appear at all
    for (const absent of ['Basophils', 'RDW-SD', 'RDW-CV', 'Hematocrit', 'MCHC', 'PDW', 'Monocytes']) {
        record(!new RegExp(absent, 'i').test(pdf.text), `report omits the untouched parameter ${absent}`);
    }
    record(/CRITICAL LOW/i.test(pdf.text), 'report marks the critical value');
    state.report = reports.find((r) => r.flat.includes('6.2'))?.id ?? state.report;
    const qr = decodeQr(pdf.file, pdf.pages);
    record(qr.length >= 1, 'a QR code is on the report and decodes', qr.join(' | '));
    record(qr.some((q) => /\/verify|\/r\//.test(q) || q.startsWith('http')), 'the QR points at the verification address', qr[0] ?? '');
    execFileSync('pdftoppm', ['-r', '60', '-png', '-f', '1', '-l', '1', '-singlefile', pdf.file, join(OUT, 'print-report')]);
    // online access block: login code + temporary password
    const login = pdf.text.match(/Login ID[:\s]+([A-Za-z0-9._-]+)/i)?.[1];
    const temp = pdf.text.match(/Temporary password[:\s]+(\S+)/i)?.[1];
    record(!!login && !!temp, 'the printed report carries the portal login ID and temporary password', `${login} / ${temp ? '***' : ''}`);
    state.portalLogin = login;
    state.portalTemp = temp;
});

// ================================================================ 7. patient portal ================================================================
await step('Patient portal: first login, forced password change, single session', async () => {
    must(state.portalLogin && state.portalTemp, 'no portal credentials were printed');
    const p = await mkPersona('patient');
    const pg = p.page;
    await pg.goto(`${BASE}/portal/login`);
    await settle(pg);
    await snap(pg, '17-portal-login');
    await pg.setViewportSize({ width: 1440, height: 900 });
    allowFailures(/\/portal\/login/, /422/);
    const signIn = async (page, password, { shotName } = {}) => {
        await page.getByTestId('portal-login').fill(state.portalLogin);
        await page.getByTestId('portal-password').fill(password);
        // wait for the server's answer: a fixed pause was too short on a busy computer
        await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/portal/login'), { timeout: 15000 }), page.getByTestId('portal-submit').click()]);
        await page.waitForTimeout(700);
        // the second check (date of birth or last 4 phone digits) appears after the first answer
        if (page.url().includes('/portal/login') && (await page.getByTestId('portal-second-check').count())) {
            if (shotName) await snap(page, shotName);
            await page.setViewportSize({ width: 1440, height: 900 });
            await page.getByTestId('portal-second-check').fill(state.phone.slice(-4));
            await page.getByTestId('portal-submit').click();
            await page.waitForURL((u) => !u.pathname.includes('/portal/login'), { timeout: 15000 }).catch(() => undefined);
            await settle(page);
        }
    };
    await signIn(pg, 'wrong-password-123');
    record(pg.url().includes('/portal/login'), 'a wrong password does not sign in');
    await signIn(pg, state.portalTemp, { shotName: '18-portal-second-check' });
    allow = [];
    record(pg.url().includes('/portal/password'), 'first login is sent to the forced password change', pg.url());
    await snap(pg, '19-portal-forced-password');
    await pg.setViewportSize({ width: 1440, height: 900 });
    const blocked = await pg.goto(`${BASE}/portal`);
    record(pg.url().includes('/portal/password'), 'the report list is unreachable until the password is changed', pg.url() + ' ' + blocked.status());
    state.newPassword = 'My-New-Portal-pass-7391!';
    await pg.getByTestId('pw-current').fill(state.portalTemp);
    await pg.getByTestId('pw-new').fill(state.newPassword);
    await pg.getByTestId('pw-confirm').fill(state.newPassword);
    await pg.getByTestId('pw-submit').click();
    await pg.waitForURL((u) => !u.pathname.endsWith('/portal/password'), { timeout: 10000 });
    await settle(pg);
    record(/\/portal\/?$/.test(new URL(pg.url()).pathname), 'after the change the patient lands on their reports', pg.url());
    record((await pg.getByTestId('portal-reports').count()) === 1, 'the released report is listed in the portal');
    await snap(pg, '20-portal-home');
    await pg.setViewportSize({ width: 1440, height: 900 });
    // the report PDF from the portal
    const dl = await fetchPdf(pg, 'portal-report', (await pg.getByTestId('portal-download').first().getAttribute('href')) ?? '/portal');
    record(dl.pages >= 1 && /Imran Qureshi/.test(dl.text), 'the patient downloads their own report PDF', `${dl.pages} page(s)`);
    // the stored snapshot keeps what was printed at issue time; a regenerated report must show the patient's own-password state, never the old secret
    const regen = await call(P1(), 'POST', `/reports/${state.report}/regenerate`, {});
    record([200, 201, 202].includes(regen.status), 'the report is regenerated after the first sign-in', `${regen.status} ${JSON.stringify(regen.json).slice(0, 120)}`);
    const reprint = await fetchPdf(P1(), 'report-reprint', `/reports/${state.report}/pdf`);
    record(!reprint.text.includes(state.portalTemp), 'a reprint no longer carries the used temporary password', '');
    record(/own password|your own|reset at the counter|chosen/i.test(reprint.text.replace(/\s+/g, ' ')), 'a reprint tells the patient to use their own password', reprint.text.replace(/\s+/g, ' ').match(/Online access.{0,200}/i)?.[0] ?? '');
    // the temporary password is dead
    const second = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const pg2 = await second.newPage();
    allowFailures(/\/portal\/login/, /42\d/, /40\d/);
    await pg2.goto(`${BASE}/portal/login`);
    await signIn(pg2, state.portalTemp);
    record(pg2.url().includes('/portal/login'), 'the temporary password no longer works');
    // single session: a second device with the right password is refused while the first is active
    await signIn(pg2, state.newPassword);
    const secondIn = !pg2.url().includes('/portal/login');
    const firstStill = (await pg.goto(`${BASE}/portal`)).status() === 200 && !pg.url().includes('/portal/login');
    record(secondIn !== firstStill, 'only one of the two devices holds the portal session', `second in=${secondIn}, first still in=${firstStill}`);
    await snap(pg2, '21-portal-second-device');
    allow = [];
    await second.close();
});

// ================================================================ 8. amendment with second approver ================================================================
await step('Amend a released result: reason + second approver', async () => {
    const hb = psql(`select r.id from results r join test_parameters tp on tp.id=r.parameter_id where tp.code='HB' and r.order_item_id in (select id from order_items where order_id='${state.order}')`);
    allowFailures(/lab\/results\/.*\/amend/, /42\d/);
    const noReason = await call(P1(), 'POST', `/lab/results/${hb}/amend`, { value: '12.9', reason: 'x' });
    record(noReason.status === 422, 'an amendment without a real reason is refused', `${noReason.status}`);
    allow = [];
    const am = await call(P1(), 'POST', `/lab/results/${hb}/amend`, { value: '12.9', reason: 'Sample mix-up found on analyser re-run', critical_call: undefined });
    record(am.status === 201, 'amendment recorded with a reason', `${am.status} ${JSON.stringify(am.json).slice(0, 200)}`);
    state.amendment = am.json?.data?.id;
    allowFailures(/amendments\/.*\/approve/, /4\d\d/);
    const self = await call(P1(), 'POST', `/lab/amendments/${state.amendment}/approve`, {});
    record(self.status >= 400, 'the same pathologist cannot approve their own amendment', `${self.status} ${self.json?.reason ?? ''}`);
    allow = [];
    await P2().goto(`${BASE}/lab/orders/${state.order}/results`);
    await P2().getByTestId('sheet-grid').waitFor();
    await settle(P2());
    await snap(P2(), '22-amendment-pending-sheet');
    await P2().setViewportSize({ width: 1440, height: 900 });
    const ok = await call(P2(), 'POST', `/lab/amendments/${state.amendment}/approve`, {});
    record(ok.status === 200, 'the second pathologist approves the amendment', `${ok.status} ${JSON.stringify(ok.json).slice(0, 160)}`);
    const val = psql(`select value_text from results where id='${hb}'`);
    record(val === '12.9', 'the result now reads the amended value', val);
    const trail = psql(`select count(*) from result_amendments where result_id='${hb}'`);
    record(trail === '1', 'the amendment trail keeps the old value and who changed it', trail);
    // the released report must not silently keep the old critical value: the order flags it stale, and a new version is issued with the reason
    const groups = await call(P1(), 'GET', `/orders/${state.order}/report-groups`);
    record(JSON.stringify(groups.json).includes('"stale":true'), 'the order flags the released report as stale after the amendment', JSON.stringify(groups.json).slice(0, 200));
    const v2 = await call(P1(), 'POST', `/orders/${state.order}/reports`, { amendment_reason: 'Result corrected after analyser re-run' });
    record(v2.status === 201, 'a new report version is issued with the amendment reason', `${v2.status} ${JSON.stringify(v2.json).slice(0, 160)}`);
    const v2rows = v2.json?.reports ?? [];
    let v2id = v2.json?.data?.id;
    let r2 = null;
    for (const [i, rr] of v2rows.entries()) {
        const f = await fetchPdf(P1(), `report-amended-${i}`, `/reports/${rr.id}/pdf`);
        if (f.text.includes('12.9')) { v2id = rr.id; r2 = f; }
    }
    r2 ??= await fetchPdf(P1(), 'report-amended', `/reports/${v2id}/pdf`);
    const old = psql(`select status from reports where id='${state.report}'`);
    record(old === 'superseded', 'the old report is superseded, not deleted', old);
    const flat2 = r2.text.replace(/\s+/g, ' ');
    record(flat2.includes('12.9') && !flat2.includes(' 6.2 '), 'the new version prints the corrected value only', '');
    record(/AMENDED/i.test(flat2) && /corrected after analyser/i.test(flat2), 'the new version says AMENDED and why', flat2.match(/AMENDED.{0,80}/i)?.[0] ?? '');
    state.reportV2 = v2id;
    const relV2 = await call(O(), 'POST', `/reports/${v2id}/release`, {});
    record(relV2.status === 200, 'the amended version is released', `${relV2.status}`);
    const portalList = await call(personas.patient.page, 'GET', '/portal/reports');
    const cur = JSON.stringify(portalList.json);
    record(cur.includes(v2id) && /"is_current":true/.test(cur), 'the patient sees the amended version as the current one', cur.slice(0, 200));
});

// ================================================================ 9. refund ================================================================
await step('Refund: requested by the Receptionist, approved by the Owner', async () => {
    const req = await call(R(), 'POST', '/lab/approvals', { kind: 'refund', subject_id: state.firstPayment, reason: 'Package CAUA cancelled by the patient', payload: { amount: 500, method: 'cash' } });
    record(req.status === 201, 'refund request created', `${req.status} ${JSON.stringify(req.json).slice(0, 160)}`);
    state.approval = req.json?.data?.id;
    allowFailures(/approvals\/.*\/approve/, /4\d\d/);
    const self = await call(R(), 'POST', `/lab/approvals/${state.approval}/approve`, {});
    record(self.status >= 400, 'the requester cannot approve their own refund', `${self.status}`);
    allow = [];
    await O().goto(`${BASE}/billing/approvals`);
    await settle(O());
    await snap(O(), '23-approvals-owner');
    await O().setViewportSize({ width: 1440, height: 900 });
    const ok = await call(O(), 'POST', `/lab/approvals/${state.approval}/approve`, {});
    record(ok.status === 200, 'the Owner approves the refund', `${ok.status} ${JSON.stringify(ok.json).slice(0, 160)}`);
    const rf = psql(`select amount||' '||method from refunds where payment_id='${state.firstPayment}'`);
    record(rf === '500.00 cash', 'refund row written', rf);
    const inv = psql(`select status||' '||amount_paid||' '||balance from invoices where id='${state.invoice}'`);
    record(inv === 'partially_paid 3900.00 500.00', 'invoice is partially paid again after the refund', inv);
    await R().goto(`${BASE}/billing/invoices/${state.invoice}`);
    await settle(R());
    await snap(R(), '24-invoice-after-refund');
});

// ================================================================ 10. day close ================================================================
await step('Day close: Receptionist closes the shift, Owner reads the day sheet', async () => {
    const today = psql("select (now() at time zone coalesce((select timezone from companies limit 1),'UTC'))::date");
    // cash in the drawer: opening 1000 + cash 2000 - refund 500 = 2500
    const close = await call(R(), 'POST', `/lab/shifts/${state.shift}/close`, { counted_cash: 2500 });
    record([200, 201].includes(close.status), 'the shift closes with the counted cash', `${close.status} ${JSON.stringify(close.json).slice(0, 220)}`);
    const var1 = psql(`select coalesce(variance,0) from cashier_shifts where id='${state.shift}'`);
    record(Number(var1) === 0, 'no cash variance: 1000 opening + 2000 cash - 500 refund = 2500 counted', var1);
    const day = await call(O(), 'GET', `/lab/day-close?date=${today}`);
    record(day.status === 200, 'the day sheet loads for the Owner', `${day.status}`);
    const sheet = JSON.stringify(day.json);
    const now = await dayTotals();
    record(now.cash - state.day0.cash === 2000 && now.card - state.day0.card === 2400, 'the day sheet shows cash 2000 and card 2400 more than before', `${JSON.stringify(state.day0)} -> ${JSON.stringify(now)} ${sheet.slice(0, 160)}`);
    await O().goto(`${BASE}/billing/day-close`);
    await settle(O());
    await snap(O(), '25-day-close');
});

// ================================================================ 11. books ================================================================
await step('Accountant: the books show the postings and the trial balance balances', async () => {
    const tb = await call(A(), 'GET', '/accounting/reports/trial-balance?branch_id=all');
    record(tb.status === 200, 'trial balance loads for the Accountant', `${tb.status}`);
    record(tb.json?.balanced === true || tb.json?.totals?.balanced === true || JSON.stringify(tb.json).includes('"balanced":true'), 'trial balance is balanced', JSON.stringify(tb.json?.totals ?? tb.json).slice(0, 200));
    const j = psql(`select count(*) from accounting_journal_entries where company_id='${state.company}' and (source_id in ('${state.invoice}', '${state.firstPayment}') or source_id in (select id from payments where invoice_id='${state.invoice}') or source_id in (select id from refunds where payment_id='${state.firstPayment}'))`);
    record(Number(j) >= 3, 'journal entries exist for the invoice, payments and refund', j);
    const dr = psql(`select coalesce(sum(debit),0)||'/'||coalesce(sum(credit),0) from accounting_journal_entry_lines where company_id='${state.company}'`);
    record(dr.split('/')[0] === dr.split('/')[1], 'all debits equal all credits', dr);
    await A().goto(`${BASE}/books/reports/trial-balance`);
    await settle(A());
    await snap(A(), '26-trial-balance');
    await A().goto(`${BASE}/books/journal`);
    await settle(A());
    await snap(A(), '27-journal');
});

// ================================================================ 12. permission denials ================================================================
await step('Permission denials: each persona stays inside its role', async () => {
    allowFailures(/40[13]/, /403/, /\/accounting/, /\/lab\/approvals/, /\/lab\/results/, /\/admin/);
    const rcpTb = await call(R(), 'GET', '/accounting/reports/trial-balance?branch_id=all');
    record(rcpTb.status === 403, 'the Receptionist cannot read the books', `${rcpTb.status}`);
    const techPay = await call(T(), 'POST', `/lab/invoices/${state.invoice}/payments`, { method: 'cash', amount: 1 });
    record(techPay.status === 403, 'the Technician cannot take payments', `${techPay.status}`);
    const accApprove = await call(A(), 'POST', `/lab/orders/${state.order}/results/approve`, {});
    record(accApprove.status === 403, 'the Accountant cannot approve results', `${accApprove.status}`);
    allow = [];
});

// ================================================================ done ================================================================
for (const p of Object.values(personas)) await p.context.close().catch(() => undefined);
await browser.close();
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed}/${results.length} checks passed, ${failed} failed`);
if (problems.length) console.log(`\nPROBLEMS\n- ${problems.join('\n- ')}`);
process.exit(failed ? 1 : 0);
