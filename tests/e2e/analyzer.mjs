/**
 * Analyzer wave 2 UI gate (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8807 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_an node tests/e2e/analyzer.mjs
 *
 * Needs: `DB_DATABASE=pathlab_an CACHE_STORE=array php artisan serve --port=8807` on a migrate:fresh --seed DB, `npm run build` done.
 * Walks: create an HL7 instrument + family profile (admin API) -> mode switch on the instrument page (manual_only / review / direct / off) with a
 * signed HL7 message after each switch -> message log + detail with picture thumbnails -> review queue accept + order-line picker for an unmatched
 * barcode -> manual-vs-machine conflict chooser on the result sheet (clicks and the M / A keys) -> thumbnails + print-on-report toggle on the sheet
 * -> unmatched pictures linked to an order. Then sweeps the four screens at the desktop resolutions + 125/150 % zoom and in Urdu (RTL).
 * Asserts: no console errors/warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA. Screenshots: docs/screenshots/analyzer/.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { createHmac } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { deflateSync } from 'node:zlib';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'analyzer');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8807';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_an';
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
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

// ---------------- PNG maker (no dependencies): histogram-ish pictures ----------------
const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
const crc32 = (buf) => { let c = 0xffffffff; for (const b of buf) c = crcTable[(c ^ b) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(td)); return Buffer.concat([len, td, crc]); };
const png = (w, h, peaks, rgb = [32, 96, 192], scatter = false) => {
    const raw = Buffer.alloc((w * 3 + 1) * h, 255);
    const px = (x, y, c) => { if (x < 0 || y < 0 || x >= w || y >= h) return; const o = y * (w * 3 + 1) + 1 + x * 3; raw[o] = c[0]; raw[o + 1] = c[1]; raw[o + 2] = c[2]; };
    for (let y = 0; y < h; y++) raw[y * (w * 3 + 1)] = 0;
    if (scatter) {
        let s = 7; const rnd = () => ((s = (s * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff);
        for (const [cx, cy, r, c] of [[w * 0.3, h * 0.65, 14, [32, 96, 192]], [w * 0.5, h * 0.45, 12, [192, 48, 48]], [w * 0.72, h * 0.3, 14, [48, 160, 48]]]) for (let i = 0; i < 700; i++) px(Math.round(cx + (rnd() - 0.5) * 2 * r * rnd()), Math.round(cy + (rnd() - 0.5) * 2 * r * rnd()), c);
    } else {
        for (let x = 4; x < w - 4; x++) { let v = 0; for (const [mu, sd, a] of peaks) v += a * Math.exp(-((x - mu) ** 2) / (2 * sd * sd)); const top = Math.round(h - 10 - v * (h - 20)); for (let y = top; y < h - 10; y++) px(x, y, rgb); }
    }
    for (let x = 4; x < w - 4; x++) px(x, h - 10, [90, 90, 90]);
    const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
    return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
};
const PIC = {
    WBC_HIST: () => png(256, 128, [[60, 12, 0.8], [120, 16, 0.5], [190, 20, 0.3]]),
    RBC_HIST: () => png(256, 128, [[120, 26, 0.85]], [192, 48, 48]),
    PLT_HIST: () => png(256, 128, [[60, 18, 0.8]], [48, 160, 48]),
    SCATTER: () => png(200, 200, [], [0, 0, 0], true),
};

// ---------------- signed HL7 delivery (what an instrument gateway does) ----------------
let key = null;
let secret = null;
let seq = 0;
const send = async (obx, barcode, pics = []) => {
    const lines = ['MSH|^~\\&|XN|LAB|LIS|LAB|' + Date.now() + '||ORU^R01|E2E' + Date.now() + '-' + ++seq + '|P|2.5', 'PID|1||P1', `OBR|1||${barcode}`];
    obx.forEach(([code, value, flag], i) => lines.push(`OBX|${i + 1}|NM|${code}||${value}|x||${flag ?? 'N'}|||F`));
    pics.forEach((code, i) => lines.push(`OBX|${20 + i}|ED|${code}^${code} picture||^IMAGE^PNG^Base64^${PIC[code]().toString('base64')}||||||F`));
    const body = lines.join('\r');
    const ts = Math.floor(Date.now() / 1000);
    const sig = createHmac('sha256', secret).update(`${ts}\n${body}`).digest('hex');
    const r = await fetch(`${BASE}/api/v1/analyzer/messages`, { method: 'POST', headers: { 'X-Analyzer-Key': key, 'X-Analyzer-Timestamp': String(ts), 'X-Analyzer-Signature': sig, Accept: 'application/json', 'Content-Type': 'text/plain' }, body });
    const json = await r.json().catch(() => null);
    return { status: r.status, data: json?.data };
};

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();

let EXPECTED = [/\/csp-report$/];
page.on('console', (m) => {
    if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`); });
page.on('response', (r) => { if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });

const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const step = async (name, fn) => {
    if (ONLY && !/^(login|setup)/.test(name) && !ONLY.test(name)) return;
    current = name;
    const before = log.length;
    try { await fn(); } catch (e) { record(false, name, e.message.split('\n').slice(0, 4).join(' | ')); }
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const shot = (name) => page.screenshot({ path: join(OUT, `${name}.png`) });
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.scrollingElement.scrollWidth, cw: document.scrollingElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const dialogFits = async (name) => {
    const r = await page.evaluate(() => {
        const d = document.querySelector('[role="dialog"]');
        if (!d) return { ok: false, why: 'no dialog' };
        const box = d.getBoundingClientRect();
        const wide = [...d.querySelectorAll('*')].filter((e) => e.scrollWidth > e.clientWidth + 1 && getComputedStyle(e).overflowX === 'visible' && e.getBoundingClientRect().right > box.right + 1).slice(0, 3).map((e) => e.tagName + '.' + String(e.className).slice(0, 40));
        const body = [...d.querySelectorAll('*')].find((e) => getComputedStyle(e).overflowY === 'auto');
        return { ok: wide.length === 0 && (!body || body.scrollWidth <= body.clientWidth + 1), why: wide.join(',') + (body ? ` body ${body.scrollWidth}/${body.clientWidth}` : '') };
    });
    record(r.ok, `dialog content fits its panel: ${name}`, r.why);
};
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const call = (method, url, body) => page.evaluate(async ([m, u, b]) => {
    const x = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
    const r = await fetch(u, { method: m, headers: { 'X-XSRF-TOKEN': x, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
    return { status: r.status, json: await r.json().catch(() => null) };
}, [method, url, body ?? null]);
const imagesLoaded = (sel) => page.evaluate((s) => { const im = [...document.querySelectorAll(s)]; return { n: im.length, ok: im.filter((i) => i.complete && i.naturalWidth > 0).length }; }, sel);

const ids = {};

await step('login', async () => {
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill('owner@demo-lab.test');
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.startsWith('/login'));
    await settle();
    record(!page.url().includes('/login'), 'owner login');
});

await step('setup: instrument, profile, order', async () => {
    ids.cid = psql("select company_id from users where email='owner@demo-lab.test'");
    ids.bid = psql(`select id from branches where company_id='${ids.cid}' limit 1`);
    ids.dept = psql(`select id from departments where company_id='${ids.cid}' and code='HEM'`) || psql(`select department_id from tests where code='CBC' limit 1`);
    const ins = await call('POST', '/admin/api/instruments', { code: 'E2E-XN', name: 'Sysmex XN-E2E (hall)', branch_id: ids.bid, department_id: ids.dept, interface_type: 'hl7', manufacturer: 'Sysmex', model: 'XN-E2E' });
    record(ins.status === 201, 'instrument created', `status ${ins.status} ${JSON.stringify(ins.json).slice(0, 160)}`);
    ids.ins = ins.json.data.id;
    const k = await call('POST', `/admin/api/instruments/${ids.ins}/rotate-key`);
    key = k.json.data.api_key_id; secret = k.json.data.api_secret;
    const profiles = await call('GET', '/admin/api/instruments/profiles');
    record(profiles.json.data.length >= 9, 'family profiles seeded', `n=${profiles.json.data.length}`);
    const haem = profiles.json.data.find((p) => p.code === 'HAEM-5PART');
    const ap = await call('POST', `/admin/api/instruments/${ids.ins}/apply-profile`, { profile_id: haem.id });
    record(ap.status === 200 && ap.json.data.mapped >= 2, 'HAEM-5PART applied', JSON.stringify(ap.json.data).slice(0, 160));
    ids.codes = psql(`select string_agg(analyzer_code, ',' order by analyzer_code) from analyzer_test_maps where instrument_id='${ids.ins}'`).split(',');

    const pat = await call('POST', '/lab/patients', { name: 'Hamza Siddiqui', sex: 'male', age_years: 36, phone: `0301${Math.floor(1000000 + Math.random() * 8999999)}`, confirm_duplicate: true });
    ids.patient = pat.json.data.id;
    const cbc = psql("select id from tests where code='CBC'");
    const mk = async () => {
        const o = await call('POST', '/lab/orders', { patient_id: ids.patient, items: [{ type: 'test', id: cbc }], collect_now: true });
        if (o.status !== 201) throw new Error(`order failed ${o.status} ${JSON.stringify(o.json).slice(0, 200)}`);
        const order = o.json.data.order.id;
        return { order, barcode: psql(`select barcode from samples where order_id='${order}' limit 1`), orderNo: psql(`select order_no from orders where id='${order}'`) };
    };
    ids.o1 = await mk(); ids.o2 = await mk(); ids.o3 = await mk();
    record(Boolean(ids.o1.barcode && ids.o2.barcode), 'orders and tubes', `${ids.o1.barcode} ${ids.o2.barcode} ${ids.o3.barcode}`);
    record(psql("select print_analyzer_images from tests where code='CBC'") === 't', 'CBC template prints analyzer pictures by default');
    ids.hgb = ids.codes.includes('HGB') ? 'HGB' : ids.codes[0];
});

await step('mode switch on the instrument page', async () => {
    await page.goto(`${BASE}/instruments/${ids.ins}`);
    await settle();
    await page.getByTestId('mode-switch').waitFor();
    await shot('instrument-mode-1440');
    await noOverflow('instrument page');
    await axe('instrument page');
    const dept = psql(`select analyzer_mode from departments where id='${ids.dept}'`);
    record(dept === 'manual_only', 'department default is manual_only', dept);
    const eff = await page.getByTestId('mode-effective').innerText();
    record(/Manual only/.test(eff), 'new instrument inherits manual only', eff);

    const setMode = async (m) => {
        await page.waitForTimeout(1200); // the previous save reloads the page data: do not click while it is still replacing the draft
        for (let i = 0; i < 4; i++) {
            await page.getByTestId(`mode-${m}`).check();
            await page.waitForTimeout(250);
            if (await page.getByTestId('ins-detail-save').isEnabled()) break;
        }
        await page.getByTestId('ins-detail-save').click();
        await page.waitForFunction(() => document.querySelector('[data-testid="ins-detail-save"]')?.disabled === true, null, { timeout: 8000 }); // saved and reloaded
        await page.waitForTimeout(500);
        return psql(`select analyzer_mode from instruments where id='${ids.ins}'`);
    };
    for (const m of ['off', 'auto_import_review', 'manual_only']) {
        const got = await setMode(m);
        record(got === m, `mode ${m} saved from the switch`, got);
    }
    const audits = psql(`select count(*) from audit_logs where auditable_id='${ids.ins}' and new_values->>'action'='instrument_mode_changed'`);
    record(Number(audits) >= 3, 'every mode change is audited', `rows=${audits}`);
});

const setModeApi = (m) => call('PATCH', `/admin/api/instruments/${ids.ins}`, { analyzer_mode: m });
const msgCount = () => Number(psql(`select count(*) from analyzer_messages where instrument_id='${ids.ins}'`));
const resultOf = (order, param) => psql(`select r.value_text||'|'||r.source||'|'||r.status from results r join order_items oi on oi.id=r.order_item_id join test_parameters p on p.id=r.parameter_id where oi.order_id='${order}' and p.code='${param}'`);

await step('modes: manual_only logs, off discards, review queues', async () => {
    const wbc = ids.codes.includes('WBC') ? 'WBC' : ids.codes[1];
    // manual_only (default): logged + pictures kept, nothing applied
    let r = await send([[wbc, '6.4']], ids.o1.barcode, ['WBC_HIST', 'RBC_HIST', 'PLT_HIST', 'SCATTER']);
    record(r.status === 202 && r.data.created === 0 && r.data.queued === 0 && r.data.images === 4 && r.data.mode === 'manual_only', 'manual_only: logged, pictures stored, nothing applied', JSON.stringify(r.data));
    record(resultOf(ids.o1.order, 'WBC') === '' || !/analyzer/.test(resultOf(ids.o1.order, 'WBC')), 'manual_only: no analyzer value on the sheet');
    // off
    await setModeApi('off');
    r = await send([[wbc, '6.5']], ids.o1.barcode, ['WBC_HIST']);
    record(r.status === 202 && r.data.status === 'discarded' && r.data.images === 0, 'off: acknowledged, logged as discarded, nothing stored', JSON.stringify(r.data));
    // redelivery is idempotent (same body would have to be re-sent: use the duplicate flag from a repeat of the exact message)
    await setModeApi('auto_import_review');
    r = await send([[wbc, '7.7']], ids.o2.barcode, ['WBC_HIST']);
    record(r.status === 202 && r.data.queued >= 1 && r.data.created === 0, 'review: value queued, not applied', JSON.stringify(r.data));
    ids.reviewMsg = r.data.message_id;
});

await step('analyzer messages + detail + thumbnails', async () => {
    await page.goto(`${BASE}/lab/analyzer/messages`);
    await settle();
    await shot('messages-1440');
    await noOverflow('messages');
    await axe('messages');
    const rows = await page.locator('table tbody tr').count();
    record(rows >= 3, 'message log lists the deliveries', `rows=${rows}`);
    await page.locator('table tbody tr', { hasText: '4 stored' }).first().click();
    await page.getByTestId('message-detail').waitFor();
    await page.waitForTimeout(500);
    await dialogFits('message detail');
    await page.waitForFunction(() => [...document.querySelectorAll('[data-testid="message-detail"] img')].every((i) => i.complete && i.naturalWidth > 0), null, { timeout: 6000 }).catch(() => undefined);
    const imgs = await imagesLoaded('[data-testid="message-detail"] img');
    await shot('message-detail-1440');
    record(imgs.n >= 1 && imgs.ok === imgs.n, 'message detail shows picture thumbnails (loaded)', JSON.stringify(imgs));
    const text = await page.getByTestId('message-detail').innerText();
    record(!/iVBOR/.test(text) && /picture/i.test(text), 'raw base64 is not shown, a placeholder is');
    await axe('message detail');
    await page.keyboard.press('Escape');
});

await step('queue: accept with keyboard, picker for an unmatched barcode', async () => {
    const wbc = ids.codes.includes('WBC') ? 'WBC' : ids.codes[1];
    await send([[wbc, '5.1']], 'NOSUCHTUBE9', []);
    await page.goto(`${BASE}/lab/analyzer/queue?filter[status]=pending`);
    await settle();
    await shot('queue-1440');
    await noOverflow('queue');
    await axe('queue');
    const pending = Number(psql(`select count(*) from analyzer_review_queue where instrument_id='${ids.ins}' and status='pending'`));
    record(pending >= 2, 'queue holds the awaiting-review and the unmatched value', `pending=${pending}`);
    record(Number(psql(`select count(*) from analyzer_review_queue where instrument_id='${ids.ins}' and reason='awaiting_review'`)) >= 1, 'awaiting_review reason present');

    // accept the unmatched one through the order-line picker
    await page.locator('tr', { hasText: 'NOSUCHTUBE9' }).first().getByRole('button', { name: 'Accept' }).click();
    await page.getByTestId('order-picker').waitFor();
    await page.getByTestId('order-picker-q').fill(ids.o3.orderNo);
    await page.getByTestId('order-picker').locator('input[type="radio"]').first().waitFor({ timeout: 6000 });
    await dialogFits('order picker');
    await shot('queue-picker-1440');
    await axe('queue picker');
    await page.getByTestId('order-picker').locator('input[type="radio"]:not([disabled])').first().check();
    await page.getByRole('dialog').getByRole('button', { name: 'Accept' }).click();
    await page.getByRole('dialog').waitFor({ state: 'detached', timeout: 8000 });
    await page.waitForTimeout(600);
    const got = resultOf(ids.o3.order, 'WBC');
    record(/^5\.1/.test(got) && /analyzer/.test(got), 'unmatched value accepted onto the picked order line', got);

    // accept the awaiting-review one by keyboard: Tab to the button, Enter
    const first = page.locator('tr', { hasText: ids.o2.barcode }).first().getByRole('button', { name: 'Accept' });
    await first.focus();
    await page.keyboard.press('Enter');
    const dlg = page.getByRole('dialog');
    await dlg.waitFor({ timeout: 6000 });
    await dlg.getByRole('button', { name: 'Accept' }).click();
    await dlg.waitFor({ state: 'detached', timeout: 8000 });
    await page.waitForTimeout(600);
    record(/^7\.7/.test(resultOf(ids.o2.order, 'WBC')), 'awaiting-review value accepted from the keyboard', resultOf(ids.o2.order, 'WBC'));
});

await step('conflict chooser on the result sheet', async () => {
    await setModeApi('auto_import_direct');
    const wbc = ids.codes.includes('WBC') ? 'WBC' : ids.codes[1];
    // the person typed Hb and WBC; the machine then reports different numbers
    const item = psql(`select id from order_items where order_id='${ids.o1.order}' limit 1`);
    const pid = (c) => psql(`select p.id from test_parameters p join order_items oi on oi.test_id=p.test_id where oi.id='${item}' and p.code='${c}'`);
    const typed = await call('POST', `/lab/orders/${ids.o1.order}/results`, { mode: 'enter', entries: [{ order_item_id: item, parameter_id: pid('HB'), value: '13.9' }, { order_item_id: item, parameter_id: pid('WBC'), value: '9.9' }] });
    record(typed.status === 200, 'values typed by hand', `status ${typed.status}`);
    const r = await send([[ids.hgb, '12.1'], [wbc, '6.1']], ids.o1.barcode, ['WBC_HIST']);
    record(r.status === 202 && r.data.conflicts >= 1, 'machine values over typed values open conflicts', JSON.stringify(r.data));

    await page.goto(`${BASE}/lab/orders/${ids.o1.order}/results`);
    await page.getByTestId('sheet-grid').waitFor();
    await settle();
    const banner = await page.getByTestId('conflict-banner').count();
    record(banner === 1, 'banner says values need a choice');
    const rows = await page.getByTestId('conflict-row').count();
    record(rows >= 1, 'conflict rows shown under the parameters', `rows=${rows}`);
    const first = page.getByTestId('conflict-row').first();
    const both = (await first.getByTestId('conflict-manual').innerText()) + ' || ' + (await first.getByTestId('conflict-machine').innerText());
    record(/Typed/.test(both) && /Analyzer/.test(both), 'both values with source badges', both.replace(/\n/g, ' '));
    await shot('sheet-conflict-1440');
    await axe('sheet with conflicts');
    const before = Number(psql(`select count(*) from result_conflicts where status='resolved' and order_item_id='${item}'`));

    // keyboard: focus "Keep typed", press A -> analyzer value chosen
    await first.getByTestId('keep-manual').focus();
    await page.keyboard.press('a');
    await page.waitForFunction((n) => document.querySelectorAll('[data-testid="conflict-row"]').length < n, rows, { timeout: 8000 }).catch(() => undefined);
    await page.waitForTimeout(600);
    const after1 = Number(psql(`select count(*) from result_conflicts where status='resolved' and order_item_id='${item}'`));
    record(after1 === before + 1, 'key A resolves the conflict (analyzer value used)', `${before} -> ${after1}`);
    const ch = psql(`select choice from result_conflicts where status='resolved' and order_item_id='${item}' order by resolved_at limit 1`);
    record(ch === 'machine', 'resolution recorded as machine', ch);

    const left = await page.getByTestId('conflict-row').count();
    if (left > 0) {
        await page.getByTestId('conflict-row').first().getByTestId('use-machine').focus();
        await page.keyboard.press('m');
        await page.waitForFunction((n) => document.querySelectorAll('[data-testid="conflict-row"]').length < n, left, { timeout: 8000 }).catch(() => undefined);
        await page.waitForTimeout(600);
        const ch2 = psql(`select string_agg(choice, ',' order by resolved_at) from result_conflicts where status='resolved' and order_item_id='${item}'`);
        record(/manual/.test(ch2), 'key M keeps the typed value', ch2);
    }
    const audit = psql(`select count(*) from audit_logs where new_values->>'action'='result_conflict_resolved'`);
    record(Number(audit) >= 1, 'choices are audited', `rows=${audit}`);
    await page.waitForTimeout(500);
    record((await page.getByTestId('conflict-banner').count()) === 0, 'banner gone once everything is chosen');
});

await step('thumbnails + print toggle on the sheet', async () => {
    await page.goto(`${BASE}/lab/orders/${ids.o1.order}/results`);
    await page.getByTestId('sheet-grid').waitFor();
    await settle();
    const strips = page.getByTestId('analyzer-image');
    const n = await strips.count();
    record(n >= 4, 'thumbnails on the result sheet', `n=${n}`);
    const imgs = await imagesLoaded('[data-testid="analyzer-image"] img');
    record(imgs.n > 0 && imgs.ok === imgs.n, 'thumbnails actually loaded (signed URLs work)', JSON.stringify(imgs));
    await strips.first().scrollIntoViewIfNeeded();
    await shot('sheet-thumbnails-1440');
    const kinds = await page.locator('[data-testid="analyzer-image"]').evaluateAll((els) => els.map((e) => e.getAttribute('data-kind')));
    record(kinds.includes('wbc_histogram') && kinds.includes('scattergram'), 'histograms and scattergram classified', kinds.join(','));
    const t = page.getByTestId('print-toggle').first();
    const was = await t.isChecked();
    await t.focus();
    await page.keyboard.press('Space');
    await page.waitForTimeout(800);
    const falses = Number(psql(`select count(*) from analyzer_images where order_id='${ids.o1.order}' and print_on_report=false`));
    record(was === true && falses === 1, 'print-on-report toggles from the keyboard (default on for the CBC template)', `was ${was}, pictures now not printed: ${falses}`);
    record(Number(psql(`select count(*) from audit_logs where new_values->>'action' in ('analyzer_image_print_on','analyzer_image_print_off')`)) >= 1, 'toggle audited');
    await strips.first().getByRole('button').first().click();
    await page.getByRole('dialog').waitFor();
    await page.waitForTimeout(400);
    await dialogFits('picture viewer');
    await shot('sheet-picture-viewer-1440');
    await axe('picture viewer');
    await page.keyboard.press('Escape');
});

await step('unmatched pictures: link to an order', async () => {
    await setModeApi('manual_only');
    await send([], 'NOBARCODE77', ['RBC_HIST']);
    await page.goto(`${BASE}/lab/analyzer/messages`);
    await settle();
    await page.getByRole('tab', { name: 'Pictures' }).click();
    await page.getByTestId('unmatched-pictures').waitFor();
    await page.getByTestId('unmatched-picture').first().waitFor({ timeout: 8000 }).catch(() => undefined);
    await page.waitForTimeout(500);
    const cards = await page.getByTestId('unmatched-picture').count();
    record(cards >= 1, 'unmatched picture waits for a person', `cards=${cards}`);
    await shot('pictures-unmatched-1440');
    await noOverflow('unmatched pictures');
    await axe('unmatched pictures');
    await page.getByTestId('link-picture').first().click();
    await page.getByTestId('order-picker-q').fill(ids.o2.orderNo);
    await page.getByTestId('order-picker').locator('input[type="radio"]').first().waitFor({ timeout: 6000 });
    await page.getByTestId('order-picker').locator('input[type="radio"]').first().check();
    await page.getByRole('dialog').getByRole('button', { name: 'Link to order' }).click();
    await page.waitForTimeout(900);
    const linked = psql(`select count(*) from analyzer_images where order_id='${ids.o2.order}' and barcode_hint='NOBARCODE77'`);
    record(linked === '1', 'picture linked to the chosen order', linked);
});

await step('sweep: four screens x resolutions + zoom', async () => {
    const screens = [['instrument', `/instruments/${ids.ins}`], ['messages', '/lab/analyzer/messages'], ['queue', '/lab/analyzer/queue'], ['sheet', `/lab/orders/${ids.o1.order}/results`]];
    const combos = [...DESKTOPS.map(([w, h]) => ({ w, h, tag: `${w}x${h}` })), ...[1.25, 1.5].map((z) => ({ w: Math.round(1920 / z), h: Math.round(1080 / z), tag: `1920x1080@${Math.round(z * 100)}pct` }))];
    for (const c of combos) {
        await page.setViewportSize({ width: c.w, height: c.h });
        for (const [name, path] of screens) {
            await page.goto(`${BASE}${path}`);
            await settle();
            await noOverflow(`${name} @${c.tag}`);
            if (['1280x720', '2560x1440', '1920x1080@150pct'].includes(c.tag)) await shot(`${name}-${c.tag}`);
        }
    }
});

await step('rtl: urdu', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const [name, path] of [['instrument', `/instruments/${ids.ins}`], ['messages', '/lab/analyzer/messages'], ['queue', '/lab/analyzer/queue'], ['sheet', `/lab/orders/${ids.o1.order}/results`]]) {
        await page.goto(`${BASE}${path}`);
        await settle();
        const dir = await page.evaluate(() => document.documentElement.dir);
        record(dir === 'rtl', `${name} is rtl`, dir);
        await noOverflow(`${name} rtl`);
        await shot(`${name}-rtl-1440`);
        await axe(`${name} rtl`);
    }
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (log.length) console.log('unattributed noise:\n' + log.join('\n'));
if (failed.length) {
    console.log('\nFAILURES:\n' + problems.join('\n'));
    process.exit(1);
}
