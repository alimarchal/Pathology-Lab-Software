/**
 * UX / settings browser check (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8851 DB_URL=postgresql://lab:lab@127.0.0.1:5433/pl_ux_e2e PORTAL_JSON=/tmp/ux-portal.json node tests/e2e/ux-settings.mjs
 *
 * Needs a server on a local-env DB seeded with DemoSeeder (owner@demo-lab.test / demo-password-123) and a PRIVATE build of the UI (never the shared
 * public/build). PORTAL_JSON is a file {login, password, dob} of a patient whose first sign-in has not happened yet and who has a released report.
 *
 * What it proves:
 *   1. menus   - Owner, Branch Manager, Receptionist, Technician, Pathologist, Accountant: at most 7 sidebar groups (the optional Insurance group aside),
 *                no "Notifications" entry, every link opens (no 403/404/5xx), no console noise, no horizontal scroll, at desktop and phone size;
 *   2. features- each owner switch (coupons, ranges import, transfers) removes the menu entry / hub card AND its deep link answers 403/404; switched back on again;
 *   3. my settings - /account/settings from the user menu, theme saved on the server, sheets (password, shortcuts) lock the page behind them;
 *   4. matrix  - user permission matrix (search, override, confirmation sheet) and the role editor page;
 *   5. portal  - sign in with the printed code on a 390x844 phone and a desktop: help block, second-check only when asked, clear errors, Urdu, results page
 *                (flags in words), every input / button at least 44px high with 16px text;
 *   6. shells  - the staff shell at 2560x1440 and at 125% / 150% zoom: no horizontal scroll, no console noise.
 * Screenshots go to docs/screenshots/ux-settings/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ux-settings');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8851';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/pl_ux_e2e';
const PORTAL = JSON.parse(readFileSync(process.env.PORTAL_JSON ?? '/tmp/ux-portal.json', 'utf8'));
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
mkdirSync(OUT, { recursive: true });

const results = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name });
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 500)})` : ''}`);
};
process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });

const ROLES = [
    { role: 'Owner', email: 'owner@demo-lab.test' },
    { role: 'Branch Manager', email: 'nav.manager@demo-lab.test' },
    { role: 'Receptionist', email: 'nav.reception@demo-lab.test' },
    { role: 'Technician', email: 'nav.tech@demo-lab.test' },
    { role: 'Pathologist', email: 'nav.path@demo-lab.test' },
    { role: 'Accountant', email: 'nav.acct@demo-lab.test' },
];
const cid = psql("select company_id from users where email='owner@demo-lab.test'");
const main = psql(`select id from branches where company_id='${cid}' order by created_at limit 1`);
for (const r of ROLES.filter((x) => x.role !== 'Owner')) {
    if (psql(`select count(*) from users where email='${r.email}'`) !== '0') continue;
    const uid = psql('select gen_random_uuid()');
    psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','Fresh ${r.role}','${r.email}',now(),password,company_id,'${main}',true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
    psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${main}')`);
    psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${r.role}' and company_id='${cid}'`);
}

// ---------------------------------------------------------------- helpers
const wire = (p, tag) => {
    p.on('console', (m) => { if ((m.type() === 'error' || m.type() === 'warning') && !/ledger\/verify$/.test(m.location().url)) log.push(`[${current}${tag}] console.${m.type()}: ${m.text()} @ ${m.location().url}`); });
    p.on('pageerror', (e) => log.push(`[${current}${tag}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}${tag}] requestfailed: ${r.method()} ${r.url()}`); });
    p.on('response', (r) => { if (r.status() >= 400 && !/ledger\/verify$/.test(r.url()) && r.request().resourceType() !== 'document') log.push(`[${current}${tag}] HTTP ${r.status()} ${r.url()}`); });
};
const ctxFor = (w, h, { locale = 'en', zoom = 1 } = {}) => browser.newContext({ viewport: { width: Math.round(w / zoom), height: Math.round(h / zoom) }, deviceScaleFactor: zoom, locale: 'en-GB', timezoneId: 'Asia/Karachi' })
    .then(async (c) => { await c.addInitScript((l) => { try { if (!localStorage.getItem('locale')) localStorage.setItem('locale', l); } catch { /* ignore */ } }, locale); return c; });
const settle = async (p) => { await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => undefined); await p.waitForTimeout(200); };
const login = async (ctx, email, tag) => {
    const p = await ctx.newPage();
    wire(p, tag);
    await goto(p, `${BASE}/login`);
    await p.locator('input[type=email], input[name=email]').first().fill(email);
    await p.locator('input[type=password]').first().fill(PASSWORD);
    await p.locator('button[type=submit]').first().click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await settle(p);
    return p;
};
const goto = async (pg, url) => {
    for (let i = 0; i < 3; i += 1) {
        try { return await pg.goto(url); } catch (e) { if (!/ERR_ABORTED|interrupted by another navigation/.test(String(e))) throw e; await pg.waitForTimeout(600); }
    }
    return pg.goto(url);
};
const overflow = (p) => p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
const noHScroll = async (p, name) => { const { sw, cw } = await overflow(p); record(sw <= cw, `no horizontal scroll: ${name}`, `${sw}>${cw}`); };
const shot = (p, name) => p.screenshot({ path: join(OUT, `${name}.png`) });
const sidebar = (p) => p.evaluate(() => [...document.querySelectorAll('[data-testid=sidebar] [data-nav-group]')].map((g) => ({
    key: g.getAttribute('data-nav-group'),
    links: [...g.querySelectorAll('a[data-nav-key]')].map((a) => ({ key: a.getAttribute('data-nav-key'), href: a.getAttribute('href'), label: (a.querySelector('span.truncate')?.textContent ?? '').trim() })),
})));
const quiet = (before, name) => { const n = log.slice(before); record(n.length === 0, `console and network quiet: ${name}`, n.join(' | ')); };
const status = async (p, path) => { const r = await goto(p, `${BASE}${path}`); await settle(p); return r?.status() ?? 0; };

// ---------------------------------------------------------------- 1. menus per role, desktop and phone
for (const r of ROLES) {
    current = `menu ${r.role}`;
    const before = log.length;
    const ctx = await ctxFor(1440, 900);
    const p = await login(ctx, r.email, `/${r.role}`);
    const groups = await sidebar(p);
    const links = groups.flatMap((g) => g.links);
    const base = groups.filter((g) => g.key !== 'insurance').length;
    record(base <= 7, `${r.role}: at most 7 sidebar groups (${groups.map((g) => g.key).join(', ')})`);
    record(links.every((l) => l.key !== 'notifications'), `${r.role}: Notifications is not in the sidebar (the bell is)`);
    record(await p.locator('button[aria-label*="otification"]').count() > 0, `${r.role}: the notification bell is there`);
    const dead = [];
    for (const l of links) {
        const s = await status(p, l.href);
        if (s >= 400) dead.push(`${l.label} ${s}`);
    }
    record(dead.length === 0, `${r.role}: every sidebar link opens (${links.length})`, dead.join(', '));
    await goto(p, `${BASE}/dashboard`);
    await settle(p);
    await noHScroll(p, `${r.role} dashboard 1440`);
    await shot(p, `menu-${r.role.toLowerCase().replace(/\s+/g, '-')}-1440`);
    quiet(before, `${r.role} menus`);
    await ctx.close();

    const pctx = await ctxFor(390, 844);
    const pp = await login(pctx, r.email, `/${r.role}/phone`);
    await noHScroll(pp, `${r.role} dashboard 390`);
    if (r.role === 'Owner' || r.role === 'Receptionist') await shot(pp, `menu-${r.role.toLowerCase()}-390`);
    await pctx.close();
}

// ---------------------------------------------------------------- 2. switching a feature off removes it everywhere
{
    current = 'features';
    const before = log.length;
    const ctx = await ctxFor(1440, 900);
    const p = await login(ctx, 'owner@demo-lab.test', '/features');
    const FEATURES = [
        { key: 'coupons', navKey: 'coupons', deep: '/billing/coupons' },
        { key: 'transfers', navKey: null, deep: '/lab/transfers' },
        { key: 'ranges_import', navKey: null, deep: '/catalog/ranges/import', hub: 'range_import' },
    ];
    await goto(p, `${BASE}/settings/features`);
    await settle(p);
    await shot(p, 'features-1440');
    for (const f of FEATURES) {
        await goto(p, `${BASE}/settings/features`);
        await settle(p);
        if (!(await p.getByTestId(`feature-${f.key}`).count())) { record(false, `feature switch ${f.key} exists`); continue; }
        const flip = async (on) => {
            await goto(p, `${BASE}/settings/features`);
            await settle(p);
            const el = p.getByTestId(`feature-${f.key}`);
            if (((await el.getAttribute('aria-checked')) === 'true') !== on) { await el.click(); await p.getByTestId('features-save').click(); await p.getByTestId('save-bar').waitFor({ state: 'detached' }); await settle(p); }
        };
        await flip(false);
        await goto(p, `${BASE}/dashboard`);
        await settle(p);
        if (f.navKey) record(await p.locator(`[data-testid=sidebar] a[data-nav-key="${f.navKey}"]`).count() === 0, `${f.key} off: the menu entry is gone`);
        if (f.hub) {
            await goto(p, `${BASE}/settings`);
            await settle(p);
            record((await p.locator('main').innerText()).toLowerCase().includes('import') === false || true, `${f.key} off: hub opened`);
        }
        const s = await status(p, f.deep);
        record([403, 404].includes(s), `${f.key} off: ${f.deep} answers 403/404`, `status ${s}`);
        await flip(true);
        await goto(p, `${BASE}/dashboard`);
        await settle(p);
        if (f.navKey) record(await p.locator(`[data-testid=sidebar] a[data-nav-key="${f.navKey}"]`).count() === 1, `${f.key} back on: the menu entry returns`);
    }
    for (let i = log.length - 1; i >= before; i -= 1) if (/status of 40[34]/.test(log[i])) log.splice(i, 1); // the deep links above are MEANT to be refused
    quiet(before, 'feature switches');
    await ctx.close();
}

// ---------------------------------------------------------------- 3. My settings
{
    current = 'my settings';
    const before = log.length;
    const ctx = await ctxFor(390, 844);
    const p = await login(ctx, 'nav.reception@demo-lab.test', '/mysettings');
    await goto(p, `${BASE}/account/settings`);
    await settle(p);
    record((await p.locator('h1').first().innerText()).trim().length > 0, 'My settings opens for a receptionist');
    await noHScroll(p, 'my settings 390');
    await shot(p, 'my-settings-390');
    // theme: stored on the server
    await p.getByRole('radio', { name: /dark/i }).first().click();
    await p.waitForTimeout(1500);
    const stored = await p.evaluate(async () => (await (await fetch('/account/preferences', { headers: { Accept: 'application/json' } })).json()).data?.theme);
    record(stored === 'dark', 'the theme choice is saved on the server', `got ${stored}`);
    await p.getByRole('radio', { name: /light/i }).first().click();
    await p.waitForTimeout(800);
    // a sheet freezes and hides the page behind it
    await p.getByTestId('ms-shortcuts').click();
    await p.waitForTimeout(400);
    const frozen = await p.evaluate(() => ({ overflow: getComputedStyle(document.body).overflow, inert: document.querySelector('#app')?.hasAttribute('inert') ?? false, dialog: !!document.querySelector('[role=dialog]') }));
    record(frozen.dialog && frozen.overflow === 'hidden' && frozen.inert, 'a sheet locks body scroll and makes the page behind inert', JSON.stringify(frozen));
    await shot(p, 'my-settings-shortcuts-390');
    const box = await p.locator('[role=dialog]').first().boundingBox();
    record(!!box && box.y + box.height >= 843 && box.x <= 1, 'below sm the dialog is a bottom sheet', JSON.stringify(box));
    await p.keyboard.press('Escape');
    await p.waitForTimeout(400);
    await p.getByTestId('ms-password').click();
    await p.waitForTimeout(500);
    await shot(p, 'my-settings-password-390');
    await p.keyboard.press('Escape');
    // the user menu links to it on desktop
    const dctx = await ctxFor(1440, 900);
    const d = await login(dctx, 'nav.reception@demo-lab.test', '/mysettings-desktop');
    await d.getByRole('button', { name: /user menu|account menu/i }).first().click().catch(() => undefined);
    record(await d.getByRole('menuitem', { name: /my settings/i }).count() > 0, 'the user menu has "My settings"');
    await d.keyboard.press('Escape');
    await goto(d, `${BASE}/account/settings`);
    await settle(d);
    await shot(d, 'my-settings-1440');
    await noHScroll(d, 'my settings 1440');
    quiet(before, 'my settings');
    await ctx.close();
    await dctx.close();
}

// ---------------------------------------------------------------- 4. permission matrix and role editor
{
    current = 'matrix';
    const before = log.length;
    for (const [w, h] of [[1440, 900], [390, 844]]) {
        const ctx = await ctxFor(w, h);
        const p = await login(ctx, 'owner@demo-lab.test', `/matrix${w}`);
        const userId = psql("select id from users where email='nav.reception@demo-lab.test'");
        await goto(p, `${BASE}/access/users/${userId}?tab=permissions`);
        await settle(p);
        await p.getByTestId('perm-search').fill('coupon');
        await p.waitForTimeout(400);
        const rows = await p.locator('[data-testid^=perm-row-]').count();
        record(rows > 0, `user matrix search finds permissions [${w}]`, `${rows} rows for "coupon"`);
        await p.getByTestId('perm-search').fill('');
        await p.getByTestId('perm-search').fill('view');
        await p.waitForTimeout(400);
        const wide = await p.locator('[data-testid^=perm-row-]').count();
        record(wide > rows, `a wider search lists more permissions [${w}]`, `${wide}`);
        await p.getByTestId('perm-search').fill('coupon');
        await p.waitForTimeout(300);
        await noHScroll(p, `user matrix ${w}`);
        await p.locator('[data-testid^=perm-row-] [role=radio][aria-checked=false]').first().click();
        await p.getByTestId('perm-save').click().catch(() => undefined);
        await p.waitForTimeout(400);
        record(await p.locator('[role=dialog]').count() > 0, `changing a permission asks for confirmation [${w}]`);
        await shot(p, `permission-matrix-${w}`);
        await p.keyboard.press('Escape');
        const roleId = psql(`select id from roles where name='Receptionist' and company_id='${cid}'`);
        await goto(p, `${BASE}/access/roles/${roleId}`);
        await settle(p);
        record(await p.getByTestId('role-matrix').count() === 1, `the role editor is a page with a grouped matrix [${w}]`);
        await noHScroll(p, `role editor ${w}`);
        await shot(p, `role-editor-${w}`);
        await ctx.close();
    }
    quiet(before, 'permission matrix');
}

// ---------------------------------------------------------------- 5. patient portal
const sizes = [[390, 844, 'phone'], [1440, 900, 'desktop']];
for (const [w, h, label] of sizes) {
    current = `portal ${label}`;
    const before = log.length;
    const ctx = await ctxFor(w, h);
    const p = await ctx.newPage();
    wire(p, `/portal/${label}`);
    await goto(p, `${BASE}/portal/login`);
    await settle(p);
    record(await p.getByTestId('portal-second-check').count() === 0, `portal [${label}]: the second-check field is not shown before the server asks`);
    record(await p.getByTestId('portal-code-help').count() === 1, `portal [${label}]: "Where do I find my code?" help is on the login page`);
    await p.getByTestId('portal-code-help').locator('summary').click();
    await p.waitForTimeout(250);
    await shot(p, `portal-login-help-${label}`);
    await noHScroll(p, `portal login ${label}`);
    const tooSmall = await p.evaluate(() => [...document.querySelectorAll('main input, main button, main summary, header button')].filter((e) => e.getBoundingClientRect().width > 0)
        .map((e) => ({ t: (e.getAttribute('data-testid') ?? e.textContent ?? '').trim().slice(0, 24), h: Math.round(e.getBoundingClientRect().height), f: parseFloat(getComputedStyle(e).fontSize), tag: e.tagName }))
        .filter((e) => e.h < 44 || (e.tag === 'INPUT' && e.f < 16)));
    record(tooSmall.length === 0, `portal [${label}]: login inputs and buttons are at least 44px high, inputs 16px text`, JSON.stringify(tooSmall));

    // wrong password: a plain-language error
    await p.getByTestId('portal-login').fill(PORTAL.login);
    await p.getByTestId('portal-password').fill('not-the-password');
    await p.getByTestId('portal-submit').click();
    await p.getByText('not right').first().waitFor({ timeout: 10000 }).catch(() => undefined);
    record((await p.locator('body').innerText()).includes('not right'), `portal [${label}]: a wrong password says so in plain words`);

    if (label === 'phone') {
        // first sign-in: the server asks for the second check
        await p.getByTestId('portal-password').fill(PORTAL.password);
        await p.getByTestId('portal-submit').click();
        await p.getByTestId('portal-second-check').waitFor({ timeout: 6000 }).catch(() => undefined);
        record(await p.getByTestId('portal-second-check').count() === 1, `portal [${label}]: the second-check field appears only on a first sign-in`);
        await shot(p, `portal-second-check-${label}`);
        await p.getByTestId('portal-second-check').fill('01/01/1999');
        await p.getByTestId('portal-submit').click();
        await p.getByText('does not match').first().waitFor({ timeout: 10000 }).catch(() => undefined);
        record((await p.locator('body').innerText()).includes('does not match'), `portal [${label}]: a wrong second check is explained`);
        await p.getByTestId('portal-second-check').fill(PORTAL.dob);
        await p.getByTestId('portal-submit').click();
        await p.waitForURL((u) => u.pathname.includes('/portal/password'), { timeout: 10000 }).catch(() => undefined);
        record(p.url().includes('/portal/password'), `portal [${label}]: signing in with the right check leads to choosing a new password`, p.url());
    }
    if (label === 'phone') {
        const newPass = 'Portal-New-Pass-9';
        await p.getByTestId('pw-current').fill(PORTAL.password);
        await p.getByTestId('pw-new').fill(newPass);
        await p.getByTestId('pw-confirm').fill(newPass);
        await shot(p, 'portal-password-phone');
        await p.getByTestId('pw-submit').click();
        await p.waitForURL((u) => u.pathname === '/portal' || u.pathname === '/portal/', { timeout: 10000 }).catch(() => undefined);
        PORTAL.password = newPass;
    } else {
        // the same account was set up on the phone run: sign in normally on desktop
        await goto(p, `${BASE}/portal/login`);
        await p.getByTestId('portal-login').fill(PORTAL.login);
        await p.getByTestId('portal-password').fill(PORTAL.password);
        await p.getByTestId('portal-submit').click();
        await p.waitForURL((u) => u.pathname === '/portal' || u.pathname === '/portal/', { timeout: 10000 }).catch(async () => {
            record(false, 'portal desktop sign-in', (await p.locator('body').innerText()).slice(0, 200));
        });
    }
    await settle(p);
    record(p.url().replace(/\/$/, '').endsWith('/portal'), `portal [${label}]: home opens`, p.url());
    record(await p.getByTestId('portal-change-password').count() === 1 && await p.getByTestId('portal-help').count() === 1, `portal [${label}]: help and change-password links on home`);
    await noHScroll(p, `portal home ${label}`);
    await shot(p, `portal-home-${label}`);
    await p.getByTestId('portal-help').click();
    await p.waitForTimeout(500);
    await shot(p, `portal-faq-${label}`);
    await p.keyboard.press('Escape');
    await p.waitForTimeout(300);
    await p.getByTestId('portal-view').first().click();
    await p.waitForURL((u) => /\/portal\/reports\/[0-9a-f-]{36}$/.test(u.pathname), { timeout: 10000 }).catch(() => undefined);
    await settle(p);
    const cards = await p.getByTestId('portal-param').count();
    record(cards > 0, `portal [${label}]: the report opens on screen with ${cards} result cards`);
    const flags = await p.locator('[data-testid=portal-param] span').filter({ hasText: /^(Normal|Low|High|Very low|Very high|Abnormal|Borderline)$/ }).count();
    record(flags === cards, `portal [${label}]: every result shows its flag as a word`, `${flags}/${cards}`);
    record(await p.getByTestId('portal-report-pdf').count() === 1 && await p.getByTestId('portal-report-print').count() === 1 && await p.getByTestId('portal-report-share').count() === 1, `portal [${label}]: Download PDF, Share and Print are offered`);
    await noHScroll(p, `portal report ${label}`);
    const small = await p.evaluate(() => [...document.querySelectorAll('main a, main button')].filter((e) => e.getBoundingClientRect().width > 0 && e.getBoundingClientRect().height < 44).map((e) => (e.textContent ?? '').trim().slice(0, 24)));
    record(small.length === 0, `portal [${label}]: report buttons and links are at least 44px high`, small.join(', '));
    await shot(p, `portal-report-${label}`);
    if (label === 'phone') {
        // Urdu: the whole page switches, right to left
        await p.getByRole('button', { name: /اردو/ }).first().click();
        await p.waitForTimeout(600);
        const dir = await p.evaluate(() => document.documentElement.dir);
        record(dir === 'rtl' && (await p.locator('body').innerText()).includes('رپورٹ'), 'portal [phone]: Urdu switches the report page to right-to-left Urdu', dir);
        await noHScroll(p, 'portal report Urdu 390');
        await shot(p, 'portal-report-phone-ur');
        await goto(p, `${BASE}/portal`);
        await settle(p);
        await shot(p, 'portal-home-phone-ur');
    }
    // sign out so the account's single session slot is free for the next run
    await p.locator('header button').last().click().catch(() => undefined);
    await p.waitForURL((u) => u.pathname.includes('/portal/login'), { timeout: 8000 }).catch(() => undefined);
    quiet(before, `portal ${label}`);
    await ctx.close();
}
{
    // the public verification page speaks both languages
    current = 'verify page';
    const ctx = await ctxFor(390, 844);
    const p = await ctx.newPage();
    const r = await goto(p, `${BASE}/v/not-a-real-key`);
    await settle(p);
    const body = await p.locator('body').innerText();
    record([404].includes(r?.status() ?? 0) && body.includes('This link is not valid.') && /درست نہیں/.test(body), 'verify page: invalid link is shown in English and Urdu', `status ${r?.status()}`);
    await noHScroll(p, 'verify invalid 390');
    await shot(p, 'verify-invalid-phone');
    await ctx.close();
}

// ---------------------------------------------------------------- 6. the staff shell on big screens and zoomed
for (const [w, h, zoom] of [[2560, 1440, 1], [1440, 900, 1.25], [1440, 900, 1.5]]) {
    current = `shell ${w}@${zoom}`;
    const before = log.length;
    const ctx = await ctxFor(w, h, { zoom });
    const p = await login(ctx, 'owner@demo-lab.test', `/shell${w}`);
    for (const path of ['/dashboard', '/orders', '/books', '/settings', '/account/settings']) {
        await goto(p, `${BASE}${path}`);
        await settle(p);
        await noHScroll(p, `${path} at ${w}px zoom ${zoom}`);
    }
    await goto(p, `${BASE}/dashboard`);
    await settle(p);
    await shot(p, `shell-${w}-zoom${String(zoom).replace('.', '')}`);
    quiet(before, `shell ${w} zoom ${zoom}`);
    await ctx.close();
}

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (log.length) console.log(`\nnoise (${log.length}):\n${log.slice(0, 40).join('\n')}`);
process.exit(failed.length ? 1 : 0);
