/**
 * Branch-to-branch sample transfers (Playwright, plain node script), addendum 21 point 5.
 *
 *   BASE_URL=http://127.0.0.1:8812 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_xfer node tests/e2e/transfers.mjs
 *
 * Needs `php artisan serve --port=8812` on the same DB (local env, `migrate:fresh --seed`) and `npm run build` done.
 * Walks: collection tech scans tubes into a new manifest (one bad scan is refused) -> manifest sheet -> A4 manifest PDF (rasterised with pdftoppm into
 * docs/screenshots/transfers/ for a visual check) -> processing tech receives by scan and in bulk -> worklist shows the referred lines -> refuse a tube ->
 * receptionist has no access. Sweeps the Transfers screen (and the new-transfer sheet) at 375 / 768 / 1024 / 1280x720 .. 2560x1440 and 125% / 150% zoom.
 * Asserts: no console errors/warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA clean, Urdu/RTL screenshots.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'transfers');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8812';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_xfer';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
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
        // the deliberate bad scan (404) and the receptionist's forbidden page are asserted below, not noise
        if (r.status() >= 400 && !/transfers\/lookup\/NOPE|\/samples\/transfers$/.test(r.url()) && !expected.has(r.url())) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
const expected = new Set();
const mk = async (w, h) => {
    const ctx = await newCtx(w, h);
    const p = await ctx.newPage();
    wire(p);
    return { ctx, p };
};
let { ctx: ownerCtx, p: owner } = await mk();
let { ctx: senderCtx, p: sender } = await mk();
let { ctx: procCtx, p: proc } = await mk();
let page = sender;

const step = async (name, fn, { quiet = false } = {}) => {
    current = name;
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 5).join(' | '));
        try { await page.screenshot({ path: join(OUT, `FAIL-${name.replace(/\W+/g, '-')}.png`) }); } catch { /* ignore */ }
    }
    const noise = log.slice(before);
    if (noise.length && !quiet) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const shot = (name, p = page, full = false) => p.screenshot({ path: join(OUT, `${name}.png`), fullPage: full });
const settle = async (p = page) => {
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(250);
};
const axe = async (name, p = page) => {
    const res = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const noOverflow = async (name, p = page) => {
    const { sw, cw } = await p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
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
const scan = async (p, code) => {
    const input = p.getByRole('search', { name: /Scan/ }).last().locator('input');
    await input.fill(code);
    await input.press('Enter');
};

const state = {};

// ================= seed: 2 more branches, staff per branch, 4 orders with collected tubes =================
await step('login + seed', async () => {
    psql('truncate patients, cashier_shifts restart identity cascade');
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    // the branch the owner works in: the orders below are made there (the demo lab has several branches)
    const main = psql("select default_branch_id from users where email='owner@demo-lab.test'");
    const mkBranch = (code, name) => {
        if (psql(`select count(*) from branches where company_id='${cid}' and code='${code}'`) === '0') {
            psql(`insert into branches (id,company_id,code,name,is_main,is_active,numbering_prefix,address,city,phone,created_at,updated_at) values (gen_random_uuid(),'${cid}','${code}','${name}',false,true,'${code}','Plot 9, Industrial Road','Lahore','042-35001122',now(),now())`);
        }
        return psql(`select id from branches where company_id='${cid}' and code='${code}'`);
    };
    state.ref = mkBranch('REF', 'Reference Laboratory');
    state.cp = mkBranch('CP1', 'Gulberg Collection Point');
    state.old = mkBranch('OLD', 'Closed Satellite');
    psql(`update branches set is_active=false, closed_at=now() where id='${state.old}'`);
    state.main = main;
    const mkUser = (email, name, role, branch) => {
        if (psql(`select count(*) from users where email='${email}'`) !== '0') return;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,'${branch}',true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${branch}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    };
    mkUser('tech.main@demo-lab.test', 'Maryam Collection Tech', 'Technician', main);
    mkUser('tech.ref@demo-lab.test', 'Bilal Reference Tech', 'Technician', state.ref);
    mkUser('rec.ref@demo-lab.test', 'Reference Front Desk', 'Receptionist', state.ref);
    state.cid = cid;
    await login(owner, 'owner@demo-lab.test');
    const tests = ['CBC', 'LIPID', 'HBA1C', 'GLUF'].map((c) => psql(`select id from tests where company_id='${cid}' and code='${c}' limit 1`)).filter(Boolean);
    record(tests.length >= 3, 'catalog has the demo tests', tests.length);
    state.codes = [];
    for (const [i, name] of ['Imran Sheikh', 'Sana Imran', 'Hamza Imran', 'Ayesha Noor Malik'].entries()) {
        const pt = await call(owner, 'POST', '/lab/patients', { name, sex: i % 2 ? 'female' : 'male', dob: '1985-04-04', phone: `0300 111222${i}`, city: 'Lahore' });
        const o = await call(owner, 'POST', '/lab/orders', { patient_id: pt.json.data.id, collect_now: true, items: [{ type: 'test', id: tests[i % tests.length] }, { type: 'test', id: tests[(i + 1) % tests.length] }] });
        if (o.status !== 201) throw new Error(`order ${o.status} ${JSON.stringify(o.json).slice(0, 200)}`);
        for (const s of o.json.data.samples) state.codes.push(s.barcode);
        (state.orders ??= []).push(o.json.data.order.id);
    }
    record(state.codes.length >= 6, 'seed: tubes collected at the main branch', state.codes.join(','));
    await login(sender, 'tech.main@demo-lab.test');
    await login(proc, 'tech.ref@demo-lab.test');
});

// ================= 1. empty Transfers tab =================
await step('transfers tab: empty state', async () => {
    page = sender;
    await sender.goto(`${BASE}/samples`);
    await settle();
    record(await sender.locator('main').getByRole('link', { name: 'Transfers', exact: true }).count() === 1, 'the Samples page has a Tubes / Transfers switch for users who may transfer');
    await sender.locator('main').getByRole('link', { name: 'Transfers', exact: true }).click();
    await sender.waitForURL(/samples\/transfers/);
    await settle();
    record((await sender.locator('main').innerText()).includes('No transfers yet'), 'empty state says what to do next');
    await shot('01-transfers-empty');
    await axe('transfers empty');
    await noOverflow('transfers empty @1440');
});

// ================= 2. new transfer: scan, one bad tube, then manifest =================
await step('new transfer: scan tubes, refuse a bad one, create manifest', async () => {
    page = sender;
    await sender.getByTestId('new-transfer').click();
    await sender.getByRole('dialog').waitFor();
    await choose(sender.getByLabel('Send to branch'), { label: 'Reference Laboratory (REF)' });
    const picks = state.codes.slice(0, 4);
    for (const c of picks) {
        await scan(sender, c);
        await sender.getByTestId('scanned-tubes').getByText(c).waitFor();
    }
    await scan(sender, 'NOPE00000000');
    await sender.getByText('Tube not found').waitFor();
    record(await sender.getByTestId('transfer-submit').isDisabled(), 'a refused scan blocks the submit until it is removed');
    await shot('02-new-transfer-bad-scan');
    await sender.getByRole('button', { name: 'Remove NOPE00000000' }).click();
    await sender.getByLabel('Courier or carrier').fill('Rider Tariq (bike 7)');
    await sender.getByLabel('Transport condition').fill('2-8 C cool box');
    await sender.getByLabel('Reason (optional)').fill('Special test not done at this branch');
    record(await sender.getByTestId('transfer-submit').isEnabled(), 'submit is enabled once every scanned tube is valid');
    await sender.waitForTimeout(600); // let the sheet's open / button transitions finish before measuring contrast
    await axe('new transfer sheet');
    await shot('03-new-transfer-ready');
    await sender.getByTestId('transfer-submit').click();
    await sender.getByRole('dialog').getByText(/Manifest TRF-/).waitFor();
    state.manifest = (await sender.getByRole('dialog').getByText(/Manifest TRF-/).first().innerText()).replace(/^Manifest\s+/, '').trim();
    record(/^TRF-\d\d-\d{5}$/.test(state.manifest), 'manifest number comes from the locked number sequence', state.manifest);
    record((await sender.getByRole('dialog').innerText()).includes('4 tubes'), 'manifest sheet lists 4 tubes');
    record(!(await sender.getByRole('dialog').innerText()).includes('Imran Sheikh'), 'the manifest sheet shows initials, never the full patient name');
    await sender.waitForTimeout(600);
    await shot('04-manifest-sheet');
    await axe('manifest sheet');
    state.picks = picks;
});

// ================= 3. the A4 manifest PDF, rasterised =================
await step('manifest PDF', async () => {
    const res = await sender.request.get(`${BASE}/lab/transfers/manifests/${state.manifest}/pdf`);
    const body = await res.body();
    record(res.status() === 200 && body.subarray(0, 4).toString() === '%PDF', 'manifest PDF is served', `${res.status()} ${body.length} bytes`);
    const pdf = join(OUT, 'manifest.pdf');
    writeFileSync(pdf, body);
    execFileSync('pdftoppm', ['-png', '-r', '80', '-f', '1', '-l', '1', pdf, join(OUT, 'manifest-a4')]);
    const text = execFileSync('pdftotext', [pdf, '-']).toString();
    record(text.includes(state.manifest) && state.picks.every((c) => text.includes(c)), 'PDF carries the manifest number and every barcode');
    record(!/Imran Sheikh|Sana Imran|Ayesha Noor/.test(text) && /I\.S\./.test(text), 'PDF prints patient initials only');
    record(/Received by|Courier|Sent by/.test(text), 'PDF has signature lines');
});

// ================= 4. processing branch: receive by scan and in bulk =================
await step('processing branch receives', async () => {
    page = proc;
    await proc.goto(`${BASE}/samples/transfers`);
    await settle(proc);
    await proc.getByRole('tab', { name: 'Incoming' }).click();
    await settle(proc);
    const rows = await proc.locator('main').innerText();
    record(state.picks.every((c) => rows.includes(c)), 'the processing branch sees the incoming tubes');
    await shot('05-incoming-list', proc);
    await scan(proc, state.picks[0]);
    await proc.getByTestId('receive-log').getByText(`Received ${state.picks[0]}`).waitFor();
    record(true, 'one scan receives a tube');
    await scan(proc, state.picks[0]);
    await proc.getByTestId('receive-log').getByText(/Already received/).waitFor();
    record(true, 'scanning it again is refused (already received)');
    await shot('06-receive-scanned', proc);
    await axe('transfers receive', proc);
    // the rest through the manifest sheet: "Receive all tubes"
    await proc.locator('tbody').getByTestId('row-actions').first().click();
    await proc.getByRole('menuitem', { name: 'Manifest' }).click();
    await proc.getByRole('dialog').getByRole('button', { name: 'Receive all tubes' }).click();
    await proc.waitForFunction((n) => !document.querySelector('[role=dialog]') && document.body.innerText.includes('Received') && n, true);
    await settle(proc);
    record(psql(`select count(*) from sample_transfers where status='received'`) === '4', 'all four tubes are received', psql(`select string_agg(status,',') from sample_transfers`));
    record(psql(`select count(*) from samples where status='received' and branch_id='${state.main}'`) === '4', 'tubes stay on the collection branch record, status received');
    await shot('07-all-received', proc);
});

// ================= 5. worklist at the processing branch =================
await step('worklist shows referred lines', async () => {
    page = proc;
    await proc.goto(`${BASE}/worklist`);
    await settle(proc);
    const text = await proc.locator('main').innerText();
    record(/From Main Branch/.test(text), 'processing branch worklist tags lines referred from another branch', text.slice(0, 120).replace(/\n/g, ' '));
    await shot('08-worklist-referred', proc);
    await axe('worklist referred', proc);
    const r = await proc.request.get(`${BASE}/lab/orders/${state.orders[0]}/results`, { headers: { Accept: 'application/json' } });
    record(r.status() === 200, 'the result sheet of a referred order opens at the processing branch', String(r.status()));
    const o = await proc.request.get(`${BASE}/lab/orders/${state.orders[0]}`, { headers: { Accept: 'application/json' } });
    record(o.status() === 404, 'but the order itself (and its invoice) stay private to the ordering branch', String(o.status()));
});

// ================= 6. refuse + cancel =================
await step('refuse a tube and cancel a manifest', async () => {
    page = sender;
    // second manifest: 2 tubes, one is refused at the destination, the other cancelled by the sender
    const rest = state.codes.filter((c) => !state.picks.includes(c)).slice(0, 2);
    const created = await call(sender, 'POST', '/lab/transfers', { barcodes: rest, to_branch_id: state.ref, courier: 'Van 2' });
    record(created.status === 201, 'second manifest created through the API', String(created.status));
    state.manifest2 = created.json.data.manifest_no;
    page = proc;
    await proc.goto(`${BASE}/samples/transfers?filter[status]=in_transit`);
    await settle(proc);
    await proc.locator('tbody').getByTestId('row-actions').first().click();
    await proc.getByRole('menuitem', { name: 'Refuse' }).click();
    await proc.getByRole('dialog').getByLabel('Why is it refused?').fill('Tube leaked in the cool box');
    await shot('09-refuse-sheet', proc);
    await axe('refuse sheet', proc);
    await proc.getByRole('dialog').getByRole('button', { name: 'Refuse' }).click();
    await proc.getByText('Tube refused').first().waitFor();
    record(psql(`select count(*) from sample_transfers where status='rejected'`) === '1', 'refusing returns the tube to the sender with a note');
    page = sender;
    await sender.goto(`${BASE}/samples/transfers`);
    await settle(sender);
    await sender.locator('tbody tr', { hasText: 'transit' }).first().getByTestId('row-actions').click();
    await sender.getByRole('menuitem', { name: 'Cancel' }).click();
    await sender.getByText('Transfer cancelled').first().waitFor();
    record(psql(`select count(*) from sample_transfers where status='cancelled'`) === '1', 'the sender can cancel a tube that is still on the road');
    await shot('10-after-refuse-cancel', sender);
});

// ================= 7. access =================
await step('receptionist and closed branch', async () => {
    const { ctx, p } = await mk();
    await login(p, 'rec.ref@demo-lab.test');
    const r = await p.goto(`${BASE}/samples/transfers`);
    record(r?.status() === 403, 'a receptionist has no Transfers screen', String(r?.status()));
    await p.goto(`${BASE}/samples`);
    await settle(p);
    record(await p.locator('main').getByRole('link', { name: 'Transfers', exact: true }).count() === 0, 'and no Transfers tab on Samples');
    await ctx.close();
    const closed = await call(sender, 'POST', '/lab/transfers', { barcodes: [state.codes[5] ?? state.codes[0]], to_branch_id: state.old });
    record(closed.status === 422 && closed.json?.reason === 'branch_closed', 'a closed branch cannot be chosen as destination', `${closed.status} ${closed.json?.reason}`);
}, { quiet: true }); // the 403 page and the 422 are the point of this step

// ================= 8. responsive sweep =================
const sweep = async (label, w, h, { doAxe, doShot, open = false }) => {
    await sender.setViewportSize({ width: w, height: h });
    await sender.goto(`${BASE}/samples/transfers`);
    await settle(sender);
    await noOverflow(`transfers @${label}`, sender);
    if (doAxe) await axe(`transfers @${label}`, sender);
    if (doShot) await shot(`sweep-transfers-${label}`, sender);
    if (open) {
        await sender.getByTestId('new-transfer').click();
        await sender.getByRole('dialog').waitFor();
        await noOverflow(`new-transfer sheet @${label}`, sender);
        if (doShot) await shot(`sweep-new-transfer-${label}`, sender);
        await sender.keyboard.press('Escape');
    }
};
await step('sweep: phone / tablet / laptop widths', async () => {
    page = sender;
    for (const w of WIDTHS) await sweep(String(w), w, w < 768 ? 800 : 900, { doAxe: true, doShot: true, open: true });
});
await step('sweep: desktop resolutions 1280x720 .. 2560x1440', async () => {
    page = sender;
    for (const [w, h] of DESKTOPS) await sweep(`${w}x${h}`, w, h, { doAxe: w === 1280 || w === 1920, doShot: w === 1280 || w === 2560, open: w === 1280 || w === 2560 });
});
await step('sweep: browser zoom 125% / 150%', async () => {
    page = sender;
    for (const [w, h] of [[1280, 720], [1920, 1080]]) {
        for (const z of [1.25, 1.5]) await sweep(`${w}x${h}-zoom${Math.round(z * 100)}`, Math.round(w / z), Math.round(h / z), { doAxe: false, doShot: false, open: true });
    }
});

// ================= 9. Urdu / RTL =================
await step('urdu: RTL screenshots', async () => {
    page = sender;
    await sender.setViewportSize({ width: 1440, height: 900 });
    await sender.goto(`${BASE}/samples/transfers`);
    await sender.evaluate(() => localStorage.setItem('locale', 'ur'));
    await sender.reload();
    await settle(sender);
    record((await sender.evaluate(() => document.documentElement.dir)) === 'rtl', 'urdu page is RTL');
    await shot('11-urdu-transfers', sender);
    await axe('urdu transfers', sender);
    await noOverflow('urdu transfers', sender);
    await sender.getByTestId('new-transfer').click();
    await sender.getByRole('dialog').waitFor();
    await shot('12-urdu-new-transfer', sender);
    await axe('urdu new transfer sheet', sender);
    await noOverflow('urdu new transfer sheet', sender);
    await sender.keyboard.press('Escape');
    await proc.evaluate(() => localStorage.setItem('locale', 'ur'));
    await proc.goto(`${BASE}/samples/transfers`);
    await settle(proc);
    await shot('13-urdu-processing-branch', proc);
    const leaked = await sender.evaluate(() => (document.body.innerText.match(/\b(xfer|lab)\.[a-z_.]+/g) ?? []).slice(0, 5));
    record(leaked.length === 0, 'no raw i18n keys on the urdu screens', leaked.join(','));
    await sender.evaluate(() => localStorage.setItem('locale', 'en'));
    await proc.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
console.log(`\n${results.filter((r) => r.ok).length} passed, ${problems.length} failed`);
if (problems.length) {
    console.log('FAILURES:\n' + problems.map((p) => ` - ${p}`).join('\n'));
    process.exit(1);
}
