/**
 * Reference-range import screen quick check (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8871 OWNER_EMAIL=owner@x.test OWNER_PASSWORD=... node tests/e2e/ranges.mjs
 *
 * The company must have the seeded catalog (lab:seed-catalog). The script downloads the fill-in template, fills a few rows (one good, one without a
 * source, one with low > high), checks it on the import screen, then applies a clean file. At six desktop sizes (1280x720 ... 2560x1440) it asserts
 * no horizontal scroll, axe WCAG 2.x AA clean and no console errors/warnings/failed requests. Screenshots go to docs/screenshots/ranges/.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync, existsSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ranges');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8871';
const EMAIL = process.env.OWNER_EMAIL ?? 'owner@demo-lab.test';
const PASSWORD = process.env.OWNER_PASSWORD ?? 'demo-password-123';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
mkdirSync(OUT, { recursive: true });

const SIZES = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true });
const page = await context.newPage();
page.on('console', (m) => {
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => {
    if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
});

const noHScroll = async (label) => {
    for (const [w, h] of SIZES) {
        await page.setViewportSize({ width: w, height: h });
        await page.waitForTimeout(150);
        const m = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
        record(m.sw <= m.cw, `${label}: no horizontal scroll at ${w}x${h}`, `${m.sw} > ${m.cw}`);
    }
    await page.setViewportSize({ width: 1440, height: 900 });
};
const axe = async (label) => {
    const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    record(r.violations.length === 0, `${label}: axe WCAG AA`, r.violations.map((v) => `${v.id}(${v.nodes.length}): ${v.nodes[0]?.target?.join(' ')}`).join('; '));
};
const shot = async (name, w = 1440, h = 900) => {
    await page.setViewportSize({ width: w, height: h });
    await page.waitForTimeout(250);
    await page.screenshot({ path: join(OUT, `${name}.png`), fullPage: true });
};

// ---- login
current = 'login';
await page.goto(`${BASE}/login`);
await page.getByLabel('Email').fill(EMAIL);
await page.getByLabel('Password').fill(PASSWORD);
await page.getByRole('button', { name: /continue|sign in|log in/i }).click();
await page.waitForURL((u) => !u.pathname.includes('/login'));
record(!page.url().includes('/login'), 'login succeeds', page.url());

// ---- dashboard hint
current = 'dashboard';
await page.goto(`${BASE}/dashboard`);
await page.getByTestId('dash-attention').waitFor();
if (!(await page.getByTestId('range-coverage-hint').count())) await page.getByTestId('dash-attention').getByRole('button').click(); // the rest of the list opens on demand
await page.getByTestId('range-coverage-hint').waitFor();
record(await page.getByTestId('range-coverage-hint').isVisible(), 'dashboard shows the range coverage hint');
await shot('dashboard-hint');

// ---- catalog list: Range needed badge and filter
current = 'catalog';
await page.goto(`${BASE}/catalog?filter[range_needed]=1`);
await page.getByText(/need a range/i).first().waitFor();
record(true, 'catalog shows "need a range" badges under the Range needed filter');
await shot('catalog-range-needed-filter');

// ---- import screen
current = 'import-screen';
await page.goto(`${BASE}/catalog/ranges/import`);
await page.getByTestId('rng-coverage').waitFor();
await noHScroll('import screen');
await axe('import screen');
await shot('import-screen');

// template download + fill
current = 'template';
const [dl] = await Promise.all([page.waitForEvent('download'), page.getByTestId('rng-template').click()]);
const dir = mkdtempSync(join(tmpdir(), 'rng-'));
const tplPath = join(dir, 'template.csv');
await dl.saveAs(tplPath);
const text = (await (await import('node:fs/promises')).readFile(tplPath, 'utf8')).replace(/^\uFEFF/, '');
const parse = (s) => { // tiny CSV parser (quotes, doubled quotes)
    const rows = []; let row = []; let cell = ''; let q = false;
    for (let i = 0; i < s.length; i++) {
        const c = s[i];
        if (q) { if (c === '"' && s[i + 1] === '"') { cell += '"'; i++; } else if (c === '"') q = false; else cell += c; }
        else if (c === '"') q = true; else if (c === ',') { row.push(cell); cell = ''; } else if (c === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; } else if (c !== '\r') cell += c;
    }
    if (cell || row.length) { row.push(cell); rows.push(row); }
    return rows;
};
const q = (v) => (/[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v);
const rows = parse(text);
const head = rows[0];
const col = (n) => head.indexOf(n);
record(rows.length > 100, 'template has the open bands', `${rows.length - 1} rows`);
record(['low', 'high', 'source_name'].every((c) => rows.slice(1, 50).every((r) => r[col(c)] === '')), 'template low/high/source columns are empty');
const fill = (r, low, high, src) => { const o = [...r]; o[col('low')] = low; o[col('high')] = high; o[col('source_name')] = src; return o; };
const good = [fill(rows[1], '5', '40', 'In-house verified'), fill(rows[2], '10', '60', 'Tietz 7th ed. table X'), fill(rows[3], '1', '9', 'Reagent insert Example Kit')];
const noSource = fill(rows[4], '2', '8', '');
const inverted = fill(rows[5], '90', '10', 'In-house verified');
const write = (name, body) => { const p = join(dir, name); writeFileSync(p, body.map((r) => r.map(q).join(',')).join('\n')); return p; };
const mixed = write('mixed.csv', [head, ...good, noSource, inverted, ...rows.slice(6, 30)]);
const clean = write('clean.csv', [head, ...good, ...rows.slice(6, 30)]);

current = 'check-mixed';
await page.getByTestId('rng-file').setInputFiles(mixed);
await page.getByTestId('rng-check').click();
await page.getByTestId('rng-result').waitFor();
record((await page.locator('[data-status="error"]').count()) === 2, 'two rows are marked as errors');
// a row for a band that holds only a text placeholder is reported as "replaces text", a row for a free band as "new"
record((await page.locator('[data-status="created"], [data-status="replaced"]').count()) === 3, 'three rows would be saved');
record((await page.getByTestId('rng-apply').count()) === 0, 'no apply button while there are errors');
await noHScroll('preview with errors');
await axe('preview with errors');
await shot('import-preview-errors');

current = 'apply-clean';
await page.getByTestId('rng-file').setInputFiles(clean);
await page.getByTestId('rng-check').click();
await page.getByTestId('rng-apply').waitFor();
await shot('import-preview-clean');
await page.getByTestId('rng-apply').click();
await page.getByText('Ranges imported.').first().waitFor();
record(true, 'clean file applied');
await noHScroll('after apply');
await axe('after apply');
await shot('import-applied');
await shot('import-screen-2560x1440', 2560, 1440);
await shot('import-screen-1280x720', 1280, 720);

// ---- phone width still usable
current = 'phone';
await page.setViewportSize({ width: 375, height: 812 });
await page.goto(`${BASE}/catalog/ranges/import`);
await page.getByTestId('rng-coverage').waitFor();
const ph = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
record(ph.sw <= ph.cw, 'import screen: no horizontal scroll at 375x812', `${ph.sw} > ${ph.cw}`);

for (const l of log) record(false, 'console/network', l);
record(log.length === 0, 'console clean');
await browser.close();

console.log(problems.length ? `\n${problems.length} problem(s)` : '\nAll checks passed');
process.exit(problems.length ? 1 : 0);
