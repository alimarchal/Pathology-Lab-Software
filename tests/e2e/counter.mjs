/**
 * Counter UI gate (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8801 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ui1 node tests/e2e/counter.mjs
 *
 * Needs: `php artisan serve --port=8801` on the same DB (local env, DemoSeeder data), `npm run build` done.
 * Walks register patient -> new order (keyboard) -> pay -> print receipt -> open/close shift -> refund (second user approves) -> coupon,
 * and sweeps every counter screen at phone/tablet/desktop widths and the common desktop resolutions + 125%/150% zoom.
 * Asserts: no console errors/warnings, no failed requests (except intentional 4xx), no horizontal overflow, axe WCAG 2.1 AA clean.
 * Screenshots + rasterised print pages land in docs/screenshots/counter/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync, existsSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'counter');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8801';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ui1';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const WIDTHS = [375, 768, 1024, 1440];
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

// ---- seed: referrer, centre, corporate, owner discount policy, a second user who approves refunds ----
const seed = () => {
    // own DB only: start every run from an empty counter (patients cascade to orders, invoices, payments, samples)
    psql('truncate patients, coupons, cashier_shifts, approval_requests restart identity cascade');
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql(`select id from branches where company_id='${cid}' limit 1`);
    psql(`insert into referrers (id,company_id,code,name,kind,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}','DRK','Dr. Kamran Shah','doctor',true,now(),now() where not exists (select 1 from referrers where code='DRK')`);
    psql(`insert into collection_centres (id,company_id,branch_id,code,name,city,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}','${bid}','CC1','Model Town Collection Point','Lahore',true,now(),now() where not exists (select 1 from collection_centres where code='CC1')`);
    psql(`insert into corporate_clients (id,company_id,code,name,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}','ACME','Acme Textiles',true,now(),now() where not exists (select 1 from corporate_clients where code='ACME')`);
    psql(`insert into discount_policies (id,company_id,scope_type,scope_name,max_percent,requires_reason,approval_permission,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}','role','Owner',10,false,'discounts.approve',true,now(),now() where not exists (select 1 from discount_policies where scope_name='Owner')`);
    psql(`insert into referrer_commission_rules (id,company_id,referrer_id,scope,rate_type,rate,basis,effective_from,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}',r.id,'all','percent',10,'net','2020-01-01',true,now(),now() from referrers r where r.code='DRK' and not exists (select 1 from referrer_commission_rules c where c.referrer_id=r.id)`);
    const mkUser = (email, name, role) => {
        if (psql(`select count(*) from users where email='${email}'`) !== '0') return;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    };
    mkUser('manager@demo-lab.test', 'Branch Manager', 'Branch Manager');
    mkUser('reception@demo-lab.test', 'Front Desk', 'Receptionist');
    psql(`insert into discount_policies (id,company_id,scope_type,scope_name,max_percent,requires_reason,approval_permission,is_active,created_at,updated_at) select gen_random_uuid(),'${cid}','role','Receptionist',5,true,'discounts.approve',true,now(),now() where not exists (select 1 from discount_policies where scope_name='Receptionist')`);
};

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const newCtx = (w = 1440, h = 900, extra = {}) => browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true, ...extra });
let context = await newCtx();
let page = await context.newPage();

// intentional failures: duplicate patient 409, over-limit etc. are exercised on purpose and listed here
let EXPECTED_STATUS = [];
const expect4xx = (...res) => { EXPECTED_STATUS = res; };
const wire = (p) => {
    p.on('console', (m) => {
        if (/Failed to load resource/.test(m.text()) && EXPECTED_STATUS.some((re) => re.test(m.location().url))) return;
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
        log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', (r) => {
        if (r.status() >= 400 && !EXPECTED_STATUS.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
wire(page);

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn) => {
    if (ONLY && name !== 'login' && !ONLY.test(name)) return;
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

const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: opts.full ?? true });
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const axe = async (name, extra = {}) => {
    // colours are only final when fades are over (a dialog opens in 0.28 s, a button fades from disabled to enabled); endless spinners are skipped
    await page.evaluate(() => Promise.all(document.getAnimations().filter((x) => x.effect?.getTiming().iterations !== Infinity).map((x) => x.finished.catch(() => undefined))));
    let b = new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']);
    if (extra.exclude) b = b.exclude(extra.exclude);
    const res = await b.analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
/** Everything the page can scroll horizontally inside (tables that are clipped) must not hide content on desktop. */
const noInnerScroll = async (name) => {
    const bad = await page.evaluate(() =>
        [...document.querySelectorAll('main *')]
            .filter((el) => {
                const s = getComputedStyle(el);
                return (s.overflowX === 'auto' || s.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 1 && el.offsetParent !== null;
            })
            .slice(0, 3)
            .map((el) => `${el.tagName}.${(el.className + '').slice(0, 40)} ${el.scrollWidth}>${el.clientWidth}`),
    );
    record(bad.length === 0, `no inner horizontal scroll ${name}`, bad.join(' ; '));
};
const check = async (name, { inner = true, doAxe = true } = {}) => {
    await noOverflow(name);
    if (inner) await noInnerScroll(name);
    if (doAxe) await axe(name);
};
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.includes('/login'));
    await p.waitForLoadState('networkidle');
};
/** the quote is debounced (300 ms), so wait for the displayed grand total to reach a value instead of guessing */
const waitTotal = async (n) => {
    await page.waitForFunction((v) => Number((document.querySelector('[data-testid=grand-total]')?.textContent ?? '').replace(/[^0-9.]/g, '')) === v, n, { timeout: 8000 }).catch(() => {});
    return money(await page.getByTestId('grand-total').innerText());
};
const money = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
const state = {};

// ================= login =================
await step('login', async () => {
    seed();
    await login(page, 'owner@demo-lab.test');
    record(!page.url().includes('/login'), 'login succeeds', page.url());
});

// ================= 1. patients =================
await step('patients list (empty) + register', async () => {
    await page.goto(`${BASE}/patients`);
    await settle();
    record((await page.getByTestId('filters-toggle').getAttribute('aria-expanded')) === 'false', 'patient filters hidden by default');
    await shot('patients-list-empty-1440', { full: false });
    await page.goto(`${BASE}/patients/create`);
    await settle();
    await shot('patient-register-1440', { full: false });
    await page.getByLabel('Full name').fill('Ayesha Siddiqui');
    await choose(page.getByLabel('Sex'), 'female');
    await page.getByLabel('Age (years)').fill('34');
    await page.getByLabel('Phone').fill('0300 1234567');
    await page.getByLabel('CNIC').fill('35202-1234567-1');
    await page.getByRole('button', { name: 'Save' }).click();
    await page.waitForURL(/\/patients\/[0-9a-f-]{36}$/);
    await settle();
    state.patientId = page.url().split('/').pop();
    record(true, 'patient registered', state.patientId);
    await shot('patient-360-new-1440', { full: false });
});

await step('duplicate warning', async () => {
    expect4xx(/\/lab\/patients(\/check-duplicates)?$/);
    await page.goto(`${BASE}/patients/create`);
    await settle();
    await page.getByLabel('Full name').fill('Ayesha Siddiqui');
    await choose(page.getByLabel('Sex'), 'female');
    await page.getByLabel('Age (years)').fill('34');
    await page.getByLabel('Phone').fill('0300 1234567');
    await page.getByLabel('Phone').blur();
    await page.getByTestId('duplicate-warning').waitFor({ timeout: 5000 });
    record(true, 'duplicate warning shows for same phone+name');
    await shot('patient-duplicate-1440', { full: false });
    await axe('duplicate warning');
    expect4xx();
});

// ================= 2. new order (keyboard first) =================
await step('new order: shift gate + keyboard flow', async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    await shot('new-order-empty-1440', { full: false });
    // patient: type, arrow, Enter - no mouse
    const patientBox = page.getByRole('combobox', { name: 'Patient' });
    await patientBox.fill('Ayesha');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('ArrowDown').catch(() => {});
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    record(true, 'patient picked with keyboard');
    // tests: search box should take focus next
    const search = page.getByTestId('test-search');
    await search.fill('cbc');
    await page.keyboard.press('Enter'); // Enter straight after typing: waits for the matching rows, never adds a stale one
    await page.getByTestId('basket').locator('li').first().waitFor();
    await search.fill('lipid');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=basket] li').length === 2);
    const rows = await page.getByTestId('basket').locator('li').count();
    record(rows >= 1, `basket has ${rows} line(s) after keyboard adds`);
    await shot('new-order-basket-1440', { full: false });
    state.total = await waitTotal(3600);
    record(state.total === 3600, 'running total = CBC + Lipid', String(state.total));
    record(money(await page.getByTestId('totals').innerText()) > 0, 'totals block shows');

    // coupon / discount panel is progressive: closed until asked
    await page.getByRole('button', { name: 'Coupon or discount' }).click();
    await page.getByTestId('discount-panel').waitFor();
    await shot('new-order-discount-1440', { full: false });
    await axe('new order with discount panel');
    // 5% discount is inside the Owner policy (10%): no approval needed
    await page.getByLabel('Value').fill('5');
    await page.getByLabel('Reason').fill('Regular customer');
    state.afterDiscount = await waitTotal(3420);
    record((await page.getByTestId('needs-approval').count()) === 0, 'discount inside policy needs no approval');
    record(state.afterDiscount === 3420, '5% discount applied to total', String(state.afterDiscount));
    // (owners hold discounts.approve, so over-limit approval is exercised with a receptionist below)
    await page.getByLabel('Value').fill('5');
    await waitTotal(3420);

    // confirm with cash and no shift -> asks to open a shift, inline
    await page.keyboard.press('Control+Enter');
    await page.getByRole('dialog').waitFor();
    await page.waitForTimeout(400);
    await shot('new-order-open-shift-prompt-1440', { full: false });
    await axe('open shift prompt');
    await page.getByRole('dialog').getByLabel('Opening cash').fill('1000');
    await page.getByRole('dialog').getByRole('button', { name: 'Open shift' }).click();
    // after the shift opens the order is confirmed in the same motion
    await page.getByTestId('order-done').waitFor({ timeout: 15000 });
    record(true, 'order confirmed after opening a shift inline');
    await settle();
    await shot('order-done-1440', { full: false });
    state.orderTitle = await page.locator('main h1').first().innerText();
    record(money(await page.getByTestId('done-balance').innerText()) === 0, 'paid in full: balance 0');
    await axe('order done');
    await noOverflow('order done');
});

// ---- print helper: fetch the PDF with the session, rasterise page 1 at 80 dpi, keep both under docs/screenshots/counter/print ----
const PRINT_DIR = join(OUT, 'print');
mkdirSync(PRINT_DIR, { recursive: true });
const printPdf = async (name, path, { minBytes = 1500 } = {}) => {
    const res = await context.request.get(`${BASE}${path}`);
    const ct = res.headers()['content-type'] ?? '';
    const body = await res.body();
    const ok = res.status() === 200 && ct.includes('application/pdf') && body.length > minBytes && body.subarray(0, 4).toString() === '%PDF';
    record(ok, `print ${name} is a PDF`, `status=${res.status()} type=${ct} bytes=${body.length}`);
    if (!ok) return;
    const pdf = join(PRINT_DIR, `${name}.pdf`);
    writeFileSync(pdf, body);
    execFileSync('pdftoppm', ['-r', '80', '-png', '-f', '1', '-l', '1', '-singlefile', pdf, join(PRINT_DIR, name)]);
    const info = execFileSync('pdfinfo', [pdf]).toString();
    record(true, `print ${name} rasterised`, (info.match(/Page size:\s*(.*)/)?.[1] ?? '').trim());
};

// ================= 3. print + collect now =================
await step('print receipt / invoice / labels', async () => {
    const receipt = await page.getByTestId('print-receipt').getAttribute('href');
    const invoice = await page.getByTestId('print-invoice').getAttribute('href');
    state.invoiceId = invoice.split('/').pop();
    state.orderId = (await page.getByRole('link', { name: 'View order' }).getAttribute('href')).split('/').pop();
    await printPdf('receipt-80mm', receipt);
    await printPdf('invoice-a4', invoice);
    await printPdf('labels', `/print/labels?order_id=${state.orderId}`, { minBytes: 800 });
    // the receipt link is the focused default action so Enter prints right away
    record(await page.evaluate(() => document.activeElement?.getAttribute('data-testid') === 'print-receipt'), 'receipt link focused on the done screen');
    await page.getByTestId('collect-now').click();
    await page.getByText('Samples collected').first().waitFor();
    record(true, 'collect samples now from the done screen');
    await shot('order-done-collected-1440', { full: false });
});

// ================= 4. orders list + detail =================
await step('orders list + detail', async () => {
    await page.goto(`${BASE}/orders`);
    await settle();
    record((await page.getByTestId('filters-toggle').getAttribute('aria-expanded')) === 'false', 'order filters hidden by default');
    record((await page.getByText('Ayesha Siddiqui').count()) > 0, 'created order is listed');
    await shot('orders-list-1440', { full: false });
    await page.goto(`${BASE}/orders/${state.orderId}`);
    await settle();
    await page.getByTestId('status-timeline').waitFor();
    record((await page.getByTestId('order-items').locator('li').count()) >= 2, 'order detail lists the items');
    record(money(await page.getByTestId('order-balance').innerText()) === 0, 'order detail shows balance 0');
    await shot('order-detail-1440', { full: false });
    await check('order detail @1440');
});

// ================= 5. partial payment -> take payment -> refund request/approve =================
await step('order 2: partial payment then take the rest', async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    await page.getByRole('combobox', { name: 'Patient' }).fill('Ayesha');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    // returning patient: the referrer/centre of the last order should be prefilled (none yet on order 1 -> only check it does not break)
    await page.getByTestId('test-search').fill('plt');
    await page.keyboard.press('Enter');
    await waitTotal(600);
    // referrer by keyboard
    await page.getByRole('combobox', { name: 'Referred by' }).fill('Kamran');
    await page.getByRole('option', { name: /Kamran/ }).first().waitFor();
    await page.keyboard.press('Enter');
    // partial: pay 200 in cash, 400 stays due
    await page.getByTestId('pay-amount').fill('200');
    await page.waitForTimeout(200);
    record((await page.getByTestId('due-left').innerText()).includes('400'), 'partial payment leaves 400 due', await page.getByTestId('due-left').innerText());
    await shot('new-order-partial-1440', { full: false });
    await page.keyboard.press('Control+Enter');
    await page.getByTestId('order-done').waitFor();
    record(money(await page.getByTestId('done-balance').innerText()) === 400, 'done screen shows balance 400');
    state.order2 = (await page.getByRole('link', { name: 'View order' }).getAttribute('href')).split('/').pop();
    await shot('order-done-partial-1440', { full: false });
});

await step('take payment on the due order (card)', async () => {
    await page.goto(`${BASE}/orders/${state.order2}`);
    await settle();
    record(money(await page.getByTestId('order-balance').innerText()) === 400, 'order detail balance 400');
    await page.getByTestId('take-payment').click();
    await page.getByRole('dialog').waitFor();
    await choose(page.getByRole('dialog').getByLabel('Method'), 'card');
    await shot('take-payment-1440', { full: false });
    await axe('take payment sheet');
    await page.getByRole('dialog').getByLabel('Reference / slip no.').fill('SLIP-4411');
    await page.getByRole('dialog').getByRole('button', { name: 'Take payment' }).click();
    await page.getByText('Payment recorded').first().waitFor();
    await page.waitForTimeout(500);
    await settle();
    record(money(await page.getByTestId('order-balance').innerText()) === 0, 'balance 0 after taking payment');
    state.inv2 = await page.getByRole('link', { name: /invoice/i }).first().getAttribute('href').catch(() => null);
});

await step('refund: request by the cashier, approve by a different user', async () => {
    state.inv2 = psql(`select id from invoices where order_id='${state.order2}'`);
    await page.goto(`${BASE}/billing/invoices/${state.inv2}`);
    await settle();
    await shot('invoice-detail-1440', { full: false });
    await check('invoice detail @1440');
    await printPdf('receipt-payment', (await page.getByTestId('payments').getByRole('link', { name: 'Print receipt' }).last().getAttribute('href')));
    // the card payment (2nd row) is refunded 150 by card; the cash payment stays
    const row = page.getByTestId('payments').locator('li').filter({ hasText: 'Card' });
    await row.getByTestId('request-refund').click();
    await page.getByRole('dialog').waitFor();
    await page.getByRole('dialog').getByLabel('Amount').fill('150');
    await page.getByRole('dialog').getByLabel('Reason').fill('Test cancelled by doctor');
    await shot('refund-request-1440', { full: false });
    await axe('refund sheet');
    await page.getByTestId('send-refund').click();
    await page.getByText('Refund request sent').first().waitFor();
    await settle();
    record((await page.getByTestId('invoice-approvals').count()) === 1, 'pending refund approval shown on the invoice');
    // maker-checker: the requester sees no approve button on his own request
    await page.goto(`${BASE}/billing/approvals`);
    await settle();
    record((await page.getByTestId('approve').count()) === 0, 'requester cannot approve own refund (no approve button)');
    await shot('approvals-owner-1440', { full: false });
    await check('approvals @1440');

    // a different user (Branch Manager) approves
    const ctx2 = await newCtx();
    const p2 = await ctx2.newPage();
    wire(p2);
    await login(p2, 'manager@demo-lab.test');
    await p2.goto(`${BASE}/billing/approvals`);
    await p2.waitForLoadState('networkidle');
    await p2.getByTestId('approve').first().click();
    await p2.getByText('Approved').first().waitFor({ timeout: 8000 });
    record(true, 'second user approved the refund');
    await p2.waitForLoadState('networkidle');
    await p2.screenshot({ path: join(OUT, 'approvals-manager-1440.png') });
    await ctx2.close();
    await page.goto(`${BASE}/billing/invoices/${state.inv2}`);
    await settle();
    record((await page.getByTestId('refunds').locator('li').count()) === 1, 'refund recorded on the invoice');
    await shot('invoice-refunded-1440', { full: false });
});

/** The on-screen page printed on A4 (print CSS applied) -> PDF -> PNG, so the print kit output can be looked at. */
const pagePdf = async (name) => {
    const pdf = join(PRINT_DIR, `${name}.pdf`);
    await page.pdf({ path: pdf, format: 'A4', printBackground: true, margin: { top: '10mm', bottom: '10mm', left: '10mm', right: '10mm' } });
    execFileSync('pdftoppm', ['-r', '70', '-png', '-f', '1', '-l', '1', '-singlefile', pdf, join(PRINT_DIR, name)]);
    const pages = Number((execFileSync('pdfinfo', [pdf]).toString().match(/Pages:\s*(\d+)/) ?? [])[1] ?? 0);
    record(pages >= 1 && pages <= 3, `A4 print of ${name}`, `${pages} page(s)`);
};

// ================= 6. coupon admin + redemption =================
await step('coupon: create, use at the counter, usage list', async () => {
    expect4xx(/\/lab\/orders\/quote/);
    await page.goto(`${BASE}/billing/coupons`);
    await settle();
    record((await page.getByTestId('filters-toggle').getAttribute('aria-expanded')) === 'false', 'coupon filters hidden by default');
    await page.getByTestId('new-coupon').click();
    await page.getByRole('dialog').waitFor();
    await page.getByRole('dialog').getByLabel(/^Code/).fill('SAVE10');
    await page.getByRole('dialog').getByLabel(/^Name/).fill('Ten percent off');
    await page.getByRole('dialog').getByLabel(/^Percent\ \(1\-100\)/).fill('10');
    await page.getByRole('dialog').getByLabel(/^Total\ uses/).fill('5');
    await page.getByRole('dialog').getByLabel(/^Uses\ per\ patient/).fill('1');
    await shot('coupon-new-1440', { full: false });
    await axe('coupon sheet');
    await page.getByTestId('save-coupon').click();
    await page.getByText('Coupon saved').first().waitFor();
    await settle();
    record((await page.getByText('SAVE10').count()) > 0, 'coupon appears in the list');
    await shot('coupons-list-1440', { full: false });

    // use it: order with HB (600) -> 10% = 60
    await page.goto(`${BASE}/orders/create`);
    await settle();
    await page.getByRole('combobox', { name: 'Patient' }).fill('Ayesha');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    await page.getByTestId('test-search').fill('hb');
    await page.keyboard.press('Enter');
    await waitTotal(600);
    await page.getByRole('button', { name: 'Coupon or discount' }).click();
    await page.getByLabel('Coupon code').fill('SAVE10');
    await page.keyboard.press('Enter');
    const t1 = await waitTotal(540);
    record(t1 === 540, 'coupon takes 10% off', String(t1));
    await shot('new-order-coupon-1440', { full: false });
    await page.keyboard.press('Control+Enter');
    await page.getByTestId('order-done').waitFor();
    state.order3 = (await page.getByRole('link', { name: 'View order' }).getAttribute('href')).split('/').pop();
    record(money(await page.getByTestId('done-balance').innerText()) === 0, 'coupon order paid in full');

    // same patient, same coupon again -> per-patient limit message, order total stays full price
    await page.getByTestId('another-order').click();
    await page.getByRole('combobox', { name: 'Patient' }).fill('Ayesha');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    await page.getByTestId('test-search').fill('hb');
    await page.keyboard.press('Enter');
    await waitTotal(600);
    await page.getByRole('button', { name: 'Coupon or discount' }).click();
    await page.getByLabel('Coupon code').fill('SAVE10');
    await page.keyboard.press('Enter');
    await page.getByText(/already used the coupon/).waitFor({ timeout: 8000 });
    record(true, 'per-patient coupon limit is explained inline');
    await shot('new-order-coupon-limit-1440', { full: false });
    expect4xx();

    await page.goto(`${BASE}/billing/coupons`);
    await settle();
    await page.getByRole('row', { name: /SAVE10/ }).click();
    await page.getByTestId('redemptions').waitFor();
    record((await page.getByTestId('redemptions').locator('li').count()) === 1, 'usage list shows one redemption');
    await shot('coupon-usage-1440', { full: false });
    await axe('coupon usage');
});

// ================= 7. shift close, day close, commissions, discounts report =================
await step('shift close with cash reconciliation + day close', async () => {
    await page.goto(`${BASE}/billing/shifts`);
    await settle();
    await page.getByTestId('current-shift').waitFor();
    await shot('shifts-open-1440', { full: false });
    await check('shifts @1440');
    const cash = Number(psql("select coalesce(sum(amount),0) from payments where method='cash' and status='posted'"));
    await page.getByTestId('close-shift').click();
    await page.getByRole('dialog').waitFor();
    const expected = money(await page.getByTestId('expected-cash').innerText());
    record(expected === 1000 + cash, 'expected cash = opening + cash payments', `expected=${expected} db=${1000 + cash}`);
    await page.getByLabel('Counted cash').fill(String(expected - 50));
    const v = await page.getByTestId('variance').innerText();
    record(/50/.test(v), 'variance of 50 shown live', v);
    await shot('shift-close-1440', { full: false });
    await axe('close shift sheet');
    await page.getByRole('dialog').getByRole('button', { name: 'Close shift' }).click();
    await page.getByText('Shift closed').first().waitFor();
    await settle();
    await page.getByTestId('shift-detail').waitFor();
    record(/50/.test(await page.getByTestId('shift-variance').innerText()), 'closed shift shows variance');
    await shot('shift-closed-1440', { full: false });
    await pagePdf('shift-summary-a4');

    await page.goto(`${BASE}/billing/day-close`);
    await settle();
    await page.getByTestId('day-close').waitFor();
    const net = money(await page.getByTestId('net-collection').innerText());
    const dbNet = Number(psql("select coalesce(sum(amount),0) from payments where status='posted'")) - Number(psql('select coalesce(sum(amount),0) from refunds'));
    record(net === dbNet, 'day close net collection matches the ledger', `ui=${net} db=${dbNet}`);
    await shot('day-close-1440', { full: false });
    await check('day close @1440');
    await pagePdf('day-close-a4');
});

await step('commissions + payout run, discounts report', async () => {
    await page.goto(`${BASE}/billing/commissions`);
    await settle();
    record((await page.getByText('Dr. Kamran Shah').count()) > 0, 'commission accrued for the referrer');
    await shot('commissions-1440', { full: false });
    await check('commissions @1440');
    await page.getByRole('button', { name: 'Payout run' }).click();
    await page.getByRole('dialog').waitFor();
    await page.getByRole('dialog').getByRole('combobox', { name: /Referred by/ }).fill('Kam');
    await page.getByRole('option', { name: /Kamran/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByRole('dialog').getByRole('button', { name: 'Preview' }).click();
    await page.getByTestId('payout-preview').waitFor();
    await shot('payout-run-1440', { full: false });
    await axe('payout run sheet');
    await page.getByRole('dialog').getByRole('button', { name: /^Pay / }).click();
    await page.getByText('Payout recorded').first().waitFor();
    record(true, 'commission payout run recorded');
    await page.goto(`${BASE}/billing/payouts`);
    await settle();
    await shot('payouts-1440', { full: false });
    await check('payouts @1440');
    await page.goto(`${BASE}/billing/discounts`);
    await settle();
    record((await page.getByTestId('discount-total').count()) === 1, 'discounts report shows a total');
    await shot('discounts-1440', { full: false });
    await check('discounts @1440');
    await pagePdf('discounts-a4');
});

// ================= 8. patients: list filters, 360, edit, duplicate -> merge =================
await step('patients: duplicate create-anyway, 360, edit, merge', async () => {
    await page.goto(`${BASE}/patients/create`);
    await settle();
    await page.getByLabel('Full name').fill('Ayesha Siddique');
    await page.getByLabel('Age (years)').fill('34');
    await page.getByLabel('Phone').fill('0300 1234567');
    await page.getByLabel('Phone').blur();
    await page.getByTestId('duplicate-warning').waitFor();
    await page.getByRole('button', { name: /create anyway/i }).click();
    await page.waitForURL(/\/patients\/[0-9a-f-]{36}$/);
    await settle();
    state.dupId = page.url().split('/').pop();
    record(true, 'duplicate registered after the warning (create anyway)');

    // 360 of the original: balance due from the refund, timeline of orders/payments
    await page.goto(`${BASE}/patients/${state.patientId}`);
    await settle();
    record(money(await page.getByTestId('balance-due').innerText()) === 150, 'patient 360 balance due = refunded amount 150', await page.getByTestId('balance-due').innerText());
    await shot('patient-360-1440', { full: false });
    await check('patient 360 @1440');

    // edit: change city, quick keyboard save
    await page.goto(`${BASE}/patients/${state.patientId}/edit`);
    await settle();
    await page.getByLabel('City').fill('Lahore');
    await page.keyboard.press('Control+Enter').catch(() => {});
    await page.getByRole('button', { name: 'Save' }).click();
    await page.waitForURL(new RegExp(`/patients/${state.patientId}$`));
    await settle();
    record((await page.getByText('Lahore').count()) > 0, 'edited city shows on the 360');

    // merge the duplicate into the original
    await page.goto(`${BASE}/patients/${state.dupId}`);
    await settle();
    await page.locator('main').getByTestId('row-actions').first().click();
    await page.getByRole('menuitem', { name: 'Merge duplicate' }).click();
    await page.getByRole('dialog').waitFor();
    await page.getByRole('dialog').getByRole('combobox').fill('Siddiqui');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await shot('patient-merge-1440', { full: false });
    await axe('merge sheet');
    await page.getByRole('dialog').getByRole('button', { name: 'Merge patients' }).click();
    await page.waitForURL(new RegExp(`/patients/${state.patientId}$`), { timeout: 10000 });
    record(true, 'merge redirects to the surviving patient');
    await settle();

    // list with maximal filters, hidden by default
    await page.goto(`${BASE}/patients`);
    await settle();
    await page.getByTestId('filters-toggle').click();
    await page.getByTestId('filters-panel').waitFor();
    await shot('patients-filters-open-1440', { full: false });
    await check('patients filters open @1440');
    await page.getByTestId('filters-panel').getByLabel('Phone').fill('0300');
    await page.getByRole('button', { name: 'Apply filters' }).click();
    await settle();
    record((await page.getByTestId('filters-count').innerText()) === '1', 'filter count badge = 1');
    await shot('patients-list-1440', { full: false });
    await pagePdf('patients-list-a4');
});

// ================= 9. receptionist: landing, over-limit discount -> approval =================
await step('receptionist: lands on New order; over-limit discount opens an approval', async () => {
    const ctx3 = await newCtx();
    const p3 = await ctx3.newPage();
    wire(p3);
    await login(p3, 'reception@demo-lab.test');
    record(/\/orders\/create$/.test(p3.url()), 'receptionist lands on New order', p3.url());
    await p3.waitForLoadState('networkidle');
    // returning patient: referrer from the previous order is prefilled
    await p3.getByRole('combobox', { name: 'Patient' }).fill('Ayesha');
    await p3.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await p3.keyboard.press('Enter');
    await p3.getByTestId('patient-card').waitFor();
    record(await p3.locator('main').getByText('Dr. Kamran Shah').first().waitFor({ timeout: 5000 }).then(() => true, () => false), 'returning patient: last referrer prefilled');
    await p3.getByTestId('test-search').fill('plt');
    await p3.keyboard.press('Enter');
    await p3.waitForFunction(() => document.querySelectorAll('[data-testid=basket] li').length === 1);
    await p3.getByRole('button', { name: 'Coupon or discount' }).click();
    await p3.getByLabel('Value').fill('20');
    await p3.getByLabel('Reason').fill('Staff relative');
    await p3.getByTestId('needs-approval').waitFor({ timeout: 8000 });
    record(true, 'over-limit discount shows the approval notice');
    await p3.screenshot({ path: join(OUT, 'receptionist-needs-approval-1440.png') });
    // payment switches to "pay later" by itself while the discount awaits approval
    record(await p3.getByTestId('pay-later').isChecked(), 'payment is left due while the discount awaits approval');
    await p3.keyboard.press('Control+Enter');
    await p3.getByTestId('order-done').waitFor({ timeout: 15000 });
    record((await p3.getByRole('status').filter({ hasText: /approval/i }).count()) > 0, 'done screen says an approval request was opened');
    await p3.screenshot({ path: join(OUT, 'receptionist-order-done-1440.png') });
    await ctx3.close();
    // approve it as the manager
    const ctx4 = await newCtx();
    const p4 = await ctx4.newPage();
    wire(p4);
    await login(p4, 'manager@demo-lab.test');
    await p4.goto(`${BASE}/billing/approvals`);
    await p4.waitForLoadState('networkidle');
    await p4.getByTestId('approve').first().click();
    await p4.getByText('Approved').first().waitFor({ timeout: 8000 });
    await p4.waitForLoadState('networkidle');
    record((await p4.getByRole('alert').count()) === 0, 'manager approved the discount without an error');
    let disc = 0;
    for (let i = 0; i < 20 && disc === 0; i++) {
        disc = Number(psql("select coalesce(sum(amount),0) from discounts where source='manual' and approved_by is not null and reason='Staff relative'"));
        if (disc === 0) await p4.waitForTimeout(250);
    }
    record(disc === 120, 'approved discount is applied to the invoice', String(disc));
    await ctx4.close();
});

// ================= 9b. Urdu / RTL =================
await step('urdu: RTL layout of the counter screens', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${BASE}/orders/create`);
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const [name, path] of [['new-order', '/orders/create'], ['patients', '/patients'], ['order-detail', `/orders/${state.orderId}`], ['invoice-detail', `/billing/invoices/${state.inv2}`], ['shifts', '/billing/shifts'], ['coupons', '/billing/coupons']]) {
        await page.goto(`${BASE}${path}`);
        await settle();
        record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', `urdu page is RTL ${name}`);
        await noOverflow(`urdu ${name} @1440`);
        await noInnerScroll(`urdu ${name} @1440`);
        if (name === 'new-order' || name === 'invoice-detail') await axe(`urdu ${name}`);
        // no English message keys leaking through: untranslated keys render as the key itself
        const leaked = await page.evaluate(() => (document.body.innerText.match(/\bcn\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
        record(leaked.length === 0, `no raw i18n keys on urdu ${name}`, leaked.join(','));
        await shot(`urdu-${name}-1440`, { full: false });
    }
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

// ================= 10. responsive sweep: every screen at phone / tablet / laptop / desktop / zoomed =================
const SCREENS = () => [
    ['patients', '/patients'], ['patient-register', '/patients/create'], ['patient-360', `/patients/${state.patientId}`], ['patient-edit', `/patients/${state.patientId}/edit`],
    ['orders', '/orders'], ['order-detail', `/orders/${state.orderId}`],
    ['invoices', '/billing'], ['invoice-detail', `/billing/invoices/${state.inv2}`], ['approvals', '/billing/approvals'], ['shifts', '/billing/shifts'],
    ['day-close', '/billing/day-close'], ['commissions', '/billing/commissions'], ['payouts', '/billing/payouts'], ['coupons', '/billing/coupons'], ['discounts', '/billing/discounts'],
];
/** a worst-case New order: patient, 3 tests, discount panel, extra options and a split payment all open at once */
const loadBusyOrder = async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    await page.getByRole('combobox', { name: 'Patient' }).fill('Ayesha');
    await page.getByRole('option', { name: /Ayesha Siddiqui/ }).first().waitFor();
    await page.keyboard.press('Enter');
    await page.getByTestId('patient-card').waitFor();
    await page.waitForTimeout(200);
    record(await page.evaluate(() => document.activeElement?.getAttribute('data-testid') === 'test-search'), 'after picking the patient the focus moves to the test search');
    let n = 0;
    for (const code of ['cbc', 'lipid', 'hb']) {
        await page.getByTestId('test-search').fill(code);
        await page.keyboard.press('Enter');
        n += 1;
        await page.waitForFunction((c) => document.querySelectorAll('[data-testid=basket] li').length === c, n);
    }
    await page.getByRole('button', { name: 'Coupon or discount' }).click();
    await page.getByRole('button', { name: /Collection centre, corporate/ }).click();
    await page.getByRole('button', { name: 'Split payment' }).click();
    await page.waitForTimeout(500);
};
const sweepOne = async (label, w, h, { doAxe = false, doShot = false } = {}) => {
    await page.setViewportSize({ width: w, height: h });
    for (const [name, path] of SCREENS()) {
        current = `sweep ${name} @${label}`;
        const before = log.length;
        try {
            await page.goto(`${BASE}${path}`);
            await settle();
            const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
            record(sw <= cw, `no horizontal overflow ${name} @${label}`, `scrollWidth=${sw} clientWidth=${cw}`);
            if (w >= 1024) await noInnerScroll(`${name} @${label}`);
            if (doAxe) await axe(`${name} @${label}`);
            if (doShot) await shot(`${name}-${label}`, { full: false });
        } catch (e) {
            record(false, `${name} @${label}`, e.message.split('\n')[0]);
        }
        const noise = log.slice(before);
        if (noise.length) record(false, `${name} @${label}: console/network noise`, noise.join(' | '));
    }
    // New order, worst case
    current = `sweep new-order @${label}`;
    const before = log.length;
    try {
        await loadBusyOrder();
        const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
        record(sw <= cw, `no horizontal overflow new-order(busy) @${label}`, `scrollWidth=${sw} clientWidth=${cw}`);
        if (w >= 1024) {
            await noInnerScroll(`new-order(busy) @${label}`);
            const box = await page.getByTestId('confirm-order').boundingBox();
            const vh = h;
            record(!!box && box.y >= 0 && box.y + box.height <= vh, `Confirm order + total visible without scrolling @${label}`, box ? `bottom=${Math.round(box.y + box.height)} viewport=${vh}` : 'not found');
        }
        if (doAxe) await axe(`new-order(busy) @${label}`);
        if (doShot) await shot(`new-order-busy-${label}`, { full: false });
    } catch (e) {
        record(false, `new-order(busy) @${label}`, e.message.split('\n')[0]);
    }
    const noise = log.slice(before);
    if (noise.length) record(false, `new-order @${label}: console/network noise`, noise.join(' | '));
};

await step('sweep: phone / tablet / laptop widths (axe + screenshots)', async () => {
    for (const w of WIDTHS) await sweepOne(String(w), w, w < 768 ? 800 : 900, { doAxe: true, doShot: true });
});
await step('sweep: common desktop resolutions', async () => {
    for (const [w, h] of DESKTOPS) await sweepOne(`${w}x${h}`, w, h, { doAxe: w === 1280 || w === 1920, doShot: true });
});
await step('sweep: browser zoom 125% / 150%', async () => {
    // browser zoom shrinks the CSS viewport: a 1920x1080 screen at 150% is a 1280x720 CSS viewport
    for (const [w, h] of [[1280, 720], [1366, 768], [1920, 1080]]) {
        for (const z of [1.25, 1.5]) await sweepOne(`${w}x${h}-zoom${Math.round(z * 100)}`, Math.round(w / z), Math.round(h / z), { doAxe: false, doShot: false });
    }
});

// ================= wrap up =================
await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
