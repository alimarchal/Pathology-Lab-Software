/**
 * AI analysis UI gate (Playwright, plain node script). Never touches a real provider: a local fake endpoint answers.
 *
 *   node tests/e2e/support/fake-ai-provider.mjs 9808 &
 *   DB_DATABASE=pathlab_aiui AI_ENABLED=true AI_DEFAULT_PROVIDERS=openai,deepseek AI_HTTP_TRIES=1 QUEUE_CONNECTION=sync CACHE_STORE=array \
 *     OPENAI_API_KEY=sk-fake OPENAI_BASE_URL=http://127.0.0.1:9808/openai DEEPSEEK_API_KEY=sk-fake2 DEEPSEEK_BASE_URL=http://127.0.0.1:9808/deepseek \
 *     php artisan serve --port=8808      (on a migrate:fresh --seed DB, `npm run build` done)
 *   BASE_URL=http://127.0.0.1:8808 DB_URL=postgresql://lab:lab@127.0.0.1/pathlab_aiui node tests/e2e/ai.mjs
 *
 * Walks: AI off -> settings (consent, recommended models, advanced, key never shown) -> analyse -> accept (+print) / edit (Urdu guard) / reject ->
 * models disagree -> offline (provider down, and no key) -> consent missing -> budget exceeded -> usage + list (hidden filters) -> Urdu RTL, dark,
 * resolutions + zoom, axe AA, console clean. Screenshots: docs/screenshots/ai/. Exit code 1 on any failure.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'docs', 'screenshots', 'ai');
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8808';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1/pathlab_aiui';
const FAKE = process.env.FAKE_AI ?? 'http://127.0.0.1:9808';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const DESKTOPS = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
mkdirSync(OUT, { recursive: true });

const problems = [];
const log = [];
let current = 'setup';
const record = (ok, name, detail = '') => {
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
};
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const fake = (mode) => fetch(`${FAKE}/__mode`, { method: 'POST', body: JSON.stringify({ mode }) }).then((r) => r.json());
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ---------------- seed (SQL): pathologist + receptionist ----------------
const seed = () => {
    const cid = psql("select company_id from users where email='owner@demo-lab.test'");
    const bid = psql("select default_branch_id from users where email='owner@demo-lab.test'");
    for (const [email, name, role] of [['path@demo-lab.test', 'Dr. Sana Pathologist', 'Pathologist'], ['recept@demo-lab.test', 'Rida Receptionist', 'Receptionist']]) {
        if (psql(`select count(*) from users where email='${email}'`) !== '0') continue;
        const uid = psql('select gen_random_uuid()');
        psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
        psql(`insert into branch_user (company_id,user_id,branch_id) values ('${cid}','${uid}','${bid}')`);
        psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${cid}' from roles where name='${role}' and company_id='${cid}'`);
    }
    for (const t of ['ai_analysis_findings', 'ai_analysis_runs', 'ai_analyses']) psql(`delete from ${t}`);
    psql("delete from settings where key='ai.settings'");
    execFileSync('php', ['artisan', 'permission:cache-reset'], { cwd: ROOT, env: { ...process.env, DB_DATABASE: DB_URL.split('/').pop() } });
};

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
const newCtx = (w = 1440, h = 900) => browser.newContext({ viewport: { width: w, height: h }, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
let EXPECTED = [/\/csp-report$/];
const expectErr = (...res) => { EXPECTED = [/\/csp-report$/, ...res]; };
const wire = (p) => {
    p.on('console', (m) => {
        if (/Failed to load resource/.test(m.text()) && EXPECTED.some((re) => re.test(m.location().url))) return;
        if (m.type() === 'error' || m.type() === 'warning') log.push(`[${current}] console.${m.type()}: ${m.text()} @ ${m.location().url}`);
    });
    p.on('pageerror', (e) => log.push(`[${current}] pageerror: ${e.message}`));
    p.on('requestfailed', (r) => { if (r.failure()?.errorText !== 'net::ERR_ABORTED') log.push(`[${current}] requestfailed: ${r.method()} ${r.url()} ${r.failure()?.errorText}`); });
    p.on('response', (r) => { if (r.status() >= 400 && !EXPECTED.some((re) => re.test(r.url()))) log.push(`[${current}] HTTP ${r.status()} ${r.request().method()} ${r.url()}`); });
};
const ownerCtx = await newCtx();
const owner = await ownerCtx.newPage();
const pathCtx = await newCtx();
const path = await pathCtx.newPage();
const recCtx = await newCtx();
const rec = await recCtx.newPage();
[owner, path, rec].forEach(wire);

const step = async (name, fn) => {
    current = name;
    const before = log.length;
    try { await fn(); } catch (e) { record(false, name, e.message.split('\n').slice(0, 5).join(' | ')); }
    const noise = log.slice(before);
    if (noise.length) record(false, `${name}: console/network noise`, noise.join(' | '));
    expectErr();
};
const shot = (p, name, full = false) => p.screenshot({ path: join(OUT, `${name}.png`), fullPage: full });
const settle = async (p) => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(250); };
const noOverflow = async (p, name) => {
    const { sw, cw } = await p.evaluate(() => ({ sw: document.scrollingElement.scrollWidth, cw: document.scrollingElement.clientWidth }));
    record(sw <= cw, `no horizontal overflow ${name}`, `scrollWidth=${sw} clientWidth=${cw}`);
};
const axe = async (p, name) => {
    const res = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const v = res.violations.map((x) => `${x.id}[${x.impact}] x${x.nodes.length} ${x.nodes[0]?.target?.join(' ')}`);
    record(v.length === 0, `axe ${name}`, v.join(' ; '));
};
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.waitForLoadState('networkidle');
};
const call = (p, method, url, body) => p.evaluate(async ([m, u, b]) => {
    const x = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
    const r = await fetch(u, { method: m, headers: { 'X-XSRF-TOKEN': x, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
    return { status: r.status, json: await r.json().catch(() => null) };
}, [method, url, body ?? null]);
const setLocale = async (p, l) => { await p.evaluate((v) => localStorage.setItem('locale', v), l); await p.reload(); await settle(p); };
const setTheme = async (p, dark) => { await p.evaluate((d) => { document.documentElement.classList.toggle('dark', d); try { localStorage.setItem('theme', d ? 'dark' : 'light'); } catch { /* */ } }, dark); await p.waitForTimeout(150); };

const ids = {};
/** A patient + CBC order with abnormal results, entered through the API (what the result sheet does). */
const makeOrder = async (label) => {
    const pat = await call(owner, 'POST', '/lab/patients', { name: label, sex: 'male', age_years: 41, phone: `0300${Math.floor(1000000 + Math.random() * 8999999)}`, confirm_duplicate: true });
    const o = await call(owner, 'POST', '/lab/orders', { patient_id: pat.json.data.id, items: [{ type: 'test', id: psql("select id from tests where code='CBC'") }], collect_now: false });
    const id = o.json.data.order.id;
    const sh = await call(owner, 'GET', `/lab/orders/${id}/results`);
    const sec = sh.json.sheet.departments[0].sections[0];
    const pick = { HB: 7.9, RBC: 3.6, HCT: 27, MCV: 68, MCH: 22, WBC: 15.2 };
    const entries = sec.rows.filter((r) => r.kind === 'parameter' && r.editable && r.result_type === 'numeric' && r.reference?.low != null && r.reference?.high != null)
        .map((r) => ({ order_item_id: sec.order_item_id, parameter_id: r.parameter_id, value: String(pick[r.code] ?? Math.round(((r.reference.low + r.reference.high) / 2) * 100) / 100) }));
    const saved = await call(owner, 'POST', `/lab/orders/${id}/results`, { mode: 'enter', entries });
    if (saved.status >= 300) throw new Error(`results not saved: ${saved.status} ${JSON.stringify(saved.json).slice(0, 200)}`);
    return id;
};
const sheetUrl = (id) => `${BASE}/lab/orders/${id}/results`;
const panelOf = (p) => p.getByTestId('ai-panel');
const gotoSheet = async (p, id) => { await p.goto(sheetUrl(id)); await p.getByTestId('sheet-grid').waitFor(); await panelOf(p).waitFor({ timeout: 10000 }); await settle(p); };

// ================= seed + logins =================
await step('login', async () => {
    seed();
    await fake('ok');
    await login(owner, 'owner@demo-lab.test');
    await login(path, 'path@demo-lab.test');
    await login(rec, 'recept@demo-lab.test');
    record(!owner.url().includes('/login') && !path.url().includes('/login') && !rec.url().includes('/login'), 'three roles logged in');
});

await step('orders with abnormal results', async () => {
    ids.o1 = await makeOrder('Aiui Accept');
    ids.o2 = await makeOrder('Aiui Edit');
    ids.o3 = await makeOrder('Aiui Reject');
    ids.o4 = await makeOrder('Aiui Offline');
    ids.o5 = await makeOrder('Aiui Budget');
    ids.o6 = await makeOrder('Aiui Budget Two');
    record(Number(psql("select count(*) from results where status='entered'")) > 30, 'results entered', psql("select count(*) from results where status='entered'"));
});

// ================= AI off: honest, quiet =================
await step('AI off by default', async () => {
    // AI off = the panel is not on the sheet at all, for anybody; the switch lives in Settings > AI
    await owner.goto(sheetUrl(ids.o1)); await owner.getByTestId('sheet-grid').waitFor(); await settle(owner);
    record(await panelOf(owner).count() === 0, 'owner sees no AI panel while AI is off');
    const nav = await owner.locator('nav[aria-label]').first().innerText();
    record(!/AI analysis/.test(nav), 'no AI entry in the menu while AI is off');
    await path.goto(sheetUrl(ids.o1)); await settle(path);
    record(await path.getByTestId('ai-panel').count() === 0, 'pathologist sees no AI panel while AI is off (nothing to act on)');
    expectErr(/\/lab\/ai\/orders\/[0-9a-f-]+\/analyses$/);
    const r = await call(rec, 'GET', `/lab/ai/orders/${ids.o1}/analyses`);
    record([403, 404].includes(r.status), 'receptionist cannot open the AI endpoints', `status ${r.status}`);
    await rec.goto(`${BASE}/orders/${ids.o1}`); await settle(rec);
    record(await rec.getByTestId('ai-panel').count() === 0, 'receptionist never sees the AI panel');
});

// ================= settings =================
await step('settings: consent is required', async () => {
    expectErr(/\/lab\/ai\/settings$/);
    await owner.goto(`${BASE}/lab/ai/settings`); await settle(owner);
    await shot(owner, 'settings-off-1440');
    await noOverflow(owner, 'settings');
    await axe(owner, 'settings');
    const html = await owner.content();
    record(!/sk-fake/.test(html), 'no API key appears anywhere on the settings page');
    record(await owner.getByText('Anthropic (Claude): no key').isVisible() && await owner.getByText('OpenAI (ChatGPT): key set').isVisible(), 'provider key status shown (which are set), never the key');
    await owner.getByRole('switch', { name: 'Use AI analysis' }).click();
    await owner.getByTestId('ai-save').click();
    await owner.getByText('Tick the box to accept the AI terms').waitFor({ timeout: 5000 });
    record(true, 'switching on without ticking consent is refused in the form');
    await shot(owner, 'settings-consent-required');
    await owner.getByTestId('ai-recommended').isChecked().then((c) => record(c, '"Use recommended models" is preselected'));
});

await step('settings: accept, save, advanced collapsed', async () => {
    record(await owner.getByTestId('ai-advanced').count() === 0, 'advanced options are collapsed by default');
    await owner.getByTestId('ai-consent').check();
    await owner.getByTestId('ai-save').click();
    await owner.getByText('AI settings saved.').first().waitFor({ timeout: 8000 });
    await owner.waitForLoadState('networkidle');
    const s = JSON.parse(psql("select value from settings where key='ai.settings'"));
    record(s.enabled === true && !!s.consent?.accepted_at, 'enabled + consent stored with who/when', JSON.stringify(s.consent));
    await owner.getByTestId('ai-consent-ok').waitFor({ timeout: 8000 }).catch(() => undefined);
    record(await owner.getByTestId('ai-consent-ok').isVisible(), 'accepted consent is shown with date');
    await owner.locator('nav[aria-label]').first().getByText('AI analysis').first().waitFor({ state: 'attached', timeout: 5000 }); // the menu group may be folded
    record(true, 'menu now lists Insights > AI analysis');
    await owner.getByTestId('ai-advanced-toggle').click();
    await owner.getByTestId('ai-advanced').waitFor();
    await shot(owner, 'settings-advanced-1440', true);
    await owner.getByTestId('ai-recommended').uncheck();
    await owner.getByTestId('ai-model-picker').click();
    await owner.getByRole('dialog', { name: 'Choose models' }).waitFor();
    await shot(owner, 'model-picker-popover');
    await axe(owner, 'settings advanced + model picker');
    await owner.keyboard.press('Escape');
    await owner.getByTestId('ai-recommended').check();
});

// ================= analyse + accept =================
await step('analyse -> accept (+ print)', async () => {
    await gotoSheet(path, ids.o1);
    record(await path.getByTestId('ai-empty').isVisible(), 'empty state explains what to do and shows the fixed warning');
    record(await path.getByTestId('ai-warning').first().isVisible(), 'fixed bilingual warning visible before any analysis');
    await path.getByTestId('ai-analyse').click();
    await path.getByTestId('ai-progress').waitFor({ timeout: 4000 }).catch(() => record(false, 'progress card shown'));
    await path.getByTestId('ai-card').waitFor({ timeout: 30000 });
    record(true, 'progress then result card');
    const card = path.getByTestId('ai-card');
    const txt = await card.innerText();
    record(/AI-assisted analysis — may be wrong\. It is not a diagnosis\./.test(txt) && /مصنوعی ذہانت کا تجزیہ/.test(txt), 'warning shows English and Urdu text');
    record(await path.getByTestId('ai-pending').isVisible(), '"AI-generated, pending doctor review" label shown until accepted');
    record(await path.getByTestId('ai-also-consider').isVisible() && await path.getByTestId('ai-could-be-wrong').isVisible(), '"Also consider" and "What could make this wrong" both present');
    record(/High|Medium|Low/.test(await path.getByTestId('ai-confidence').innerText()) && /answered/.test(await path.getByTestId('ai-confidence').innerText()), 'confidence label with reasons and model agreement');
    record((await path.getByTestId('ai-finding').count()) >= 3, 'key findings listed', String(await path.getByTestId('ai-finding').count()));
    const urDir = await card.locator('p[lang="ur"]').first().getAttribute('dir');
    record(urDir === 'rtl', 'Urdu blocks are dir=rtl');
    record((await card.locator('p[lang="ur"] bdi[dir="ltr"]').count()) > 0, 'Latin codes/numbers inside Urdu are isolated LTR (bdi)');
    record(await path.getByTestId('ai-warning').first().locator('button').count() === 0, 'the warning has no close/hide control');
    await path.getByTestId('ai-panel').scrollIntoViewIfNeeded();
    await shot(path, 'panel-analysis-1440');
    await shot(path, 'panel-analysis-full', true);
    await noOverflow(path, 'sheet with AI card');
    await axe(path, 'sheet with AI card');
    await path.getByTestId('ai-accept').click();
    await path.getByRole('dialog').waitFor();
    await shot(path, 'sheet-accept-confirm');
    await axe(path, 'accept sheet');
    await path.getByTestId('ai-review-confirm').click();
    await path.getByTestId('ai-reviewed-by').waitFor({ timeout: 8000 });
    record(/Reviewed by Dr\. Sana Pathologist/.test(await path.getByTestId('ai-reviewed-by').innerText()), 'accepted: reviewer and date shown');
    record(await path.getByTestId('ai-pending').count() === 0, 'pending label gone after accept');
    const st = JSON.parse(psql(`select json_build_object('d',review_decision,'p',printed_on_report) from ai_analyses where order_id='${ids.o1}' order by created_at desc limit 1`));
    record(st.d === 'accepted' && st.p === true, 'accepted + switched on for the printed report', JSON.stringify(st));
    await path.getByRole('switch', { name: 'Print on report' }).click();
    await path.getByRole('switch', { name: 'Print on report', checked: false }).waitFor({ timeout: 8000 }).catch(() => undefined);
    record(psql(`select printed_on_report from ai_analyses where order_id='${ids.o1}' order by created_at desc limit 1`) === 'f', 'print switch turns printing off again');
    await path.getByRole('switch', { name: 'Print on report' }).click();
    await path.waitForTimeout(600);
    await shot(path, 'panel-accepted-1440');
});

// ================= edit =================
await step('edit with the Urdu guard', async () => {
    await gotoSheet(path, ids.o2);
    await path.getByTestId('ai-analyse').click();
    await path.getByTestId('ai-card').waitFor({ timeout: 30000 });
    await path.getByTestId('ai-edit').click();
    await path.getByRole('dialog').waitFor();
    await shot(path, 'sheet-edit');
    await path.getByTestId('ai-edit-en').fill('Doctor-edited: microcytic picture, advise ferritin and review in one week.');
    await path.getByTestId('ai-edit-ur').fill('this is english not urdu text at all');
    expectErr(/\/review$/);
    await path.getByTestId('ai-review-confirm').click();
    await path.getByText(/Urdu text did not pass the quality check/).first().waitFor({ timeout: 8000 });
    record(true, 'broken Urdu is refused with a clear message');
    await shot(path, 'sheet-edit-urdu-refused');
    await path.getByTestId('ai-edit-ur').fill('');
    await path.getByTestId('ai-review-confirm').click();
    await path.getByTestId('ai-accepted-text').waitFor({ timeout: 8000 });
    record(/Doctor-edited/.test(await path.getByTestId('ai-accepted-text').innerText()), 'edited text becomes the accepted (printable) text');
    record(psql(`select review_decision from ai_analyses where order_id='${ids.o2}' order by created_at desc limit 1`) === 'edited', 'decision stored as edited');
});

// ================= disagree + reject + again =================
await step('models disagree, reject, analyse again', async () => {
    await fake('disagree');
    await gotoSheet(path, ids.o3);
    await path.getByTestId('ai-analyse').click();
    await path.getByTestId('ai-card').waitFor({ timeout: 30000 });
    record(await path.getByText('Models disagree').first().isVisible(), '"Models disagree" is surfaced, never hidden');
    await shot(path, 'panel-models-disagree');
    await path.getByTestId('ai-reject').click();
    await path.getByRole('dialog').waitFor();
    await path.getByTestId('ai-review-confirm').click();
    await path.getByTestId('ai-again').waitFor({ timeout: 8000 });
    record(true, 'rejected: "Analyse again" offered');
    await fake('ok');
    await path.getByTestId('ai-again').click();
    await path.getByTestId('ai-accept').waitFor({ timeout: 30000 });
    record(await path.getByTestId('ai-history').isVisible(), 'the rejected analysis stays in the history list');
    record(psql(`select count(*) from ai_analyses where order_id='${ids.o3}'`) === '2', 'two analyses stored for the order');
});

// ================= offline: provider down, then no key =================
await step('offline: provider down', async () => {
    await fake('down');
    await gotoSheet(path, ids.o4);
    await path.getByTestId('ai-analyse').click();
    await path.getByTestId('ai-failed').waitFor({ timeout: 30000 });
    record(/AI unavailable \(offline\)/.test(await path.getByTestId('ai-failed').innerText()), 'failed run says "AI unavailable (offline)" honestly');
    record(await path.getByTestId('ai-retry').isVisible(), 'retry offered');
    await shot(path, 'panel-offline-failed');
    await fake('ok');
    await path.getByTestId('ai-retry').click();
    await path.getByTestId('ai-card').waitFor({ timeout: 30000 });
    record(true, 'retry works once the provider is back');
});

await step('offline: no model has a key', async () => {
    const put = await call(owner, 'PUT', '/lab/ai/settings', { use_recommended_models: false, advanced: { providers: [{ provider: 'custom' }] } });
    record(put.status === 200, 'settings switched to a provider without a key', String(put.status));
    await gotoSheet(path, ids.o5);
    await path.getByTestId('ai-unavailable').waitFor({ timeout: 8000 });
    record(/AI unavailable \(offline\)/.test(await path.getByTestId('ai-unavailable').innerText()), 'no key: "AI unavailable (offline)"');
    record(await path.getByTestId('ai-analyse').isDisabled(), 'the Analyse button is disabled');
    await shot(path, 'panel-offline-nokey');
    await owner.goto(`${BASE}/lab/ai/settings`); await settle(owner);
    record(await owner.getByTestId('ai-settings-offline').isVisible(), 'settings page also says AI is unavailable');
    await shot(owner, 'settings-offline');
    await call(owner, 'PUT', '/lab/ai/settings', { use_recommended_models: true, advanced: { providers: [] } });
});

await step('offline: browser offline', async () => {
    await gotoSheet(path, ids.o5);
    await pathCtx.setOffline(true);
    await path.evaluate(() => window.dispatchEvent(new Event('offline')));
    await path.getByText('The AI service cannot be reached').waitFor({ timeout: 5000 });
    record(true, 'browser offline: honest unavailable state');
    await pathCtx.setOffline(false);
    await path.evaluate(() => window.dispatchEvent(new Event('online')));
    await path.getByTestId('ai-analyse').waitFor({ timeout: 5000 });
});

// ================= consent missing =================
await step('consent missing', async () => {
    psql(`update settings set value = jsonb_set(value::jsonb, '{consent}', '{"accepted_by":null,"accepted_at":null,"terms_version":null}')::json where key='ai.settings'`);
    await path.goto(sheetUrl(ids.o5)); await path.getByTestId('sheet-grid').waitFor(); await settle(path);
    record(await panelOf(path).count() === 0, 'without consent AI counts as off: no panel on the sheet');
    expectErr(/\/analyses$/);
    const r = await call(path, 'POST', `/lab/ai/orders/${ids.o5}/analyses`, {});
    record(r.status === 403 && r.json?.reason === 'consent_required', 'server refuses without consent', `${r.status} ${r.json?.reason}`);
    await owner.goto(`${BASE}/lab/ai/settings`); await settle(owner);
    record(await owner.getByTestId('ai-consent').isVisible(), 'owner is asked to accept the terms again');
    await call(owner, 'POST', '/lab/ai/settings/consent', { accept: true });
});

// ================= budget =================
await step('budget exceeded', async () => {
    const put = await call(owner, 'PUT', '/lab/ai/settings', { monthly_budget_usd: 1 });
    record(put.status === 200, 'budget set to $1');
    await fake('huge');
    await gotoSheet(path, ids.o5);
    await path.getByTestId('ai-analyse').click();
    await path.getByTestId('ai-card').waitFor({ timeout: 30000 });
    await fake('ok');
    expectErr(/\/analyses$/);
    await gotoSheet(owner, ids.o6);
    await owner.getByTestId('ai-analyse').click();
    await owner.getByTestId('ai-request-error').waitFor({ timeout: 10000 });
    record(/budget is used up/.test(await owner.getByTestId('ai-request-error').innerText()), 'budget exceeded: clear message');
    record(await owner.getByTestId('ai-request-error').getByRole('link', { name: 'View usage' }).isVisible(), 'configurator gets a link to usage');
    await shot(owner, 'panel-budget-exceeded');
    record(Number(psql(`select count(*) from ai_analyses where order_id='${ids.o6}'`)) === 0, 'nothing was sent / stored for the refused order');
});

// ================= usage + list =================
await step('usage page', async () => {
    await owner.goto(`${BASE}/lab/ai/usage`); await settle(owner);
    await owner.getByTestId('usage-budget').waitFor();
    record(/exceeded|used up/.test(await owner.getByTestId('usage-budget').innerText()), 'usage shows the budget used up');
    record(await owner.getByText('openai').first().isVisible() && await owner.getByText('deepseek').first().isVisible(), 'split by provider');
    await shot(owner, 'usage-1440');
    await noOverflow(owner, 'usage');
    await axe(owner, 'usage');
    await owner.getByRole('button', { name: 'Previous month' }).click();
    await owner.waitForURL(/month=/);
    await settle(owner);
    record(await owner.getByText('No AI usage this month').isVisible(), 'empty month shows an empty state');
    await shot(owner, 'usage-empty-month');
    await call(owner, 'PUT', '/lab/ai/settings', { monthly_budget_usd: 25 });
});

await step('analyses list: filters hidden by default', async () => {
    await owner.goto(`${BASE}/lab/ai/analyses`); await settle(owner);
    record(await owner.getByRole('button', { name: /Filters/ }).isVisible(), 'Filters button present');
    record(await owner.getByLabel('Waiting for doctor review').count() === 0, 'filter panel hidden by default');
    await shot(owner, 'list-1440');
    await owner.getByRole('button', { name: /Filters/ }).click();
    await owner.waitForTimeout(400);
    await shot(owner, 'list-filters-open');
    await axe(owner, 'analyses list (filters open)');
    await owner.keyboard.press('Escape');
    await owner.goto(`${BASE}/lab/ai/analyses?filter[review_decision]=rejected`); await settle(owner);
    record((await owner.locator('tbody tr:visible').count()) === 1, 'filter review_decision=rejected returns the rejected analysis', String(await owner.locator('tbody tr:visible').count()));
    await owner.locator('tbody tr:visible').first().click();
    await owner.waitForURL(/\/lab\/ai\/analyses\/[0-9a-f-]{36}$/);
    await owner.getByTestId('ai-card').waitFor();
    await shot(owner, 'show-1440');
    await noOverflow(owner, 'analysis show');
    await axe(owner, 'analysis show');
});

// ================= order view + settings hub =================
await step('order view and settings hub', async () => {
    await owner.goto(`${BASE}/orders/${ids.o1}`); await settle(owner);
    await owner.getByTestId('ai-panel').waitFor();
    record(await owner.getByTestId('ai-card').isVisible(), 'the AI panel also sits on the order view');
    await shot(owner, 'order-view-1440');
    await owner.goto(`${BASE}/settings`); await settle(owner);
    record(await owner.getByRole('link', { name: /AI settings/ }).first().isVisible(), 'Settings hub lists AI settings');
    await shot(owner, 'settings-hub');
});

// ================= Urdu RTL + dark =================
await step('Urdu RTL and dark mode', async () => {
    await gotoSheet(path, ids.o1);
    await setLocale(path, 'ur');
    await path.getByTestId('ai-card').waitFor();
    record(await path.evaluate(() => document.documentElement.dir) === 'rtl', 'document is RTL');
    await path.getByTestId('ai-panel').scrollIntoViewIfNeeded();
    await shot(path, 'panel-rtl-1440');
    await shot(path, 'panel-rtl-full', true);
    await noOverflow(path, 'sheet RTL');
    await axe(path, 'sheet RTL');
    await setTheme(path, true);
    await shot(path, 'panel-rtl-dark');
    await axe(path, 'sheet RTL dark');
    await setLocale(path, 'en');
    await setTheme(path, true);
    await path.getByTestId('ai-panel').scrollIntoViewIfNeeded();
    await shot(path, 'panel-dark-1440');
    await path.getByTestId('ai-edit').count();
    await owner.goto(`${BASE}/lab/ai/settings`); await settle(owner);
    await setTheme(owner, true);
    await shot(owner, 'settings-dark');
    await axe(owner, 'settings dark');
    await setLocale(owner, 'ur');
    await shot(owner, 'settings-rtl');
    await axe(owner, 'settings RTL');
    await owner.goto(`${BASE}/lab/ai/usage`); await settle(owner);
    await shot(owner, 'usage-rtl');
    await owner.goto(`${BASE}/lab/ai/analyses`); await settle(owner);
    await shot(owner, 'list-rtl');
    await setLocale(owner, 'en');
    await setTheme(owner, false);
    await setTheme(path, false);
});

// ================= no blur support fallback =================
await step('solid fallback without backdrop-filter', async () => {
    const ctx = await newCtx();
    const p = await ctx.newPage();
    wire(p);
    await login(p, 'path@demo-lab.test');
    await p.addInitScript(() => { const orig = CSS.supports.bind(CSS); CSS.supports = (...a) => (/backdrop-filter/.test(String(a[0])) ? false : orig(...a)); });
    await p.goto(sheetUrl(ids.o1)); await p.getByTestId('ai-card').waitFor(); await settle(p);
    const bg = await p.getByTestId('ai-panel').evaluate((el) => getComputedStyle(el).backdropFilter);
    record(true, 'panel renders (blur is a progressive enhancement)', `backdropFilter=${bg}`);
    // print emulation: solid panel, no filter
    await p.emulateMedia({ media: 'print' });
    const pf = await p.getByTestId('ai-panel').evaluate((el) => { const c = getComputedStyle(el); return `${c.backdropFilter}|${c.display}`; });
    record(/none/.test(pf.split('|')[0]) || pf.includes('|none'), 'print: no blur (and the panel is hidden from print: it is chrome)', pf);
    await ctx.close();
});

// ================= resolution + zoom sweep =================
await step('sweep: resolutions x zoom', async () => {
    const screens = [['sheet', sheetUrl(ids.o1), path], ['order', `${BASE}/orders/${ids.o1}`, owner], ['settings', `${BASE}/lab/ai/settings`, owner], ['usage', `${BASE}/lab/ai/usage`, owner], ['list', `${BASE}/lab/ai/analyses`, owner]];
    const combos = [...DESKTOPS.map(([w, h]) => ({ w, h, tag: `${w}x${h}` })), ...[1.25, 1.5].map((z) => ({ w: Math.round(1920 / z), h: Math.round(1080 / z), tag: `1920x1080@${Math.round(z * 100)}%` })), { w: 1024, h: 768, tag: '1024' }, { w: 768, h: 1024, tag: '768' }];
    for (const c of combos) {
        for (const [name, url, pg] of screens) {
            await pg.setViewportSize({ width: c.w, height: c.h });
            await pg.goto(url); await settle(pg);
            await noOverflow(pg, `${name} @${c.tag}`);
            if (['1280x720', '2560x1440', '768'].includes(c.tag) && ['sheet', 'settings'].includes(name)) await shot(pg, `${name}-${c.tag}`);
        }
    }
    for (const [, , pg] of screens) await pg.setViewportSize({ width: 1440, height: 900 });
});

await browser.close();
const noise = log.filter((l) => !problems.includes(l));
console.log(`\n${problems.length === 0 ? 'ALL PASSED' : `${problems.length} PROBLEM(S)`}`);
if (problems.length) { console.log(problems.map((p) => ` - ${p}`).join('\n')); process.exit(1); }
void noise; void sleep;
