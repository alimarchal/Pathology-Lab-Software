/**
 * Referring-doctor portal, trend charts and patient feedback (Playwright, plain node script).
 *
 *   E2E_CREDS=/path/creds.json BASE_URL=http://127.0.0.1:8815 node tests/e2e/doctor-portal.mjs
 *
 * Needs a THROWAWAY database seeded by tests/e2e/support/DoctorPortalSeed.php (writes the credentials file) and `php artisan serve` on that database
 * with a built frontend. Walks: forced password change, the doctor's home / orders / download / commissions / profile at 390x844 and 1440x900,
 * a rival doctor and a foreign report (404), Urdu RTL, the public feedback form (one use), the patient trend chart, the staff trend panel, vitals,
 * the feedback dashboard and Settings > Report extras. Every page: zero console errors, no horizontal scroll. Screenshots land in
 * docs/screenshots/doctor-portal/ and docs/screenshots/trends/. Exit code 1 when any check fails.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT_DOC = join(ROOT, 'docs', 'screenshots', 'doctor-portal');
const OUT_TR = join(ROOT, 'docs', 'screenshots', 'trends');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8815';
const C = JSON.parse(readFileSync(process.env.E2E_CREDS ?? '/tmp/doctor-portal-creds.json', 'utf8'));
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const SIZES = { phone: [390, 844], desktop: [1440, 900] };
mkdirSync(OUT_DOC, { recursive: true });
mkdirSync(OUT_TR, { recursive: true });

const results = [];
const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};
const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const newPage = async (size = 'desktop', extra = {}) => {
    const [width, height] = SIZES[size];
    const ctx = await browser.newContext({ viewport: { width, height }, locale: 'en-GB', timezoneId: 'Asia/Karachi', acceptDownloads: true, ...extra });
    const p = await ctx.newPage();
    p.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`); });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    return p;
};
const settle = async (p) => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(150); };
const noOverflow = async (p, name) => {
    const o = await p.evaluate(() => ({ sw: document.documentElement.scrollWidth, iw: window.innerWidth }));
    record(o.sw <= o.iw + 1, `no horizontal scroll: ${name}`, `${o.sw} vs ${o.iw}`);
};
const shot = async (p, dir, name) => { await p.screenshot({ path: join(dir, `${name}.png`), fullPage: true }); };
const doctorLogin = async (p, cred) => {
    await p.goto(`${BASE}/doctor/login`);
    await p.getByTestId('doctor-login').fill(cred.login);
    await p.getByTestId('doctor-password').fill(cred.password);
    await p.getByTestId('doctor-submit').click();
    await p.waitForURL((u) => !u.pathname.endsWith('/doctor/login'));
    await settle(p);
};
const pdfOf = async (p, path) => {
    const r = await p.context().request.get(`${BASE}${path}`);
    return { status: r.status(), type: r.headers()['content-type'] ?? '', body: await r.body() };
};

try {
    // ---- 1. first sign-in: forced password change (phone) -------------------------------------------------------------------------
    current = 'fresh doctor';
    let p = await newPage('phone');
    await p.goto(`${BASE}/doctor/login`);
    await settle(p);
    await shot(p, OUT_DOC, 'login-phone');
    await noOverflow(p, 'login 390');
    await doctorLogin(p, C.fresh);
    record(p.url().includes('/doctor/password'), 'temporary password forces the change page first', p.url());
    await shot(p, OUT_DOC, 'forced-password-phone');
    await noOverflow(p, 'forced password 390');
    await p.goto(`${BASE}/doctor/orders`);
    record(p.url().includes('/doctor/password'), 'cannot reach orders before changing the password');
    await p.getByTestId('pw-current').fill(C.fresh.password);
    await p.getByTestId('pw-new').fill('Fresh-Doctor-2026!x');
    await p.getByTestId('pw-confirm').fill('Fresh-Doctor-2026!x');
    await p.getByTestId('pw-submit').click();
    await p.waitForURL((u) => u.pathname === '/doctor' || u.pathname === '/doctor/');
    await settle(p);
    record(true, 'password changed, lands on home');
    await shot(p, OUT_DOC, 'home-empty-phone');
    await p.context().close();

    // ---- 2. Dr Rana: the real thing, both sizes -------------------------------------------------------------------------------------
    for (const size of ['phone', 'desktop']) {
        current = `rana ${size}`;
        p = await newPage(size);
        await doctorLogin(p, C.rana);
        record(new URL(p.url()).pathname.replace(/\/$/, '') === '/doctor', `rana signs in (${size})`, p.url());
        await shot(p, OUT_DOC, `home-${size}`);
        await noOverflow(p, `home ${size}`);

        await p.goto(`${BASE}/doctor/orders`);
        await settle(p);
        const nos = await p.getByTestId('doctor-order').allInnerTexts();
        const joined = nos.join('\n');
        record(nos.length === 9, `rana sees her 9 orders (${size})`, String(nos.length));
        record(!joined.includes('A-0004') && !joined.includes('Dawood'), 'the rival doctor\'s patient is not listed');
        record(joined.includes('A-0001') && joined.includes('A-0002') && joined.includes('A-0003'), 'patients of both branches are listed');
        await shot(p, OUT_DOC, `orders-${size}`);
        await noOverflow(p, `orders ${size}`);

        await p.getByTestId('doctor-search').fill('Dawood');
        await p.getByTestId('doctor-search-go').click();
        await p.waitForURL((u) => u.search.includes('q=Dawood'));
        await settle(p);
        record((await p.getByTestId('doctor-order').count()) === 0, 'searching for the rival\'s patient finds nothing');
        await p.goto(`${BASE}/doctor/orders?stage=ready`);
        await settle(p);
        record((await p.getByTestId('doctor-order').count()) >= 8, 'stage filter: ready');

        const links = await p.getByTestId('doctor-download').count();
        record(links >= 8, `download buttons on ready orders (${size})`, String(links));
        if (size === 'desktop') {
            const href = await p.getByTestId('doctor-download').first().getAttribute('href');
            const got = await pdfOf(p, href);
            record(got.status === 200 && got.type.includes('application/pdf') && got.body.subarray(0, 4).toString() === '%PDF', 'own report downloads as a PDF', `${got.status} ${got.type}`);
            const rival = await pdfOf(p, `/doctor/reports/${C.rival_report}/pdf`);
            record(rival.status === 404, 'a rival doctor\'s report is 404', String(rival.status));
            const bogus = await pdfOf(p, '/doctor/reports/00000000-0000-7000-8000-000000000000/pdf');
            record(bogus.status === 404, 'an unknown report is 404');
            const staff = await pdfOf(p, '/patients');
            record([401, 403, 302].includes(staff.status) || staff.status === 200 && false, 'a doctor cannot open the staff area', String(staff.status));
            const last = await pdfOf(p, `/doctor/reports/${C.last_report}/pdf`);
            writeFileSync('/tmp/doctor-last-report.pdf', last.body);
        }

        await p.goto(`${BASE}/doctor/commissions`);
        await settle(p);
        await shot(p, OUT_DOC, `commissions-${size}`);
        await noOverflow(p, `commissions ${size}`);
        await p.goto(`${BASE}/doctor/profile`);
        await settle(p);
        await shot(p, OUT_DOC, `profile-${size}`);
        await noOverflow(p, `profile ${size}`);

        if (size === 'phone') {
            await p.goto(`${BASE}/doctor/orders`);
            await p.getByRole('button', { name: 'اردو' }).click();
            await settle(p);
            record((await p.locator('html').getAttribute('dir')) === 'rtl', 'Urdu switches the page to RTL');
            await shot(p, OUT_DOC, 'orders-urdu-phone');
            await noOverflow(p, 'orders urdu 390');
            await p.evaluate(() => localStorage.setItem('locale', 'en'));
        }
        await p.getByTestId('doctor-logout').click().catch(() => p.evaluate(() => fetch('/doctor/logout', { method: 'POST' })));
        await p.waitForURL(/doctor\/login/).catch(() => {});
        await p.context().close();
    }

    // ---- 3. the rival doctor sees only his own ------------------------------------------------------------------------------------
    current = 'malik';
    p = await newPage('desktop');
    await doctorLogin(p, C.malik);
    await p.goto(`${BASE}/doctor/orders`);
    await settle(p);
    const mal = (await p.getByTestId('doctor-order').allInnerTexts()).join('\n');
    record(mal.includes('A-0004') && !mal.includes('A-0001') && !mal.includes('Hamid'), 'rival doctor sees only his own patient');
    const cross = await pdfOf(p, `/doctor/reports/${C.own_report}/pdf`);
    record(cross.status === 404, 'and cannot fetch Dr Rana\'s report', String(cross.status));
    await p.context().close();

    // ---- 4. the feedback form (public, no login) ------------------------------------------------------------------------------------
    for (const size of ['phone', 'desktop']) {
        current = `feedback ${size}`;
        p = await newPage(size);
        const url = BASE + new URL(C.feedback[size === 'phone' ? 0 : 2]).pathname;
        await p.goto(url);
        await settle(p);
        record(await p.getByTestId('feedback-stars').isVisible(), `feedback form shows stars (${size})`);
        await shot(p, OUT_DOC, `feedback-${size}`);
        await noOverflow(p, `feedback ${size}`);
        if (size === 'phone') {
            await p.getByRole('radio', { name: /4/ }).click();
            await p.getByTestId('feedback-comment').fill('Clear report, polite staff.');
            await p.getByTestId('feedback-submit').click();
            await p.getByTestId('feedback-thanks').waitFor();
            record(true, 'feedback submitted');
            await shot(p, OUT_DOC, 'feedback-thanks-phone');
            await p.goto(url);
            await settle(p);
            record(await p.getByTestId('feedback-closed').isVisible(), 'the same link cannot be used twice');
            await shot(p, OUT_DOC, 'feedback-used-phone');
        }
        await p.context().close();
    }
    current = 'feedback invalid';
    p = await newPage('phone');
    await p.goto(`${BASE}/feedback/${'a'.repeat(77)}`);
    await settle(p);
    record(await p.getByTestId('feedback-closed').isVisible(), 'a forged link shows the neutral closed page');
    await p.context().close();

    // ---- 5. patient portal: trend chart ------------------------------------------------------------------------------------------------
    current = 'patient trends';
    p = await newPage('phone');
    await p.goto(`${BASE}/portal/login`);
    await p.getByTestId('portal-login').fill(C.patient.login);
    await p.getByTestId('portal-password').fill(C.patient.password);
    await p.getByTestId('portal-submit').click();
    // the form shows the second check only when the server asks for it
    const second = p.getByTestId('portal-second-check');
    await Promise.race([second.waitFor(), p.waitForURL((u) => !u.pathname.includes('/portal/login'))]);
    if (p.url().includes('/portal/login') && (await second.count())) {
        await second.fill(C.patient.dob);
        await p.getByTestId('portal-submit').click();
    }
    await p.waitForURL((u) => !u.pathname.includes('/portal/login'));
    await settle(p);
    const panel = p.getByTestId('portal-trends');
    await panel.waitFor();
    await p.getByTestId('trend-chart').waitFor({ timeout: 10000 }).catch(() => undefined); // drawn after its own request; the checks below still decide
    for (const size of ['phone', 'desktop']) {
        await p.setViewportSize({ width: SIZES[size][0], height: SIZES[size][1] });
        await p.waitForTimeout(250);
        record(await p.getByTestId('trend-chart').isVisible(), `portal shows the trend chart (${size})`);
        const rows = await p.locator('[data-testid="trend-chart"] tbody tr').count();
        record(rows === 6, `the chart table lists all six HbA1c results in one unit (${size})`, String(rows));
        record(/converted/i.test(await panel.innerText()), 'mixed units are converted and the patient is told');
        await panel.scrollIntoViewIfNeeded();
        await shot(p, OUT_TR, `portal-trend-${size}`);
        await noOverflow(p, `portal trends ${size}`);
    }
    await p.context().close();

    // ---- 6. staff: trends + vitals on the patient page, feedback dashboard, settings -----------------------------------------------
    current = 'staff';
    p = await newPage('desktop');
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(C.owner.email);
    await p.getByLabel('Password').fill(C.owner.password);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.includes('/login'));
    await settle(p);
    await p.goto(`${BASE}/lab/patients/${C.patient.id}?tab=results`);
    await settle(p);
    await p.getByTestId('staff-trends').waitFor();
    record(await p.getByTestId('staff-trends').isVisible(), 'staff patient page has the trend panel');
    record(await p.getByTestId('vitals-card').isVisible(), 'and the vitals card');
    await shot(p, OUT_TR, 'staff-patient-trends-desktop');
    await noOverflow(p, 'staff patient desktop');
    await p.goto(`${BASE}/feedback`);
    await settle(p);
    record(await p.getByTestId('feedback-tiles').isVisible(), 'feedback dashboard tiles');
    await shot(p, OUT_DOC, 'feedback-dashboard-desktop');
    await noOverflow(p, 'feedback dashboard desktop');
    await p.goto(`${BASE}/settings/report-extras`);
    await settle(p);
    await shot(p, OUT_TR, 'report-extras-settings-desktop');
    await noOverflow(p, 'report extras desktop');
    await p.close();
    p = await newPage('phone');
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(C.owner.email);
    await p.getByLabel('Password').fill(C.owner.password);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.includes('/login'));
    await settle(p);
    await p.goto(`${BASE}/settings/report-extras`);
    await settle(p);
    await shot(p, OUT_TR, 'report-extras-settings-phone');
    await noOverflow(p, 'report extras 390');
    await p.goto(`${BASE}/feedback`);
    await settle(p);
    await shot(p, OUT_DOC, 'feedback-dashboard-phone');
    await noOverflow(p, 'feedback dashboard 390');
    await p.context().close();

    // ---- 7. the printed report with trend page and plain-language page -------------------------------------------------------------------
    if (existsSync('/tmp/doctor-last-report.pdf')) {
        try {
            execFileSync('pdftoppm', ['-r', '70', '-png', '/tmp/doctor-last-report.pdf', join(OUT_TR, 'printed-report')]);
            record(true, 'printed report rasterised (pages in docs/screenshots/trends)');
        } catch (e) {
            record(false, 'pdftoppm', String(e.message).slice(0, 120));
        }
    }
} catch (e) {
    record(false, `script error in ${current}`, String(e.stack ?? e).slice(0, 400));
}

const consoleProblems = log.filter((l) => !/Failed to load resource: the server responded with a status of (404|403|401|410|422|423|409)/.test(l));
record(consoleProblems.length === 0, 'zero console errors', consoleProblems.slice(0, 5).join(' | '));
await browser.close();
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed}/${results.length} checks passed`);
if (failed) console.log(problems.map((x) => ` - ${x}`).join('\n'));
process.exit(failed ? 1 : 0);
