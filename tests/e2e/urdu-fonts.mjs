/**
 * Urdu fonts check (Playwright, plain node script): self-hosted Google Urdu fonts, per-font line spacing, Settings > Urdu font.
 *
 *   BASE_URL=http://127.0.0.1:8941 DB_URL=postgresql://lab:lab@127.0.0.1:5432/urdufont_e2e node tests/e2e/urdu-fonts.mjs
 *
 * Needs a server on a local-env DB seeded with DemoSeeder and a UI build (use a private build copy, never the shared public/build).
 * Checks, for EVERY font choice (the company font is switched through the real Settings endpoint):
 *   - key Urdu screens (dashboard, new order, patient page, result sheet, accounting, appointments, Settings > Urdu font) at 1280x720: screenshot in
 *     docs/screenshots/urdu-fonts/<font>/, no horizontal scroll, console clean, the chosen font file is the one that was downloaded, only that font;
 *   - Urdu text boxes: no vertical overflow inside overflow-hidden parents (clip candidates), line box taller than the font size x 1.4;
 *   - offline: every request that is not to the app host is aborted and counted (must be 0); fonts still load;
 *   - lazy loading: in English no Urdu font file is requested; switching to Urdu requests exactly the chosen font (regular + bold);
 *   - desktop sizes 1280x720..2560x1440 and 125/150% zoom without horizontal scroll (default font, Settings + dashboard + order);
 *   - axe WCAG 2.1 AA (default font, key screens, Urdu);
 *   - per-user override and permission: a receptionist cannot change the company font (403) but can pick their own; reset works.
 * Exit code 1 when anything fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'urdu-fonts');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8941';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5432/urdufont_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const FONTS = ['nastaliq', 'gulzar', 'naskh', 'notosans', 'amiri', 'lateef', 'scheherazade', 'harmattan', 'vazirmatn'];
const ONLY_FONTS = (process.env.FONTS ?? '').split(',').filter(Boolean);
const DESKTOPS = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
const ZOOMS = [1, 1.25, 1.5];
const OWNER = ['owner@demo-lab.test', 'demo-password-123'];
const RECEPTION = ['reception-uf@demo-lab.test', 'demo-password-123'];
mkdirSync(OUT, { recursive: true });

const results = [];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 400)})` : ''}`);
};

process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const external = [];
const fontRequests = [];
const newContext = async ({ w = 1280, h = 720, zoom = 1, locale = 'ur', storageState } = {}) => {
    const ctx = await browser.newContext({ viewport: { width: Math.round(w / zoom), height: Math.round(h / zoom) }, deviceScaleFactor: zoom, locale: 'en-GB', timezoneId: 'Asia/Karachi', storageState });
    await ctx.addInitScript((l) => { try { localStorage.setItem('locale', l); localStorage.setItem('theme', 'light'); } catch { /* ignore */ } }, locale);
    // fully offline: nothing but the app host may be contacted
    await ctx.route((url) => new URL(url).origin !== new URL(BASE).origin && !/^(data|blob):/.test(url.protocol), (route) => { external.push(route.request().url()); return route.abort(); });
    return ctx;
};
const wire = (p) => {
    p.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`); });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.url()} ${r.failure()?.errorText}`); });
    p.on('response', (r) => { if (r.status() >= 400) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });
    p.on('request', (r) => { if (r.url().includes('/fonts/urdu/')) fontRequests.push(r.url().replace(BASE, '')); });
};

const login = async (ctx, [email, password]) => {
    const p = await ctx.newPage();
    wire(p);
    await p.goto(`${BASE}/login`);
    // by type, not by label: the page may be in Urdu
    await p.locator('input[type=email], input[name=email]').first().fill(email);
    await p.locator('input[type=password]').fill(password);
    await p.locator('form button[type=submit]').click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.waitForLoadState('networkidle');
    return p;
};
const call = async (p, method, url, body) => {
    const xsrf = decodeURIComponent((await p.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const r = await p.context().request.fetch(`${BASE}${url}`, { method, failOnStatusCode: false, maxRedirects: 0, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, ...(body ? { data: body } : {}) });
    let json = null;
    try { json = await r.json(); } catch { /* not json */ }
    return { status: r.status(), json };
};

// ---------------------------------------------------------------- data: a receptionist, Urdu patients, orders
const cid = psql(`select id from companies where slug='demo-lab'`);
if (psql(`select count(*) from users where email='${RECEPTION[0]}'`) === '0') {
    const bid = psql(`select id from branches where company_id='${cid}' limit 1`);
    const uid = psql('select gen_random_uuid()');
    psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','Front Desk','${RECEPTION[0]}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='${OWNER[0]}'`);
    psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
    psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='Receptionist' and company_id='${cid}'`);
}
let ownerCtx = await newContext({ locale: 'en' });
let page = await login(ownerCtx, OWNER);
const state = await ownerCtx.storageState();
const ids = { cbc: psql(`select id from tests where code='CBC' and company_id='${cid}' limit 1`), lft: psql(`select id from tests where code='LFT' and company_id='${cid}' limit 1`) };
const names = ['عائشہ خان', 'محمد علی ٹھاکر', 'ڈاکٹر ثناء اقبال', 'بلال احمد'];
const patientIds = [];
for (const [i, name] of names.entries()) {
    const r = await call(page, 'POST', '/lab/patients', { name, sex: i % 2 ? 'male' : 'female', dob: `19${70 + i}-0${i + 1}-1${i}`, phone: `0300 77${String(i).padStart(5, '0')}`, address: 'گلی نمبر ۵، اسلام آباد' });
    if (r.json?.data?.id) patientIds.push(r.json.data.id);
}
let orderId = null;
if (patientIds[0]) {
    await call(page, 'POST', '/lab/shifts/open', { opening_cash: '1000' });
    const o = await call(page, 'POST', '/lab/orders', { patient_id: patientIds[0], items: [{ type: 'test', id: ids.cbc }, { type: 'test', id: ids.lft }] });
    orderId = o.json?.data?.id ?? o.json?.data?.order?.id ?? o.json?.id ?? null;
    if (!orderId) console.log(`order refused: ${o.status} ${JSON.stringify(o.json).slice(0, 300)}`);
}
record(patientIds.length === names.length && !!orderId, 'seed: Urdu patients and an order', `patients=${patientIds.length} order=${orderId} ${JSON.stringify(results.length)}`);
await ownerCtx.close();

const SCREENS = [
    ['dashboard', '/dashboard'],
    ['new-order', '/orders/create'],
    ['patient', patientIds[0] ? `/lab/patients/${patientIds[0]}` : '/lab/patients'],
    ['result-sheet', orderId ? `/lab/orders/${orderId}/results` : '/lab/results'],
    ['accounting', '/books'],
    ['appointments', '/appointments'],
    ['settings-hub', '/settings'],
    ['settings-urdu-font', '/settings/urdu-font'],
];

const setCompanyFont = async (font) => {
    const ctx = await newContext({ locale: 'en', storageState: state });
    const p = await ctx.newPage();
    wire(p);
    await p.goto(`${BASE}/robots.txt`);
    const r = await call(p, 'PUT', '/settings/urdu-font', { font, user_override: true });
    await ctx.close();
    return r;
};

/** Urdu text must have room: every element with Urdu text has a line box taller than 1.4 x its font size; clip candidates inside overflow:hidden parents are listed. */
const typography = (p) => p.evaluate(() => {
    const ur = /[\u0600-\u06FF]/;
    const tight = [];
    const clipped = [];
    const seen = new Set();
    for (const el of document.querySelectorAll('body *')) {
        if (el.closest('script,style,svg,[hidden],.sr-only') || !el.offsetParent || (el.offsetWidth <= 1 && el.offsetHeight <= 1) /* for screen readers only */) continue;
        const own = [...el.childNodes].filter((n) => n.nodeType === 3 && ur.test(n.textContent)).length > 0;
        if (!own) continue;
        const cs = getComputedStyle(el);
        const fs = parseFloat(cs.fontSize);
        const lh = cs.lineHeight === 'normal' ? fs * 1.4 : parseFloat(cs.lineHeight);
        const key = `${el.tagName}.${(el.className + '').slice(0, 30)}`;
        if (lh < fs * 1.4 && !seen.has(`t${key}`)) { seen.add(`t${key}`); tight.push(`${key} lh=${(lh / fs).toFixed(2)}`); }
        // clip candidate: an overflow-hidden ancestor (or itself) whose box is shorter than the text's line box
        for (let a = el, d = 0; a && a !== document.body && d < 4; a = a.parentElement, d++) {
            const s = getComputedStyle(a);
            if ((s.overflowY === 'hidden' || s.overflow === 'hidden') && a.scrollHeight > a.clientHeight + 1 && a.clientHeight > 0 && !seen.has(`c${key}`)) { seen.add(`c${key}`); clipped.push(`${key} in ${a.tagName}.${(a.className + '').slice(0, 30)} ${a.scrollHeight}>${a.clientHeight}`); break; }
        }
    }
    return { tight, clipped };
});

const noOverflow = async (p) => p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));

// ---------------------------------------------------------------- per font
const PHASES = new Set((process.env.PHASES ?? 'fonts,lazy,axe,sizes,override').split(','));
const fonts = ONLY_FONTS.length ? ONLY_FONTS : FONTS;
for (const font of PHASES.has('fonts') ? fonts : []) {
    mkdirSync(join(OUT, font), { recursive: true });
    const set = await setCompanyFont(font);
    record(set.status === 200, `[${font}] company font saved through Settings endpoint`, set.status);

    const ctx = await newContext({ locale: 'ur', storageState: state });
    const p = await ctx.newPage();
    wire(p);
    fontRequests.length = 0;
    external.length = 0;
    for (const [name, path] of SCREENS) {
        current = `${font}/${name}`;
        const before = log.length;
        await p.goto(`${BASE}${path}`);
        await p.waitForLoadState('networkidle');
        await p.evaluate(() => document.fonts.ready);
        await p.waitForTimeout(350);
        const html = await p.evaluate(() => ({ lang: document.documentElement.lang, dir: document.documentElement.dir, font: document.documentElement.dataset.urduFont }));
        const { sw, cw } = await noOverflow(p);
        const loaded = await p.evaluate((f) => document.fonts.check(`16px 'UrduUI-${f}'`, 'ا'), font);
        const t = await typography(p);
        await p.screenshot({ path: join(OUT, font, `${name}.png`), fullPage: false });
        record(html.lang === 'ur' && html.dir === 'rtl' && html.font === font, `[${font}] ${name}: Urdu RTL, data-urdu-font`, JSON.stringify(html));
        record(sw <= cw, `[${font}] ${name}: no horizontal scroll`, `${sw}>${cw}`);
        record(loaded, `[${font}] ${name}: font UrduUI-${font} loaded`);
        record(t.tight.length === 0, `[${font}] ${name}: Urdu line height >= 1.4`, t.tight.slice(0, 4).join('; '));
        record(t.clipped.length === 0, `[${font}] ${name}: no clip candidates`, t.clipped.slice(0, 4).join('; '));
        const noise = log.slice(before);
        record(noise.length === 0, `[${font}] ${name}: console/network clean`, noise.slice(0, 3).join(' | '));
    }
    const mine = new Set(fontRequests.map((u) => u.split('/')[3]));
    record(mine.size === 1 && mine.has(font), `[${font}] only this font was downloaded`, [...mine].join(','));
    record(fontRequests.filter((u) => u.endsWith('.woff2')).length >= 1, `[${font}] woff2 served from the app (no CDN)`, fontRequests.slice(0, 3).join(','));
    record(external.length === 0, `[${font}] offline: no external request`, external.slice(0, 3).join(','));
    await ctx.close();
}

// ---------------------------------------------------------------- lazy loading: English requests no Urdu font; Urdu requests only the chosen one
if (PHASES.has('lazy')) {
    await setCompanyFont('nastaliq');
    const ctx = await newContext({ locale: 'en', storageState: state });
    const p = await ctx.newPage();
    wire(p);
    current = 'lazy';
    fontRequests.length = 0;
    await p.goto(`${BASE}/dashboard`);
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(400);
    record(fontRequests.length === 0, 'lazy: English UI requests no Urdu font file', fontRequests.join(','));
    await ctx.addInitScript(() => localStorage.setItem('locale', 'ur')); // the context's own script writes 'en' on every load, so a plain setItem is lost on reload
    await p.reload();
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(500);
    const got = [...new Set(fontRequests)].sort();
    record(got.length === 2 && got.every((u) => u.startsWith('/fonts/urdu/nastaliq/')), 'lazy: Urdu requests only the chosen font (regular + bold)', got.join(','));
    // lab font switched off: the device's own font, nothing downloaded
    const off = await call(p, 'PUT', '/settings/urdu-font', { font: 'nastaliq', enabled: false });
    fontRequests.length = 0;
    await p.reload();
    await p.waitForLoadState('networkidle');
    await p.waitForTimeout(500);
    record(off.status === 200 && fontRequests.length === 0 && (await p.evaluate(() => document.documentElement.dataset.urduFont)) === 'system', 'switched off: the device font is used and no Urdu font is requested', fontRequests.join(','));
    await call(p, 'PUT', '/settings/urdu-font', { font: 'nastaliq', enabled: true });
    // network off: the font is already cached by the browser and a new font file is still reachable on the same host only
    await ctx.close();
}

// ---------------------------------------------------------------- axe + sizes + zoom (default font)
if (PHASES.has('axe') || PHASES.has('sizes')) {
    await setCompanyFont('nastaliq');
    const ctx = await newContext({ locale: 'ur', storageState: state });
    const p = await ctx.newPage();
    wire(p);
    for (const [name, path] of PHASES.has('axe') ? SCREENS : []) {
        current = `axe/${name}`;
        await p.goto(`${BASE}${path}`);
        await p.waitForLoadState('networkidle');
        await p.waitForTimeout(300);
        const res = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
        record(v.length === 0, `axe AA (Urdu, nastaliq) ${name}`, v.join(' ; '));
    }
    await ctx.close();

    for (const zoom of PHASES.has('sizes') ? ZOOMS : []) {
        for (const [w, h] of DESKTOPS) {
            const c = await newContext({ w, h, zoom, locale: 'ur', storageState: state });
            const q = await c.newPage();
            wire(q);
            for (const [name, path] of SCREENS.filter(([n]) => ['dashboard', 'new-order', 'settings-urdu-font', 'result-sheet'].includes(n))) {
                current = `size/${w}x${h}@${zoom}/${name}`;
                const before = log.length;
                await q.goto(`${BASE}${path}`);
                await q.waitForLoadState('networkidle');
                const { sw, cw } = await noOverflow(q);
                record(sw <= cw && log.length === before, `no horizontal scroll / console clean ${w}x${h} @${Math.round(zoom * 100)}% ${name}`, `${sw}>${cw} ${log.slice(before, before + 1).join('')}`);
            }
            await c.close();
        }
    }
}

// ---------------------------------------------------------------- per-user override and permission gating
if (PHASES.has('override')) {
    await setCompanyFont('nastaliq');
    const ctx = await newContext({ locale: 'ur' });
    const p = await login(ctx, RECEPTION);
    current = 'override';
    const company = await call(p, 'PUT', '/settings/urdu-font', { font: 'amiri' });
    record(company.status === 403, 'receptionist cannot change the company font (403)', company.status);
    const mine = await call(p, 'PUT', '/settings/urdu-font/me', { font: 'amiri' });
    record(mine.status === 200, 'receptionist can pick their own font', mine.status);
    await p.goto(`${BASE}/dashboard`);
    await p.waitForLoadState('networkidle');
    const f = await p.evaluate(() => document.documentElement.dataset.urduFont);
    record(f === 'amiri', 'personal override applies to the receptionist screens', f);
    await p.goto(`${BASE}/settings/urdu-font`);
    await p.waitForLoadState('networkidle');
    record((await p.getByTestId('urdu-font-list').count()) === 0, 'receptionist does not see the company font list');
    await p.screenshot({ path: join(OUT, 'settings-receptionist.png') });
    const bad = await call(p, 'PUT', '/settings/urdu-font/me', { font: 'comic-sans' });
    record(bad.status === 422, 'unknown font id is rejected (422)', bad.status);
    const reset = await call(p, 'PUT', '/settings/urdu-font/me', { font: null });
    await p.goto(`${BASE}/dashboard`);
    const f2 = await p.evaluate(() => document.documentElement.dataset.urduFont);
    record(reset.status === 200 && f2 === 'nastaliq', 'reset returns to the company font', `${reset.status} ${f2}`);
    // company switches personal choice off
    const o = await newContext({ locale: 'en', storageState: state });
    const op = await o.newPage();
    await op.goto(`${BASE}/robots.txt`);
    await call(op, 'PUT', '/settings/urdu-font', { font: 'nastaliq', user_override: false });
    const blocked = await call(p, 'PUT', '/settings/urdu-font/me', { font: 'amiri' });
    record(blocked.status === 409, 'personal choice refused while the lab allows one font only (409)', blocked.status);
    await call(op, 'PUT', '/settings/urdu-font', { font: 'nastaliq', user_override: true });
    const audits = psql(`select count(*) from audit_logs where new_values->>'action' like 'urdu_font.%'`);
    record(Number(audits) >= 2, 'company and personal changes are audited', audits);
    await o.close();
    await ctx.close();
}

await browser.close();
console.log(`\n${results.filter((r) => r.ok).length} passed, ${problems.length} failed`);
if (problems.length) {
    console.log(problems.map((x) => ` - ${x}`).join('\n'));
    process.exit(1);
}
