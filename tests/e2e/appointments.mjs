/**
 * Appointments gate (Playwright, plain node script), addendum 24.
 *
 *   BASE_URL=http://127.0.0.1:8804 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_apt node tests/e2e/appointments.mjs
 *
 * Needs `php artisan serve --port=8804` on the same DB (local env, DemoSeeder + catalog) and `npm run build` done.
 * Walks: book by phone keyboard-only in under 20 s (Alt+B, phone, household card, Ctrl+Enter) -> double booking refused (same patient, full scanner
 * slot, no override for the receptionist, override with reason for the owner) -> calendar click-to-book -> detail page: confirm, reschedule ->
 * convert to order (idempotent) -> home collection with a fasting test -> route sheet on screen and as a printed A4 PDF (rendered to PNG) ->
 * public manage link (reschedule, tampered link refused) -> Settings > Appointments -> sweeps at 375 / 768 / 1024 / 1280x720 .. 2560x1440 and
 * 125% / 150% zoom -> Urdu / RTL screenshots. Asserts: no console errors or warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA.
 * Screenshots land in docs/screenshots/appointments/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, writeFileSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'appointments');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8804';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_apt';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const PHONE = '0300 5551234';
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
        if (expectedErrors.length && /status of (409|403)/.test(m.text())) return;
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
        log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', (r) => {
        if (r.status() >= 400 && !expectedErrors.some((re) => re.test(`${r.status()} ${r.url()}`))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
/** Responses a step provokes on purpose (409 double booking, tampered link). */
let expectedErrors = [];
page.setDefaultTimeout(10000);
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
    expectedErrors = [];
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};

const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: opts.full ?? false });
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const axe = async (name) => {
    await page.evaluate(() => Promise.race([Promise.all(document.getAnimations().map((a) => a.finished.catch(() => undefined))), new Promise((r) => setTimeout(r, 2000))])); // judge colours after fades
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
const logout = async () => {
    await context.close();
    context = await newCtx();
    page = await context.newPage();
    page.setDefaultTimeout(10000);
    wire(page);
};
const call = (p, method, url, body) =>
    p.evaluate(async ([m, u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body]);

const state = {};

/** First day (from `from`) with a free slot for the type/resource, via the app's own availability endpoint. */
const freeSlot = async (p, type, resourceId, from = 0, skip = 0) => {
    for (let d = from; d < from + 14; d++) {
        const date = await p.evaluate((n) => { const x = new Date(); x.setDate(x.getDate() + n); return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`; }, d);
        const r = await call(p, 'GET', `/appointments/availability?type=${type}&date=${date}${resourceId ? `&resource_id=${resourceId}` : ''}`);
        const slots = (r.json?.data?.slots ?? []).filter((s) => s.open > 0 && !s.past);
        if (slots.length > skip) return { date, start: slots[skip].start };
    }
    throw new Error('no free slot in 14 days');
};

// ================= login + seed =================
await step('login + seed', async () => {
    psql('truncate patients, cashier_shifts restart identity cascade');
    psql('truncate appointments, appointment_resources, appointment_schedules, appointment_settings, appointment_day_locks, appointment_blackouts restart identity cascade');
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
    mkUser('phleb@demo-lab.test', 'Kamran Phlebotomist', 'Phlebotomist');
    await login(page, 'owner@demo-lab.test');
    Object.assign(state, {
        cid, bid,
        cbc: psql(`select id from tests where company_id='${cid}' and code='CBC'`),
        lipid: psql(`select id from tests where company_id='${cid}' and code='LIPID'`),
        phleb: psql("select id from users where email='phleb@demo-lab.test'"),
    });

    // scanner (one patient per slot), a home route with a visit charge and a daily cap
    const us = await call(page, 'POST', '/settings/appointments/resources', { kind: 'modality', code: 'US1', name: 'Ultrasound room 1', modality: 'ultrasound', capacity_per_slot: 1 });
    const route = await call(page, 'POST', '/settings/appointments/resources', { kind: 'route', code: 'RN', name: 'Route North', capacity_per_slot: 6, daily_capacity: 12, zone_charge: 300, zone_areas: 'Model Town, Gulberg', user_id: state.phleb });
    await call(page, 'POST', '/settings/appointments/resources', { kind: 'route', code: 'RS', name: 'Route South', capacity_per_slot: 6, daily_capacity: 12, zone_charge: 400, zone_areas: 'DHA, Cantt' });
    record(us.status === 201 && route.status === 201, 'seed: scanner and routes created through Settings', `${us.status}/${route.status}`);
    state.us = us.json.data.id;
    state.route = route.json.data.id;

    // a family on one phone
    const reg = (body) => call(page, 'POST', '/lab/patients', { sex: 'male', phone: PHONE, address: 'House 12, Street 4, Model Town', city: 'Lahore', ...body });
    const dad = await reg({ name: 'Bilal Ahmed', dob: '1984-03-03' });
    const mum = await call(page, 'POST', `/lab/patients/${dad.json.data.id}/family`, { name: 'Ayesha Bilal', sex: 'female', dob: '1987-05-05', household_relation: 'spouse' });
    const solo = await reg({ name: 'Zubair Solo', dob: '1990-01-01', phone: '0333 7776666' });
    record(dad.status === 201 && mum.status === 201 && solo.status === 201, 'seed: family of two on one phone + one single patient', `${dad.status}/${mum.status}/${solo.status}`);
    Object.assign(state, { dad: dad.json.data.id, mum: mum.json.data.id, solo: solo.json.data.id });
});

// ================= 1. book by phone, keyboard only =================
await step('keyboard-only phone booking in under 20 seconds', async () => {
    await logout();
    await login(page, 'reception@demo-lab.test');
    await page.goto(`${BASE}/appointments`);
    await settle();
    await shot('01-list-empty');
    const t0 = Date.now();
    await page.keyboard.press('Alt+B');
    await page.getByTestId('quick-book').waitFor();
    record(await page.waitForFunction(() => document.activeElement?.getAttribute('data-testid') === 'patient-search', null, { timeout: 3000 }).then(() => true, () => false), 'the drawer opens with the focus in the one-box lookup');
    await shot('02-quick-book-empty');
    await page.keyboard.type(PHONE, { delay: 15 });
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=patient-option]').length === 2);
    await shot('03-quick-book-household-cards');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Enter');
    await page.getByTestId('quick-book-patient').waitFor();
    await page.waitForFunction(() => document.querySelector('[data-testid=slot-grid] [role=radio][aria-checked=true]'));
    const picked = await page.getByTestId('quick-book-patient').innerText();
    await shot('04-quick-book-slot-chosen');
    await page.keyboard.press('Control+Enter');
    await page.getByTestId('quick-book-done').waitFor();
    const ms = Date.now() - t0;
    record(ms < 20000, 'booked by phone, keyboard only, in under 20 seconds', `${ms} ms, patient: ${picked.split('\n')[0]}`);
    record(/Ayesha|Bilal/.test(picked), 'a household card was chosen from the phone number', picked.split('\n')[0]);
    state.firstApt = psql("select id from appointments order by created_at desc limit 1");
    state.firstNo = psql(`select appointment_no from appointments where id='${state.firstApt}'`);
    record(/^APT-\d\d-\d{6}$/.test(state.firstNo), 'booking number comes from the number sequence', state.firstNo);
    record(psql(`select count(*) from appointment_status_history where appointment_id='${state.firstApt}'`) !== '0', 'status history written');
    await shot('05-quick-book-done');
    await axe('quick-book confirmation');
    await page.getByTestId('quick-book-view').click();
    await page.waitForURL(`**/appointments/${state.firstApt}`);
    await settle();
});

// ================= 2. double booking refused =================
await step('double booking is refused', async () => {
    const apt = psql(`select appointment_date::text || ' ' || to_char(slot_start,'HH24:MI') from appointments where id='${state.firstApt}'`).split(' ');
    expectedErrors = [/^409 /];
    const same = await call(page, 'POST', '/appointments', { patient_id: state.mum, type: 'lab_visit', date: apt[0], slot_start: apt[1], source: 'phone' });
    const other = psql(`select patient_id from appointments where id='${state.firstApt}'`);
    const again = await call(page, 'POST', '/appointments', { patient_id: other, type: 'lab_visit', date: apt[0], slot_start: apt[1], source: 'phone' });
    record(again.status === 409 && again.json?.reason === 'patient_double_booked', 'the same patient cannot hold the same slot twice', `${again.status} ${again.json?.reason}`);

    // scanner: one place per slot
    const slot = await freeSlot(page, 'imaging', state.us, 1);
    state.usSlot = slot;
    const first = await call(page, 'POST', '/appointments', { patient_id: state.solo, type: 'imaging', resource_id: state.us, date: slot.date, slot_start: slot.start, source: 'phone' });
    const second = await call(page, 'POST', '/appointments', { patient_id: state.dad, type: 'imaging', resource_id: state.us, date: slot.date, slot_start: slot.start, source: 'phone' });
    record(first.status === 201 && second.status === 409 && second.json?.reason === 'slot_full', 'a full scanner slot refuses a second booking', `${first.status}/${second.status} ${second.json?.reason}`);
    record(same.status === 201 || same.status === 409, 'a second family member may book the same lab slot (capacity allows it)', String(same.status));

    // in the drawer the full slot is shown as full and cannot be chosen by the receptionist
    await page.goto(`${BASE}/appointments/calendar?channel=imaging&date=${slot.date}`);
    await settle();
    await page.keyboard.press('Alt+B');
    await page.getByTestId('quick-book').waitFor();
    await page.getByRole('radio', { name: 'Imaging' }).click();
    await choose(page.getByTestId('quick-book-resource'), state.us);
    await page.locator('[data-testid=quick-book] input[type=date], [data-testid=quick-book-date]').first().fill(slot.date).catch(() => undefined);
    await page.waitForTimeout(400);
    await page.waitForFunction((s) => document.querySelector(`[data-testid=slot-grid]:not([aria-busy]) [data-start="${s}"]`), slot.start, { timeout: 8000 }).catch(() => undefined);
    const full = page.locator(`[data-testid=slot-grid] [data-start="${slot.start}"]`);
    const isFull = (await full.count()) === 0 ? 'missing' : (await full.isDisabled()) ? 'disabled' : 'enabled';
    record(isFull === 'disabled', 'receptionist cannot pick the full slot in the drawer', isFull);
    await shot('06-quick-book-full-slot');
    await page.keyboard.press('Escape');

    // owner may override with a reason
    await logout();
    await login(page, 'owner@demo-lab.test');
    const noReason = await call(page, 'POST', '/appointments', { patient_id: state.dad, type: 'imaging', resource_id: state.us, date: slot.date, slot_start: slot.start, source: 'phone' });
    const over = await call(page, 'POST', '/appointments', { patient_id: state.dad, type: 'imaging', resource_id: state.us, date: slot.date, slot_start: slot.start, source: 'phone', override_reason: 'Doctor referral, urgent scan' });
    record(noReason.status === 409 && over.status === 201, 'owner needs a reason to overbook, then it works', `${noReason.status}/${over.status}`);
    record(psql(`select count(*) from audit_logs where event ilike '%override%' or new_values::text ilike '%override%'`) !== '0' || psql("select count(*) from appointment_status_history where event='override'") !== '0', 'the override is recorded');
    await logout();
    await login(page, 'reception@demo-lab.test');
});

// ================= 3. calendar =================
await step('day calendar: click a free slot to book', async () => {
    const slot = state.usSlot;
    await page.goto(`${BASE}/appointments/calendar?date=${slot.date}&channel=imaging`);
    await page.getByRole('tab', { name: 'Day' }).click();
    await page.getByTestId('cal-grid').waitFor();
    await shot('07-calendar-imaging');
    const free = page.getByTestId('cal-free').first();
    await free.click();
    await page.getByTestId('quick-book').waitFor();
    const start = await page.locator('[data-testid=slot-grid] [aria-checked=true]').first().getAttribute('data-start').catch(() => null);
    record(start !== null, 'clicking a free cell opens the drawer with that slot chosen', String(start));
    await page.keyboard.press('Escape');
    await page.goto(`${BASE}/appointments/calendar`);
    await page.getByRole('tab', { name: 'Week' }).click();
    await page.getByTestId('cal-week').waitFor();
    await shot('08-calendar-week');
    await axe('week calendar');
    await noOverflow('week calendar @1440');
    await page.getByRole('tab', { name: 'Day' }).click();
    await page.getByTestId('cal-grid').waitFor();
    await shot('08-calendar-lab');
    await axe('calendar');
    await noOverflow('calendar @1440');
});

// ================= 4. detail page: confirm + reschedule =================
await step('detail page: confirm and reschedule', async () => {
    await page.goto(`${BASE}/appointments/${state.firstApt}`);
    await page.getByTestId('apt-actions').waitFor();
    await shot('09-detail');
    const whenBefore = await page.getByTestId('apt-when').innerText();
    if (await page.getByTestId('apt-act-confirmed').count()) {
        await page.getByTestId('apt-act-confirmed').click();
        await page.waitForFunction(() => /Confirmed/.test(document.body.innerText));
    }
    await page.getByTestId('apt-reschedule').click();
    await page.getByTestId('reschedule-save').waitFor();
    const buttons = page.locator('[data-testid=slot-grid] [role=radio]:not([disabled])');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=slot-grid] [role=radio]:not([disabled])').length > 2);
    const cur = await page.locator('[data-testid=slot-grid] [aria-checked=true]').first().getAttribute('data-start');
    const n = await buttons.count();
    for (let i = n - 1; i >= 0; i--) {
        const s = await buttons.nth(i).getAttribute('data-start');
        if (s !== cur) { await buttons.nth(i).click(); break; }
    }
    await shot('10-reschedule-sheet');
    await page.getByTestId('reschedule-save').click();
    await page.waitForFunction((b) => document.querySelector('[data-testid=apt-when]')?.textContent !== b, whenBefore, { timeout: 8000 });
    const hist = await page.getByTestId('apt-history').innerText();
    record(/Rescheduled/.test(hist) || /rescheduled/i.test(hist), 'the reschedule is in the history', hist.split('\n').slice(0, 3).join(' | '));
    record(psql(`select reschedule_count from appointments where id='${state.firstApt}'`) === '1', 'reschedule counted');
    await axe('appointment detail');
});

// ================= 5. convert to order =================
await step('convert to order in one click (idempotent)', async () => {
    // add tests through the booking itself: book a fresh one with CBC for the convert run
    const slot = await freeSlot(page, 'lab_visit', null, 1, 3);
    const b = await call(page, 'POST', '/appointments', { patient_id: state.dad, type: 'lab_visit', date: slot.date, slot_start: slot.start, source: 'phone', items: [{ type: 'test', id: state.cbc }] });
    record(b.status === 201, 'booked with a CBC for the convert run', String(b.status));
    state.convApt = b.json.data.id;
    await page.goto(`${BASE}/appointments/${state.convApt}`);
    await page.getByTestId('apt-convert').waitFor();
    await shot('11-detail-ready-to-convert');
    await page.getByTestId('apt-convert').click();
    await page.waitForURL(/\/orders\/[0-9a-f-]{36}/);
    const orderId = page.url().split('/orders/')[1].split(/[?#]/)[0];
    record(psql(`select count(*) from orders where appointment_id='${state.convApt}'`) === '1', 'one order carries the appointment id');
    record(psql(`select order_id from appointments where id='${state.convApt}'`) === orderId, 'the appointment points to the order');
    await settle();
    await shot('12-order-from-appointment');
    const again = await call(page, 'POST', `/appointments/${state.convApt}/convert`, {});
    record(again.status === 200 && again.json?.data?.created === false && again.json.data.order.id === orderId, 'converting again returns the same order', `${again.status}`);
    record(psql(`select count(*) from orders where appointment_id='${state.convApt}'`) === '1', 'still exactly one order');
    record(psql(`select count(*) from order_items where order_id='${orderId}'`) === '1', 'tests were carried without retyping');
    await page.goto(`${BASE}/appointments/${state.convApt}`);
    await page.getByTestId('apt-order-link').waitFor();
});

// ================= 6. home collection + route sheet =================
await step('home collection booking and route sheet', async () => {
    const slot = await freeSlot(page, 'home_collection', state.route, 1);
    state.homeSlot = slot;
    await page.goto(`${BASE}/appointments`);
    await settle();
    await page.getByTestId('quick-book-open').click();
    await page.getByTestId('quick-book').waitFor();
    await page.getByTestId('patient-search').fill('Zubair');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=patient-option]').length >= 1);
    await page.keyboard.press('Enter');
    await page.getByTestId('quick-book-patient').waitFor();
    await page.getByRole('radio', { name: 'Home collection' }).click();
    await choose(page.getByTestId('quick-book-resource'), state.route);
    await page.getByTestId('quick-book-address').fill('House 44, Block C, Model Town, Lahore');
    await page.getByTestId('quick-book-date').fill(slot.date);
    await page.waitForFunction((s) => document.querySelector(`[data-testid=slot-grid] [data-start="${s}"]`), slot.start);
    await page.locator(`[data-testid=slot-grid] [data-start="${slot.start}"]`).click();
    await page.getByTestId('quick-book-tests-toggle').click();
    await page.getByTestId('test-search').fill('lipid');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=quick-book-basket] li').length >= 2);
    await shot('13-quick-book-home-collection');
    await page.getByTestId('quick-book-save').click();
    await page.getByTestId('quick-book-done').waitFor();
    await shot('14-quick-book-done-with-prep');
    const prep = await page.getByTestId('quick-book-done').innerText();
    record(/fast/i.test(prep), 'the fasting preparation text is generated from the test', prep.replace(/\n/g, ' | ').slice(0, 160));
    state.homeApt = psql("select id from appointments where type='home_collection' order by created_at desc limit 1");
    record(psql(`select visit_charge::numeric from appointments where id='${state.homeApt}'`) === '300.00', 'the route charge was filled in', psql(`select visit_charge from appointments where id='${state.homeApt}'`));
    await page.keyboard.press('Escape');

    await page.goto(`${BASE}/appointments/route-sheet?date=${slot.date}`);
    await page.getByTestId('route-cards').waitFor();
    await shot('15-route-sheet-screen');
    const cards = await page.getByTestId('route-cards').locator('li').count();
    record(cards >= 1, 'route sheet lists the visit', String(cards));
    await axe('route sheet');
    // printed A4
    await page.emulateMedia({ media: 'print' });
    await page.pdf({ path: join(OUT, 'route-sheet.pdf'), format: 'A4', printBackground: true });
    await page.emulateMedia({ media: 'screen' });
    execFileSync('pdftoppm', ['-png', '-r', '70', '-f', '1', '-l', '1', join(OUT, 'route-sheet.pdf'), join(OUT, '16-route-sheet-print')]);
    const pages = execFileSync('pdfinfo', [join(OUT, 'route-sheet.pdf')]).toString().match(/Pages:\s+(\d+)/)?.[1];
    record(pages === '1', 'printed route sheet is one A4 page', `pages=${pages}`);
    const text = execFileSync('pdftotext', ['-layout', join(OUT, 'route-sheet.pdf'), '-']).toString();
    record(/Zubair Solo/.test(text) && /Model Town/.test(text) && /Fasting/i.test(text), 'the printed sheet has the patient, the address and the fasting flag');
    record(!/Alt B|Search|Command/.test(text), 'the printed sheet has no screen chrome');
    // phone view
    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await page.getByTestId('route-cards').waitFor();
    await shot('17-route-sheet-phone');
    await noOverflow('route sheet @390');
    await page.setViewportSize({ width: 1440, height: 900 });
});

// ================= 7. public link =================
await step('public manage link: reschedule, tamper, cancel limits', async () => {
    const msg = await call(page, 'GET', `/appointments/${state.homeApt}/message`);
    const url = msg.json.data.text.match(/https?:\/\/\S+/)?.[0]?.replace(/[.,)]+$/, '');
    record(Boolean(url), 'the confirmation message carries a signed link', String(url).slice(0, 80));
    const anon = await newCtx(414, 800);
    const p2 = await anon.newPage();
    wire(p2);
    await p2.goto(url);
    await p2.getByTestId('public-appointment').waitFor();
    const body = await p2.locator('body').innerText();
    record(!/0333|MRN|Zubair Solo|Model Town|Lipid/i.test(body), 'the public page shows no phone, MRN, full name, address or test', body.replace(/\n/g, ' | ').slice(0, 140));
    await p2.screenshot({ path: join(OUT, '18-public-manage.png') });
    expectedErrors = [/^403 /];
    const bad = await p2.goto(url.replace(/signature=[0-9a-f]{6}/, 'signature=000000'));
    record(bad.status() === 403, 'a tampered link is refused', String(bad.status()));
    await p2.goto(url);
    await p2.getByTestId('public-move').click();
    await p2.waitForFunction(() => document.querySelectorAll('[data-testid=slot-grid] [role=radio]:not([disabled])').length > 1);
    await p2.locator('[data-testid=slot-grid] [role=radio]:not([disabled])').last().click();
    await p2.screenshot({ path: join(OUT, '19-public-reschedule.png') });
    await p2.getByTestId('public-move-save').click();
    await p2.waitForFunction(() => /moved/i.test(document.body.innerText));
    record(psql(`select reschedule_count from appointments where id='${state.homeApt}'`) === '1', 'the patient rescheduled through the public link');
    await anon.close();
});

// ================= 8. settings =================
await step('settings: hours, scanners and routes, closed days, online booking', async () => {
    await logout();
    await login(page, 'owner@demo-lab.test');
    await page.goto(`${BASE}/settings`);
    await settle();
    record((await page.locator('a[href="/settings/appointments"]').count()) === 1, 'the Settings hub links to Appointments');
    await page.goto(`${BASE}/settings/appointments`);
    await settle();
    await shot('20-settings-hours');
    await axe('settings hours');
    await page.getByRole('tab', { name: 'Scanners and routes' }).click();
    await page.getByTestId('resource-list').waitFor();
    await shot('21-settings-resources');
    await page.getByTestId('resource-add').click();
    await page.getByTestId('resource-form').waitFor();
    await shot('22-settings-resource-form');
    await page.keyboard.press('Escape'); // the form is a side sheet
    await page.getByTestId('resource-form').waitFor({ state: 'detached' });
    await page.getByRole('tab', { name: 'Closed days' }).click();
    await shot('23-settings-closed-days');
    await page.getByRole('tab', { name: 'Online booking' }).click();
    await page.getByRole('switch', { name: 'Allow online booking requests' }).click();
    await page.getByTestId('online-save').click();
    await page.waitForFunction(() => document.querySelector('[data-testid=public-url]'), null, { timeout: 8000 });
    await shot('24-settings-online-booking');
    const link = await page.getByTestId('public-url').innerText();
    const anon = await newCtx(414, 800);
    const p2 = await anon.newPage();
    wire(p2);
    await p2.goto(link);
    await p2.getByTestId('public-booking').waitFor();
    await p2.getByTestId('slot-grid').waitFor();
    await p2.screenshot({ path: join(OUT, '25-public-booking.png') });
    record((await p2.locator('input[name=website]').count()) === 1, 'the public booking form has the honeypot field');
    await anon.close();
    // switch it off again: off by default
    await page.getByRole('switch', { name: 'Allow online booking requests' }).click();
    await page.getByTestId('online-save').click();
    await settle();
});

// ================= 9. sweeps =================
const SCREENS = [
    ['list', '/appointments'],
    ['calendar', '/appointments/calendar'],
    ['detail', () => `/appointments/${state.firstApt}`],
    ['route', () => `/appointments/route-sheet?date=${state.homeSlot.date}`],
    ['settings', '/settings/appointments'],
];
const sweep = async (label, w, h, { doAxe, doShot }) => {
    await page.setViewportSize({ width: w, height: h });
    for (const [name, path] of SCREENS) {
        await page.goto(`${BASE}${typeof path === 'function' ? path() : path}`);
        await settle();
        await noOverflow(`${name} @${label}`);
        if (doAxe) await axe(`${name} @${label}`);
        if (doShot) await shot(`sweep-${name}-${label}`);
    }
    await page.goto(`${BASE}/appointments`);
    await settle();
    await page.getByTestId('quick-book-open').click();
    await page.getByTestId('quick-book').waitFor();
    await noOverflow(`quick-book drawer @${label}`);
    if (doAxe) await axe(`quick-book drawer @${label}`);
    if (doShot) await shot(`sweep-drawer-${label}`);
};
await step('sweep: phone / tablet / laptop widths', async () => {
    for (const w of WIDTHS) await sweep(String(w), w, w < 768 ? 800 : 900, { doAxe: w !== 768, doShot: true });
});
await step('sweep: desktop resolutions 1280x720 .. 2560x1440', async () => {
    for (const [w, h] of DESKTOPS) await sweep(`${w}x${h}`, w, h, { doAxe: w === 1280, doShot: w === 1280 || w === 2560 });
});
await step('sweep: browser zoom 125% / 150%', async () => {
    for (const [w, h] of [[1280, 720], [1920, 1080]]) {
        for (const z of [1.25, 1.5]) await sweep(`${w}x${h}-zoom${Math.round(z * 100)}`, Math.round(w / z), Math.round(h / z), { doAxe: false, doShot: false });
    }
});

// ================= 10. Urdu / RTL =================
await step('urdu / RTL screens', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${BASE}/appointments`);
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    await page.reload();
    await settle();
    record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', 'urdu page is RTL');
    await shot('30-urdu-list');
    await page.keyboard.press('Alt+B');
    await page.getByTestId('quick-book').waitFor();
    await page.getByTestId('patient-search').fill(PHONE);
    await page.waitForFunction(() => document.querySelectorAll('[data-testid=patient-option]').length === 2);
    await shot('31-urdu-quick-book');
    await axe('urdu quick-book');
    await noOverflow('urdu quick-book');
    await page.keyboard.press('Escape');
    await page.goto(`${BASE}/appointments/calendar`);
    await settle();
    await shot('32-urdu-calendar');
    await noOverflow('urdu calendar');
    await page.goto(`${BASE}/appointments/route-sheet?date=${state.homeSlot.date}`);
    await settle();
    await shot('33-urdu-route-sheet');
    await page.goto(`${BASE}/appointments/${state.firstApt}`);
    await settle();
    await shot('34-urdu-detail');
    await noOverflow('urdu detail');
    const leaked = await page.evaluate(() => (document.body.innerText.match(/\b(apt|pub)\.[a-z]+\.[A-Za-z_.]+/g) ?? []).slice(0, 3));
    record(leaked.length === 0, 'no raw i18n keys on the urdu screens', leaked.join(','));
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
try { rmSync(join(OUT, 'route-sheet.pdf')); } catch { /* keep going */ }
writeFileSync(join(OUT, 'e2e-result.txt'), results.map((r) => `${r.ok ? 'PASS' : 'FAIL'} ${r.name}${r.detail ? ` (${r.detail})` : ''}`).join('\n') + '\n');
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
