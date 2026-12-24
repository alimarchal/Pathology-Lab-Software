/** Shared helpers for the persona pass (tests/e2e/persona*.mjs): one browser context per persona, in-session JSON calls, console watch. */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..');
export const OUT = join(ROOT, 'docs', 'screenshots', 'persona');
export const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8931';
export const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/persona_qa';
export const PASSWORD = 'Scenario#2026-pass';
mkdirSync(OUT, { recursive: true });

export const results = [];
export const log = [];
import { readFileSync, writeFileSync } from 'node:fs';
const STATE_FILE = process.env.STATE_FILE ?? join(process.env.TMPDIR ?? '/tmp', 'persona-state.json');
export const state = existsSync(STATE_FILE) && process.env.FRESH !== '1' ? JSON.parse(readFileSync(STATE_FILE, 'utf8')) : {};
export const saveState = () => writeFileSync(STATE_FILE, JSON.stringify(state, null, 1));
let current = 'setup';
export const setCurrent = (n) => { current = n; };
export const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 300)})` : ''}`);
};
process.env.PGOPTIONS = '-c client_min_messages=warning';
export const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

export const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined), args: ['--no-sandbox'] });
export let EXPECTED = [/\/csp-report$/];
export const expectStatus = (...re) => { EXPECTED = [/\/csp-report$/, ...re]; };
const wire = (p, who) => {
    p.on('console', (m) => {
        if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}/${who}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}/${who}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}/${who}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`); });
    p.on('response', (r) => { if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}/${who}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });
};

const people = {};
export const login = async (who, email, { w = 1440, h = 900, lenient = false } = {}) => {
    const context = await browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true });
    await context.route(/\/\/wa\.me\//, (r) => r.fulfill({ status: 200, contentType: 'text/html', body: '<title>wa.me stub</title>' }));
    const page = await context.newPage();
    wire(page, who);
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    if (lenient) await page.waitForTimeout(2500);
    else {
        await page.waitForURL((u) => !u.pathname.startsWith('/login'));
        await page.waitForLoadState('networkidle');
    }
    people[who] = { context, page, email };
    if (!process.env.KEEP_PAGES) await page.goto(`${BASE}/robots.txt`); // idle pages must not poll /lab/notifications/unread-count against a small test server
    return people[who];
};
export const as = (who) => people[who];

/** In-session JSON call (cookie + CSRF header, exactly what the SPA does). Returns {status, json, text}. */
export const call = async (who, method, url, body, extraHeaders = {}) => {
    const { context } = people[who];
    const xsrf = decodeURIComponent((await context.cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const r = await context.request.fetch(`${BASE}${url}`, {
        method, failOnStatusCode: false, maxRedirects: 0,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest', ...extraHeaders },
        data: body ?? undefined,
    });
    const text = await r.text();
    let json = null;
    try { json = JSON.parse(text); } catch { /* html or pdf */ }
    return { status: r.status(), json, text, headers: r.headers(), buffer: null, res: r };
};
export const getBuf = async (who, url) => {
    const r = await people[who].context.request.get(`${BASE}${url}`, { failOnStatusCode: false });
    return { status: r.status(), buf: await r.body(), headers: r.headers() };
};

export const shot = async (who, name, full = false) => as(who).page.screenshot({ path: join(OUT, `${name}.png`), fullPage: full });
export const settle = async (who) => { await as(who).page.waitForLoadState('networkidle'); await as(who).page.waitForTimeout(250); };
export const goto = async (who, path) => { await as(who).page.goto(`${BASE}${path}`); await settle(who); };

export const overflow = async (who) => as(who).page.evaluate(() => ({ sw: document.scrollingElement.scrollWidth, cw: document.scrollingElement.clientWidth, path: location.pathname }));

export const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
export const step = async (name, fn) => {
    if (ONLY && !name.startsWith('0') && !ONLY.test(name)) return;
    current = name;
    const before = log.length;
    try { await fn(); } catch (e) { record(false, name, e.message.split('\n').slice(0, 5).join(' | ')); }
    saveState();
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
};
export const finish = async () => {
    await browser.close();
    const failed = results.filter((r) => !r.ok);
    console.log(`\n${results.length - failed.length}/${results.length} checks passed, ${failed.length} failed`);
    for (const f of failed) console.log(`  FAIL ${f.name} -> ${f.detail}`);
    process.exit(failed.length ? 1 : 0);
};
export const eq = (a, b, name, detail = '') => record(JSON.stringify(a) === JSON.stringify(b), name, `${detail} got=${JSON.stringify(a)} want=${JSON.stringify(b)}`);
