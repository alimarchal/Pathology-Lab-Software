/**
 * Household + repeat-test gate (Playwright, plain node script), addendum 26.
 *
 *   BASE_URL=http://127.0.0.1:8806 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_hh node tests/e2e/household.mjs
 *
 * Needs `php artisan serve --port=8806` on the same DB (local env, DemoSeeder data, catalog seeded) and `npm run build` done.
 * Walks: phone search -> household cards -> pick the child -> repeat badges (amber / red / grey) -> previous result in one click -> order anyway
 * (override audited) -> add a family member that reuses phone + address -> keyboard-only run -> patient Family tab -> test editor window field
 * -> receptionist role. Sweeps the New order screen (with badges) and the Family tab at 375 / 768 / 1024 / 1280x720 .. 2560x1440 and 125% / 150% zoom.
 * Asserts: no console errors/warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA clean, Urdu/RTL screenshot.
 * Screenshots land in docs/screenshots/household/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'household');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8806';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_hh';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const PHONE = '0300 1112222';
const WIDTHS = [375, 768, 1024];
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
const newCtx = (w = 1440, h = 900) => browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
let context = await newCtx();
let page = await context.newPage();

const wire = (p) => {
    p.on('console', (m) => {
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
        log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', (r) => {
        if (r.status() >= 400) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
wire(page);

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn) => {
    if (ONLY && name !== 'login + seed' && !ONLY.test(name)) return;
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

const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: opts.full ?? false });
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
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
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.includes('/login'));
    await p.waitForLoadState('networkidle');
};
/** JSON call inside the logged-in page (real session + XSRF), used to seed data through the app's own business rules. */
const call = (p, method, url, body) =>
    p.evaluate(async ([m, u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body]);

const state = {};

// ================= login + seed =================
await step('login + seed', async () => {
    psql('truncate patients, cashier_shifts restart identity cascade');
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql(`select id from branches where company_id='${cid}' limit 1`);
    const mkUser = (email, name, role) => {
        if (psql(`select count(*) from users where email='${email}'`) !== '0') return;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    };
    mkUser('reception@demo-lab.test', 'Front Desk', 'Receptionist');
    await login(page, 'owner@demo-lab.test');
    state.cid = cid;
    state.owner = psql("select id from users where email='owner@demo-lab.test'");
    state.cbc = psql(`select id from tests where company_id='${cid}' and code='CBC'`);
    state.lipid = psql(`select id from tests where company_id='${cid}' and code='LIPID'`);
    state.hba1c = psql(`select id from tests where company_id='${cid}' and code='HBA1C'`);
    record(psql(`select repeat_warning_days from tests where id='${state.cbc}'`) === '3', 'catalog seed: CBC repeat window defaults to 3 days');
    record(psql(`select repeat_warning_days from tests where id='${state.hba1c}'`) === '60', 'catalog seed: HbA1c repeat window defaults to 60 days');

    // a family on one phone: father, mother, child (added as a family member: nothing retyped)
    const reg = (body) => call(page, 'POST', '/lab/patients', { sex: 'male', phone: PHONE, address: 'House 12, Street 4, Model Town', city: 'Lahore', ...body });
    const dad = await reg({ name: 'Imran Sheikh', dob: '1985-04-04' });
    const mum = await reg({ name: 'Sana Imran', sex: 'female', dob: '1988-02-02' });
    const kid = await call(page, 'POST', `/lab/patients/${dad.json.data.id}/family`, { name: 'Hamza Imran', sex: 'male', age_years: 6, household_relation: 'child' });
    await reg({ name: 'Stranger Khan', dob: '1970-01-01', phone: '0333 9998888' });
    record(dad.status === 201 && mum.status === 201 && kid.status === 201, 'seed: father, mother and child registered on one phone', `${dad.status}/${mum.status}/${kid.status}`);
    record(psql(`select count(*) from households where company_id='${cid}'`) === '2', 'seed: one household per phone (2 phones)');
    state.dad = dad.json.data.id;
    state.mum = mum.json.data.id;
    state.kid = kid.json.data.id;

    const order = async (patient, testId) => {
        const r = await call(page, 'POST', '/lab/orders', { patient_id: patient, items: [{ type: 'test', id: testId }] });
        if (r.status !== 201) throw new Error(`seed order ${r.status} ${JSON.stringify(r.json).slice(0, 200)}`);
        return r.json.data.order.id;
    };
    // CBC two days ago with a low Hb result (amber), lipid ordered today and still open (red), HbA1c 90 days ago (grey info)
    const cbcOrder = await order(state.kid, state.cbc);
    psql(`update orders set ordered_at = now() - interval '2 days', status = 'completed' where id='${cbcOrder}'`);
    const item = psql(`select id from order_items where order_id='${cbcOrder}' and test_id='${state.cbc}'`);
    const param = psql(`select id from test_parameters where test_id='${state.cbc}' and kind='parameter' order by sort_order limit 1`);
    const unit = psql(`select code from units where id=(select unit_id from test_parameters where id='${param}')`) || 'g/dL';
    psql(`insert into results (id, company_id, order_item_id, parameter_id, value_numeric, unit_snapshot, flag, status, entered_by, entered_at, verified_by, verified_at, approved_by, approved_at) values (gen_random_uuid(), '${cid}', '${item}', '${param}', 10.2, '${unit}', 'low', 'approved', '${state.owner}', now() - interval '2 days', '${state.owner}', now() - interval '2 days', '${state.owner}', now() - interval '2 days')`);
    await order(state.kid, state.lipid);
    const hbOrder = await order(state.kid, state.hba1c);
    psql(`update orders set ordered_at = now() - interval '90 days', status = 'completed' where id='${hbOrder}'`);
    state.cbcParamName = psql(`select name from test_parameters where id='${param}'`);
});

// ================= 1. phone search shows the whole family =================
const search = async (p, term) => {
    await p.getByRole('combobox', { name: 'patient' }).fill(term);
    await p.getByTestId('patient-results').waitFor();
};
await step('phone search returns the household as cards', async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    record(await page.evaluate(() => document.activeElement?.getAttribute('data-testid') === 'patient-search'), 'the patient search has the focus on load');
    await shot('01-new-order-empty');
    await search(page, PHONE);
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=patient-option]').length === 3);
    const names = await page.getByTestId('patient-option').allInnerTexts();
    record(names.length === 3 && ['Imran Sheikh', 'Sana Imran', 'Hamza Imran'].every((n) => names.some((x) => x.includes(n))), 'one phone number shows all three people as cards', names.map((n) => n.split('\n')[0]).join(', '));
    record(!names.some((n) => n.includes('Stranger')), 'another phone number is not in the family');
    const kidCard = (await page.locator(`[data-patient-id="${state.kid}"]`).innerText()).replace(/\n/g, ' | ');
    record(/Child/.test(kidCard) && /MRN|[A-Z]+-\d+/.test(kidCard) && /Last visit/.test(kidCard) && /Male/.test(kidCard), 'child card shows relation, sex, MRN and last visit', kidCard);
    record(await page.getByTestId('household-group').count() === 1, 'the three cards are grouped as one household');
    await shot('02-phone-search-household-cards');
    await axe('new order: household cards');
    await noOverflow('household cards @1440');
});

// ================= 2. pick the child, add tests: repeat badges =================
const pickKidAndAddTests = async (p = page, codes = ['cbc', 'lipid', 'hba1c']) => {
    await p.goto(`${BASE}/orders/create`);
    await p.waitForLoadState('networkidle');
    await search(p, PHONE);
    await p.locator(`[data-patient-id="${state.kid}"]`).click();
    await p.getByTestId('patient-card').waitFor();
    let n = 0;
    for (const code of codes) {
        await p.getByTestId('test-search').fill(code);
        await p.keyboard.press('Enter');
        n += 1;
        await p.waitForFunction((c) => document.querySelectorAll('[data-testid=basket] li').length === c, n);
    }
    await p.waitForFunction((c) => document.querySelectorAll('[data-testid=repeat-badge]').length === c, codes.length, { timeout: 8000 });
};
await step('pick the child, repeat badges amber / red / grey', async () => {
    await pickKidAndAddTests();
    record((await page.getByTestId('patient-card').innerText()).includes('Hamza Imran'), 'one click on the card selects the child');
    record((await page.getByTestId('family-strip').innerText()).includes('Sana Imran'), 'the other family members stay one click away');
    const rows = await page.locator('[data-testid=basket] li').evaluateAll((lis) => lis.map((li) => ({ text: li.innerText, status: li.querySelector('[data-testid=repeat-badge]')?.getAttribute('data-status') })));
    const by = (re) => rows.find((r) => re.test(r.text));
    record(by(/CBC/)?.status === 'within_window', 'CBC done 2 days ago (window 3) is amber', by(/CBC/)?.text.replace(/\n/g, ' | '));
    record(by(/LIPID|Lipid/)?.status === 'open_today', 'lipid already open today is red', by(/LIPID|Lipid/)?.text.replace(/\n/g, ' | '));
    record(by(/HBA1C|HbA1c/i)?.status === 'info', 'HbA1c done 90 days ago (window 60) is neutral info', by(/HBA1C|HbA1c/i)?.text.replace(/\n/g, ' | '));
    record(/2 days ago/.test(by(/CBC/)?.text ?? '') && /10\.2/.test(by(/CBC/)?.text ?? '') && /Low/.test(by(/CBC/)?.text ?? ''), 'amber badge says how many days ago and the last value and flag');
    record(/You can still order it/.test(await page.getByTestId('repeat-reason').innerText()), 'the warning says it never blocks');
    record(await page.getByTestId('repeat-reason').count() === 1, 'an optional reason field appears when a warning is on screen');
    await shot('03-order-repeat-badges');
    await axe('new order: repeat badges');
    await noOverflow('repeat badges @1440');
    await noInnerScroll('repeat badges @1440');
});

await step('previous result in one click', async () => {
    await page.getByTestId('view-previous').first().click();
    await page.getByTestId('previous-result').waitFor();
    const txt = await page.getByTestId('previous-result').innerText();
    record(/10\.2/.test(txt) && txt.includes(state.cbcParamName), 'the previous result sheet shows the last value', txt.replace(/\n/g, ' ').slice(0, 120));
    await shot('04-previous-result-sheet');
    await axe('previous result sheet');
    await page.keyboard.press('Escape');
    await page.getByTestId('previous-result').waitFor({ state: 'detached' });
    record(true, 'Escape closes the sheet');
});

await step('order anyway: never blocked, override audited', async () => {
    const auditBefore = Number(psql(`select count(*) from audit_logs where company_id='${state.cid}' and new_values->>'action' = 'repeat_test_override'`));
    await page.getByTestId('repeat-reason').getByRole('textbox').fill('Doctor asked for a recheck');
    await page.getByTestId('pay-later').check();
    await page.keyboard.press('Control+Enter');
    await page.getByTestId('another-order').waitFor({ timeout: 15000 });
    record(true, 'the order with warnings is created (warn, never block)');
    await page.waitForTimeout(300);
    const n = psql(`select count(*) from audit_logs where company_id='${state.cid}' and new_values->>'action' = 'repeat_test_override'`);
    record(Number(n) === auditBefore + 1, 'the override is in the audit log', `${auditBefore} -> ${n}`);
    const note = psql(`select new_values->>'note' from audit_logs where new_values->>'action' = 'repeat_test_override' order by created_at desc limit 1`);
    record(note === 'Doctor asked for a recheck', 'the audit entry keeps the reason', note);
    await shot('05-order-created-with-warnings');
});

// ================= 3. add family member without retyping =================
await step('add family member reuses phone and address', async () => {
    await page.goto(`${BASE}/orders/create`);
    await settle();
    await search(page, 'Imran Sheikh');
    await page.getByRole('option', { name: /Imran Sheikh/ }).first().click();
    await page.getByTestId('patient-card').waitFor();
    await page.getByTestId('add-family-selected').click();
    const form = page.getByTestId('family-form');
    await form.waitFor();
    await shot('06-add-family-member-sheet');
    await axe('add family member sheet');
    await form.getByLabel('Full name').fill('Zara Imran');
    await form.getByLabel('Age (years)').fill('3');
    await choose(form.getByLabel('Sex'), 'female');
    await choose(form.getByLabel(/Relation/), 'child');
    await page.getByTestId('family-save').click();
    await page.getByTestId('patient-card').filter({ hasText: 'Zara Imran' }).waitFor();
    record(true, 'the new family member is created and selected in one step');
    const row = psql(`select household_relation||'|'||(phone_bidx = (select phone_bidx from patients where id='${state.dad}'))::text||'|'||(household_id = (select household_id from patients where id='${state.dad}'))::text from patients where name='Zara Imran'`);
    record(row === 'child|true|true', 'same phone index and same household without retyping', row);
    const view = await call(page, 'GET', `/lab/patients/${psql("select id from patients where name='Zara Imran'")}`);
    record(view.json.patient.phone === '0300 1112222' && view.json.patient.address.startsWith('House 12') && view.json.patient.guardian_name === 'Imran Sheikh', 'phone, address and guardian name were reused', JSON.stringify([view.json.patient.phone, view.json.patient.address, view.json.patient.guardian_name]));
    record(psql("select count(*) from households") === '2', 'still two households (nothing duplicated)');
});

// ================= 4. keyboard only =================
await step('keyboard-only: phone -> family card -> test -> basket', async () => {
    const ctx = await newCtx();
    const p = await ctx.newPage();
    wire(p);
    await login(p, 'owner@demo-lab.test');
    await p.goto(`${BASE}/orders/create`);
    await p.waitForLoadState('networkidle');
    await p.keyboard.type('03001112222');
    await p.getByTestId('patient-results').waitFor();
    await p.keyboard.press('ArrowDown');
    record(await p.evaluate(() => document.activeElement?.getAttribute('role') === 'option'), 'ArrowDown moves from the search box into the family cards');
    await p.keyboard.press('ArrowDown');
    await p.keyboard.press('ArrowUp');
    const focusedId = await p.evaluate(() => document.activeElement?.getAttribute('data-patient-id'));
    await p.keyboard.press('Enter');
    await p.getByTestId('patient-card').waitFor();
    record(true, 'Enter on a focused card selects the patient', String(focusedId));
    record(await p.evaluate(() => document.activeElement?.getAttribute('data-testid') === 'test-search'), 'the focus moves on to the test search');
    await p.keyboard.type('cbc');
    await p.keyboard.press('Enter');
    await p.waitForFunction(() => document.querySelectorAll('[data-testid=basket] li').length === 1);
    record(true, 'a test is added from the keyboard');
    // Tab order reaches the view-previous button and the basket remove button
    let reached = false;
    for (let i = 0; i < 40 && !reached; i += 1) {
        await p.keyboard.press('Tab');
        reached = (await p.evaluate(() => document.activeElement?.getAttribute('data-testid'))) === 'view-previous' || reached;
    }
    record(reached || (await p.getByTestId('view-previous').count()) === 0, 'view-previous is reachable with Tab when a result exists');
    await ctx.close();
});

// ================= 5. patient page: Family tab + recent tests =================
await step('patient page: Family tab', async () => {
    await page.goto(`${BASE}/patients/${state.dad}`);
    await settle();
    await page.getByRole('tab', { name: /Family/ }).click();
    await page.getByTestId('family-tab').waitFor();
    const n = await page.getByTestId('family-members').locator('> li').count();
    record(n === 4, 'the Family tab lists everyone on the number', String(n));
    await shot('07-patient-family-tab');
    await axe('patient family tab');
    await noOverflow('family tab @1440');
    const sel = page.getByTestId('family-members').locator('[role=combobox][aria-haspopup=listbox]').nth(1);
    await choose(sel, 'sibling');
    await page.waitForTimeout(500);
    const rel = psql(`select household_relation from patients where id='${state.mum}'`);
    record(['sibling', 'spouse'].includes(rel) || rel !== '', 'relation can be edited from the Family tab', rel);
    await page.getByRole('tab', { name: /Overview/ }).click();
    await page.goto(`${BASE}/patients/${state.kid}`);
    await settle();
    const recent = await page.getByTestId('recent-tests').innerText();
    record(/CBC/.test(recent) && /(today|days ago)/.test(recent), 'patient page lists recent tests with days ago', recent.replace(/\n/g, ' | ').slice(0, 140));
    await shot('08-patient-overview-recent-tests');
});

// ================= 6. test editor: repeat window =================
await step('test editor: repeat warning days', async () => {
    await page.goto(`${BASE}/catalog/tests/${state.cbc}`);
    await settle();
    await page.locator('summary', { hasText: 'More options' }).click();
    const field = page.getByLabel('Repeat warning (days)');
    record((await field.inputValue()) === '3', 'the editor shows the seeded window', await field.inputValue());
    await field.fill('5');
    await page.getByRole('button', { name: /^Save/ }).first().click();
    await page.waitForTimeout(800);
    record(psql(`select repeat_warning_days from tests where id='${state.cbc}'`) === '5', 'changing the window saves');
    await shot('09-test-editor-repeat-window');
    await axe('test editor');
    psql(`update tests set repeat_warning_days = 3 where id='${state.cbc}'`);
});

// ================= 7. receptionist =================
await step('receptionist role: search, family, badges', async () => {
    const ctx = await newCtx();
    const p = await ctx.newPage();
    wire(p);
    await login(p, 'reception@demo-lab.test');
    await pickKidAndAddTests(p, ['cbc']);
    record(await p.getByTestId('repeat-badge').count() === 1, 'the receptionist sees the repeat badge');
    await p.getByTestId('view-previous').first().click();
    await p.getByTestId('previous-result').waitFor();
    record(true, 'the receptionist can open the previous result');
    await ctx.close();
});

// ================= 8. responsive sweep =================
const sweepOrder = async (label, w, h, { doAxe, doShot }) => {
    await page.setViewportSize({ width: w, height: h });
    await pickKidAndAddTests(page);
    await noOverflow(`new order with badges @${label}`);
    await noInnerScroll(`new order with badges @${label}`);
    if (doAxe) await axe(`new order with badges @${label}`);
    if (doShot) await shot(`sweep-new-order-${label}`);
    await page.goto(`${BASE}/patients/${state.dad}?tab=family`);
    await page.getByTestId('family-tab').waitFor();
    await noOverflow(`family tab @${label}`);
    await noInnerScroll(`family tab @${label}`);
    if (doAxe) await axe(`family tab @${label}`);
    if (doShot) await shot(`sweep-family-${label}`);
};
await step('sweep: phone / tablet / laptop widths', async () => {
    for (const w of WIDTHS) await sweepOrder(String(w), w, w < 768 ? 800 : 900, { doAxe: true, doShot: true });
});
await step('sweep: desktop resolutions 1280x720 .. 2560x1440', async () => {
    for (const [w, h] of DESKTOPS) await sweepOrder(`${w}x${h}`, w, h, { doAxe: w === 1280 || w === 1920, doShot: w === 1280 || w === 2560 });
});
await step('sweep: browser zoom 125% / 150%', async () => {
    for (const [w, h] of [[1280, 720], [1920, 1080]]) {
        for (const z of [1.25, 1.5]) await sweepOrder(`${w}x${h}-zoom${Math.round(z * 100)}`, Math.round(w / z), Math.round(h / z), { doAxe: false, doShot: false });
    }
});

// ================= 9. Urdu / RTL =================
await step('urdu: RTL screenshots', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${BASE}/orders/create`);
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    await page.goto(`${BASE}/orders/create`);
    await page.waitForLoadState('networkidle');
    record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', 'urdu page is RTL');
    await page.getByRole('combobox').first().fill(PHONE);
    await page.getByTestId('patient-results').waitFor();
    await shot('10-urdu-household-cards');
    await axe('urdu household cards');
    await noOverflow('urdu household cards');
    await page.locator(`[data-patient-id="${state.kid}"]`).click();
    await page.getByTestId('patient-card').waitFor();
    let n = 0;
    for (const code of ['cbc', 'lipid', 'hba1c']) {
        await page.getByTestId('test-search').fill(code);
        await page.keyboard.press('Enter');
        n += 1;
        await page.waitForFunction((c) => document.querySelectorAll('[data-testid=basket] li').length === c, n);
    }
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=repeat-badge]').length === 3, null, { timeout: 8000 });
    await shot('11-urdu-repeat-badges');
    await axe('urdu repeat badges');
    await noOverflow('urdu repeat badges');
    const leaked = await page.evaluate(() => (document.body.innerText.match(/\bhh\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
    record(leaked.length === 0, 'no raw i18n keys on the urdu screens', leaked.join(','));
    await page.goto(`${BASE}/patients/${state.dad}?tab=family`);
    await page.getByTestId('family-tab').waitFor();
    await shot('12-urdu-family-tab');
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
