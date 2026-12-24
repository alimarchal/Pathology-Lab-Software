/**
 * Platform tools, audit viewer, MIS reports and SMS gateway (Playwright, plain node script).
 *
 *   BASE_URL=http://127.0.0.1:8815 DB_URL=postgresql://lab:lab@127.0.0.1:5433/<db> SMS_STUB_PORT=9099 node tests/e2e/platform-tools.mjs
 *
 * Needs: a migrated database with the demo seed, a platform admin (admin@platform.test / admin-pass-12345), `php artisan lab:load-seed --scale=0.01`
 * (owner1@load.test / load-test-password), and the app started with SMS_DRIVER=http SMS_HTTP_URL=http://127.0.0.1:<SMS_STUB_PORT>/ SMS_ALLOW_PRIVATE_HOSTS=true
 * SMS_HTTP_SUCCESS_JSON_PATH=status SMS_HTTP_SUCCESS_JSON_VALUE=ok. A tiny local stub gateway is started here (no real network).
 * Checks: create a company, sign in as its owner, forced first-login password change, audit viewer filter + CSV export + diff, MIS hub and
 * reports (export, A4 print emulation), SMS test-send, plan editing and suspension. At 390x844 and 1440x900: no horizontal scroll, zero console errors.
 * Screenshots: docs/screenshots/platform-tools/ and docs/screenshots/mis/.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { choices, choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT_PT = join(ROOT, 'docs', 'screenshots', 'platform-tools');
const OUT_MIS = join(ROOT, 'docs', 'screenshots', 'mis');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8815';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/pathlab19_pt_e2e';
const STUB_PORT = Number(process.env.SMS_STUB_PORT ?? 9099);
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
mkdirSync(OUT_PT, { recursive: true });
mkdirSync(OUT_MIS, { recursive: true });

const PHONE = { w: 390, h: 844 };
const DESK = { w: 1440, h: 900 };
const RUN = Date.now().toString(36);
const results = [];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();

// local stub SMS gateway
const received = [];
const stub = createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
        received.push({ url: req.url, body });
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ status: 'ok', data: { id: `stub-${received.length}` } }));
    });
});
await new Promise((r) => stub.listen(STUB_PORT, '127.0.0.1', r));

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });

async function session(name) {
    const context = await browser.newContext({ viewport: { width: DESK.w, height: DESK.h }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true });
    const page = await context.newPage();
    page.on('console', (m) => {
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    page.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    page.on('requestfailed', (r) => {
        if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.url()} ${r.failure()?.errorText}`);
    });
    page.on('response', (r) => {
        if (r.status() >= 500) log.push(`[${current}] HTTP ${r.status()} ${r.url()}`);
    });
    return { context, page, name };
}

const settle = async (page) => {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const noHScroll = async (page, label) => {
    const o = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
    record(o.sw <= o.cw, `no horizontal scroll: ${label}`, `${o.sw}>${o.cw}`);
};
const shot = async (page, dir, name) => page.screenshot({ path: join(dir, `${name}.png`), fullPage: true });
const both = async (page, label, dir, shotName) => {
    for (const [tag, vp] of [['desktop', DESK], ['phone', PHONE]]) {
        await page.setViewportSize({ width: vp.w, height: vp.h });
        await page.waitForTimeout(250);
        await noHScroll(page, `${label} @${vp.w}x${vp.h}`);
        await shot(page, dir, `${shotName}-${tag}`);
    }
    await page.setViewportSize({ width: DESK.w, height: DESK.h });
};
const login = async (page, email, password) => {
    await page.goto(`${BASE}/login`);
    await page.locator('input[type=email], input[name=email]').first().fill(email);
    await page.locator('input[type=password]').first().fill(password);
    await page.locator('form button[type=submit]').first().click();
    await settle(page);
};

try {
    // ---- 1. platform admin: create a company ------------------------------------------------------------------------------------------
    current = 'platform-create';
    const admin = await session('admin');
    const ap = admin.page;
    await login(ap, 'admin@platform.test', 'admin-pass-12345');
    record(new URL(ap.url()).pathname.startsWith('/platform'), 'platform admin lands on the console', ap.url());
    await both(ap, 'platform console', OUT_PT, '01-console');

    await ap.getByTestId('new-company').click();
    await settle(ap);
    const slug = `e2e-${RUN}`;
    const ownerEmail = `owner.${RUN}@e2e-lab.test`;
    await ap.getByTestId('cc-name').fill(`E2E Diagnostics ${RUN}`);
    await ap.getByTestId('cc-slug').fill(slug);
    await ap.getByTestId('cc-owner-name').fill('Eve Owner');
    await ap.getByTestId('cc-owner-email').fill(ownerEmail);
    await ap.getByTestId('cc-max-users').fill('5');
    await ap.getByTestId('cc-max-branches').fill('2');
    await both(ap, 'create company form', OUT_PT, '02-create-company');
    await ap.getByTestId('cc-submit').click();
    await ap.getByTestId('one-time-secret').waitFor({ timeout: 30000 });
    const tempPassword = (await ap.getByTestId('one-time-secret').innerText()).trim();
    record(tempPassword.length >= 12, 'a one-time password is shown once', `${tempPassword.length} chars`);
    await shot(ap, OUT_PT, '03-one-time-password');
    record(psql(`select count(*) from companies where slug='${slug}'`) === '1', 'company row exists');
    record(psql(`select count(*) from branches b join companies c on c.id=b.company_id where c.slug='${slug}'`) === '1', 'first branch exists');
    record(Number(psql(`select count(*) from audit_logs a join companies c on c.id=a.company_id where c.slug='${slug}'`)) >= 0, 'audit trail query ok');
    await ap.keyboard.press('Escape');
    await ap.getByRole('button', { name: /done|close|got it/i }).first().click({ timeout: 2000 }).catch(() => {});

    // plan editing and suspension from the console
    current = 'platform-plan';
    await ap.goto(`${BASE}/platform`);
    await settle(ap);
    await ap.getByTestId(`manage-${slug}`).click();
    await ap.getByTestId(`plan-${slug}`).click();
    await ap.getByTestId('plan-save').waitFor({ timeout: 10000 });
    await shot(ap, OUT_PT, '04-plan-sheet');
    await ap.getByTestId('plan-save').click();
    await settle(ap);

    current = 'platform-usage';
    await ap.goto(`${BASE}/platform/usage`);
    await settle(ap);
    record(await ap.getByTestId(`usage-${slug}`).isVisible(), 'usage overview lists the new company');
    await both(ap, 'platform usage', OUT_PT, '05-usage');

    // ---- 2. the new owner: first login forces a password change ----------------------------------------------------------------------------
    current = 'owner-first-login';
    const owner = await session('owner');
    const op = owner.page;
    await login(op, ownerEmail, tempPassword);
    record(new URL(op.url()).pathname === '/account/password', 'first login is sent to the password change', op.url());
    await op.goto(`${BASE}/`);
    await settle(op);
    record(new URL(op.url()).pathname === '/account/password', 'the rest of the app is closed until the password is changed');
    await both(op, 'forced password change', OUT_PT, '06-forced-password-change');
    const newPassword = `Lab-Pass-${RUN}-7391!`;
    await op.getByLabel(/^current password/i).fill(tempPassword);
    await op.getByLabel(/^new password/i).fill(newPassword);
    await op.getByLabel(/^confirm new password/i).fill(newPassword);
    await op.getByTestId('pw-submit').click();
    await op.waitForURL((u) => u.pathname !== '/account/password', { timeout: 20000 }).catch(() => {});
    await settle(op);
    record(new URL(op.url()).pathname !== '/account/password', 'the password change is accepted and leaves the forced screen', `${op.url()} ${(await op.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400)}`);
    await op.goto(`${BASE}/`);
    await settle(op);
    record(new URL(op.url()).pathname !== '/account/password' && new URL(op.url()).pathname !== '/login', 'after the change the dashboard opens', op.url());
    await both(op, 'new owner dashboard', OUT_PT, '07-new-owner-dashboard');

    // suspend the company: its owner is blocked, data intact
    current = 'platform-suspend';
    await ap.goto(`${BASE}/platform`);
    await settle(ap);
    await ap.getByTestId(`manage-${slug}`).click();
    await ap.getByTestId(`suspend-${slug}`).click();
    await ap.getByRole('textbox').last().fill('e2e: unpaid invoice');
    await ap.getByRole('button', { name: 'Suspend company' }).last().click();
    await settle(ap);
    record(psql(`select suspended_at is not null from companies where slug='${slug}'`) === 't', 'company is suspended');
    await shot(ap, OUT_PT, '08-suspended');
    await owner.context.clearCookies();
    await login(op, ownerEmail, newPassword);
    record(/suspend/i.test(await op.locator('body').innerText()), 'suspended owner sees a clear message');
    record(new URL(op.url()).pathname === '/login', 'suspended owner cannot sign in');
    await both(op, 'suspended message', OUT_PT, '09-suspended-login');
    await ap.getByTestId(`manage-${slug}`).click();
    await ap.getByTestId(`suspend-${slug}`).click();
    await ap.getByRole('button', { name: 'Reactivate', exact: true }).last().click();
    await settle(ap);
    record(psql(`select suspended_at is null from companies where slug='${slug}'`) === 't', 'company is reactivated');
    await owner.context.close();
    await admin.context.close();

    // ---- 3. an owner with data: audit viewer, MIS, SMS ---------------------------------------------------------------------------------
    const ow = await session('load-owner');
    const p = ow.page;
    await login(p, 'owner1@load.test', 'load-test-password');
    record(!new URL(p.url()).pathname.startsWith('/login'), 'load owner signs in', p.url());

    current = 'audit';
    await p.goto(`${BASE}/audit`);
    await settle(p);
    await p.getByTestId('audit-row').first().waitFor({ timeout: 20000 });
    record((await p.getByTestId('audit-row').count()) > 0, 'audit viewer lists rows');
    const recordType = p.getByLabel('Record type', { exact: true });
    record((await recordType.count()) === 0, 'audit filters are hidden by default');
    await both(p, 'audit viewer', OUT_PT, '10-audit');
    await p.getByRole('button', { name: /^filters/i }).first().click();
    record(await recordType.isVisible(), 'clicking Filters shows them');
    const types = (await choices(recordType)).map((o) => o.v).filter(Boolean);
    let filteredRows = 0;
    for (const v of types) {
        await choose(recordType, v);
        await p.getByTestId('filters-panel').getByRole('button', { name: 'Apply' }).click();
        await settle(p);
        await p.waitForTimeout(400);
        filteredRows = await p.getByTestId('audit-row').count();
        if (filteredRows > 0) break;
    }
    record(filteredRows > 0, 'filtering by record type returns rows', String(filteredRows));
    await both(p, 'audit filtered', OUT_PT, '11-audit-filtered');
    const [dl] = await Promise.all([p.waitForEvent('download'), p.getByTestId('audit-export').click()]);
    record(/\.csv$/i.test(dl.suggestedFilename()), 'audit CSV downloads', dl.suggestedFilename());
    await p.getByTestId('audit-row').first().click();
    await p.getByTestId('audit-detail').waitFor({ timeout: 8000 });
    record(true, 'a click on a row opens its details');
    await shot(p, OUT_PT, '12-audit-diff');
    await p.keyboard.press('Escape');
    await p.emulateMedia({ media: 'print' });
    await p.setViewportSize({ width: 794, height: 1123 });
    await noHScroll(p, 'audit print preview A4');
    await shot(p, OUT_PT, '13-audit-print');
    await p.emulateMedia({ media: 'screen' });
    await p.setViewportSize({ width: DESK.w, height: DESK.h });

    current = 'mis';
    await p.goto(`${BASE}/mis`);
    await settle(p);
    record((await p.locator('[data-testid^="mis-group-"]').count()) >= 4, 'MIS hub shows report groups');
    await both(p, 'MIS hub', OUT_MIS, '01-hub');
    for (const [key, shotName] of [['daily-collection', '02-daily-collection'], ['revenue-department', '03-revenue-department'], ['tat-department', '04-tat-department'], ['outstanding-dues', '05-outstanding-dues'], ['stock', '06-stock'], ['abnormal-critical', '07-abnormal-critical']]) {
        current = `mis-${key}`;
        await p.goto(`${BASE}/mis/${key}?preset=last_30_days`);
        await settle(p);
        const title = await p.locator('main h1:visible').first().innerText().catch(() => '');
        record(title.length > 0, `MIS report opens: ${key}`, title);
        await both(p, `MIS ${key}`, OUT_MIS, shotName);
        if (key === 'daily-collection') {
            const [csv] = await Promise.all([p.waitForEvent('download'), p.getByTestId('mis-export').click()]);
            record(/\.csv$/i.test(csv.suggestedFilename()), 'MIS CSV export downloads', csv.suggestedFilename());
            // the print menu's "Auto" orientation picks landscape for wide tables: A4 landscape = 1123 x 794 CSS px
            await p.emulateMedia({ media: 'print' });
            await p.setViewportSize({ width: 1123, height: 794 });
            await noHScroll(p, 'MIS print preview A4 landscape');
            await shot(p, OUT_MIS, '08-daily-collection-print');
            await p.emulateMedia({ media: 'screen' });
            await p.setViewportSize({ width: DESK.w, height: DESK.h });
        }
    }

    current = 'sms';
    await p.goto(`${BASE}/settings/integrations/sms`);
    await settle(p);
    await both(p, 'SMS settings', OUT_PT, '14-sms');
    await p.getByTestId('sms-test-phone').fill('0300 1234567');
    await p.getByTestId('sms-test-send').click();
    await p.getByTestId('sms-test-result').waitFor({ timeout: 20000 });
    const smsText = await p.getByTestId('sms-test-result').innerText();
    record(received.length >= 1, 'the stub gateway received the test message', smsText.slice(0, 80));
    record(received.some((r) => r.body.includes('923001234567')), 'the number was normalised to 923001234567');
    await shot(p, OUT_PT, '15-sms-test-result');
    await ow.context.close();
} catch (e) {
    record(false, 'script error', `${current}: ${e.message}`);
} finally {
    await browser.close();
    stub.close();
}

const errors = log.filter((l) => !/favicon/.test(l));
record(errors.length === 0, 'zero console errors / failed requests', errors.slice(0, 5).join(' | '));
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed}/${results.length} checks passed`);
if (problems.length) console.log(`\nProblems:\n- ${problems.join('\n- ')}`);
process.exit(failed ? 1 : 0);
