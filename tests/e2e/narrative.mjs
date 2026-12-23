/**
 * Narrative editor: default-confirmation gate (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8811 DB_URL=postgresql://lab:lab@127.0.0.1:5432/pathlab_fix node tests/e2e/narrative.mjs
 *
 * Needs `php artisan serve --port=8811` on the same DB (DemoSeeder data, catalog seeded) and `npm run build` done.
 * Walks: open a USG report (normal text is prefilled but flagged "Default - confirm", impression empty) -> submit is refused with a clear message
 * -> confirm one section from the keyboard -> "Confirm all sections as normal" -> "Insert normal impression" -> submit -> a second user (pathologist)
 * approves -> the printed PDF carries the confirmed text. Then sweeps 1280x720 .. 2560x1440 and 125% / 150% zoom.
 * Asserts: no console errors/warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA clean.
 * Screenshots land in docs/screenshots/narrative/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'narrative');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8811';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5432/pathlab_fix';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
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
        if (/status of 422.*\/submit$/.test(`${m.text()} @ ${m.location().url}`)) return; // the refused submit is the point of the test
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
        log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', async (r) => {
        const body = r.status() >= 400 ? await r.text().catch(() => '') : '';
        // the refused submit is an expected 422; everything else >= 400 is noise
        if (r.status() === 422 && /\/submit$/.test(r.url())) return;
        if (r.status() >= 400) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()} ${body.slice(0, 200)}`);
    });
};
wire(page);

const step = async (name, fn) => {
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

const state = {};
const sweep = async (label, w, h, { doAxe = true, doShot = true } = {}) => {
    await page.setViewportSize({ width: w, height: h });
    await page.goto(`${BASE}/lab/narrative/${state.item2}`);
    await page.getByTestId('narr-confirm-all').waitFor();
    await settle();
    if (doShot) await shot(`sweep-${label}`);
    await noOverflow(label);
    if (doAxe) await axe(label);
};

await step('login + seed', async () => {
    psql('truncate patients restart identity cascade'); // own throwaway dev DB: start every run from a clean slate
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql("select default_branch_id from users where email='owner@demo-lab.test'");
    if (psql("select count(*) from users where email='radiologist@demo-lab.test'") === '0') {
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','Dr Second','radiologist@demo-lab.test',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='Radiologist' and company_id='${cid}'`);
    }
    await login(page, 'owner@demo-lab.test');
    state.cid = cid;
    state.usg = psql(`select id from tests where company_id='${cid}' and code='USG-ABD'`);
    const reg = await call(page, 'POST', '/lab/patients', { sex: 'female', name: 'Narrative Check', phone: '0300 5550123', address: 'House 1, Model Town', city: 'Lahore', age_years: 41 });
    state.patient = reg.json?.data?.id ?? reg.json?.data?.patient?.id;
    record(!!state.patient, 'patient registered', JSON.stringify(reg.json).slice(0, 160));
    for (const k of ['item', 'item2']) {
        const o = await call(page, 'POST', '/lab/orders', { patient_id: state.patient, items: [{ type: 'test', id: state.usg }] });
        const oid = o.json?.data?.order?.id;
        record(!!oid, `order ${k} created`, JSON.stringify(o.json).slice(0, 160));
        state[k] = psql(`select id from order_items where order_id='${oid}' limit 1`);
        if (k === 'item') state.order = oid;
    }
});

await step('defaults are flagged and submit is refused', async () => {
    await page.goto(`${BASE}/lab/narrative/${state.item}`);
    await page.getByTestId('narr-confirm-all').waitFor();
    await settle();
    const badges = await page.locator('[data-default=true]').count();
    record(badges > 3, 'prefilled sections carry the default flag', `count=${badges}`);
    const badgeText = await page.locator('[data-default=true]').first().innerText();
    record(/Default - confirm/i.test(badgeText), 'badge reads "Default - confirm"');
    record((await page.locator('#sec-impression').inputValue()) === '', 'impression is empty');
    record(await page.getByTestId('narr-insert-normal').isDisabled(), 'insert normal impression is disabled before confirmation');
    await shot('01-defaults-unconfirmed', { full: true });
    await axe('editor unconfirmed');
    await noOverflow('editor unconfirmed');
    await page.getByTestId('narr-submit').click();
    await page.getByText(/confirm|required|unconfirmed/i).first().waitFor();
    await settle();
    await shot('02-submit-refused');
    const status = psql(`select status from order_items where id='${state.item}'`);
    record(!['entered', 'verified', 'approved'].includes(status), 'item is not submitted', status);
});

await step('keyboard confirm of a single section', async () => {
    const first = page.locator('[data-default=true]').first();
    const key = await first.getAttribute('data-testid');
    const before = await page.locator('[data-default=true]').count();
    await first.locator('button', { hasText: /^Confirm/ }).focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction((n) => document.querySelectorAll('[data-default=true]').length === n - 1, before, { timeout: 8000 });
    record(true, 'Enter on the section Confirm button confirms it', key);
    await shot('03-one-confirmed');
});

await step('confirm all, normal impression, submit', async () => {
    await page.getByTestId('narr-confirm-all').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-default=true]').length === 0, null, { timeout: 8000 });
    record(psql(`select count(*) from audit_logs where event='custom' and new_values->>'event'='narrative.confirm_all'`) !== '0', 'confirm-all is audited');
    await page.getByTestId('narr-insert-normal').click();
    await page.waitForFunction(() => document.querySelector('#sec-impression')?.value.length > 0, null, { timeout: 8000 });
    await shot('04-all-confirmed-normal-impression', { full: true });
    await axe('editor confirmed');
    await page.getByTestId('narr-submit').click();
    await page.waitForFunction(() => !document.querySelector('[data-testid=narr-submit]'), null, { timeout: 8000 }).catch(() => {});
    await settle();
    const status = psql(`select status from order_items where id='${state.item}'`);
    record(['entered', 'resulted', 'verified', 'approved'].includes(status), 'submitted', status);
});

await step('second user approves and the PDF prints the confirmed text', async () => {
    await context.close();
    context = await newCtx();
    page = await context.newPage();
    wire(page);
    await login(page, 'radiologist@demo-lab.test');
    await page.goto(`${BASE}/lab/narrative/${state.item}`);
    await page.getByTestId('narr-verify').waitFor();
    await settle();
    await shot('05-radiologist-before-verify');
    await page.getByTestId('narr-verify').click();
    await page.getByTestId('narr-approve').waitFor();
    await settle();
    await shot('06-radiologist-before-approve');
    await page.getByTestId('narr-approve').click();
    await page.waitForFunction(() => !document.querySelector('[data-testid=narr-approve]'), null, { timeout: 10000 }).catch(() => {});
    await settle();
    const status = psql(`select status from order_items where id='${state.item}'`);
    record(status === 'approved', 'approved by the second user', status);
    const sample = psql(`select s->>'value' from narrative_results, jsonb_array_elements(sections) s where s->>'key'='liver' and order_item_id='${state.item}'`);
    const gen = await call(page, 'POST', `/orders/${state.order}/reports`, {});
    record(gen.status < 300, 'report generated for the order', `${gen.status} ${JSON.stringify(gen.json).slice(0, 150)}`);
    const rid = psql(`select id from reports where order_id='${state.order}' order by created_at desc limit 1`);
    record(!!rid, 'a report exists for the order');
    const pdf = await page.request.get(`${BASE}/reports/${rid}/pdf`);
    record(pdf.ok(), 'pdf downloads', `status ${pdf.status()}`);
    const f = join(tmpdir(), `narr-${Date.now()}.pdf`);
    writeFileSync(f, await pdf.body());
    const txt = execFileSync('pdftotext', ['-layout', f, '-']).toString();
    record(sample.length > 0 && txt.replace(/\s+/g, ' ').includes(sample.slice(0, 30)), 'the report prints the confirmed section text', sample.slice(0, 40));
    const imp = psql(`select impression from narrative_results where order_item_id='${state.item}'`);
    record(imp.length > 0 && txt.replace(/\s+/g, ' ').includes(imp.slice(0, 40)), 'the report prints the inserted normal impression', imp.slice(0, 40));
});

await step('sweep: desktop sizes', async () => {
    await context.close();
    context = await newCtx();
    page = await context.newPage();
    wire(page);
    await login(page, 'owner@demo-lab.test');
    for (const [w, h] of DESKTOPS) await sweep(`${w}x${h}`, w, h, { doAxe: w === 1280 || w === 2560 });
});

await step('sweep: browser zoom 125% / 150%', async () => {
    for (const [w, h] of [[1280, 720], [1920, 1080], [2560, 1440]]) {
        for (const z of [1.25, 1.5]) await sweep(`${w}x${h}-zoom${Math.round(z * 100)}`, Math.round(w / z), Math.round(h / z), { doAxe: false, doShot: z === 1.5 && w === 1280 });
    }
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('FAILURES:');
    for (const p of problems) console.log(' - ' + p);
    process.exit(1);
}
