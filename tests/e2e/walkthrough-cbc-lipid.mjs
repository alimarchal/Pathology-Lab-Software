/**
 * Step-by-step screenshot walkthrough: two fictional patients order CBC + Lipid Profile, one pays CASH, one pays by CARD.
 *
 *   BASE_URL=http://127.0.0.1:8957 DB_URL=postgresql://lab:lab@127.0.0.1:5433/walk_e2e node tests/e2e/walkthrough-cbc-lipid.mjs
 *
 * Needs the same as tests/e2e/critical-path.mjs (freshly seeded private app + database, QUEUE_CONNECTION=sync, built assets, poppler-utils).
 * Images (1440 px wide) go to docs/screenshots/walkthrough-cbc-lipid/patientA-cash and patientB-card, named NN-short-name.png.
 * Prices: CBC 900 and Lipid Profile 2700 come from the seeded default price list (nothing is overridden).
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { tmpdir } from 'node:os';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'walkthrough-cbc-lipid');
const WORK = join(tmpdir(), `walkthrough-${process.pid}`);
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8957';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/walk_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
mkdirSync(WORK, { recursive: true });

const results = [];
const record = (ok, name, detail = '') => {
    results.push({ ok, name });
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 300)})` : ''}`);
};
const money = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const must = (c, m) => { if (!c) throw new Error(m); };

const PERSONAS = {
    reception: ['wk-reception@demo-lab.test', 'Rida Receptionist', 'Receptionist'],
    phleb: ['wk-phleb@demo-lab.test', 'Pooja Phlebotomist', 'Phlebotomist'],
    tech: ['wk-tech@demo-lab.test', 'Tariq Technician', 'Technician'],
    path1: ['wk-path1@demo-lab.test', 'Dr. Sana Pathologist', 'Pathologist'],
    path2: ['wk-path2@demo-lab.test', 'Dr. Bilal Pathologist', 'Pathologist'],
    owner: ['owner@demo-lab.test', 'Owner', 'Owner'],
};
const S = {};
const seed = () => {
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql(`select id from branches where company_id='${cid}' order by created_at limit 1`);
    S.company = cid;
    for (const [email, name, role] of Object.values(PERSONAS)) {
        if (role === 'Owner' || psql(`select count(*) from users where email='${email}'`) !== '0') continue;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    }
    if (psql(`select count(*) from referrers where name='Dr. Sample Doctor'`) === '0') {
        psql(`insert into referrers (id,company_id,code,name,kind,specialization,is_active,created_at,updated_at) values (gen_random_uuid(),'${cid}','DR-SAMPLE','Dr. Sample Doctor','doctor','General Physician',true,now(),now())`);
    }
};

const browser = await chromium.launch({ headless: true, executablePath: CHROME, args: ['--no-sandbox'] });
const personas = {};
const mk = async (key) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', acceptDownloads: true });
    const page = await context.newPage();
    personas[key] = { context, page };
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
    p.evaluate(async ([m, u, b]) => {
        const x = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        const r = await fetch(u, { method: m, headers: { 'X-XSRF-TOKEN': x, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body ?? null]);
const settle = async (p) => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(300); };
const R = () => personas.reception.page;
const F = () => personas.phleb.page;
const T = () => personas.tech.page;
const P1 = () => personas.path1.page;
const P2 = () => personas.path2.page;
const O = () => personas.owner.page;

let dir = OUT;
const shot = async (p, name, { full = false, clip } = {}) => {
    await settle(p);
    if (/^(04|05)/.test(name)) await p.evaluate(() => window.scrollTo(0, 0));
    await p.screenshot({ path: join(dir, `${name}.png`), fullPage: full, clip });
    console.log(`  shot ${name}`);
};
const fetchPdf = async (p, name, path) => {
    const res = await p.context().request.get(`${BASE}${path}`);
    const body = await res.body();
    const file = join(WORK, `${name}.pdf`);
    writeFileSync(file, body);
    const ok = res.status() === 200 && body.subarray(0, 4).toString() === '%PDF';
    record(ok, `${name} is a PDF`, `status=${res.status()} bytes=${body.length}`);
    const pages = Number((execFileSync('pdfinfo', [file]).toString().match(/Pages:\s+(\d+)/) ?? [])[1] ?? 0);
    const size = execFileSync('pdfinfo', [file]).toString().match(/Page size:\s+(.*)/)?.[1] ?? '';
    return { file, pages, size, text: execFileSync('pdftotext', ['-layout', file, '-']).toString() };
};
const raster = (pdf, outName, r = 100) => execFileSync('pdftoppm', ['-r', String(r), '-png', '-f', '1', '-l', '1', '-singlefile', pdf, join(dir, outName)]);

const CBC_VALUES = [
    [/^(Hemoglobin|Haemoglobin|HB|Hb)\b/i, '12.8'], [/^(WBC|Total Leu|TLC|White)/i, '7.4'], [/^(RBC|Red Blood)/i, '4.6'], [/^(PLT|Platelet)/i, '265'],
    [/^(HCT|Hematocrit|Haematocrit|PCV)/i, '38.5'], [/^MCV/i, '86'], [/^MCH\b/i, '28'], [/^MCHC/i, '33'],
];
const LIPID_VALUES = { 'Total Cholesterol': '212', Triglycerides: '178', 'HDL Cholesterol': '44', 'LDL Cholesterol': '132' };

const order = [];
async function patientFlow(P) {
    dir = join(OUT, P.folder);
    mkdirSync(dir, { recursive: true });
    const st = { name: P.name };
    console.log(`\n===== ${P.name} (${P.method}) =====`);

    // 01 reception home + search by mobile
    await R().goto(`${BASE}/orders/create`);
    await settle(R());
    await R().getByRole('combobox', { name: 'Patient' }).fill(P.phone.replace(/-/g, ''));
    await R().waitForTimeout(900);
    await shot(R(), '01-reception-search-by-mobile');
    const hits = await R().getByTestId('patient-option').count();
    record(P.expectHousehold ? hits >= 1 : true, `01 search by mobile (${P.phone}) lists ${hits} patient(s)`);

    // 02 register patient
    await R().goto(`${BASE}/patients/create`);
    await settle(R());
    await R().getByLabel('Full name').fill(P.name);
    await choose(R().getByLabel('Sex'), P.sex);
    await R().getByLabel('Age (years)').fill(String(P.age));
    await R().getByLabel('Phone').fill(P.phone);
    await R().getByLabel('CNIC').fill(P.cnic);
    await R().getByLabel('City').fill('Muzaffarabad');
    await R().getByLabel('Address').fill(P.address);
    await R().waitForTimeout(500);
    await shot(R(), '02-register-patient-filled', { full: true });
    await R().getByRole('button', { name: 'Save' }).click();
    await R().waitForURL(/\/patients\/[0-9a-f-]{36}$/);
    st.patient = R().url().split('/').pop();
    // 03 patient 360
    await shot(R(), '03-patient-360', { full: true });

    // 04 order (tall window so the whole order form and the payment panel fit in one picture)
    await R().setViewportSize({ width: 1440, height: 1250 });
    await R().goto(`${BASE}/orders/create`);
    await settle(R());
    await R().getByRole('combobox', { name: 'Patient' }).fill(P.name.split(' ')[0]);
    await R().getByRole('option', { name: new RegExp(P.name) }).first().click();
    await R().getByTestId('patient-card').waitFor();
    const search = R().getByTestId('test-search');
    let n = 0;
    for (const q of ['CBC', 'LIPID']) {
        n += 1;
        for (let a = 0; a < 3; a++) {
            await search.fill('');
            await search.fill(q);
            await R().waitForTimeout(600);
            await R().keyboard.press('Enter');
            const ok = await R().waitForFunction((w) => document.querySelectorAll('[data-testid=basket] li').length >= w, n, { timeout: 6000 }).then(() => true, () => false);
            if (ok) break;
        }
    }
    record((await R().getByTestId('basket').locator('li').count()) === 2, '04 basket holds CBC + Lipid Profile');
    // referring doctor
    await R().getByLabel('Referred by').fill('Dr. Sample');
    await R().getByRole('option', { name: /Dr\. Sample Doctor/ }).first().click();
    await R().waitForTimeout(600);
    st.total = money(await R().getByTestId('grand-total').innerText());
    record(st.total === 3600, '04 total = CBC 900 + Lipid 2700', String(st.total));
    await search.fill('');
    await search.blur();
    await R().evaluate(() => window.scrollTo(0, 0));
    await shot(R(), '04-new-order-basket-referrer');

    // 05 payment
    if (P.method === 'cash') {
        await R().getByTestId('pay-amount').fill('2000');
        await R().waitForTimeout(400);
        await shot(R(), '05a-payment-cash-partial-2000');
        await R().getByTestId('confirm-order').click();
        // the cash needs an open shift: the open-shift sheet appears when none is open
        const sheet = R().getByRole('dialog');
        const needShift = await sheet.waitFor({ timeout: 4000 }).then(() => true, () => false);
        record(needShift, '05 cash with no open shift asks to open one first');
        if (needShift) {
            await sheet.getByLabel(/opening cash/i).fill('1000').catch(() => undefined);
            await shot(R(), '05b-cash-needs-open-shift');
            await sheet.getByRole('button', { name: /^Open/ }).click();
        }
    } else {
        await R().getByRole('group', { name: 'Method' }).getByRole('button', { name: /Card/ }).click();
        await R().getByTestId('pay-amount').fill('3600');
        await R().getByLabel('Reference / slip no.').fill('POS-4821-AP778');
        await R().waitForTimeout(400);
        await shot(R(), '05-payment-card-reference');
        await R().getByTestId('confirm-order').click();
    }
    await R().getByTestId('order-done').waitFor({ timeout: 20000 });
    st.order = (await R().getByRole('link', { name: 'View order' }).getAttribute('href')).split('/').pop();
    st.invoice = psql(`select id from invoices where order_id='${st.order}'`);

    if (P.method === 'cash') {
        await shot(R(), '05c-order-done-balance-1600', { full: true });
        record(money(await R().getByTestId('done-balance').innerText()) === 1600, '05 balance 1600 after the short payment');
        await R().goto(`${BASE}/orders/${st.order}`);
        await settle(R());
        await R().getByTestId('take-payment').click();
        await R().getByRole('dialog').waitFor();
        await choose(R().getByRole('dialog').getByLabel('Method'), 'cash');
        await R().getByRole('dialog').getByLabel('Amount').fill('1600');
        await shot(R(), '05d-take-rest-cash-1600');
        await R().getByRole('dialog').getByRole('button', { name: 'Take payment' }).click();
        await R().getByText('Payment recorded').first().waitFor();
    }
    const inv = psql(`select status||' '||amount_paid||' '||balance from invoices where id='${st.invoice}'`);
    record(inv === 'paid 3600.00 0.00', '05 invoice is paid in full', inv);
    st.pays = psql(`select string_agg(method||':'||amount||':'||coalesce(reference,'-')||':'||coalesce(shift_id::text,'no-shift'), ' | ' order by created_at) from payments where invoice_id='${st.invoice}'`);
    console.log('  payments:', st.pays);

    await R().setViewportSize({ width: 1440, height: 1250 });
    // 06 invoice page paid + print preview A5
    await R().goto(`${BASE}/billing/invoices/${st.invoice}`);
    await settle(R());
    await shot(R(), '06a-invoice-paid', { full: true });
    await R().getByRole('link', { name: /^Print invoice/ }).click();
    await R().getByTestId('print-frame').waitFor();
    await R().getByTestId('print-format-a5').click();
    await R().waitForTimeout(1500);
    await shot(R(), '06b-print-preview-a5');
    await R().keyboard.press('Escape');
    await R().setViewportSize({ width: 1440, height: 900 });

    // 07 printed pages rasterised
    const a5 = await fetchPdf(R(), `inv-a5-${P.key}`, `/print/invoices/${st.invoice}?format=a5&colour_mode=colour&for=print`);
    record(a5.pages === 1, `07 A5 invoice is one page`, `${a5.pages} page(s), ${a5.size}`);
    raster(a5.file, '07a-printed-invoice-a5', 110);
    const rc = await fetchPdf(R(), `receipt-${P.key}`, `/print/receipt?invoice_id=${st.invoice}&format=thermal&colour_mode=mono&for=print`);
    raster(rc.file, '07b-printed-receipt-thermal', 130);
    record(/3,?600/.test(rc.text), '07 receipt shows 3,600', rc.size);

    // 08 samples
    const tubes = psql(`select id||'|'||barcode from samples where order_id='${st.order}'`).split('\n').filter(Boolean);
    record(tubes.length >= 1, `08 ${tubes.length} tube(s) with barcodes`, tubes.map((t) => t.split('|')[1]).join(','));
    await F().goto(`${BASE}/samples`);
    await settle(F());
    await shot(F(), '08a-phlebotomist-samples-waiting');
    for (const t of tubes) {
        const c = await call(F(), 'POST', `/lab/samples/${t.split('|')[0]}/collect`, {});
        must([200, 201].includes(c.status), `collect ${c.status}`);
    }
    const lbl = await fetchPdf(F(), `labels-${P.key}`, `/print/labels?order_id=${st.order}`);
    raster(lbl.file, '08b-barcode-labels', 300);
    await F().goto(`${BASE}/samples`);
    await settle(F());
    await shot(F(), '08c-samples-collected');
    for (const t of tubes) await call(T(), 'POST', `/lab/samples/${t.split('|')[0]}/receive`, {});

    // 09 results (tall window so more of the grid shows)
    await T().setViewportSize({ width: 1440, height: 1250 });
    await T().goto(`${BASE}/lab/orders/${st.order}/results`);
    await T().getByTestId('sheet-grid').waitFor();
    await settle(T());
    await T().getByTestId('tab-CBC').click();
    const cbcLabels = await T().locator('[data-testid=section-CBC] input[data-grid]').evaluateAll((e) => e.map((x) => x.getAttribute('aria-label')));
    for (const [re, v] of CBC_VALUES) {
        const l = cbcLabels.find((x) => re.test(x ?? ''));
        if (l) await T().getByLabel(l, { exact: true }).fill(v);
    }
    await T().waitForTimeout(500);
    await T().locator('[data-testid=section-CBC]').scrollIntoViewIfNeeded();
    await T().evaluate(() => { document.querySelector('[data-testid=section-CBC]')?.scrollIntoView({ block: 'start' }); window.scrollBy(0, -190); });
    await shot(T(), '09a-technician-cbc-entry');
    await T().getByTestId('tab-LIPID').click();
    const lipLabels = await T().locator('[data-testid=section-LIPID] input[data-grid]').evaluateAll((e) => e.map((x) => x.getAttribute('aria-label')));
    for (const [name, v] of Object.entries(LIPID_VALUES)) {
        const l = lipLabels.find((x) => (x ?? '').startsWith(name));
        if (l) await T().getByLabel(l, { exact: true }).fill(v);
    }
    await T().waitForTimeout(500);
    await T().evaluate(() => { document.querySelector('[data-testid=section-LIPID]')?.scrollIntoView({ block: 'start' }); window.scrollBy(0, -190); });
    await shot(T(), '09b-technician-lipid-entry');
    // untouched defaults stay draft until the section is confirmed: confirm each test tab, then submit
    for (const code of ['LIPID', 'CBC']) {
        await T().getByTestId(`tab-${code}`).click();
        const btn = T().getByTestId(`confirm-${code}`);
        if (await btn.count()) {
            await btn.click();
            await T().getByText(/confirmed/i).first().waitFor({ timeout: 8000 }).catch(() => undefined);
            await T().waitForTimeout(1500);
        }
    }
    await T().getByTestId('submit-results').click();
    await T().waitForTimeout(2000);
    const rs = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${st.order}'`);
    record(rs === 'entered', '09 results are entered', rs);
    console.log('  CBC inputs', cbcLabels.length, 'lipid inputs', lipLabels.length);

    await T().setViewportSize({ width: 1440, height: 900 });
    // 10 verify + approve
    await P2().goto(`${BASE}/lab/orders/${st.order}/results`);
    await P2().getByTestId('sheet-grid').waitFor();
    await settle(P2());
    await shot(P2(), '10a-pathologist-review-before-verify');
    await P2().getByTestId('verify-all').click();
    await P2().waitForTimeout(1800);
    await P1().goto(`${BASE}/lab/orders/${st.order}/results`);
    await P1().getByTestId('sheet-grid').waitFor();
    await settle(P1());
    await shot(P1(), '10b-second-pathologist-approve');
    await P1().getByTestId('approve-all').click();
    await P1().waitForTimeout(2000);
    const rs2 = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${st.order}'`);
    record(rs2 === 'approved', '10 results approved', rs2);
    await shot(P1(), '10c-approved');

    // 11 report
    const gen = await call(P1(), 'POST', `/orders/${st.order}/reports`, {});
    record([200, 201].includes(gen.status), '11 report generated', `${gen.status}`);
    st.report = gen.json?.data?.id ?? psql(`select id from reports where order_id='${st.order}' order by created_at desc limit 1`);
    // reports are one per test by default: release and fetch each report of the order
    const groups = (await call(P1(), 'GET', `/orders/${st.order}/report-groups`)).json?.data ?? [];
    const cards = groups.filter((g) => g.report_id);
    record(cards.length >= 2, '11 the order lists one report per test (CBC, LIPID)', `${cards.length} report(s)`);
    for (const g of cards) {
        if (psql(`select released_at is not null from reports where id='${g.report_id}'`) !== 't') await call(O(), 'POST', `/reports/${g.report_id}/release`, {});
    }
    const pdfs = [];
    for (const [i, g] of cards.entries()) pdfs.push({ g, ...(await fetchPdf(P1(), `report-${P.key}-${i}`, new URL(g.urls?.view ?? `/reports/${g.report_id}/pdf`, BASE).pathname)) });
    const cbc = pdfs.find((r) => /12\.8/.test(r.text));
    const lip = pdfs.find((r) => /212/.test(r.text) && /178/.test(r.text));
    st.report = cbc?.g.report_id ?? st.report;
    await P1().goto(`${BASE}/reports/view/${st.report}`);
    await P1().waitForTimeout(2500);
    await shot(P1(), '11a-report-page');
    if (cbc) raster(cbc.file, '11b-printed-report-a4-page1', 100);
    record(!!cbc && cbc.pages >= 1 && /7\.4/.test(cbc.text), '11 CBC report PDF carries the CBC values', cbc ? `${cbc.pages} page(s) ${cbc.size}` : 'not found');
    record(!!lip && /212/.test(lip.text) && /132/.test(lip.text), '11 lipid report PDF carries the lipid values', lip ? `${lip.pages} page(s) ${lip.size}` : 'not found');
    record(!!cbc && !!lip && cbc !== lip && !/Cholesterol|Triglycerides/i.test(cbc.text) && !/Hemoglobin|Haemoglobin|Platelet/i.test(lip.text), '11 no test values leak into the other test report');

    // 12 cashier
    if (P.method === 'cash') {
        await R().goto(`${BASE}/billing/shifts`);
        await shot(R(), '12a-cashier-shift-open-cash-drawer');
    }
    await O().goto(`${BASE}/billing/day-close`);
    await settle(O());
    await shot(O(), '12-cashier-day-close-cash-vs-card', { full: true });
    st.journal = psql(`select string_agg(a.code||' '||a.name||' Dr '||l.debit||' Cr '||l.credit, ' ; ') from accounting_journal_entry_lines l join accounting_chart_of_accounts a on a.id=l.account_id join accounting_journal_entries e on e.id=l.journal_entry_id where e.source_type='payment' and e.source_id in (select id from payments where invoice_id='${st.invoice}')`);
    console.log('  receipt postings (debit lines):', st.journal);
    order.push(st);
}

try {
    seed();
    for (const key of Object.keys(PERSONAS)) await mk(key);
    for (const [key, [email]] of Object.entries(PERSONAS)) await login(personas[key].page, email);
    // Patient B's child is already registered on the shared mobile
    const kid = await call(R(), 'POST', '/lab/patients', { name: 'Hamza Bilal', sex: 'male', age_years: 8, phone: '0301-7654321' });
    record(kid.status === 201, 'child Hamza Bilal (8y) pre-registered on 0301-7654321', `${kid.status} ${JSON.stringify(kid.json).slice(0, 120)}`);
    await patientFlow({ key: 'A', folder: 'patientA-cash', method: 'cash', name: 'Ayesha Khan', sex: 'female', age: 34, phone: '0300-1234567', cnic: '82101-1234567-1', address: 'House 12, Chattar, Muzaffarabad', expectHousehold: false });
    await patientFlow({ key: 'B', folder: 'patientB-card', method: 'card', name: 'Bilal Ahmed', sex: 'male', age: 41, phone: '0301-7654321', cnic: '82101-7654321-9', address: 'Street 4, Upper Adda, Muzaffarabad', expectHousehold: true });
    // close the receptionist shift: opening 1000 + cash 3600 = 4600 counted, card is not in the drawer
    const shift = psql(`select s.id from cashier_shifts s join users u on u.id=s.user_id where s.status='open' and u.email='${PERSONAS.reception[0]}' limit 1`);
    const closer = psql(`select u.email from cashier_shifts s join users u on u.id=s.user_id where s.id='${shift}'`);
    const closePage = Object.values(personas).find((_, i) => PERSONAS[Object.keys(PERSONAS)[i]][0] === closer)?.page ?? R();
    const close = await call(closePage, 'POST', `/lab/shifts/${shift}/close`, { counted_cash: 4600 });
    record([200, 201].includes(close.status), 'shift closes with counted cash 4600', `${close.status} ${JSON.stringify(close.json).slice(0, 200)}`);
    dir = join(OUT, 'patientB-card');
    await R().goto(`${BASE}/billing/shifts`);
    await shot(R(), '12b-shift-closed');
    await O().goto(`${BASE}/billing/day-close`);
    await shot(O(), '12c-day-close-after-shift-closed');
} catch (e) {
    record(false, 'script crashed', `${e.message.split('\n')[0]} @ ${(e.stack ?? '').split('\n').find((l) => l.includes('walkthrough'))?.trim()}`);
}
for (const p of Object.values(personas)) await p.context.close().catch(() => undefined);
await browser.close();
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed}/${results.length} checks passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
