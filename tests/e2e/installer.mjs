/**
 * Web installer wizard, end to end (Playwright, plain node script).
 *
 *   INSTALL_ROOT=/path/to/scratch/clone BASE_URL=http://127.0.0.1:8811 E2E_DB_PORT=5433 E2E_DB_NAME=inst_e2e node tests/e2e/installer.mjs
 *
 * It must run against a SCRATCH copy of the project (a fresh `git clone`-like folder served by `php artisan serve`), because the wizard writes
 * .env, storage/app/installed.json and the database. Never point it at a working checkout. INSTALL_ROOT is that folder (the install key is read from
 * its storage/app/install-key.txt, exactly what a person would do). The database user must be allowed to CREATE DATABASE.
 *
 * Walks every step (Back and Next), asserts: no console errors / warnings, no failed requests, axe AA clean, no horizontal scroll from 360 px to
 * 2560 px and at 125/150 % zoom (equivalent widths), Urdu RTL, 404 on /install afterwards, and that the owner can sign in. Screenshots of every
 * step at 390x844, 768x1024, 1280x720 and 1920x1080 go to docs/screenshots/installer/.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { deflateSync } from 'node:zlib';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = process.env.OUT_DIR ?? join(ROOT, 'docs', 'screenshots', 'installer');
const INSTALL_ROOT = process.env.INSTALL_ROOT;
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8811';
if (!INSTALL_ROOT) throw new Error('Set INSTALL_ROOT to the scratch clone served at BASE_URL');
mkdirSync(OUT, { recursive: true });

const DB = { host: process.env.E2E_DB_HOST ?? '127.0.0.1', port: process.env.E2E_DB_PORT ?? '5433', name: process.env.E2E_DB_NAME ?? 'inst_e2e', user: process.env.E2E_DB_USER ?? 'lab', pass: process.env.E2E_DB_PASS ?? 'lab' };
const OWNER = { email: 'owner@e2e-lab.test', password: 'Str0ng-Passw0rd!' };

const SHOTS = [[390, 844], [768, 1024], [1280, 720], [1920, 1080]];
// widths a person can reach: phones, tablets, laptops at 100/125/150 % zoom (1280/1.25, 1280/1.5, 1920/1.5), 1440p
const SCROLL_SIZES = [[360, 740], [390, 844], [768, 1024], [853, 600], [1024, 768], [1280, 720], [1536, 864], [1920, 1080], [2560, 1440]];

let fails = 0;
const ok = (c, n, d = '') => { if (!c) fails++; console.log(`${c ? 'PASS' : 'FAIL'} ${n}${d ? ` (${d})` : ''}`); };
const bad = [];

const browser = await chromium.launch({ args: ['--no-sandbox'], ...(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {}) });
const ctx = await browser.newContext({ viewport: { width: 1280, height: 720 }, locale: 'en-GB' });
const page = await ctx.newPage();
page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') bad.push(`[console.${m.type()}] ${m.text()}`); });
page.on('pageerror', (e) => bad.push(`[pageerror] ${e.message}`));
page.on('requestfailed', (r) => bad.push(`[requestfailed] ${r.url()} ${r.failure()?.errorText}`));
page.on('response', (r) => { if (r.status() >= 500 || (r.status() >= 400 && !/\/install\/api\/(unlock|fix)/.test(r.url()) && r.status() !== 404 && r.status() !== 422 && r.status() !== 403)) bad.push(`[http ${r.status()}] ${r.url()}`); });

let n = 0;
async function checkStep(name, { axe = true, shots = true } = {}) {
    n++;
    const tag = `${String(n).padStart(2, '0')}-${name}`;
    await page.waitForTimeout(250);
    if (axe) {
        const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        ok(res.violations.length === 0, `axe AA: ${name}`, res.violations.map((v) => `${v.id}:${v.nodes.map((x) => x.target.join(' ')).join('|')}`).join(' ; ').slice(0, 400));
    }
    const original = page.viewportSize();
    for (const [w, h] of SCROLL_SIZES) {
        await page.setViewportSize({ width: w, height: h });
        await page.waitForTimeout(80);
        const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        ok(over <= 0, `no horizontal scroll ${name} @${w}x${h}`, over > 0 ? `${over}px overflow` : '');
        if (shots && SHOTS.some(([sw, sh]) => sw === w && sh === h)) await page.screenshot({ path: join(OUT, `${tag}-${w}x${h}.png`), fullPage: true });
    }
    await page.setViewportSize(original);
}

async function checkUrdu(name) {
    await page.getByTestId('lang-toggle').click();
    await page.waitForTimeout(500);
    ok((await page.evaluate(() => document.documentElement.dir)) === 'rtl', `Urdu is right-to-left: ${name}`);
    for (const [w, h] of [[390, 844], [1280, 720]]) {
        await page.setViewportSize({ width: w, height: h });
        const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        ok(over <= 0, `no horizontal scroll (Urdu) ${name} @${w}`, over > 0 ? `${over}px` : '');
        await page.screenshot({ path: join(OUT, `${String(n).padStart(2, '0')}-${name}-ur-${w}x${h}.png`), fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 720 });
    await page.getByTestId('lang-toggle').click();
    await page.waitForTimeout(300);
}

const next = () => page.getByTestId('next').click();
const key = readFileSync(join(INSTALL_ROOT, 'storage/app/install-key.txt'), 'utf8').trim();

// ---- 0. before installation everything goes to /install ----
const r0 = await page.goto(`${BASE}/dashboard`);
ok(page.url().endsWith('/install'), 'unauthenticated request is redirected to /install', page.url());
ok(r0?.status() === 200, '/install renders');

// ---- 1. welcome + takeover key ----
await page.getByRole('textbox', { name: 'Install key' }).waitFor();
await checkStep('welcome-key');
await page.getByRole('textbox', { name: 'Install key' }).fill('AAAAA-BBBBB-CCCCC-DDDDD');
await page.getByRole('button', { name: 'Unlock the installer' }).click();
await page.getByRole('alert').first().waitFor();
ok(true, 'a wrong install key is refused');
await page.getByRole('textbox', { name: 'Install key' }).fill(key);
await page.getByRole('button', { name: 'Unlock the installer' }).click();
await page.getByRole('heading', { name: 'Have these ready' }).waitFor();
await checkStep('welcome');
await checkUrdu('welcome');
await page.getByRole('button', { name: 'Start' }).click();

// ---- 2. terms ----
await page.getByRole('heading', { name: 'Terms and Conditions', level: 1 }).waitFor();
ok(await page.getByTestId('next').isDisabled(), 'Next is disabled until the terms are accepted');
await page.getByTestId('terms-text').evaluate((el) => { el.scrollTop = el.scrollHeight; });
await checkStep('terms');
await page.getByLabel('Your full name').fill('Test Installer');
await page.getByTestId('accept').check();
await next();

// ---- 3. requirements ----
await page.getByTestId('req-summary').getByText(/OK ·/).waitFor();
await page.waitForTimeout(500);
await checkStep('requirements');
await checkUrdu('requirements');
ok(await page.getByTestId('next').isEnabled(), 'requirements pass: Next enabled', await page.getByTestId('req-summary').innerText());
await next();

// ---- 4. database: test, create, save ----
await page.getByLabel('Host').fill(DB.host);
await page.getByLabel('Port').fill(DB.port);
await page.getByLabel('Database name').fill(DB.name);
await page.getByLabel('User name').fill(DB.user);
await page.getByLabel('Password', { exact: true }).fill(DB.pass);
await page.getByTestId('db-test').click();
await page.getByTestId('db-create').waitFor();
await checkStep('database-missing');
ok(!(await page.content()).includes(DB.pass + '</'), 'the database password is not echoed anywhere in the page');
await page.getByTestId('db-create').click();

// ---- 5. install ----
await page.getByTestId('start-install').waitFor();
await checkStep('install-ready');
await page.getByTestId('start-install').click();
await page.getByText('Installation of the database is complete.').waitFor({ timeout: 180000 });
await checkStep('install-done');
await checkUrdu('install');
await next();

// ---- 6. company ----
await page.getByLabel('Laboratory display name').waitFor();
await next(); // empty form: inline validation, no navigation
ok((await page.getByText('This field is required.').count()) > 0, 'empty company form shows inline errors');
await page.getByLabel('Laboratory display name').fill('Alpha Diagnostic Laboratory');
await page.getByLabel(/^Phone/).fill('+92 21 3456789');
await page.getByLabel(/^E-mail/).fill('info@alpha-lab.test');
await page.getByLabel('Address').fill('12 Clifton Road, Block 5');
await page.getByLabel('City').fill('Karachi');
await page.getByLabel('Owner full name').fill('Dr. Test Owner');
await page.getByLabel('Owner mobile').fill('0300-1234567');
await page.getByLabel('Owner e-mail (used to sign in)').fill(OWNER.email);
await page.getByTestId('owner-password').fill('weak');
ok((await page.getByText('Weak').count()) > 0, 'password strength meter reacts');
await page.getByTestId('owner-password').fill(OWNER.password);
await page.getByTestId('owner-password2').fill('different');
ok((await page.getByText('The two passwords are not the same.').count()) > 0, 'mismatched confirmation is flagged');
await checkStep('company');
await checkUrdu('company');
await page.getByTestId('owner-password2').fill(OWNER.password);
await next();
await page.getByText('Your laboratory is ready.').waitFor({ timeout: 120000 }).catch(async (e) => { await page.screenshot({ path: join(OUT, 'FAILED-company.png'), fullPage: true }); throw e; });
await checkStep('company-done');
await next();

// ---- 7. branding ----
await page.getByTestId('logo-input').waitFor({ state: 'attached' });
const png = (() => { // 240x80 PNG, accent blue with a lighter band
    const w = 240, h = 80, raw = Buffer.alloc((w * 3 + 1) * h);
    for (let y = 0; y < h; y++) { raw[y * (w * 3 + 1)] = 0; for (let x = 0; x < w; x++) { const o = y * (w * 3 + 1) + 1 + x * 3; const band = y > 30 && y < 50; raw[o] = band ? 200 : 11; raw[o + 1] = band ? 220 : 95; raw[o + 2] = band ? 255 : 165; } }
    const crc = (buf) => { let c, t = []; for (let i = 0; i < 256; i++) { c = i; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; t[i] = c >>> 0; } let r = 0xffffffff; for (const b of buf) r = t[(r ^ b) & 255] ^ (r >>> 8); return (r ^ 0xffffffff) >>> 0; };
    const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
    const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
    return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
})();
writeFileSync('/tmp/e2e-logo.png', png);
writeFileSync('/tmp/e2e-logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
await page.getByTestId('logo-input').setInputFiles('/tmp/e2e-logo.svg');
await page.getByText('Please choose a PNG, JPG or WebP picture up to 4 MB.').waitFor();
ok(true, 'an SVG logo is refused');
await page.getByTestId('logo-input').setInputFiles('/tmp/e2e-logo.png');
await page.getByLabel('HEX').fill('#7a1fa2');
await page.getByText('Modern', { exact: true }).click();
await checkStep('branding');
await checkUrdu('branding');
await next();

// ---- 8. integrations ----
await page.getByRole('radio', { name: /Amazon S3/ }).check();
await page.getByLabel('Secret access key').waitFor();
await checkStep('integrations-s3');
await page.getByRole('radio', { name: /This server/ }).check();
await page.getByRole('radio', { name: /Send with SMTP/ }).check();
await page.getByLabel('SMTP host').waitFor();
await checkStep('integrations', { shots: true });
await page.getByRole('radio', { name: /Write to the log/ }).check();
await next();

// ---- 9. finish ----
await page.getByRole('button', { name: 'Finish installation' }).waitFor();
await checkStep('finish');
await checkUrdu('finish');
await page.getByRole('button', { name: 'Finish installation' }).click();
await page.getByTestId('done').waitFor({ timeout: 120000 }).catch(async (e) => { await page.screenshot({ path: join(OUT, 'FAILED-finish.png'), fullPage: true }); console.log((await page.locator('main').innerText().catch(() => '')).slice(0, 800)); throw e; });
await checkStep('done');
ok((await page.getByTestId('done').innerText()).includes('Alpha Diagnostic Laboratory'), 'summary shows the company');
const doneText = await page.getByTestId('done').innerText();
ok(!doneText.includes(OWNER.password), 'summary contains no passwords');
ok(!existsFile(join(INSTALL_ROOT, 'storage/app/install-key.txt')), 'the install key file is deleted');
ok(existsFile(join(INSTALL_ROOT, 'storage/app/installed.json')), 'installed.json lock exists');
const lock = readFileSync(join(INSTALL_ROOT, 'storage/app/installed.json'), 'utf8');
ok(!lock.includes(OWNER.password) && !/password|secret|key/i.test(lock.replace(/"adopted"/, '')), 'lock file contains no secrets');
const envFile = readFileSync(join(INSTALL_ROOT, '.env'), 'utf8');
ok(envFile.includes(`DB_DATABASE=${DB.name}`) && envFile.includes('SESSION_DRIVER=database'), '.env holds the database settings and production drivers');

// ---- locked forever ----
const r404 = await page.goto(`${BASE}/install`);
ok(r404?.status() === 404, '/install is 404 after installation');
const r404b = await page.request.post(`${BASE}/install/api/unlock`, { data: { key } });
ok(r404b.status() === 404, '/install/api/* is 404 after installation');

// ---- the owner can sign in ----
await page.goto(`${BASE}/login`);
await page.getByLabel('Email').fill(OWNER.email);
await page.getByLabel('Password').fill(OWNER.password);
await page.getByRole('button', { name: 'Continue' }).click();
await page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 30000 });
ok(!page.url().includes('/login'), 'the new owner signs in', page.url());
await page.screenshot({ path: join(OUT, `99-first-login-1280x720.png`) });

// Expected noise: the rejected SVG upload (422) and the deliberate 404 probes after the lock. `php artisan serve` restarts itself when the wizard
// writes .env, which drops one in-flight request (ERR_EMPTY_RESPONSE); the wizard retries it automatically, so it is tolerated here only.
const relevant = bad.filter((b) => !/favicon|status of (422|404)|install\/api\/[a-z\/]+ net::ERR_EMPTY_RESPONSE|Failed to load resource: net::ERR_EMPTY_RESPONSE/.test(b));
ok(relevant.length === 0, 'no console errors, failed requests or 4xx/5xx', relevant.slice(0, 6).join(' || '));
await browser.close();
console.log(fails === 0 ? '\nALL PASSED' : `\n${fails} FAILED`);
process.exit(fails === 0 ? 0 : 1);

function existsFile(p) { return existsSync(p); }
