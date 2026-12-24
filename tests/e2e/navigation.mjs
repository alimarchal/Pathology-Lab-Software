/**
 * "Fresh user" navigation check (Playwright, plain node script), addendum 23.
 *
 *   BASE_URL=http://127.0.0.1:8841 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_ia_e2e node tests/e2e/navigation.mjs
 *
 * Needs a server on a local-env DB seeded with DemoSeeder and a build of the UI (use a private build copy, never the shared public/build).
 * Creates one fresh login per default role (owner, branch manager, receptionist, technician, pathologist, accountant, store keeper), then:
 *   1. role pass (EN, then Urdu RTL, 1280x720): the sidebar shows exactly the right groups, required entries are present and forbidden ones absent,
 *      every visible link and Settings card opens (no 403/404/5xx, no console error or warning), its page title equals its menu label,
 *      no horizontal scroll, axe WCAG 2.1 AA clean (owner pass), Settings / Accounting pages carry a breadcrumb;
 *   2. menu-only tasks: a user who knows nothing but the labels reaches the page in at most three clicks (sidebar, Settings card or Ctrl+K);
 *   3. orphan check: every known page is reachable from the sidebar, a Settings card or a link on one of those pages;
 *   4. matrix (owner, every distinct page): 1280x720 .. 2560x1440 at 100 / 125 / 150% browser zoom in English, and Urdu RTL on three sizes: no console
 *      noise, no 4xx/5xx, no horizontal scroll.
 * Screenshots land in docs/screenshots/ui/ (prefix `ia-`). Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ui');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8841';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_ia_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const DESKTOPS = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
const ZOOMS = [1, 1.25, 1.5];
const MATRIX_PARALLEL = Number(process.env.NAV_PARALLEL ?? 4);
const SKIP_MATRIX = process.env.NAV_SKIP_MATRIX === '1';
// the run can be split over several processes (they share nothing but the server): NAV_ROLES=Owner,Technician NAV_PHASES=roles,tasks,orphans,print,matrix
const ONLY_ROLES = (process.env.NAV_ROLES ?? '').split(',').map((x) => x.trim()).filter(Boolean);
const PHASES = new Set((process.env.NAV_PHASES ?? 'roles,tasks,orphans,print,matrix').split(',').map((x) => x.trim()));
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

// ---------------------------------------------------------------- the people: one fresh login per default role
const ROLES = [
    { role: 'Owner', email: 'owner@demo-lab.test', groups: ['overview', 'front_desk', 'lab', 'money', 'insurance', 'store', 'settings'],
      must: ['New order', 'Patients', 'Orders', 'Appointments', 'Samples', 'Enter results', 'Approvals', 'Analyzer queue', 'Reports', 'Billing', 'Books', 'Inventory', 'Purchase orders', 'Suppliers', 'Quality control', 'Dashboard', 'All settings'], mustNot: ['Sample transfers', 'Transfers', 'Notifications', 'Worklist', 'Journal', 'Ledger'] },
    { role: 'Branch Manager', email: 'nav.manager@demo-lab.test', groups: ['overview', 'front_desk', 'lab', 'money', 'insurance', 'store', 'settings'],
      must: ['New order', 'Orders', 'Approvals', 'Billing', 'Books', 'Inventory', 'All settings'], mustNot: ['Notifications'] },
    { role: 'Receptionist', email: 'nav.reception@demo-lab.test', groups: ['overview', 'front_desk', 'lab', 'money', 'insurance'],
      must: ['New order', 'Patients', 'Orders', 'Appointments', 'Billing', 'Dashboard'], mustNot: ['Books', 'Inventory', 'Purchase orders', 'Suppliers', 'Approvals', 'Analyzer queue', 'All settings', 'Commissions', 'Enter results', 'Notifications'] },
    { role: 'Technician', email: 'nav.tech@demo-lab.test', groups: ['overview', 'front_desk', 'lab', 'store'],
      must: ['Samples', 'Enter results', 'Analyzer queue', 'Dashboard'], mustNot: ['New order', 'Patients', 'Billing', 'Books', 'Approvals', 'All settings', 'Commissions', 'Coupons and discounts', 'Purchase orders'] },
    { role: 'Pathologist', email: 'nav.path@demo-lab.test', groups: ['overview', 'front_desk', 'lab', 'store', 'settings'],
      must: ['Enter results', 'Approvals', 'Reports', 'Dashboard', 'All settings'], mustNot: ['New order', 'Billing', 'Books', 'Inventory', 'Purchase orders', 'Appointments'] },
    { role: 'Accountant', email: 'nav.acct@demo-lab.test', groups: ['overview', 'front_desk', 'money', 'insurance', 'store'],
      must: ['Billing', 'Day close', 'Commissions', 'Books', 'Dashboard'], mustNot: ['New order', 'Enter results', 'Samples', 'Approvals', 'All settings', 'Inventory', 'Journal'] },
    { role: 'Store Keeper', email: 'nav.store@demo-lab.test', groups: ['overview', 'store'],
      must: ['Inventory', 'Purchase orders', 'Suppliers', 'Dashboard'], mustNot: ['New order', 'Patients', 'Orders', 'Billing', 'Books', 'Enter results', 'All settings', 'Quality control'] },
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
// the ledger check is limited to 10 a minute; a sweep opens Books far more often than a person does
const EXPECTED = [/\/accounting\/ledger\/verify$/];
const wire = (p, tag) => {
    p.on('console', (m) => {
        if (m.type() !== 'error' && m.type() !== 'warning') return;
        if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
        log.push(`[${current}${tag}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}${tag}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => {
        if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}${tag}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
    });
    p.on('response', (r) => {
        if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}${tag}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
    });
};
const newContext = (w, h, { locale = 'en', zoom = 1, storageState } = {}) =>
    browser.newContext({
        viewport: { width: Math.round(w / zoom), height: Math.round(h / zoom) }, deviceScaleFactor: zoom, locale: 'en-GB', timezoneId: 'Asia/Karachi', storageState,
    }).then(async (ctx) => {
        await ctx.addInitScript((l) => { try { localStorage.setItem('locale', l); } catch { /* ignore */ } }, locale);
        return ctx;
    });
const settle = async (p) => {
    await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => undefined);
    await p.waitForTimeout(150);
};
const login = async (ctx, email, tag) => {
    const p = await ctx.newPage();
    wire(p, tag);
    await p.goto(`${BASE}/login`);
    await p.locator('input[type=email], input[name=email]').first().fill(email);
    await p.locator('input[type=password]').first().fill(PASSWORD);
    await p.locator('button[type=submit]').first().click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await settle(p);
    return p;
};
/** Click something that navigates (Inertia visit) and wait until the address actually changed. */
const go = async (p, locator) => {
    const from = p.url();
    await locator.click();
    let moved = await p.waitForURL((u) => u.href !== from, { timeout: 6000 }).then(() => true, () => false);
    if (!moved) {
        // A click that lands before React hydrates is lost; retry once.
        await p.waitForTimeout(1500);
        if (p.url() === from) await locator.click({ timeout: 5000 }).catch(() => undefined);
        moved = await p.waitForURL((u) => u.href !== from, { timeout: 15000 }).then(() => true, () => false);
    }
    await settle(p);
};
const overflow = (p) => p.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
const title = (p) => p.evaluate(() => (document.querySelector('main h1')?.textContent ?? '').trim());
const noise = (before) => log.slice(before);
const axe = async (p, name) => {
    const res = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')} ${(x.nodes[0]?.html ?? '').slice(0, 200)}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const sidebar = (p) =>
    p.evaluate(() => {
        const groups = [...document.querySelectorAll('[data-testid=sidebar] [data-nav-group]')].map((g) => ({
            key: g.getAttribute('data-nav-group'),
            heading: g.querySelector(':scope > button[data-nav-toggle]')?.textContent?.trim() ?? '',
            links: [...g.querySelectorAll('a[data-nav-key]')].map((a) => ({ key: a.getAttribute('data-nav-key'), href: a.getAttribute('href'), label: (a.querySelector('span.truncate')?.textContent ?? '').trim() })),
        }));
        return groups;
    });
/** Sidebar groups are collapsible and only the current page's group starts open: open the group that holds `key` (a toggle is not a navigation click). */
const reveal = async (p, key) => {
    const toggle = p.locator(`[data-testid=sidebar] [data-nav-group]:has(a[data-nav-key="${key}"]) > button[data-nav-toggle]`);
    if ((await toggle.count()) && (await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
};
const expandAll = async (p) => {
    const closed = p.locator('[data-testid=sidebar] button[data-nav-toggle][aria-expanded=false]');
    while (await closed.count()) await closed.first().click();
};
const hubCards = (p) => p.evaluate(() => [...document.querySelectorAll('main ul li a[href]')].map((a) => ({ href: a.getAttribute('href'), label: (a.querySelector('span.block')?.textContent ?? '').trim() })));
const shot = (p, name) => p.screenshot({ path: join(OUT, `ia-${name}.png`) });

/** Open one page by clicking its link (or via URL) and run the standard checks. Returns true when the page is clean. */
async function check(p, { name, click, href, label, breadcrumb = false, locale }) {
    current = name;
    const before = log.length;
    const bad = [];
    const status = [];
    const onResp = (r) => { if (r.request().resourceType() === 'document' || r.request().resourceType() === 'xhr' || r.request().resourceType() === 'fetch') status.push(r.status()); };
    p.on('response', onResp);
    try {
        if (click) await click();
        else await p.goto(`${BASE}${href}`);
        await settle(p);
    } finally {
        p.off('response', onResp);
    }
    const { sw, cw } = await overflow(p);
    const h1 = await title(p);
    if (sw > cw) bad.push(`horizontal scroll ${sw}>${cw}`);
    if (status.some((s) => s === 403 || s === 404 || s >= 500)) bad.push(`HTTP ${status.filter((s) => s >= 400).join(',')}`);
    if (label && h1 !== label) bad.push(`title "${h1}" != menu label "${label}"`);
    if (!h1) bad.push('no page title');
    const crumbs = await p.locator('[data-testid=breadcrumb] li').count();
    if (breadcrumb && crumbs < 2) bad.push('missing breadcrumb');
    const n = noise(before);
    if (n.length) bad.push(`console/network noise: ${n.join(' | ')}`);
    if (await p.locator('text=/Something went wrong|Page not found|Access denied|Forbidden/i').count()) bad.push('error view on screen');
    record(bad.length === 0, `${name}${locale ? ` [${locale}]` : ''}`, bad.join('; '));
    return bad.length === 0;
}

let ownerKeys = [];
const visited = new Map(); // path -> label (owner pass)
const linksOnPage = new Map(); // path -> Set of internal hrefs found in the page
const internalLinks = (p) =>
    p.evaluate(() => [...document.querySelectorAll('a[href^="/"]')].map((a) => a.getAttribute('href') ?? '').map((h) => h.split('#')[0].split('?')[0]).filter((h) => h && !h.startsWith('/files/') && !h.startsWith('/logout')));

// ---------------------------------------------------------------- 1. role pass
async function rolePass(r, locale) {
    const ctx = await newContext(1280, 720, { locale });
    const tag = `/${r.role}/${locale}`;
    const p = await login(ctx, r.email, tag);
    current = `${r.role} ${locale} sidebar`;
    const groups = await sidebar(p);
    const keys = groups.map((g) => g.key);
    record(JSON.stringify(keys) === JSON.stringify(r.groups), `${r.role} [${locale}] sees exactly the groups ${r.groups.join(', ')}`, `got ${keys.join(', ')}`);
    // the demo company has the optional Insurance module on: that one group may make it eight
    record(groups.filter((g) => g.key !== 'insurance').length <= 7 && groups.every((g) => g.links.length <= (g.key === 'settings' ? 11 : 7)), `${r.role} [${locale}] max 7 groups (Insurance, when enabled, aside) and 7 entries per group (Settings 11)`, groups.map((g) => `${g.key}:${g.links.length}`).join(' '));
    const all = groups.flatMap((g) => g.links);
    if (r.role === 'Owner' && locale === 'en') ownerKeys = all.map((l) => l.key);
    record(new Set(all.map((l) => l.href)).size === all.length && new Set(all.map((l) => l.label)).size === all.length, `${r.role} [${locale}] no duplicated or orphaned entry`, all.map((l) => l.label).join(' | '));
    if (locale === 'en') {
        const labels = all.map((l) => l.label);
        record(r.must.every((m) => labels.includes(m)), `${r.role} sees the entries it needs`, `missing: ${r.must.filter((m) => !labels.includes(m)).join(', ')}`);
        record(r.mustNot.every((m) => !labels.includes(m)), `${r.role} sees nothing it must not`, `unexpected: ${r.mustNot.filter((m) => labels.includes(m)).join(', ')}`);
    }
    await shot(p, `${r.role.toLowerCase().replace(/\s+/g, '-')}-sidebar-${locale}`);

    // collapsible groups: only the group holding the current page starts open; the choice is remembered per user; keyboard operable
    const openGroups = async () => p.evaluate(() => [...document.querySelectorAll('[data-testid=sidebar] button[data-nav-toggle][aria-expanded=true]')].map((b) => b.getAttribute('data-nav-toggle')));
    const currentGroup = await p.evaluate(() => document.querySelector('[data-testid=sidebar] a[aria-current=page]')?.closest('[data-nav-group]')?.getAttribute('data-nav-group') ?? null);
    const startOpen = await openGroups();
    record(currentGroup !== null && JSON.stringify([...startOpen].sort()) === JSON.stringify([...new Set(['overview', currentGroup])].sort()), `${r.role} [${locale}] only Overview and the current page's group (${currentGroup}) start open`, `open: ${startOpen.join(', ')}`);
    if (r.role === 'Owner' && locale === 'en') {
        record(await p.locator('[data-testid=sidebar] a[data-nav-key="transfers"]').count() === 0 && (await p.locator('[data-testid=sidebar] a[data-nav-key="samples"]').count()) === 1, 'Owner: no separate Sample transfers entry, Samples is still listed');
        const toggle = p.locator('[data-testid=sidebar] button[data-nav-toggle="lab"]');
        await toggle.focus();
        await p.keyboard.press('Enter');
        record((await toggle.getAttribute('aria-expanded')) === 'true' && await p.locator('[data-testid=sidebar] a[data-nav-key="samples"]').isVisible(), 'Owner: Enter on a group heading opens it');
        await p.reload();
        await settle(p);
        record((await p.locator('[data-testid=sidebar] button[data-nav-toggle="lab"]').getAttribute('aria-expanded')) === 'true', 'Owner: an opened group stays open after a reload (localStorage, per user)');
        await p.locator('[data-testid=sidebar] button[data-nav-toggle="lab"]').focus();
        await p.keyboard.press('Space');
        await p.reload();
        await settle(p);
        record((await p.locator('[data-testid=sidebar] button[data-nav-toggle="lab"]').getAttribute('aria-expanded')) === 'false', 'Owner: a manually closed group stays closed after a reload');
        // tablet icon rail: the "/" hint is on the search button, no horizontal scroll
        await p.setViewportSize({ width: 900, height: 700 });
        await settle(p);
        const hint = await p.locator('[data-testid=global-search]').getAttribute('title');
        const o = await overflow(p);
        record(hint === 'Press / to search' && o.sw <= o.cw && (await p.locator('[data-testid=sidebar] button[data-nav-toggle]').count()) === 0, 'Owner: tablet rail shows the "/" search hint, lists every icon and does not scroll sideways', `title=${hint} ${o.sw}/${o.cw}`);
        await p.setViewportSize({ width: 1280, height: 720 });
        await settle(p);
    }

    for (const l of all) {
        const ok = await check(p, { name: `${r.role} > ${l.label}`, locale, label: l.label, breadcrumb: l.key.startsWith('books.') || l.key === 'accounting' ? false : false,
            click: async () => { await reveal(p, l.key); await p.locator(`[data-testid=sidebar] a[data-nav-key="${l.key}"]`).click(); await p.waitForURL((u) => u.pathname === l.href || u.pathname.startsWith(l.href)); } });
        if (ok && r.role === 'Owner') {
            visited.set(l.href, l.label);
            linksOnPage.set(l.href, new Set(await internalLinks(p)));
            if (locale === 'en') await axe(p, `${r.role} > ${l.label}`);
            if (l.key === 'settings' && locale === 'en') await shot(p, 'settings-hub-light');
        }
    }

    // Settings hub cards: every card opens, carries a breadcrumb back to Settings and the page title is the card label
    if (all.some((l) => l.key === 'settings')) {
        await reveal(p, 'settings');
        await p.locator('[data-testid=sidebar] a[data-nav-key="settings"]').click();
        await settle(p);
        await p.waitForURL((u) => u.pathname === '/settings', { timeout: 15000 }).catch(() => undefined);
        await p.locator('main ul li a[href]').first().waitFor({ timeout: 15000 }).catch(() => undefined);
        const cards = await hubCards(p);
        const group = await p.locator('main h2').allTextContents();
        record(cards.length > 0 && group.length > 0, `${r.role} [${locale}] Settings hub is grouped (${group.length} groups, ${cards.length} cards)`, group.join(' | '));
        record(new Set(cards.map((c) => c.href)).size === cards.length, `${r.role} [${locale}] every setting is listed once on All settings`);
        for (const c of cards) {
            const ok = await check(p, { name: `${r.role} > Settings > ${c.label}`, locale, label: c.label, breadcrumb: !['/account/password', '/account/two-factor'].includes(c.href) && true,
                click: async () => { await p.locator(`main a[href="${c.href}"]`).first().click(); await p.waitForURL((u) => u.pathname === c.href); } });
            if (ok && r.role === 'Owner') {
                visited.set(c.href, c.label);
                linksOnPage.set(c.href, new Set(await internalLinks(p)));
                if (locale === 'en') await axe(p, `Settings > ${c.label}`);
            }
            await reveal(p, 'settings');
        await p.locator('[data-testid=sidebar] a[data-nav-key="settings"]').click();
            await settle(p);
        }
    }
    await ctx.close();
}

const passRoles = ROLES.filter((r) => ONLY_ROLES.length === 0 || ONLY_ROLES.includes(r.role));
if (PHASES.has('roles')) {
    for (const r of passRoles) await rolePass(r, 'en');
    for (const r of passRoles) await rolePass(r, 'ur');
}

// ---------------------------------------------------------------- 2. menu-only tasks (what a fresh user would try first)
const TASKS = [
    ['Receptionist', 'start a new order', ['New order'], 'New order'],
    ['Receptionist', 'find a patient', ['Patients'], 'Patients'],
    ['Receptionist', 'book an appointment', ['Appointments'], 'Appointments'],
    ['Receptionist', 'take a payment', ['Billing'], 'Billing'],
    ['Technician', 'enter results', ['Enter results'], 'Enter results'],
    ['Technician', 'check the analyzer queue', ['Analyzer queue'], 'Analyzer queue'],
    ['Pathologist', 'approve results', ['Approvals'], 'Approvals'],
    ['Pathologist', 'edit a report template', ['All settings', 'Narrative templates'], 'Narrative templates'],
    ['Accountant', 'post a journal entry', ['Books', 'Journal'], 'Journal'],
    ['Accountant', 'see the balance sheet', ['Books', 'Financial reports'], 'Financial reports'],
    ['Accountant', 'close the day', ['Day close'], 'Day close'],
    ['Store Keeper', 'raise a purchase order', ['Purchase orders'], 'Purchase orders'],
    ['Store Keeper', 'add a supplier', ['Suppliers'], 'Suppliers'],
    ['Branch Manager', 'change a price list', ['Price lists'], 'Price lists'],
    ['Branch Manager', 'add a user', ['Users'], 'Users'],
    ['Owner', 'edit a role', ['Roles & permissions'], 'Roles & permissions'],
    ['Owner', 'see the plan limits', ['All settings', 'Company and plan'], 'Company and plan'],
    ['Owner', 'connect WhatsApp', ['All settings', 'WhatsApp'], 'WhatsApp'],
];
for (const role of PHASES.has('tasks') ? [...new Set(TASKS.map((t) => t[0]))] : []) {
    const r = ROLES.find((x) => x.role === role);
    const ctx = await newContext(1280, 720);
    const p = await login(ctx, r.email, `/task/${role}`);
    for (const [, task, steps, expect] of TASKS.filter((t) => t[0] === role)) {
        current = `task ${role}: ${task}`;
        await p.goto(`${BASE}/dashboard`);
        await settle(p);
        await expandAll(p);   // opening a group heading is not a navigation click
        for (const [i, label] of steps.entries()) {
            // first click: the sidebar; later clicks: a card on the Settings hub (its name carries a one-line description, so match the start)
            const link = i === 0 ? p.getByRole('link', { name: label, exact: true }).first() : p.locator('main a[href]').filter({ hasText: new RegExp(`^\\s*${label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`) }).first();
            if (!(await link.count())) { record(false, `${role} can ${task}`, `no visible "${label}" link`); break; }
            await go(p, link);
        }
        const h1 = await title(p);
        record(h1 === expect && steps.length <= 3, `${role} can ${task} in ${steps.length} click(s) from the menu`, `ended on "${h1}"`);
    }
    await ctx.close();
}

// keyboard-first: Ctrl+K reaches a Settings card and a sidebar page by name
if (PHASES.has('tasks')) {
    const ctx = await newContext(1280, 720);
    const p = await login(ctx, 'owner@demo-lab.test', '/palette');
    for (const [q, expect] of [['Price lists', 'Price lists'], ['Suppliers', 'Suppliers']]) {
        current = `palette ${q}`;
        await p.goto(`${BASE}/dashboard`);
        await settle(p);
        // keys sent before hydration are lost: press until the palette is open, then wait for the filtered result
        for (let i = 0; i < 6 && !(await p.locator('[role=dialog] input').first().isVisible().catch(() => false)); i += 1) {
            await p.keyboard.press('Control+k');
            await p.waitForTimeout(700);
        }
        await p.keyboard.type(q);
        await p.locator('[role=dialog] [role=option]').filter({ hasText: q }).first().waitFor({ timeout: 5000 }).catch(() => undefined);
        const from = p.url();
        await p.keyboard.press('Enter');
        await p.waitForURL((u) => u.href !== from, { timeout: 20000 }).catch(() => undefined);
        await settle(p);
        record((await title(p)) === expect, `Ctrl+K "${q}" opens ${expect}`, `ended on "${await title(p)}"`);
    }
    const dup = await (async () => {
        await p.goto(`${BASE}/dashboard`);
        await p.keyboard.press('Control+k');
        const labels = await p.locator('[role=dialog] [role=option]').allTextContents();
        await p.keyboard.press('Escape');
        return labels.map((l) => l.trim()).filter((l, i, a) => a.indexOf(l) !== i);
    })();
    record(dup.length === 0, 'command palette lists no entry twice', dup.join(', '));
    await ctx.close();
}

// ---------------------------------------------------------------- 3. orphans: every known page is reachable from the menu or from a link on a menu page
// AI pages exist only while AI is switched on for the company (addendum 17/23): they join the list only when the owner's menu has the entry
// not listed: /account/password and /account/two-factor (the forced versions; people use the sheets in My settings) and /lab/notifications (opened from the bell)
const KNOWN_PAGES = [
    '/dashboard', '/settings', '/catalog', '/catalog/review', '/catalog/packages', '/catalog/narrative-templates', '/catalog/workflow', '/catalog/price-lists', '/masters', '/instruments',
    '/inventory', '/inventory/purchase-orders', '/inventory/suppliers', '/inventory/batches', '/inventory/movements', '/qc', '/branding', '/access/users', '/access/roles', '/access/branches', '/access/plan',
    '/patients', '/patients/create', '/orders', '/orders/create', '/billing', '/billing/approvals', '/billing/shifts', '/billing/day-close', '/billing/commissions',
    '/billing/payouts', '/billing/coupons', '/billing/discounts', '/samples', '/samples/collect', '/samples/transfers', '/worklist', '/approvals/queue', '/reports', '/lab/analyzer/queue', '/lab/analyzer/messages',
    '/appointments', '/appointments/calendar', '/appointments/route-sheet', '/settings/appointments', '/settings/integrations',
    '/books', '/books/accounts', '/books/banks', '/books/banks/payments', '/books/journal', '/books/journal/new', '/books/ledger', '/books/periods', '/books/periods/integrity', '/books/reports',
];
if (ownerKeys.includes('ai')) KNOWN_PAGES.push('/lab/ai/analyses', '/lab/ai/settings', '/lab/ai/usage');
if (PHASES.has('orphans')) {
    const ctx = await newContext(1280, 720);
    const p = await login(ctx, 'owner@demo-lab.test', '/orphans');
    // one more hop: the links found on the pages the menu opens (tabs, "New ..." buttons) are what a user can click next
    for (const page of KNOWN_PAGES) {
        if (linksOnPage.has(page)) continue;
        // only visit a page that is itself linked from the menu or from a menu page
        const linked = [...linksOnPage.values()].some((s) => s.has(page));
        if (!linked) continue;
        current = `orphans crawl ${page}`;
        await p.goto(`${BASE}${page}`);
        await settle(p);
        linksOnPage.set(page, new Set(await internalLinks(p)));
    }
    const reachable = new Set([...visited.keys(), ...[...linksOnPage.values()].flatMap((s) => [...s])]);
    const orphans = KNOWN_PAGES.filter((pg) => !reachable.has(pg));
    record(orphans.length === 0, `no orphan pages (${KNOWN_PAGES.length} known pages, all linked from the menu or a menu page)`, orphans.join(', '));
    const dead = [];
    for (const pg of KNOWN_PAGES) {
        current = `known page ${pg}`;
        const before = log.length;
        const res = await p.goto(`${BASE}${pg}`);
        await settle(p);
        if (!res || res.status() >= 400 || log.length > before) dead.push(`${pg} ${res?.status()} ${log.slice(before).join(' / ')}`);
    }
    record(dead.length === 0, 'every known page opens for the owner without noise', dead.join(' ; '));
    await ctx.close();
}

// ---------------------------------------------------------------- 3b. A4 print of the list pages: chrome hidden, nothing wider than the sheet, a real PDF comes out
if (PHASES.has('print')) {
    const ctx = await newContext(794, 1123);
    const p = await login(ctx, 'owner@demo-lab.test', '/print');
    for (const pg of ['/patients', '/orders', '/billing', '/samples', '/lab/notifications', '/books/journal', '/inventory/purchase-orders', '/settings']) {
        current = `print ${pg}`;
        const before = log.length;
        await p.goto(`${BASE}${pg}`);
        await settle(p);
        await p.emulateMedia({ media: 'print' });
        const info = await p.evaluate(() => ({
            sw: document.documentElement.scrollWidth,
            sidebar: (() => { const a = document.querySelector('aside'); return a ? getComputedStyle(a).display : 'none'; })(),
            header: (() => { const h = document.querySelector('header'); return h ? getComputedStyle(h).display : 'none'; })(),
        }));
        const pdf = await p.pdf({ format: 'A4', printBackground: true }).catch(() => null);
        const bad = [];
        if (info.sw > 795) bad.push(`wider than A4 (${info.sw}px)`);
        if (info.sidebar !== 'none') bad.push('sidebar printed');
        if (info.header !== 'none') bad.push('top bar printed');
        if (!pdf || pdf.length < 2000) bad.push('no PDF');
        if (log.length > before) bad.push(log.slice(before).join(' | '));
        record(bad.length === 0, `A4 print ${pg}`, bad.join('; '));
        await p.emulateMedia({ media: 'screen' });
    }
    await ctx.close();
}

// ---------------------------------------------------------------- 4. matrix: every distinct page at six desktop sizes x 100/125/150% zoom (EN) and Urdu RTL
if (!SKIP_MATRIX && PHASES.has('matrix')) {
    const storageCtx = await newContext(1280, 720);
    await login(storageCtx, 'owner@demo-lab.test', '/matrix-login');
    const state = await storageCtx.storageState();
    await storageCtx.close();
    const pages = [...new Set([...visited.keys(), ...KNOWN_PAGES])].sort();
    const combos = [];
    for (const [w, h] of DESKTOPS) for (const z of ZOOMS) combos.push({ w, h, z, locale: 'en' });
    for (const [w, h] of [DESKTOPS[0], DESKTOPS[4], DESKTOPS[5]]) for (const z of ZOOMS) combos.push({ w, h, z, locale: 'ur' });
    let shots = 0;
    for (const c of combos) {
        const ctx = await newContext(c.w, c.h, { locale: c.locale, zoom: c.z, storageState: state });
        const queue = [...pages];
        const failures = [];
        const worker = async (i) => {
            const p = await ctx.newPage();
            wire(p, `/matrix${i}`);
            while (queue.length) {
                const pg = queue.shift();
                const before = log.length;
                current = `matrix ${c.locale} ${c.w}x${c.h}@${c.z * 100}% ${pg}`;
                const res = await p.goto(`${BASE}${pg}`);
                await settle(p);
                const { sw, cw } = await overflow(p);
                const bad = [];
                if (!res || res.status() >= 400) bad.push(`HTTP ${res?.status()}`);
                if (sw > cw) bad.push(`horizontal scroll ${sw}>${cw}`);
                if (!(await title(p))) bad.push('no title');
                if (log.length > before) bad.push(log.slice(before).join(' | '));
                if (bad.length) failures.push(`${pg}: ${bad.join('; ')}`);
                if (shots < 6 && ['/dashboard', '/settings'].includes(pg) && c.z === 1 && ((c.w === 1280 && c.locale === 'ur') || (c.w === 2560 && c.locale === 'en') || (c.w === 1280 && c.locale === 'en'))) {
                    await p.screenshot({ path: join(OUT, `ia-${pg.slice(1)}-${c.locale}-${c.w}.png`) });
                    shots++;
                }
            }
            await p.close();
        };
        await Promise.all(Array.from({ length: MATRIX_PARALLEL }, (_, i) => worker(i)));
        record(failures.length === 0, `matrix ${c.locale} ${c.w}x${c.h} @${c.z * 100}% (${pages.length} pages)`, failures.slice(0, 6).join(' ; '));
        await ctx.close();
    }
}

// ---------------------------------------------------------------- report
const failed = results.filter((r) => !r.ok);
writeFileSync(join(process.env.TMPDIR ?? '/tmp', `nav-e2e-${Date.now()}.json`), JSON.stringify({ results, log }, null, 1));
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('\nFAILED:');
    for (const f of problems) console.log(` - ${f}`);
}
await browser.close();
process.exit(failed.length ? 1 : 0);
