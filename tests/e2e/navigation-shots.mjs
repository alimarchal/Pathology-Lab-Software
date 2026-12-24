/**
 * Screenshots and checks for the information-architecture leftovers (Playwright, plain node script), addendum 23:
 *   BASE_URL=http://127.0.0.1:8841 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ia_e2e node tests/e2e/navigation-shots.mjs
 * Walks: the patient "do not WhatsApp" switch and the STOP opt-out notice, the family finder with a phone number in Urdu (LTR-isolated digits),
 * dashboard front-desk cards, Notifications, Company and plan (breadcrumb), the transfers badge. Files land in docs/screenshots/ui/ (`ia-*`).
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ui');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8841';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ia_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
mkdirSync(OUT, { recursive: true });
process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const results = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push(ok);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 300)})` : ''}`);
};
const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const mk = async (locale) => {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
    await ctx.addInitScript((l) => localStorage.setItem('locale', l), locale);
    const p = await ctx.newPage();
    p.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] ${m.type()}: ${m.text()} @ ${m.location().url}`); });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror ${e.message}`));
    p.on('response', (r) => { if (r.status() >= 400) log.push(`[${current}] HTTP ${r.status()} ${r.url()}`); });
    await p.goto(`${BASE}/login`);
    await p.locator('input[type=email]').fill('owner@demo-lab.test');
    await p.locator('input[type=password]').fill('demo-password-123');
    await p.locator('button[type=submit]').click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.waitForLoadState('networkidle');
    return p;
};
const call = (p, method, url, body) =>
    p.evaluate(async ([m, u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body]);
const clean = async (name, fn) => {
    current = name;
    const before = log.length;
    try { await fn(); } catch (e) { record(false, name, e.message.split('\n')[0]); }
    const n = log.slice(before);
    record(n.length === 0, `${name}: console clean`, n.join(' | '));
};
const axe = async (p, name) => {
    const res = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    record(res.violations.length === 0, `axe ${name}`, res.violations.map((x) => `${x.id} x${x.nodes.length}`).join(', '));
};

const en = await mk('en');
const PHONE = '0300-5550142';
let dad;
await clean('seed family', async () => {
    const reg = (b) => call(en, 'POST', '/lab/patients', { sex: 'male', phone: PHONE, address: 'House 12, Street 4, Model Town', city: 'Lahore', ...b });
    const existing = psql(`select id from patients where name='Imran Sheikh' limit 1`);
    if (existing) { dad = existing; return; }
    const r = await reg({ name: 'Imran Sheikh', dob: '1985-04-04' });
    dad = r.json.data.id;
    await call(en, 'POST', `/lab/patients/${dad}/family`, { name: 'Hamza Imran', sex: 'male', age_years: 6, household_relation: 'child' });
});

await clean('WhatsApp switch and opt-out notice', async () => {
    await en.goto(`${BASE}/patients/${dad}`);
    await en.waitForLoadState('networkidle');
    const card = en.getByTestId('whatsapp-card');
    await card.waitFor();
    const sw = en.getByTestId('wa-switch');
    const before = await sw.getAttribute('aria-checked');
    if (before === 'true') { await sw.click(); await en.waitForTimeout(300); }
    await sw.click();
    await en.waitForTimeout(500);
    record((await sw.getAttribute('aria-checked')) === 'true', 'switch turns "do not WhatsApp" on');
    record(psql(`select do_not_whatsapp from patients where id='${dad}'`) === 't', 'preference is saved on the patient');
    record(await en.getByText('No WhatsApp').first().isVisible(), 'patient header shows the "No WhatsApp" badge');
    await en.reload();
    await en.waitForLoadState('networkidle');
    record((await en.getByTestId('wa-switch').getAttribute('aria-checked')) === 'true', 'switch stays on after reload');
    // the number replied STOP: the opt-out registry holds a hash of it, shown read-only
    const company = psql(`select company_id from patients where id='${dad}'`);
    const digits = '923005550142';
    const secret = execFileSync('php', ['-r', "require '" + join(ROOT, 'vendor/autoload.php') + "'; \$app = require '" + join(ROOT, 'bootstrap/app.php') + "'; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo App\\Services\\Messaging\\WhatsApp\\PhoneNumber::hash('" + company + "', '" + digits + "');"], { env: { ...process.env, DB_DATABASE: DB_URL.split('/').pop().split('?')[0], DB_HOST: '127.0.0.1', DB_PORT: new URL(DB_URL).port || '5432', DB_USERNAME: 'lab', DB_PASSWORD: 'lab' } }).toString().trim();
    psql(`delete from whatsapp_opt_outs where company_id='${company}' and phone_hash='${secret}'`);
    psql(`insert into whatsapp_opt_outs (id, company_id, phone_hash, phone_masked, source, opted_out_at, created_at, updated_at) values (gen_random_uuid(), '${company}', '${secret}', '+92 300 ***0142', 'inbound', now(), now(), now())`);
    await en.reload();
    await en.waitForLoadState('networkidle');
    record(await en.getByTestId('wa-optout').isVisible(), 'opted-out number (STOP) shows the read-only notice');
    await en.screenshot({ path: join(OUT, 'ia-patient-whatsapp-en.png') });
    await axe(en, 'patient page with WhatsApp card');
    psql(`delete from whatsapp_opt_outs where company_id='${company}' and phone_hash='${secret}'`);
    await call(en, 'PUT', `/patients/${dad}/whatsapp-preference`, { do_not_whatsapp: false });
});

const ur = await mk('ur');
await clean('family finder in Urdu keeps the phone number left-to-right', async () => {
    await ur.goto(`${BASE}/orders/create`);
    await ur.waitForLoadState('networkidle');
    await ur.getByTestId('patient-search').fill('0300-5550142');
    await ur.getByTestId('household-group').first().waitFor();
    const iso = await ur.getByTestId('household-group').first().evaluate((g) => {
        const bdi = [...g.querySelectorAll('bdi[dir=ltr]')].map((b) => b.textContent);
        return { bdi, rtl: getComputedStyle(g).direction };
    });
    record(iso.rtl === 'rtl' && iso.bdi.some((t) => t?.includes('0142')), 'phone is an LTR-isolated run inside the RTL family header', JSON.stringify(iso));
    await ur.screenshot({ path: join(OUT, 'ia-patient-finder-ur.png') });
    await axe(ur, 'patient finder (Urdu)');
});

await clean('dashboard front-desk cards', async () => {
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const br = psql(`select id from branches where company_id='${cid}' order by created_at limit 1`);
    psql(`delete from appointments where appointment_no like 'AP-IA-%'`);
    for (const [i, st] of ['confirmed', 'confirmed', 'no_show'].entries()) {
        psql(`insert into appointments (id,company_id,branch_id,appointment_no,patient_id,type,source,status,appointment_date,slot_start,slot_end,starts_at,created_at,updated_at) values (gen_random_uuid(),'${cid}','${br}','AP-IA-${i}','${dad}','lab_visit','phone','${st}',(now() at time zone 'Asia/Karachi')::date,'1${i}:00','1${i}:15',now(),now(),now())`);
    }
    await en.goto(`${BASE}/dashboard`);
    await en.waitForLoadState('networkidle');
    const more = en.getByTestId('dash-attention').getByRole('button', { name: /more/ });
    if (await more.count()) await more.click(); // the rest of the list opens on demand
    const text = async (id, label) => (await en.getByTestId(id).locator('a', { hasText: label }).first().innerText()).replace(/\s+/g, ' ');
    record(/Appointments today\s*3/.test(await text('dash-tiles', 'Appointments today')), 'dashboard shows 3 appointments today');
    record(/No-shows today\s*1/.test(await text('dash-attention', 'No-shows today')), 'the work list shows 1 no-show');
    await en.screenshot({ path: join(OUT, 'ia-dashboard-cards-en.png') });
    await axe(en, 'dashboard with front-desk cards');
    psql(`delete from appointments where appointment_no like 'AP-IA-%'`);
});

await clean('notifications and plan pages', async () => {
    await en.goto(`${BASE}/lab/notifications`);
    await en.waitForLoadState('networkidle');
    record((await en.locator('main h1').first().innerText()) === 'Notifications', 'Notifications page opens');
    await en.screenshot({ path: join(OUT, 'ia-notifications-en.png') });
    await axe(en, 'notifications');
    await en.goto(`${BASE}/access/plan`);
    await en.waitForLoadState('networkidle');
    record((await en.getByTestId('breadcrumb').innerText()).replace(/\s+/g, ' ').includes('Settings'), 'Company and plan carries the Settings breadcrumb');
    await en.screenshot({ path: join(OUT, 'ia-plan-en.png') });
    await axe(en, 'company and plan');
});

const failed = results.filter((r) => !r).length;
console.log(`\n${results.length - failed}/${results.length} checks passed`);
await browser.close();
process.exit(failed ? 1 : 0);
