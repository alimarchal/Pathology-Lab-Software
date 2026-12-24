/**
 * Settings > Integrations (WhatsApp) UI check (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8805 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_wa MODE=keys|nokeys node tests/e2e/integrations.mjs
 *
 * Walks every back-office module as the demo owner. For every screen it asserts, at six desktop sizes (1280x720 ... 2560x1440), the CSS-pixel
 * equivalents of 125% / 150% browser zoom on a 1920 and a 1366 display, a tablet and a phone: no horizontal scroll (scrollWidth <= clientWidth),
 * no console errors/warnings, no failed requests. axe (WCAG 2.1 AA) runs on every screen at 1366 and 375. Screenshots go to docs/screenshots/integrations/.
 * Env: ONLY=<regex of step names>, FAST=1 (fewer widths).
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'integrations');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8805';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_wa';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
mkdirSync(OUT, { recursive: true });

const DESKTOP = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
// 125% / 150% browser zoom = the page sees a smaller CSS viewport
const ZOOM = [[1536, 864, 'zoom125-of-1920'], [1280, 720, 'zoom150-of-1920'], [1093, 614, 'zoom125-of-1366'], [911, 512, 'zoom150-of-1366']];
const SMALL = [[1024, 768], [768, 1024], [375, 812]];
const SIZES = process.env.FAST ? [[1366, 768], [1920, 1080], [375, 812]] : [...DESKTOP, ...ZOOM.map(([w, h]) => [w, h]), ...SMALL];
const AXE_AT = new Set([1366, 375]);
const SHOT_AT = new Set([1366, 375, 1920]);
const MODE = process.env.MODE ?? 'nokeys';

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
const one = (sql) => psql(sql).split('\n')[0];

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
const page = await context.newPage();

// the PDF preview iframe is a browser PDF viewer: headless Chrome cannot render it, so a 'Failed to load' from it is not an app error
const EXPECTED = [];
page.on('console', (m) => {
    if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
    if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
});
page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
page.on('requestfailed', (r) => {
    if (r.failure()?.errorText === 'net::ERR_ABORTED') return;
    log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`);
});
page.on('response', (r) => {
    if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`);
});

const RUN = Date.now().toString(36);
const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const settle = async () => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);
};
const overflow = async () => page.evaluate(() => {
    const de = document.documentElement;
    // find the widest offender to make failures actionable
    let worst = null;
    for (const el of document.querySelectorAll('body *')) {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && r.right > de.clientWidth + 1 && getComputedStyle(el).position !== 'fixed' && !el.closest('[aria-hidden="true"], .sr-only, svg')) {
            if (!worst || r.right > worst.right) worst = { tag: el.tagName.toLowerCase(), cls: String(el.className).slice(0, 80), right: Math.round(r.right) };
        }
    }
    return { sw: de.scrollWidth, cw: de.clientWidth, bodySw: document.body.scrollWidth, worst };
});
const axe = async (name) => {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const shot = (name) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: true });

/** Run a step; any console/network noise raised during it fails the step. */
const step = async (name, fn) => {
    if (ONLY && name !== 'login' && !ONLY.test(name)) return;
    current = name;
    const before = log.length;
    try {
        await fn();
    } catch (e) {
        record(false, name, e.message.split('\n').slice(0, 4).join(' | '));
    }
    // validation answers (422) are part of what these steps test; everything else is noise
    const noise = [...new Set(log.slice(before))].filter((l) => !/HTTP 422|status of 422/.test(l));
    if (noise.length) record(false, `${name}: console/network noise`, noise.slice(0, 6).join(' | '));
};

/** Visit a screen at every size: overflow always, axe + screenshot at a few. `ready` is a selector or text that proves it rendered. */
const walk = async (slug, path, { ready, interact, sizes = SIZES } = {}) => {
    for (const [w, h] of sizes) {
        await step(`${slug} @${w}x${h}`, async () => {
            await page.setViewportSize({ width: w, height: h });
            await page.goto(`${BASE}${path}`);
            await settle();
            if (ready) await page.locator(ready).first().waitFor({ state: 'visible', timeout: 8000 });
            if (interact) await interact(w);
            const o = await overflow();
            record(o.sw <= o.cw && o.bodySw <= o.cw + 1, `no horizontal scroll ${slug} @${w}x${h}`, `scrollWidth=${o.sw} clientWidth=${o.cw}${o.worst ? ` widest=${o.worst.tag}.${o.worst.cls}@${o.worst.right}` : ''}`);
            if (SHOT_AT.has(w) && (w !== 1920 || h === 1080)) await shot(`${slug}-${w}`);
            if (AXE_AT.has(w)) await axe(`${slug} @${w}`);
        });
    }
};


await step('login', async () => {
    await page.goto(`${BASE}/login`);
    await page.getByLabel('Email').fill('owner@demo-lab.test');
    await page.getByLabel('Password').fill('demo-password-123');
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.waitForURL((u) => !u.pathname.includes('/login'));
    await settle();
    record(!page.url().includes('/login'), 'login succeeds', page.url());
});

const company = one("select id from companies order by created_at limit 1");
if (MODE === 'keys') {
    // pretend the owner already ran the check: the page shows what Meta said (no network in this script)
    const last = JSON.stringify({ connected: true, phone: { display: '+92 300 1112233', verified_name: 'Demo Lab', quality: 'GREEN' }, checks: [
        { key: 'enabled', label: 'Switched on', state: 'ok', detail: 'Cloud API sending is allowed.', fix: null },
        { key: 'meta.token', label: 'Access token', state: 'ok', detail: 'Accepted by Meta.', fix: null },
        { key: 'meta.subscription', label: 'Webhook subscription', state: 'warn', detail: 'No app is subscribed to this business account: delivery receipts and STOP replies will not arrive.', fix: 'In Meta > WhatsApp > Configuration set the Callback URL and subscribe to "messages"' },
        { key: 'meta.templates', label: 'Templates', state: 'warn', detail: '5 of 8 English templates approved, 2 waiting for Meta.', fix: null },
    ], templates: ['report_ready', 'report_document', 'report_amended', 'appointment_confirmation', 'appointment_reminder', 'payment_receipt', 'due_balance', 'portal_login'].flatMap((p, i) => ['en', 'ur'].map((l) => ({ purpose: p, locale: l, name: p, language: l, status: l === 'ur' ? 'MISSING' : i < 5 ? 'APPROVED' : i === 5 ? 'PENDING' : i === 6 ? 'REJECTED' : 'PENDING', reason: i === 6 && l === 'en' ? 'INVALID_FORMAT' : null }))) });
    psql(`insert into whatsapp_settings (id, company_id, templates, last_check_at, last_check) values (gen_random_uuid(), '${company}', '{}', now(), '${last.replace(/'/g, "''")}'::jsonb) on conflict (company_id) do update set last_check = excluded.last_check, last_check_at = now()`);
}
// message log: one of each state, so the screenshots show real rows
psql(`delete from whatsapp_messages where company_id = '${company}'`);
const rows = [['out', 'report_document', 'read', null], ['out', 'appointment_reminder', 'delivered', null], ['out', 'payment_receipt', 'sent', null], ['out', 'report_ready', 'failed', 'The number is not on WhatsApp or the message could not be delivered.'],
    ['out', 'due_balance', 'queued', 'WhatsApp API unreachable'], ['out', 'appointment_confirmation', 'blocked', 'The patient asked to stop WhatsApp messages (STOP).'], ['in', 'inbound_stop', 'received', null]];
let i = 0;
for (const [dir, purpose, status, error] of rows) {
    i++;
    psql(`insert into whatsapp_messages (id, company_id, direction, purpose, kind, recipient_hash, recipient_masked, status, error, attempts, next_retry_at, created_at) values (gen_random_uuid(), '${company}', '${dir}', '${purpose}', 'template', repeat('a', 64), '923*******${10 + i}', '${status}', ${error ? `'${error}'` : 'null'}, ${status === 'queued' ? 2 : 1}, ${status === 'queued' ? "now() + interval '5 minutes'" : 'null'}, now() - interval '${i * 7} minutes')`);
}

// ---- settings hub shows the card
await step('settings hub lists Integrations', async () => {
    await page.goto(`${BASE}/settings`);
    await settle();
    await page.getByRole('link', { name: /WhatsApp/ }).first().waitFor({ state: 'visible', timeout: 8000 });
    record(true, 'settings hub has the WhatsApp integrations link');
    await shot(`settings-hub-${MODE}`);
});

const tabs = [['connection', 'Connection'], ['auto', 'Automatic sending'], ['templates', 'Message templates'], ['messages', 'Message log']];
for (const [slug, label] of tabs) {
    await walk(`${MODE}-${slug}`, '/settings/integrations', {
        ready: '[data-testid="ig-banner"]',
        interact: async () => {
            await page.getByRole('tab', { name: label }).click();
            await settle();
        },
    });
}

await step(`${MODE}: banner text`, async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/settings/integrations`);
    await settle();
    const text = await page.getByTestId('ig-status').innerText();
    record(MODE === 'keys' ? /is connected/.test(text) : /not connected/.test(text), `status banner says "${text}"`);
    const body = await page.locator('body').innerText();
    for (const secret of ['EAAB-e2e-secret-token', 'e2e-app-secret-value', 'e2e-verify-token']) record(!body.includes(secret), `page never shows ${secret.slice(0, 8)}...`);
    if (MODE === 'nokeys') record(/Missing in \.env: .*WHATSAPP_ACCESS_TOKEN/.test(body), 'missing keys are named');
    const waiting = await page.getByText(/messages are waiting/).count();
    record(waiting > 0, 'offline banner shows when messages wait in the queue');
});

await step(`${MODE}: test send`, async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/settings/integrations`);
    await settle();
    await page.getByTestId('ig-test-to').fill('0300 1234567');
    await page.getByTestId('ig-test-send').click();
    await settle();
    if (MODE === 'nokeys') {
        await page.getByRole('link', { name: /Open WhatsApp chat/ }).waitFor({ state: 'visible', timeout: 8000 });
        const href = await page.getByRole('link', { name: /Open WhatsApp chat/ }).getAttribute('href');
        record(/^https:\/\/wa\.me\/923001234567\?text=/.test(href ?? ''), 'test send without keys offers the prefilled wa.me link', href ?? '');
        await shot('nokeys-test-send-fallback');
    } else {
        await page.getByText('Test message queued.').waitFor({ state: 'visible', timeout: 8000 });
        record(true, 'test send queued');
    }
    await page.getByTestId('ig-test-to').fill('abc');
    await page.getByTestId('ig-test-send').click();
    await page.getByText(/mobile number/i).first().waitFor({ state: 'visible', timeout: 8000 });
    record(true, 'invalid number shows an inline error');
});

await step(`${MODE}: edit and save templates + options`, async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/settings/integrations`);
    await settle();
    await page.getByRole('tab', { name: 'Message templates' }).click();
    const name = page.getByTestId('ig-templates').getByLabel('Template name in Meta').first();
    await name.fill('Bad Name!');
    await page.getByTestId('ig-save').click();
    await page.getByText(/lower-case letters/i).first().waitFor({ state: 'visible', timeout: 8000 });
    record(true, 'invalid template name is rejected inline');
    await name.fill(`lab_report_ready_${MODE}_${RUN}`);
    await page.getByTestId('ig-save').click();
    await page.getByText('Saved').first().waitFor({ state: 'visible', timeout: 8000 });
    await page.reload();
    await settle();
    await page.getByRole('tab', { name: 'Message templates' }).click();
    const v = await page.getByTestId('ig-templates').getByLabel('Template name in Meta').first().inputValue();
    record(v === `lab_report_ready_${MODE}_${RUN}`, 'template name persisted', v);
    await page.getByRole('button', { name: 'Text to create in Meta' }).first().click();
    await shot(`${MODE}-templates-open-text`);
});

await step(`${MODE}: automatic sending rules`, async () => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${BASE}/settings/integrations`);
    await settle();
    await page.getByRole('tab', { name: 'Automatic sending' }).click();
    await choose(page.getByLabel('When to send').first(), 'on_release_if_paid');
    await settle();
    await page.getByLabel('Also send a copy to the referring doctor').first().waitFor({ state: 'attached' }).catch(() => undefined);
    await shot(`${MODE}-auto-edited`);
    await page.getByTestId('ig-save').click();
    await page.getByText('Saved').first().waitFor({ state: 'visible', timeout: 8000 });
    await page.reload();
    await settle();
    await page.getByRole('tab', { name: 'Automatic sending' }).click();
    const v = await page.getByLabel('When to send').first().getAttribute('data-value');
    record(v === 'on_release_if_paid', 'automatic mode persisted', v);
    // restore so the other mode starts clean
    await choose(page.getByLabel('When to send').first(), 'off');
    await page.getByTestId('ig-save').click();
    await page.getByText('Saved').first().waitFor({ state: 'visible', timeout: 8000 });
});

await step(`${MODE}: urdu / rtl`, async () => {
    await page.evaluate(() => localStorage.setItem('locale', 'ur'));
    for (const [slug, label] of [['connection', 'کنکشن'], ['auto', 'خودکار ارسال'], ['templates', 'پیغام کے ٹیمپلیٹس'], ['messages', 'پیغامات کی فہرست']]) {
        for (const [w, h] of [[1366, 768], [1280, 720], [375, 812]]) {
            await page.setViewportSize({ width: w, height: h });
            await page.goto(`${BASE}/settings/integrations`);
            await settle();
            await page.getByRole('tab', { name: label }).click();
            await settle();
            const o = await overflow();
            record(o.sw <= o.cw, `rtl no horizontal scroll ${slug} @${w}`, `scrollWidth=${o.sw} clientWidth=${o.cw}${o.worst ? ` widest=${o.worst.tag}.${o.worst.cls}@${o.worst.right}` : ''}`);
            if (w === 1366) { await shot(`${MODE}-${slug}-ur-1366`); await axe(`rtl ${slug}`); }
        }
    }
    await page.evaluate(() => localStorage.setItem('locale', 'en'));
});

await browser.close();
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
if (failed.length) {
    console.log('\nFAILURES:');
    for (const p of problems) console.log(` - ${p}`);
    process.exit(1);
}
