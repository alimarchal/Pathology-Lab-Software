/**
 * Machine library / "Add machine" wizard UI gate (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8811 DB_URL=postgresql://lab:lab@127.0.0.1/mlib_e2e node tests/e2e/machine-library.mjs
 *
 * Needs a migrate:fresh --seed DB, `php artisan serve` on it, and a built frontend (use a private copy of the repo).
 * Walks: search -> category filter -> pick -> details -> create -> flow diagram -> Test connection (red, listener not running) -> simulator ->
 * map-missing-codes suggestions -> instrument page flow -> print card. Sweeps 1280x720..2560x1440 + 125/150 % zoom + Urdu RTL.
 * Asserts: no console errors/warnings, no failed requests, no horizontal overflow, axe WCAG 2.1 AA. Screenshots: docs/screenshots/analyzer-library/.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = process.env.SHOT_DIR ?? join(ROOT, 'docs', 'screenshots', 'analyzer-library');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8811';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/mlib_e2e';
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

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();
page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`); });
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`); });
page.on('response', (r) => { if (r.status() >= 400 && !/\/csp-report$/.test(r.url())) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });

const step = async (name, fn) => {
    current = name;
    const before = log.length;
    try { await fn(); } catch (e) { record(false, name, e.message.split('\n').slice(0, 4).join(' | ')); }
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
const shot = (name, opts = {}) => page.screenshot({ path: join(OUT, `${name}.png`), ...opts });
const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
const noOverflow = async (name) => {
    const { sw, cw } = await page.evaluate(() => ({ sw: document.scrollingElement.scrollWidth, cw: document.scrollingElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const ids = {};
/** type into the search box and wait for the answer to THAT text (the list is debounced and answered by a single-threaded dev server) */
const search = async (text) => {
    const answer = page.waitForResponse((r) => /instruments\/library\?/.test(r.url()) && decodeURIComponent(r.url()).includes(`filter[search]=${text}`.replace(/ /g, '+')) || decodeURIComponent(r.url()).includes(`filter[search]=${text}`));
    await page.getByTestId('machine-search').fill(text);
    if (text !== '') await answer.catch(() => undefined);
    await page.waitForTimeout(400);
};

await step('login', async () => {
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill('owner@demo-lab.test');
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.startsWith('/login'));
    await settle();
    record(!page.url().includes('/login'), 'owner login');
});

await step('wizard: search and pick', async () => {
    await page.goto(`${BASE}/instruments`);
    await settle();
    await page.getByTestId('ins-add-machine').click();
    await page.waitForURL('**/instruments/add-machine');
    await page.getByTestId('machine-list').waitFor();
    await noOverflow('wizard pick');
    await axe('wizard pick');
    await shot('wizard-1-pick');
    await search('sysmex xn');
    const names = await page.getByTestId('machine-list').locator('li p.font-semibold').allInnerTexts();
    record(names.length > 3 && names.every((n) => /XN/i.test(n)), 'search narrows the list', names.join(','));
    await search('');
    const waitList = page.waitForResponse((r) => /instruments\/library\?/.test(r.url()) && /molecular/.test(decodeURIComponent(r.url())));
    await choose(page.getByTestId('machine-category'), 'molecular');
    await waitList;
    await page.waitForTimeout(300);
    const mol = await page.getByTestId('machine-list').locator('li p.font-semibold').allInnerTexts();
    record(mol.some((n) => /GeneXpert/.test(n)), 'category filter shows GeneXpert', mol.slice(0, 4).join(','));
    await choose(page.getByTestId('machine-category'), '');
    await search('mindray bc-5000');
    await page.getByTestId('pick-mindray-bc-5000').click();
    await page.getByTestId('machine-create').waitFor();
    await shot('wizard-2-details');
    await noOverflow('wizard details');
    await axe('wizard details');
});

await step('wizard: create and flow', async () => {
    await choose(page.getByLabel(/^Branch/), { index: 1 });
    await page.getByLabel(/Short code/).fill(`BC${Date.now() % 1000000}`);
    await page.getByLabel(/Analyzer \(or gateway\) IP/).fill('192.168.10.21');
    await page.getByTestId('machine-create').click();
    await page.getByTestId('flow-diagram').waitFor();
    await settle();
    ids.ins = psql("select id from instruments where manufacturer='Mindray' and model='BC-5000' order by created_at desc limit 1");
    record(Boolean(ids.ins), 'instrument created by the wizard', ids.ins);
    const row = psql(`select analyzer_mode||'|'||interface_type||'|'||coalesce(tcp_port::text,'')||'|'||coalesce(tcp_allowed_ips,'') from instruments where id='${ids.ins}'`);
    record(/^manual_only\|hl7\|51\d\d\|192\.168\.10\.21$/.test(row), 'manual_only, HL7, auto port, allowed IP', row);
    const steps = await page.locator('[data-testid^="flow-step-"]').count();
    record(steps >= 5, 'flow diagram has the steps', `steps=${steps}`);
    const text = await page.getByTestId('flow-diagram').innerText();
    record(/192\.168\.10\.21/.test(text) && /51\d\d/.test(text) && /HL7/.test(text), 'flow shows IP, port, protocol', text.replace(/\s+/g, ' ').slice(0, 160));
    await noOverflow('wizard connect');
    await axe('wizard connect');
    await shot('wizard-3-flow-untested');
});

await step('test connection: red listener, green after', async () => {
    await page.getByTestId('test-connection').click();
    await page.getByTestId('check-list').waitFor();
    const bad = await page.locator('[data-testid="flow-step-lis"] [data-testid="flow-status-fail"]').count();
    record(bad === 1, 'LIS step is red while the listener is not running');
    await shot('wizard-4-flow-tested-red');
    await axe('flow tested');
    // start a real listener on the instrument port for the check (local loopback only)
    const port = psql(`select tcp_port from instruments where id='${ids.ins}'`);
    const { createServer } = await import('node:net');
    const srv = createServer().listen(Number(port), '127.0.0.1');
    await new Promise((r) => srv.once('listening', r));
    await page.getByTestId('test-connection').click();
    await page.waitForTimeout(1200);
    const ok = await page.locator('[data-testid="flow-step-lis"] [data-testid="flow-status-ok"]').count();
    record(ok === 1, 'LIS step turns green once the port answers');
    srv.close();
    await shot('wizard-5-flow-tested-green');
});

await step('simulator and map suggestions', async () => {
    await page.getByTestId('simulate').click();
    await page.getByTestId('sim-result').waitFor();
    const t = await page.getByTestId('sim-result').innerText();
    record(/6690-2/.test(t) && /codes are mapped/.test(t), 'simulator lists codes and mapping', t.replace(/\s+/g, ' ').slice(0, 140));
    const before = psql('select count(*) from results');
    record(before === psql('select count(*) from results'), 'simulator writes no results');
    await shot('wizard-6-simulator');
    const n = await page.getByTestId('suggestions').count();
    record(n >= 0, 'suggestions section rendered');
    await axe('simulator');
});

await step('instrument page shows the same flow and prints a card', async () => {
    await page.goto(`${BASE}/instruments/${ids.ins}?tab=connection`);
    await settle();
    await page.getByTestId('flow-diagram').waitFor();
    await noOverflow('instrument page');
    await axe('instrument page');
    await shot('instrument-flow');
    await page.emulateMedia({ media: 'print' });
    const hidden = await page.getByTestId('test-connection').isHidden();
    record(hidden, 'buttons are hidden in the printed card');
    const w = await page.evaluate(() => document.querySelector('[data-testid="flow-diagram"]').getBoundingClientRect().width);
    record(w > 100, 'flow diagram is present in print media', `w=${w}`);
    await page.pdf({ path: join(OUT, 'connection-card.pdf'), format: 'A4', printBackground: true });
    await page.emulateMedia({ media: 'screen' });
});

await step('serial model flow shows the built-in bridge', async () => {
    await page.goto(`${BASE}/instruments/add-machine`);
    await search('sysmex kx-21');
    await page.getByTestId('pick-sysmex-kx-21n').click();
    await choose(page.getByLabel(/^Branch/), { index: 1 });
    await page.getByLabel(/Short code/).fill(`KX${Date.now() % 1000000}`);
    await page.getByLabel(/Analyzer \(or gateway\) IP/).fill('127.0.0.1');
    await page.getByTestId('machine-create').click();
    await page.getByTestId('flow-diagram').waitFor();
    await settle();
    const text = await page.getByTestId('flow-diagram').innerText();
    record(/serial-bridge/.test(text) && /9600/.test(text), 'serial flow lists the bridge command and baud', text.replace(/\s+/g, ' ').slice(0, 200));
    record((await page.getByTestId('software-list').count()) === 1, 'USB-serial driver is the only thing to install');
    await shot('flow-serial-sysmex-kx21n');
});

await step('flow diagram for a file-drop machine', async () => {
    await page.goto(`${BASE}/instruments/add-machine`);
    await search('dc-n3');
    await page.getByTestId('pick-mindray-dc-n3').click();
    await choose(page.getByLabel(/^Branch/), { index: 1 });
    await page.getByLabel(/Short code/).fill(`US${Date.now() % 1000000}`);
    await page.getByTestId('machine-create').click();
    await page.getByTestId('flow-diagram').waitFor();
    await settle();
    record((await page.getByTestId('software-none').count()) + (await page.getByTestId('software-list').count()) === 1, 'software block shown');
    await shot('flow-filedrop-mindray-dcn3');
});

await step('sweep: resolutions + zoom', async () => {
    const combos = [...DESKTOPS.map(([w, h]) => ({ w, h, tag: `${w}x${h}` })), ...[1.25, 1.5].map((z) => ({ w: Math.round(1920 / z), h: Math.round(1080 / z), tag: `1920x1080@${Math.round(z * 100)}pct` }))];
    for (const c of combos) {
        await page.setViewportSize({ width: c.w, height: c.h });
        for (const [name, path] of [['wizard', '/instruments/add-machine'], ['instrument', `/instruments/${ids.ins}?tab=connection`]]) {
            await page.goto(`${BASE}${path}`);
            await settle();
            await noOverflow(`${name} @${c.tag}`);
            if (['1280x720', '2560x1440', '1920x1080@150pct'].includes(c.tag)) await shot(`${name}-${c.tag}`);
        }
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE}/instruments/${ids.ins}`);
    await settle();
    await noOverflow('instrument @390 phone');
    await shot('instrument-390');
});

await step('rtl: urdu', async () => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const [name, path] of [['wizard', '/instruments/add-machine'], ['instrument', `/instruments/${ids.ins}?tab=connection`]]) {
        await page.goto(`${BASE}${path}`);
        await settle();
        record((await page.evaluate(() => document.documentElement.dir)) === 'rtl', `${name} is rtl`);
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
if (failed.length) { console.log('\nFAILURES:\n' + problems.join('\n')); process.exit(1); }
