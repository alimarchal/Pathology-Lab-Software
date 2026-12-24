/**
 * Takes the pictures of the guide from a running lab with DEMO data, each once in English and once in Urdu, and writes them with their numbers to
 * resources/help/pictures/<lang>-<id>.webp. Then run build.mjs.
 *
 *   LAB_PASSWORD=<password of the demo logins, see README> node scripts/guide/shoot.mjs
 *   ONLY=dues,sheet ...                    some pictures only
 *   BASE_URL=http://127.0.0.1:8000 ...     another server (default https://pathology.test)
 *
 * Reads only: every request that would write is answered here and never reaches the server (except signing in and working out a price), so no order,
 * result, language or AI request is saved. Ends with exit code 1 when a picture or a numbered place is missing or a page shows an error.
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright';
import { ROOT } from './labels.mjs';
import { SHOTS } from './shots.mjs';

const BASE = (process.env.BASE_URL ?? 'https://pathology.test').replace(/\/$/, '');
const PASSWORD = process.env.LAB_PASSWORD;
if (!PASSWORD) { console.error('Set LAB_PASSWORD: the password of the demo logins (README, "Demo logins").'); process.exit(1); }
const only = (process.env.ONLY ?? '').split(',').filter(Boolean);
const OUT = join(ROOT, 'resources/help/pictures');
mkdirSync(OUT, { recursive: true });
const MAY_POST = /\/(login|portal\/login|quote|price-preview)$|\/lab\/orders\/(quote|preview)/;

const issues = [];
const browser = await chromium.launch({ channel: 'chrome' });
const canvas = await browser.newPage();
const sessions = new Map();

async function open(shot) {
    const key = shot.portal ? 'portal' : shot.user;
    if (!sessions.has(key)) {
        const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', timezoneId: 'Asia/Karachi', viewport: shot.phone ? { width: 390, height: 844 } : { width: 1366, height: 768 }, isMobile: !!shot.phone, hasTouch: !!shot.phone, deviceScaleFactor: shot.phone ? 2 : 1.5 });
        const page = await context.newPage();
        const login = shot.portal ? '/portal/login' : '/login';
        await page.goto(BASE + login);
        await page.locator(shot.portal ? 'input:not([type=password])' : 'input[type=email]').first().fill(`${shot.portal ? 'patient' : shot.user}@demo-lab.test`);
        await page.locator('input[type=password]').first().fill(PASSWORD);
        await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login'), { timeout: 60000 }), page.locator('button[type=submit]').first().click()]);
        await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
        await context.route((u) => u.origin === new URL(BASE).origin, (r) => (r.request().method() === 'GET' || MAY_POST.test(new URL(r.request().url()).pathname) ? r.fallback() : r.fulfill({ status: 200, json: { data: { results: [] } } })));
        page.on('pageerror', (e) => issues.push(`${page.shot}: ${e.message}`));
        page.on('response', (r) => r.status() >= 500 && issues.push(`${page.shot}: ${r.status()} ${new URL(r.url()).pathname}`));
        sessions.set(key, page);
    }
    return sessions.get(key);
}

const calm = async (p, ms = 500) => {
    await p.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
    await p.evaluate(() => document.fonts.ready.then(() => undefined));
    await p.waitForTimeout(ms);
};

const helpers = (p) => {
    const to = async (path) => { await p.goto(BASE + path); await calm(p); };
    const json = (path) => p.evaluate((u) => fetch(u, { headers: { Accept: 'application/json' } }).then((r) => r.json()), path);
    const rows = async (path) => { const r = await json(path); return Array.isArray(r.data) ? r.data : (Object.values(r).find((x) => Array.isArray(x?.data))?.data ?? []); };
    const patient = async (name) => rows(`/lab/patients/search?q=${encodeURIComponent(name)}`).then((r) => r[0]?.id ?? r[0]?.patient?.id);
    const h = {
        patient: async (name) => to(`/patients/${await patient(name)}`),
        basket: async (codes) => {
            await to(`/orders/create?patient=${await patient('Bilal Ahmad')}`);
            const box = p.locator('main input[role=combobox], main input[type=search]').first();
            for (const code of codes) { await box.fill(code); await p.locator('[data-testid=picker-results]').first().waitFor({ timeout: 15000 }).catch(() => {}); await p.waitForTimeout(700); await box.press('Enter'); await p.waitForTimeout(500); }
            await p.locator('[data-testid=pay-amount]').first().waitFor({ timeout: 15000 });
            await calm(p);
        },
        openDiscount: async () => {
            if (!(await p.locator('[data-testid=discount-fields]').isVisible())) await p.locator('[data-testid=discount-panel] button, [data-testid=order-summary] button[aria-expanded]').first().click();
            await p.locator('[data-testid=disc-senior], [data-testid^=disc-]:not(input)').first().click();
            await calm(p, 1200);
        },
        dueInvoice: async () => to(`/billing/invoices/${((await rows('/lab/invoices?per_page=50')).find((i) => i.status === 'partially_paid') ?? {}).id}`),
        report: async () => to(`/reports/view/${(await rows('/reports/list?per_page=5'))[0].id}`),
        role: async (name) => { await to('/access/roles'); await p.locator('main tbody tr', { hasText: name }).first().click(); await p.locator('[data-testid=role-matrix]').waitFor({ timeout: 20000 }); await calm(p); },
        // a sheet that waits for values, best one with values of an earlier visit
        sheet: async () => {
            const type = async () => { for (const [i, v] of ['10.4', '4.1', '33.5'].entries()) { await p.locator('input[data-grid]:visible').nth(i).fill(v); await p.waitForTimeout(150); } await p.locator('input[data-grid]:visible').nth(3).focus(); };
            const open = [...new Set((await rows('/lab/worklist?per_page=100')).filter((r) => /CBC|LFT|RFT/.test(JSON.stringify(r)) && /sample_collected|in_progress|pending/.test(r.status ?? r.item_status ?? '')).map((r) => r.order_id))].slice(0, 6);
            for (const id of open) {
                await to(`/lab/orders/${id}/results`);
                if (await p.locator('input[data-grid]:visible').count() > 5 && (await p.locator('[data-testid=view-previous], button[aria-label*="revious result of"]').count()) > 0) break;
            }
            if (open.length) await type();
            else issues.push('sheet: no test is waiting for results');
        },
        trend: async () => {
            const visits = Map.groupBy(await rows('/lab/orders?per_page=100'), (o) => o.patient_id);
            const best = [...visits].filter(([id]) => id).sort((a, b) => b[1].length - a[1].length).slice(0, 5);
            for (const [id] of best) {
                await to(`/patients/${id}`);
                await p.locator('main [role=tab]').nth(1).click();
                if (await p.locator('[data-testid=trend-chart]').first().waitFor({ timeout: 6000 }).then(() => true, () => false)) return calm(p);
            }
        },
        analysis: async () => {
            const list = await rows('/lab/ai/analyses?per_page=50');
            const pick = list.find((a) => a.status === 'done' && !a.review_decision) ?? list.find((a) => a.status === 'done');
            await to(`/lab/ai/analyses/${pick.id}`);
        },
    };
    return h;
};

const tag = async (p, shot) => {
    for (const [i, m] of shot.marks.entries()) {
        const at = p.locator(m.t).first();
        if (await at.waitFor({ state: 'visible', timeout: 6000 }).then(() => true, () => false)) await at.evaluate((el, n) => el.setAttribute('data-guide', `${el.getAttribute('data-guide') ?? ''} ${n} `), i + 1);
        else issues.push(`${shot.id}: place ${i + 1} (${m.en}) not found`);
    }
};

/** Draws a frame and its number over every tagged place. */
const draw = (p) => p.evaluate((host) => {
    document.getElementById('guide-marks')?.remove();
    const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n = walk.nextNode(); n; n = walk.nextNode()) if (n.nodeValue.includes(host)) n.nodeValue = n.nodeValue.replaceAll(host, 'lab.example.com');
    const layer = Object.assign(document.createElement('div'), { id: 'guide-marks' });
    layer.style.cssText = 'position:fixed;inset:0;z-index:2147483647;pointer-events:none';
    const hidden = [];
    const rtl = document.documentElement.dir === 'rtl';
    for (const el of document.querySelectorAll('[data-guide]')) for (const n of el.getAttribute('data-guide').trim().split(/\s+/)) {
        const r = el.getBoundingClientRect();
        const [x, y] = [Math.max(3, r.x - 3), Math.max(3, r.y - 3)];
        const [w, h] = [Math.min(innerWidth - 3, r.right + 3) - x, Math.min(innerHeight - 3, r.bottom + 3) - y];
        // hidden behind a sticky bar or scrolled out of its box
        const seen = document.elementFromPoint(Math.min(innerWidth - 1, r.x + r.width / 2), r.y + Math.min(r.height, innerHeight - r.y) / 2);
        if (w < 8 || h < 8 || !seen || !(el.contains(seen) || seen.contains(el))) { hidden.push(n); continue; }
        const box = document.createElement('div');
        box.style.cssText = `position:absolute;left:${x}px;top:${y}px;width:${w}px;height:${h}px;border:2.5px solid #b91c1c;border-radius:9px`;
        const no = document.createElement('div');
        no.textContent = n;
        const cx = Math.min(innerWidth - 14, Math.max(14, rtl ? x + w : x));
        no.style.cssText = `position:absolute;left:${cx - 12}px;top:${Math.max(2, y - 12)}px;width:24px;height:24px;border-radius:50%;background:#b91c1c;color:#fff;border:2px solid #fff;box-sizing:border-box;font:700 12.5px/20px system-ui;text-align:center`;
        layer.append(box, no);
    }
    document.body.append(layer);
    return hidden;
}, new URL(BASE).host);

async function save(p, name, { phone, scroll }) {
    if (scroll) await p.locator(scroll).first().evaluate((el) => { el.style.scrollMarginBottom = '24px'; el.scrollIntoView({ block: 'end' }); });
    for (const n of await draw(p)) issues.push(`${name}: place ${n} is covered or outside the picture`);
    const png = await p.screenshot();
    await p.evaluate(() => document.getElementById('guide-marks')?.remove());
    const webp = await canvas.evaluate(async ([data, max]) => {
        const img = new Image();
        img.src = `data:image/png;base64,${data}`;
        await img.decode();
        const k = Math.min(1, max / img.naturalWidth);
        const c = Object.assign(document.createElement('canvas'), { width: Math.round(img.naturalWidth * k), height: Math.round(img.naturalHeight * k) });
        const g = c.getContext('2d');
        g.imageSmoothingQuality = 'high';
        g.drawImage(img, 0, 0, c.width, c.height);
        return c.toDataURL('image/webp', 0.82).split(',')[1];
    }, [png.toString('base64'), phone ? 700 : 1600]);
    writeFileSync(join(OUT, `${name}.webp`), Buffer.from(webp, 'base64'));
}

/** Both languages from the same screen: the app's own switch is pressed, so an open window or typed text stays. */
const language = async (p, lang) => {
    if ((await p.evaluate(() => document.documentElement.lang)) !== lang) {
        await p.evaluate(() => (document.querySelector('[data-testid=language-toggle]') ?? [...document.querySelectorAll('header button, button')].find((b) => /^(اردو|English)$/.test(b.textContent.trim())))?.click());
        await p.waitForFunction((l) => document.documentElement.lang === l, lang, { timeout: 15000 }).catch(() => issues.push(`${p.shot}: the language did not change`));
    }
};

for (const shot of SHOTS.filter((s) => !only.length || only.includes(s.id))) {
    try {
        const p = await open(shot);
        p.shot = shot.id;
        await p.addStyleTag({ content: '' }).catch(() => {});
        if (!shot.phone) await p.setViewportSize({ width: 1366, height: shot.height ?? 768 });
        if (shot.go) await shot.go(p, helpers(p));
        else await p.goto(BASE + shot.path);
        await calm(p, 200);
        await language(p, 'en');
        await calm(p, shot.settle ?? 700);
        await p.evaluate(() => { for (const el of document.querySelectorAll('body > *')) if (/herd/i.test(el.tagName + el.id + el.className)) el.remove(); });
        await tag(p, shot);
        await p.mouse.move(2, 2);
        await save(p, `en-${shot.id}`, shot);
        await language(p, 'ur');
        await calm(p, 700);
        await save(p, `ur-${shot.id}`, shot);
        console.log(shot.id);
    } catch (e) {
        issues.push(`${shot.id}: ${String(e.message).split('\n')[0]}${shot.portal && /waitForURL/.test(e.message) ? ' (the demo patient is still signed in somewhere: wait 15 minutes, or sign out there)' : ''}`);
    }
}
// the patient portal allows one open session: sign out, or the next run has to wait
const portal = sessions.get('portal');
if (portal) {
    await portal.context().unrouteAll();
    await portal.evaluate(() => fetch('/portal/logout', { method: 'POST', headers: { 'X-XSRF-TOKEN': decodeURIComponent(/XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '') } })).catch(() => {});
}
await browser.close();
if (issues.length) { console.error(`\n${issues.join('\n')}`); process.exit(1); }
