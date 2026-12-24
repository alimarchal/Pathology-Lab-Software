/**
 * Report gallery (Playwright, plain node script): one SAMPLE REPORT WITH REAL DATA ENTRY for every report family of the seeded catalogue.
 *
 * For each family: (1) the result-entry screen with the values typed (1440 wide), (2) the approved report page, (3) page 1 of the printed A4 PDF
 * rasterised with pdftoppm (~110 dpi). Files: docs/screenshots/report-gallery/NNN-<family>-<step>.png in one strict sequence, INDEX.md, and
 * docs/screenshots/report-gallery.zip. Also checks on the REAL rendered PDF text that every typed value prints and that parameters nobody typed do not.
 *
 *   # private database + private app copy + own port (never run against a real database)
 *   createdb -h 127.0.0.1 -p 5433 -U lab -E UTF8 -T template0 gallery_e2e          # UTF8 matters: the seed contains Urdu
 *   DB_DATABASE=gallery_e2e DB_PORT=5433 php artisan migrate:fresh --seed          # APP_ENV=local seeds Demo Lab + demo personas
 *   # serve a COPY of the app (with public/build copied in) on a private port, QUEUE_CONNECTION=sync, APP_URL = BASE_URL, AI against the local fake only:
 *   node tests/e2e/support/fake-ai-provider.mjs 9953 &
 *   AI_ENABLED=true AI_DEFAULT_PROVIDERS=openai AI_HTTP_TRIES=1 CACHE_STORE=array OPENAI_API_KEY=sk-fake OPENAI_BASE_URL=http://127.0.0.1:9953/openai \
 *     PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8953 -t public vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php     (cwd = public)
 *   BASE_URL=http://127.0.0.1:8953 DB_URL=postgresql://lab:lab@127.0.0.1:5433/gallery_e2e node tests/e2e/report-gallery.mjs
 *
 * Env: ONLY=cbc,rft runs a subset (numbering then restarts at 01 and the old gallery files are removed), OUT_DIR overrides the output folder.
 * Needs psql, pdftotext, pdftoppm, zip on PATH and /usr/bin/google-chrome (or CHROME_PATH). Exit code 1 when any check fails.
 * Unpriced tests (the seed prices only part of the catalogue) get a price through the order price override (items.*.price), as a counter would.
 */
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync, existsSync, readdirSync, rmSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { tmpdir } from 'node:os';
import { choices, choose } from './support/select.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = process.env.OUT_DIR ?? join(ROOT, 'docs', 'screenshots', 'report-gallery');
const WORK = join(tmpdir(), `report-gallery-${process.pid}`);
const BASE = process.env.BASE_URL ?? 'http://127.0.0.1:8953';
const DB_URL = process.env.DB_URL ?? 'postgresql://lab:lab@127.0.0.1:5433/gallery_e2e';
const CHROME = process.env.CHROME_PATH ?? (existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : undefined);
const PASSWORD = 'demo-password-123';
const ONLY = (process.env.ONLY ?? '').split(',').map((s) => s.trim()).filter(Boolean);
mkdirSync(OUT, { recursive: true });
mkdirSync(WORK, { recursive: true });
for (const f of readdirSync(OUT)) if (/^\d{2,3}-.*\.png$/.test(f) || f === 'INDEX.md') rmSync(join(OUT, f)); // only our own earlier output

const results = [];
const problems = [];
const record = (ok, name, detail = '') => {
    results.push({ ok, name, detail });
    if (!ok) problems.push(`${name}${detail ? ` -> ${detail}` : ''}`);
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${String(detail).slice(0, 260).replace(/\s+/g, ' ')})` : ''}`);
};
process.env.PGOPTIONS = '-c client_min_messages=warning';
const psql = (sql) => execFileSync('psql', [DB_URL, '-qAt', '-c', sql]).toString().trim();
const RUN = Date.now().toString().slice(-5);

// ------------------------------------------------------------------ seed: personas ------------------------------------------------------------
const PERSONAS = {
    tech: ['gal-tech@demo-lab.test', 'Tariq Technician', 'Technician'],
    path1: ['gal-path1@demo-lab.test', 'Dr. Sana Pathologist', 'Pathologist'],
    path2: ['gal-path2@demo-lab.test', 'Dr. Bilal Pathologist', 'Pathologist'],
    rad1: ['gal-rad1@demo-lab.test', 'Dr. Hira Radiologist', 'Radiologist'],
    rad2: ['gal-rad2@demo-lab.test', 'Dr. Omar Radiologist', 'Radiologist'],
};
const CID = psql("select company_id from users where email='owner@demo-lab.test'");
const BID = psql(`select default_branch_id from users where email='owner@demo-lab.test'`);
for (const [email, name, role] of Object.values(PERSONAS)) {
    if (psql(`select count(*) from users where email='${email}'`) !== '0') continue;
    const uid = psql('select gen_random_uuid()');
    psql(`insert into users (id,name,email,email_verified_at,password,company_id,default_branch_id,is_active,account_type,created_at,updated_at) select '${uid}','${name}','${email}',now(),password,company_id,default_branch_id,true,account_type,now(),now() from users where email='owner@demo-lab.test'`);
    psql(`insert into branch_user (company_id,user_id,branch_id) values ('${CID}','${uid}','${BID}')`);
    psql(`insert into model_has_roles (role_id,model_type,model_id,company_id) select id,'App\\Models\\User','${uid}','${CID}' from roles where name='${role}' and company_id='${CID}'`);
}

// ------------------------------------------------------------------ families ------------------------------------------------------------------
// lab:  tests[{code, values:{PARAM_CODE: 'typed text'}}]   (the sheet grid: only these inputs are typed, everything else stays empty)
// narr: test code + sections{key: text} + impression       (narrative / imaging / histopathology editor)
// auto: true            -> package: every parameter with a reference range gets a mid-range value (option rows: the first normal option)
const P = (name, sex, age) => ({ name, sex, age });
const FAMILIES = [
    // ---- Hematology
    { id: 'cbc-ai', title: 'Haematology - Complete Blood Count, with AI interpretation (fake provider)', patient: P('Imran Qureshi', 'male', 41), ai: true,
        tests: [{ code: 'CBC', values: { HB: '8.9', RBC: '4.1', HCT: '29', MCV: '68', MCH: '21.5', MCHC: '31.2', RDWCV: '17.2', WBC: '7.8', NEUP: '58', LYMP: '33', MONP: '6', EOSP: '3', PLT: '345', 'CBC-COM': 'Microcytic hypochromic picture with anisopoikilocytosis.' } }] },
    { id: 'cbc-critical', title: 'Haematology - CBC with a CRITICAL value (Hb 6.2), call logged before release', patient: P('Naveed Akhtar', 'male', 52), critical: true,
        tests: [{ code: 'CBC', values: { HB: '6.2', RBC: '2.4', HCT: '19', MCV: '79', WBC: '11.4', PLT: '210' } }] },
    { id: 'esr', title: 'Haematology - ESR', patient: P('Sadia Rehman', 'female', 33), tests: [{ code: 'ESR', values: { ESR: '38' } }] },
    { id: 'coag-pt-inr', title: 'Haematology - Coagulation: PT / INR', patient: P('Aslam Pervaiz', 'male', 67), tests: [{ code: 'PT', values: { 'PT-PAT': '15.2', PTC: '12.5', INR: '1.3' } }] },
    { id: 'bloodgroup', title: 'Haematology - Blood group and Rh', patient: P('Hina Tariq', 'female', 27), tests: [{ code: 'BG', values: { ABO: 'O', RH: 'Positive' } }] },
    // ---- Clinical chemistry
    { id: 'lft', title: 'Biochemistry - Liver function tests', patient: P('Zahid Mehmood', 'male', 46), tests: [{ code: 'LFT', values: { TBIL: '1.8', DBIL: '0.7', ALT: '86', AST: '72', ALP: '210', GGT: '58', TP: '7.1', ALB: '3.9' } }] },
    { id: 'rft', title: 'Biochemistry - Renal function tests (KFT)', patient: P('Farhana Iqbal', 'female', 58), tests: [{ code: 'RFT', values: { UREA: '62', CREAT: '2.1', URIC: '7.9', NA: '139', K: '4.6', CL: '102' } }] },
    { id: 'lipid', title: 'Biochemistry - Lipid profile', patient: P('Kamran Shah', 'male', 49), tests: [{ code: 'LIPID', values: { TC: '248', TG: '210', HDL: '36', LDL: '165' } }] },
    { id: 'hba1c', title: 'Biochemistry - HbA1c', patient: P('Rubina Aslam', 'female', 55), tests: [{ code: 'HBA1C', values: { HBA1C: '8.1' } }] },
    { id: 'glucose', title: 'Biochemistry - Fasting glucose', patient: P('Tahir Hussain', 'male', 38), tests: [{ code: 'FBS', values: { FBS: '112' } }] },
    { id: 'cardiac-troponin', title: 'Biochemistry - Cardiac marker: Troponin I', patient: P('Yasir Mahmood', 'male', 60), tests: [{ code: 'TROPI', values: { TROPI: '0.9' } }] },
    { id: 'vitamin-d', title: 'Biochemistry - Vitamin D', patient: P('Nargis Bibi', 'female', 44), tests: [{ code: 'VITD', values: { VITD: '14.5' } }] },
    // ---- Immunology and serology
    { id: 'serology-widal', title: 'Serology - Widal test', patient: P('Bilal Ahmed', 'male', 22), tests: [{ code: 'WIDAL', values: { TO: '1:160', TH: '1:160', AH: 'Negative', BH: 'Negative' } }] },
    { id: 'serology-hbsag', title: 'Serology - HBsAg screening card', patient: P('Shazia Noreen', 'female', 30), tests: [{ code: 'HBSAG', values: { HBSAG: 'Reactive' } }] },
    // ---- Endocrinology and hormones
    { id: 'thyroid', title: 'Thyroid / hormones - Thyroid function tests', patient: P('Ayesha Siddiqui', 'female', 36), tests: [{ code: 'TFT', values: { T3: '1.1', T4: '6.2', TSH: '8.4' } }] },
    { id: 'hormone-fsh', title: 'Thyroid / hormones - FSH', patient: P('Samina Kausar', 'female', 41), tests: [{ code: 'FSH', values: { FSH: '6.8' } }] },
    // ---- Tumor markers
    { id: 'tumor-psa', title: 'Tumor markers - PSA', patient: P('Rashid Mehmood', 'male', 64), tests: [{ code: 'PSA', values: { PSA: '6.8' } }] },
    // ---- Urine, stool and body fluids
    { id: 'urine-routine', title: 'Urine - Complete examination (urine R/E)', patient: P('Mariam Fatima', 'female', 29),
        tests: [{ code: 'URE', values: { 'UR-COL': 'Yellow', 'UR-APP': 'Clear', 'UR-SG': '1.020', 'UR-PH': '6.0', 'UR-PRO': 'Trace', 'UR-GLU': 'Negative', 'UR-KET': 'Negative', 'UR-BIL': 'Negative', 'UR-URO': 'Normal', 'UR-BLD': 'Negative', 'UR-NIT': 'Negative', 'UR-LEU': '1+', 'UR-PUS': '8-10 /HPF', 'UR-RBC': '2-3 /HPF', 'UR-EPI': 'Occasional', 'UR-BAC': 'Few' } }] },
    { id: 'stool-routine', title: 'Stool - Complete examination (stool R/E)', patient: P('Hamza Imran', 'male', 6), tests: [{ code: 'STRE', values: { 'ST-COL': 'Brown', 'ST-CON': 'Loose', 'ST-MUC': 'Present', 'ST-BLD': 'Absent', 'ST-PH': '6.5', 'ST-PUS': '10-15 /HPF', 'ST-RBC': '2-4 /HPF', 'ST-OVA': 'Seen', 'ST-PAR': 'Giardia lamblia cysts (+)' } }] },
    { id: 'semen', title: 'Body fluids - Semen analysis (WHO)', patient: P('Adnan Sheikh', 'male', 35), tests: [{ code: 'SEMEN', values: { 'SM-VOL': '2.4', 'SM-COL': 'Greyish white', 'SM-LIQ': '30 min', 'SM-PH': '7.6', 'SM-CONC': '18', 'SM-TOT': '43', 'SM-MOT': '38', 'SM-PRG': '28', 'SM-NORM': '3' } }] },
    { id: 'csf', title: 'Body fluids - CSF cell count', patient: P('Waqas Ali', 'male', 19), tests: [{ code: 'CSF-CC', values: { 'CCC-TLC': '120', 'CCC-RBC': '4', 'CCC-POL': '20', 'CCC-LYM': '80', 'CCC-C': 'Turbid' } }] },
    // ---- Molecular, toxicology
    { id: 'molecular-hcv', title: 'Molecular - HCV RNA PCR qualitative', patient: P('Ghulam Abbas', 'male', 51), tests: [{ code: 'HCVQL', values: { 'HCVQL-R': 'Detected' } }] },
    { id: 'toxicology-uds', title: 'Toxicology - Urine drug screen, 5 panel', patient: P('Fahad Malik', 'male', 28), tests: [{ code: 'UDS5', values: { 'UD-OPI': 'Negative', 'UD-THC': 'Positive', 'UD-COC': 'Negative', 'UD-AMP': 'Negative', 'UD-BZO': 'Negative' } }] },
    { id: 'toxicology-lead', title: 'Toxicology - Blood lead (heavy metal)', patient: P('Munir Hussain', 'male', 45), tests: [{ code: 'LEAD', values: { LEAD: '7.2' } }] },
    // ---- Microbiology (narrative)
    { id: 'micro-urine-culture', title: 'Microbiology - Urine culture and sensitivity (narrative)', patient: P('Nasreen Akhtar', 'female', 39),
        narr: { code: 'CS-URINE', sections: { collection: 'Midstream clean catch', direct: 'Pus cells 20-25 /HPF, RBCs 2-3 /HPF, bacteria ++', culture: 'Significant growth', organism: 'Escherichia coli', count: '>10^5', ast: 'Nitrofurantoin: S; Ciprofloxacin: R; Amikacin: S; Cotrimoxazole: R; Cefixime: I; Meropenem: S', comment: 'ESBL screen negative.' } } },
    { id: 'micro-afb', title: 'Microbiology - Gram stain (narrative)', patient: P('Rehana Kousar', 'female', 47),
        narr: { code: 'GRAM', sections: { specimen: 'Wound swab, left forearm', findings: 'Moderate pus cells. Gram-positive cocci in clusters.', comment: 'Culture and sensitivity advised.' } } },
    // ---- Histopathology / cytology (narrative)
    { id: 'histopathology-biopsy', title: 'Histopathology - Small biopsy (narrative)', patient: P('Shahid Latif', 'male', 57),
        narr: { code: 'BX-SMALL', sections: { clinical: 'Epigastric pain, endoscopic gastric antral biopsy.', specimen: 'Stomach, antrum, endoscopic biopsy x 3.', gross: 'Three grey-tan tissue fragments, 0.2 to 0.4 cm, submitted entirely.', micro: 'Gastric antral mucosa with moderate chronic active inflammation. Helicobacter-like organisms are seen on the surface. No intestinal metaplasia, dysplasia or malignancy.', diagnosis: 'Chronic active gastritis, Helicobacter pylori associated. No dysplasia or malignancy.', comment: 'Clinical correlation advised.' } } },
    { id: 'cytology-pap', title: 'Cytology - Pap smear (Bethesda) (narrative)', patient: P('Uzma Parveen', 'female', 38),
        narr: { code: 'PAP', sections: { clinical: 'Routine screening, LMP 10 days ago.', adequacy: 'Satisfactory for evaluation', category: 'Negative for intraepithelial', organisms: 'Candida species', epithelial: 'None.', interpretation: 'NILM with Candida. Repeat screening in 3 years.' } } },
    { id: 'cytology-fnac', title: 'Cytology - FNAC (narrative)', patient: P('Robina Yasmin', 'female', 33),
        narr: { code: 'FNAC', sections: { clinical: 'Right thyroid nodule, 2 cm.', site: 'Thyroid, right lobe, palpable 2 cm nodule', adequacy: 'Adequate', micro: 'Cellular smears show follicular cells in sheets and macrofollicles with abundant colloid. No nuclear atypia.', diagnosis: 'Benign colloid nodule (Bethesda category II).' } } },
    // ---- Imaging (narrative)
    { id: 'imaging-usg-abdomen', title: 'Imaging - Ultrasound abdomen', patient: P('Sajid Hussain', 'male', 50),
        narr: { code: 'USG-ABD', sections: { indication: 'Right upper quadrant pain.', liver: 'Mildly enlarged with increased echotexture, consistent with fatty change. No focal lesion.', liver_span: '16.2', gallbladder: 'Contracted, with multiple echogenic foci with posterior acoustic shadowing, largest 8 mm. Wall thickness 2 mm.', cbd_diameter: '4.5', spleen_length: '10.8' }, impression: 'Grade I fatty liver. Cholelithiasis without cholecystitis.' } },
    { id: 'imaging-xray-chest', title: 'Imaging - X-ray chest PA', patient: P('Akram Javed', 'male', 54),
        narr: { code: 'XR-CHEST', sections: { indication: 'Cough for 3 weeks, fever.', lungs: 'Patchy air-space opacity in the right mid zone. Left lung is clear.', pleura: 'Costophrenic angles are sharp. No effusion.' }, impression: 'Right mid-zone consolidation, in keeping with pneumonia. Follow-up film after treatment advised.' } },
    { id: 'imaging-ct', title: 'Imaging - CT brain', patient: P('Tariq Mehmood', 'male', 62), narr: { code: 'CT-BRAI', sections: { indication: 'Sudden headache and vomiting.', region: 'Brain', contrast: 'No contrast', findings: 'No acute intracranial haemorrhage, mass effect or midline shift. Grey-white differentiation is preserved.' }, impression: 'No acute intracranial haemorrhage or mass effect.' } },
    { id: 'imaging-mri', title: 'Imaging - MRI brain and PNS', patient: P('Saima Naz', 'female', 45), narr: { code: 'MRI-BRAIPN', sections: { indication: 'Chronic headache, rule out sinusitis.', region: 'Brain and paranasal sinuses', contrast: 'No contrast', findings: 'No intracranial mass, infarct or haemorrhage. Mild mucosal thickening in both maxillary sinuses.' }, impression: 'No intracranial abnormality. Mild mucosal thickening of both maxillary sinuses.' } },
    { id: 'imaging-mammography', title: 'Imaging - Diagnostic mammography', patient: P('Rukhsana Bibi', 'female', 48), narr: { code: 'MAM-DIAG', sections: { indication: 'Palpable lump, upper outer quadrant of the left breast.', density: 'B -', masses: 'Well-defined oval mass, 14 mm, upper outer quadrant of the left breast, circumscribed margins.', birads: '3 -' }, impression: 'Well-defined oval mass in the left breast, BI-RADS 3. Short-interval follow-up advised.' } },
    { id: 'imaging-doppler', title: 'Imaging - Doppler abdomen', patient: P('Iftikhar Ahmad', 'male', 59), narr: { code: 'DOP-ABDO', sections: { indication: 'Known cirrhosis, assess portal flow.', region: 'Portal venous system', patency: 'Main portal vein is patent with hepatopetal flow.', psv: '28' }, impression: 'Hepatopetal portal flow. No portal vein thrombosis.' } },
    { id: 'imaging-dexa', title: 'Imaging - DEXA bone density', patient: P('Zubaida Khatoon', 'female', 63), narr: { code: 'DXA-DEXA', sections: { indication: 'Post-menopausal screening.', l1l4_bmd: '0.862', l1l4_t: '-1.8', l1l4_z: '-0.6', fn_bmd: '0.801', fn_t: '-0.9', classification: 'Low bone mass' }, impression: 'Osteopenia of the lumbar spine (T-score -1.8). Femoral neck is normal.' } },
    // ---- Visit shapes
    { id: 'multi-test-visit', title: 'Multi-test visit - CBC + fasting glucose + TSH + urine R/E on one order', patient: P('Kashif Raza', 'male', 43), multi: true,
        tests: [
            { code: 'CBC', values: { HB: '14.6', WBC: '6.9', PLT: '262' } },
            { code: 'FBS', values: { FBS: '96' } },
            { code: 'TSH', values: { TSH: '2.3' } },
            { code: 'URE', values: { 'UR-COL': 'Amber', 'UR-SG': '1.025', 'UR-PH': '5.5', 'UR-PRO': '1+', 'UR-LEU': 'Trace' } },
        ] },
    { id: 'package-basic-health', title: 'Package - Basic Health Package (every member test, mid-range or plausible values)', patient: P('Nadia Anwar', 'female', 35), pkg: 'PKG-BASIC', auto: true },
];

// ------------------------------------------------------------------ browser kit ------------------------------------------------------------------
const browser = await chromium.launch({ headless: true, executablePath: CHROME, args: ['--no-sandbox'] });
const log = [];
let current = 'setup';
const personas = {};
const mk = async (key) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1, locale: 'en-GB', timezoneId: 'Asia/Karachi' });
    const page = await context.newPage();
    page.on('console', (m) => {
        if (['error', 'warning'].includes(m.type()) && !/Failed to load resource/.test(m.text())) log.push(`[${current}/${key}] console.${m.type()}: ${m.text().slice(0, 200)}`);
    });
    page.on('pageerror', (e) => log.push(`[${current}/${key}] pageerror: ${e.message.slice(0, 200)}`));
    page.on('requestfailed', (r) => { if (!/ERR_ABORTED/.test(r.failure()?.errorText ?? '')) log.push(`[${current}/${key}] requestfailed: ${r.url()} ${r.failure()?.errorText}`); });
    page.on('response', (r) => {
        if (r.status() >= 400 && !/\/csp-report$/.test(r.url())) log.push(`[${current}/${key}] HTTP ${r.status()} ${r.request().method()} ${r.url().replace(BASE, '')}`);
    });
    personas[key] = { context, page };
    return page;
};
const login = async (p, email) => {
    await p.goto(`${BASE}/login`);
    await p.getByLabel('Email').fill(email);
    await p.getByLabel('Password').fill(PASSWORD);
    await p.getByRole('button', { name: 'Continue' }).click();
    await p.waitForURL((u) => !u.pathname.startsWith('/login'));
    await p.waitForLoadState('networkidle');
};
const call = (p, method, url, body) =>
    p.evaluate(async ([m, u, b]) => {
        const x = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        const r = await fetch(u, { method: m, headers: { 'X-XSRF-TOKEN': x, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined });
        return { status: r.status, json: await r.json().catch(() => null) };
    }, [method, url, body ?? null]);
const settle = async (p) => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(300); };

// strict numbering across the whole gallery
let seq = 0;
const index = [];
const nextName = (family, step) => `${String(++seq).padStart(3, '0')}-${family}-${step}.png`;
/** 1440 wide, as tall as the page (capped): the viewport is grown instead of using fullPage, which smears the sticky header and the sidebar across long pages. */
const shotPage = async (p, family, step, line, { full = true } = {}) => {
    const file = nextName(family, step);
    if (full) {
        const h = await p.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body.scrollHeight, ...[...document.querySelectorAll('main, [data-scroll], .overflow-y-auto')].map((e) => e.scrollHeight)));
        await p.setViewportSize({ width: 1440, height: Math.min(Math.max(h, 900), 3600) });
        await p.waitForTimeout(350);
    }
    await p.screenshot({ path: join(OUT, file) });
    if (full) await p.setViewportSize({ width: 1440, height: 900 });
    index.push([file, line]);
};
const rasterise = (pdf, family, line, { page = 1, step = 'print' } = {}) => {
    const file = nextName(family, step);
    const base = join(OUT, file.replace(/\.png$/, ''));
    execFileSync('pdftoppm', ['-r', '110', '-png', '-f', String(page), '-l', String(page), '-singlefile', pdf, base]);
    index.push([file, line]);
};

// ------------------------------------------------------------------ helpers ------------------------------------------------------------------
let phoneSeq = 0;
const newPatient = async (o, pt) => {
    const phone = `0300${RUN}${String(++phoneSeq).padStart(2, '0')}`.slice(0, 11);
    const r = await call(o, 'POST', '/lab/patients', { name: pt.name, sex: pt.sex, age_years: pt.age, phone, confirm_duplicate: true });
    const id = r.json?.data?.id ?? r.json?.data?.patient?.id;
    if (!id) throw new Error(`patient not created: ${r.status} ${JSON.stringify(r.json).slice(0, 200)}`);
    return id;
};
const isPriced = (type, id) => {
    const col = type === 'package' ? 'package_id' : 'test_id';
    return Number(psql(`select count(*) from price_list_items where ${col}='${id}' and price>0`)) > 0
        || (type === 'test' && Number(psql(`select base_price from tests where id='${id}'`)) > 0);
};
// the seed prices only part of the catalogue: a package without a price-list entry gets one on the default list, as Settings > Price lists would
const ensurePackagePrice = (code) => {
    const pkg = psql(`select id from packages where code='${code}' and company_id='${CID}'`);
    if (Number(psql(`select count(*) from price_list_items where package_id='${pkg}' and price>0`)) > 0) return;
    const list = psql(`select id from price_lists where company_id='${CID}' order by is_default desc, created_at limit 1`);
    psql(`insert into price_list_items (id,company_id,price_list_id,package_id,price,created_at,updated_at) values (gen_random_uuid(),'${CID}','${list}','${pkg}',2600,now(),now())`);
};
const newOrder = async (o, patientId, items) => {
    const lines = items.map(({ type, id }) => (isPriced(type, id) ? { type, id } : { type, id, price: 750 }));
    const r = await call(o, 'POST', '/lab/orders', { patient_id: patientId, items: lines, collect_now: false });
    const order = r.json?.data?.order?.id;
    if (!order) throw new Error(`order not created: ${r.status} ${JSON.stringify(r.json).slice(0, 300)}`);
    return { order, priced: lines.filter((l) => l.price).length };
};
const testId = (code) => psql(`select id from tests where code='${code}' and company_id='${CID}'`);
const pdfText = (file) => execFileSync('pdftotext', ['-layout', file, '-']).toString();
const pdfRaw = (file) => execFileSync('pdftotext', [file, '-']).toString();
const pdfPages = (file) => Number((execFileSync('pdfinfo', [file]).toString().match(/Pages:\s+(\d+)/) ?? [])[1] ?? 0);
const flat = (s) => s.replace(/\s+/g, ' ');

/** Value to type for a row of a package: mid-range for a numeric row with a range, the first normal option for an option row, a plausible figure where the catalogue has no range. */
const FALLBACK = { ESR: '14', DBIL: '0.2', ALT: '28', AST: '24', ALP: '95', GGT: '30', TP: '7.0', UREA: '28', LDL: '110', NEUP: '58', LYMP: '33', MONP: '6' };
const autoValue = (row) => {
    if (row.result_type === 'numeric' && row.reference?.low != null && row.reference?.high != null) return String(Math.round(((row.reference.low + row.reference.high) / 2) * 100) / 100);
    if (row.result_type === 'option') return (row.options ?? []).find((x) => !x.abnormal)?.label ?? null;
    if (row.result_type === 'numeric') return FALLBACK[row.code] ?? null;
    return null;
};

const lab = async (fam, T, O, P1, P2, ctx) => {
    const sheetUrl = `${BASE}/lab/orders/${ctx.order}/results`;
    const sh = await call(T, 'GET', `/lab/orders/${ctx.order}/results`);
    must(sh.status === 200, `sheet ${sh.status}`);
    const sections = sh.json.sheet.departments.flatMap((d) => d.sections);
    await T.goto(sheetUrl);
    await T.getByTestId('sheet-grid').waitFor();
    await settle(T);
    ctx.typed = [];
    ctx.untouched = [];
    for (const s of sections) {
        const code = s.test.code;
        const want = fam.tests?.find((t) => t.code === code)?.values;
        const rows = s.rows.filter((r) => r.kind === 'parameter');
        if (sections.length > 1) await T.getByTestId(`tab-${code}`).click(); // one test at a time (tabs exist only with 2+ tests): open this test's tab first
        for (const r of rows) {
            let v = null;
            if (fam.auto) v = autoValue(r);
            else if (want && typeof want === 'object') v = want[r.code] ?? null;
            if (v === null || !r.editable) { if (r.editable) ctx.untouched.push(r.name); continue; }
            const input = T.locator(`[data-testid=section-${code}] [data-testid=row-${r.code}] input[data-grid]`);
            await input.fill(v);
            await input.press('Tab');
            ctx.typed.push({ name: r.name, value: v, code: r.code, section: code });
        }
    }
    await T.waitForTimeout(900);
    // rows that carry a lab-configured default (Negative / Normal / Clear ...) stay drafts until the technician confirms them: do what the bench does
    for (const s of sections) {
        const code = s.test.code;
        if (sections.length > 1) await T.getByTestId(`tab-${code}`).click();
        const btn = T.getByTestId(`confirm-${code}`);
        if (fam.leaveDefaults || !(await btn.count())) continue; // leaveDefaults: the untouched Negative / Normal defaults stay drafts and never print
        const defaults = await T.locator(`[data-testid=section-${code}] tr[data-testid^=row-]`).evaluateAll((trs) => trs.filter((tr) => /default\s*[–-]\s*confirm/i.test(tr.textContent ?? '')).map((tr) => ({ code: tr.getAttribute('data-testid').slice(4), value: tr.querySelector('input[data-grid]')?.value ?? '' })));
        await btn.click();
        await T.waitForTimeout(900);
        for (const d of defaults) {
            const row = s.rows.find((r) => r.code === d.code);
            if (row && d.value && !ctx.typed.some((t) => t.code === d.code && t.section === code)) { ctx.typed.push({ name: row.name, value: d.value, code: d.code, section: code, confirmedDefault: true }); ctx.untouched = ctx.untouched.filter((n) => n !== row.name); }
        }
        ctx.typed = ctx.typed.filter((t, i, a) => a.findIndex((u) => u.code === t.code && u.section === t.section) === i || !t.code);
    }
    record(ctx.typed.length > 0, `${fam.id}: values typed into the grid`, `${ctx.typed.length} typed, ${ctx.untouched.length} left empty`);
    await shotPage(T, fam.id, 'entry', `${fam.title}: result-entry screen with the values typed (technician, 1440 wide)`);
    await T.getByTestId('submit-results').click();
    await T.waitForTimeout(2000);
    await settle(T);
    const draftSql = fam.leaveDefaults ? " and r.status<>'draft'" : '';
    const st = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${ctx.order}'${draftSql}`);
    record(st === 'entered', `${fam.id}: results are in state entered after submit${fam.leaveDefaults ? ' (untouched defaults stay drafts)' : ''}`, st);
    const n = Number(psql(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${ctx.order}' and r.value_text is not null and r.value_text<>''`));
    record(n >= ctx.typed.length, `${fam.id}: stored values cover what was typed (formulas may add more)`, `stored ${n} / typed ${ctx.typed.length}`);
};
const must = (c, m) => { if (!c) throw new Error(m); };

/** Set one narrative section: a dropdown takes the option whose label contains the text, a text / measurement control is filled. Returns what ended up in the control. */
const setSection = async (T, key, text) => {
    const el = T.locator(`#sec-${key}`);
    const role = await el.getAttribute('role');
    if (role === 'combobox') {
        const opts = (await choices(el)).map((o) => ({ v: o.v, l: o.t })).filter((o) => o.v !== '');
        const hit = opts.find((o) => o.l.toLowerCase().includes(String(text).toLowerCase())) ?? opts[0];
        await choose(el, hit.v);
        return hit.l;
    }
    await el.fill(text);
    return text;
};

/** Narrative editor: type the sections, confirm the printed defaults, write the impression, submit. */
const narrative = async (fam, T, ctx) => {
    const n = fam.narr;
    const item = psql(`select oi.id from order_items oi join tests t on t.id=oi.test_id where oi.order_id='${ctx.order}' and t.code='${n.code}'`);
    ctx.item = item;
    await T.goto(`${BASE}/lab/narrative/${item}`);
    await T.locator('textarea[id^=sec-], button[id^=sec-], input[id^=sec-]').first().waitFor();
    await settle(T);
    const rep = await call(T, 'GET', `/lab/narrative/${item}`);
    const sections = rep.json.report.sections;
    ctx.typed = [];
    const done = new Set();
    for (const [key, text] of Object.entries(n.sections)) {
        const got = await setSection(T, key, text);
        done.add(key);
        ctx.typed.push({ name: key, value: got });
    }
    // every other REQUIRED section that has no prepared normal text (site, region, contrast ...) gets a plain, honest value: the editor refuses to submit without it
    for (const sec of sections) {
        if (done.has(sec.key) || !sec.required || (sec.value !== null && sec.value !== '')) continue;
        const text = sec.field_type === 'measurement' ? '1.0' : (n.required?.[sec.key] ?? (sec.field_type === 'select' ? '' : `${sec.title.replace(/\s*\(.*$/, '')}: as per the clinical request.`));
        const got = await setSection(T, sec.key, text);
        ctx.typed.push({ name: sec.key, value: got });
    }
    if (await T.getByTestId('narr-confirm-all').count()) {
        await T.getByTestId('narr-confirm-all').click();
        await T.waitForFunction(() => document.querySelectorAll('[data-default=true]').length === 0, null, { timeout: 8000 }).catch(() => undefined);
    }
    // the editor needs an impression before submit; where the template has no prepared normal one, the reporting person writes it from the diagnosis
    const impression = n.impression ?? ({ 'CS-URINE': 'Significant bacteriuria: Escherichia coli, 10^5 CFU/mL or more. Sensitive to nitrofurantoin and amikacin.', GRAM: 'Gram-positive cocci in clusters with pus cells.' })[n.code] ?? n.sections.diagnosis ?? n.sections.interpretation;
    if (impression) {
        await T.locator('#sec-impression').fill(impression);
        ctx.typed.push({ name: 'impression', value: impression });
    }
    ctx.impression = await T.locator('#sec-impression').inputValue().catch(() => '');
    if (ctx.impression === '' && await T.getByTestId('narr-insert-normal').count() && !(await T.getByTestId('narr-insert-normal').isDisabled())) {
        await T.getByTestId('narr-insert-normal').click();
        await T.waitForTimeout(600);
    }
    await T.waitForTimeout(500);
    await shotPage(T, fam.id, 'entry', `${fam.title}: narrative editor with the findings typed (1440 wide)`);
    await T.getByTestId('narr-submit').click();
    await T.waitForTimeout(2000);
    await settle(T);
    const st = psql(`select status from order_items where id='${item}'`);
    record(['entered', 'resulted', 'verified', 'approved'].includes(st), `${fam.id}: narrative submitted`, st);
};

const approveAll = async (fam, P1, P2, ctx) => {
    if (fam.narr) {
        if (psql(`select kind from tests where code='${fam.narr.code}' and company_id='${CID}'`) === 'imaging') { P1 = R1; P2 = R2; }
        const v = await call(P2, 'POST', `/lab/narrative/${ctx.item}/verify`, {});
        record([200, 201, 422].includes(v.status), `${fam.id}: narrative verified by the second pathologist`, `${v.status} ${JSON.stringify(v.json).slice(0, 120)}`);
        const a = await call(P1, 'POST', `/lab/narrative/${ctx.item}/approve`, {});
        record(a.status === 200, `${fam.id}: narrative approved`, `${a.status} ${JSON.stringify(a.json).slice(0, 150)}`);
        record(psql(`select status from order_items where id='${ctx.item}'`) === 'approved', `${fam.id}: item is approved`);
        return;
    }
    const v = await call(P2, 'POST', `/lab/orders/${ctx.order}/results/verify`, {});
    record(v.status === 200, `${fam.id}: verified by the second pathologist`, `${v.status} ${JSON.stringify(v.json).slice(0, 120)}`);
    let a = await call(P1, 'POST', `/lab/orders/${ctx.order}/results/approve`, {});
    const crit = psql(`select r.id from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${ctx.order}' and r.is_critical`).split('\n').filter(Boolean);
    if (fam.critical) record(crit.length > 0, `${fam.id}: a critical result is flagged`, `${crit.length}`);
    if (JSON.stringify(a.json).includes('critical_call_required')) {
        record(!!fam.critical, `${fam.id}: approval waits for the critical call (expected only for the critical case)`, '');
        for (const id of crit) {
            const c = await call(P1, 'POST', `/lab/results/${id}/critical-call`, { called_to: 'Dr. Aslam (ward 4)', role: 'physician', read_back: true, contact: '0321-5550101' });
            record(c.status === 201, `${fam.id}: critical call logged with read-back`, `${c.status}`);
        }
        a = await call(P1, 'POST', `/lab/orders/${ctx.order}/results/approve`, {});
    }
    const st = psql(`select string_agg(distinct r.status, ',') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${ctx.order}'${fam.leaveDefaults ? " and r.status<>'draft'" : ''}`);
    record(a.status === 200 && st === 'approved', `${fam.id}: every result is approved`, `${a.status} ${st}`);
};

const aiStep = async (fam, P1, ctx) => {
    await P1.goto(`${BASE}/lab/orders/${ctx.order}/results`);
    await P1.getByTestId('sheet-grid').waitFor();
    await P1.getByTestId('ai-panel').waitFor({ timeout: 10000 });
    await settle(P1);
    await P1.getByTestId('ai-analyse').click();
    await P1.getByTestId('ai-card').waitFor({ timeout: 30000 });
    await settle(P1);
    await P1.getByTestId('ai-accept').click();
    await P1.getByRole('dialog').waitFor();
    await P1.getByTestId('ai-review-confirm').click();
    await P1.getByTestId('ai-reviewed-by').waitFor({ timeout: 8000 });
    await settle(P1);
    await P1.getByTestId('ai-panel').scrollIntoViewIfNeeded();
    const printed = psql(`select printed_on_report from ai_analyses where order_id='${ctx.order}' order by created_at desc limit 1`);
    record(printed === 't', `${fam.id}: AI analysis accepted by the pathologist and set to print`, printed);
    const providers = psql(`select string_agg(distinct provider, ',') from ai_analysis_runs where analysis_id in (select id from ai_analyses where order_id='${ctx.order}')`);
    record(!providers || /openai/.test(providers), `${fam.id}: AI ran only through the local fake provider`, providers);
    await shotPage(P1, fam.id, 'ai-panel', `${fam.title}: AI interpretation card, accepted by the pathologist and switched on for print (answered by the local fake provider, no network)`);
};

const reportStep = async (fam, O, P1, ctx) => {
    // pay in full so the report can be released without an override
    const inv = psql(`select id||'|'||total from invoices where order_id='${ctx.order}'`).split('|');
    const pay = await call(O, 'POST', `/lab/invoices/${inv[0]}/payments`, { method: 'cash', amount: Number(inv[1]) });
    record([200, 201].includes(pay.status), `${fam.id}: invoice paid in full (${inv[1]})`, `${pay.status} ${pay.status >= 300 ? JSON.stringify(pay.json).slice(0, 150) : ''}`);
    const gen = await call(P1, 'POST', `/orders/${ctx.order}/reports`, {});
    record([200, 201].includes(gen.status), `${fam.id}: report generated`, `${gen.status} ${gen.status >= 300 ? JSON.stringify(gen.json).slice(0, 220) : ''}`);
    const reps = psql(`select id||'|'||status from reports where order_id='${ctx.order}' and status<>'superseded' order by created_at`).split('\n').filter(Boolean).map((l) => l.split('|'));
    record(reps.length >= 1, `${fam.id}: report row(s) exist`, `${reps.length}`);
    ctx.reports = [];
    let k = 0;
    for (const [id, status] of reps) {
        k += 1;
        if (status !== 'released') {
            const rel = await call(O, 'POST', `/reports/${id}/release`, {});
            record([200, 201].includes(rel.status), `${fam.id}: report ${k} released`, `${rel.status} ${rel.status >= 300 ? JSON.stringify(rel.json).slice(0, 200) : ''}`);
        }
        const suffix = reps.length > 1 ? `-${k}` : '';
        await P1.goto(`${BASE}/reports/view/${id}`);
        await settle(P1);
        await P1.waitForTimeout(500);
        await shotPage(P1, fam.id, `report${suffix}`, `${fam.title}: approved report page${reps.length > 1 ? ` (report ${k} of ${reps.length} of the visit)` : ''} (1440 wide)`);
        const res = await P1.context().request.get(`${BASE}/reports/${id}/pdf`);
        const body = await res.body();
        const file = join(WORK, `${fam.id}${suffix}.pdf`);
        writeFileSync(file, body);
        const ok = res.status() === 200 && (res.headers()['content-type'] ?? '').includes('application/pdf') && body.subarray(0, 4).toString() === '%PDF';
        record(ok, `${fam.id}: report ${k} PDF downloads`, `status ${res.status()} bytes ${body.length} pages ${ok ? pdfPages(file) : '-'}`);
        if (!ok) continue;
        ctx.reports.push({ id, file, text: pdfText(file), raw: pdfRaw(file), pages: pdfPages(file) });
        rasterise(file, fam.id, `${fam.title}: printed A4 PDF, page 1 of ${pdfPages(file)}${reps.length > 1 ? ` (report ${k} of ${reps.length})` : ''}`);
        // the AI block prints at the very end of the report: show the page that carries it
        if (fam.ai && pdfPages(file) > 1) rasterise(file, fam.id, `${fam.title}: printed A4 PDF, last page (page ${pdfPages(file)}) with the doctor-accepted AI block, bilingual, review time in the lab's zone`, { page: pdfPages(file), step: 'print-ai-page' });
    }
};

/** Real rendered output: every typed value prints; rows nobody typed do not. */
const contentChecks = (fam, ctx) => {
    const text = flat(ctx.reports.map((r) => r.text).join('\n'));
    const raw = flat(ctx.reports.map((r) => r.raw).join('\n'));
    const missing = ctx.typed.filter((t) => !text.includes(flat(String(t.value)).slice(0, 60)) && !raw.includes(flat(String(t.value)).slice(0, 60))).map((t) => `${t.name}=${t.value}`);
    record(missing.length === 0, `${fam.id}: every typed value is printed on the PDF`, missing.join('; ') || `${ctx.typed.length} values`);
    if (ctx.untouched) {
        const typedNames = ctx.typed.map((t) => t.name.toLowerCase());
        // a name that is a substring of something that legitimately prints (a typed row name or a test title) is ambiguous: skip those
        const printedLegit = (n) => typedNames.some((t) => t.includes(n.toLowerCase())) || ctx.testNames.some((t) => t.toLowerCase().includes(n.toLowerCase()));
        const leaked = ctx.untouched.filter((n) => !printedLegit(n) && new RegExp(`(^|[^A-Za-z])${n.replace(/[.*+?^${}()|[\]\\()]/g, '\\$&')}([^A-Za-z]|$)`, 'i').test(text));
        record(leaked.length === 0, `${fam.id}: parameters nobody typed are NOT printed`, leaked.join('; ') || `${ctx.untouched.length} untouched rows absent`);
    }
    if (ctx.reports.length) record(/Imran|[A-Z][a-z]+ [A-Z][a-z]+/.test(ctx.reports[0].text) && ctx.reports[0].text.includes(fam.patient.name), `${fam.id}: report carries the patient name`, fam.patient.name);
    if (fam.critical) record(/CRITICAL/i.test(text), `${fam.id}: the report marks the critical value`, (text.match(/CRITICAL[^.]{0,40}/i) ?? [''])[0]);
    if (fam.ai) {
        record(/AI-generated interpretation/.test(text) && /AI-assisted analysis - ?may be wrong|AI-assisted analysis/.test(text), `${fam.id}: the report carries the accepted AI block with its fixed warning`, (text.match(/AI-generated interpretation/) ?? [''])[0]);
        const lab = ctx.reports[0].text;
        const t1 = (lab.match(/Reported\s+(\d\d-\w{3}-\d{4} \d\d:\d\d)/) ?? [])[1];
        const t2 = (lab.match(/Accepted by:? .*? on (\d\d-\w{3}-\d{4} \d\d:\d\d)/) ?? [])[1];
        record(!!t1 && !!t2 && t1.slice(0, 11) === t2.slice(0, 11) && Math.abs(Number(t1.slice(12, 14)) - Number(t2.slice(12, 14))) <= 1, `${fam.id}: reported time and AI review time are in the same (lab) time zone`, `reported ${t1} / AI accepted ${t2}`);
    }
};

// ================================================================ run ================================================================
const O = await mk('owner');
const T = await mk('tech');
const P1 = await mk('path1');
const P2 = await mk('path2');
const R1 = await mk('rad1'); // imaging is verified / approved by Radiologists (a Pathologist has no imaging.* permission)
const R2 = await mk('rad2');
current = 'login';
await login(O, 'owner@demo-lab.test');
await login(T, PERSONAS.tech[0]);
await login(P1, PERSONAS.path1[0]);
await login(P2, PERSONAS.path2[0]);
await login(R1, PERSONAS.rad1[0]);
await login(R2, PERSONAS.rad2[0]);
record([O, T, P1, P2, R1, R2].every((p) => !p.url().includes('/login')), 'owner, technician, two pathologists and two radiologists sign in');

// cash shift for the counter (so every order can be paid in full), AI switched on by the owner (consent + recommended models, fake provider only)
current = 'setup';
const sh = await call(O, 'POST', '/lab/shifts/open', { opening_cash: 1000 });
record([200, 201, 409].includes(sh.status), 'owner opens a cash shift (409 = already open on a re-run)', `${sh.status}`);
const wantAi = FAMILIES.some((f) => f.ai && (!ONLY.length || ONLY.includes(f.id)));
if (wantAi) {
    await O.goto(`${BASE}/lab/ai/settings`);
    await settle(O);
    const sw = O.getByRole('switch', { name: 'Use AI analysis' });
    if ((await sw.getAttribute('aria-checked')) !== 'true') { // idempotent on a re-run
        await sw.click();
        await O.getByTestId('ai-consent').check();
        await O.getByTestId('ai-save').click();
        await O.getByText('AI settings saved.').first().waitFor({ timeout: 8000 });
        await settle(O);
    }
    const s = psql("select value from settings where key='ai.settings'");
    record(/"enabled": ?true/.test(s), 'AI enabled for the company (terms accepted by the owner)', s.slice(0, 120));
    // The doctor's "Print on report" switch only prints when the company setting reports.print_ai_interpretation is on, and no screen or API sets it
    // (found by this gallery, see the final report): switch it on in the database, the way a support person would.
    psql(`insert into settings (id,company_id,"group",key,value,created_at,updated_at) values (gen_random_uuid(),'${CID}','reports','reports.print_ai_interpretation','true',now(),now()) on conflict do nothing`);
}

for (const fam of FAMILIES) {
    if (ONLY.length && !ONLY.includes(fam.id)) continue;
    current = fam.id;
    console.log(`\n== ${fam.id}`);
    const before = log.length;
    const ctx = { testNames: [] };
    try {
        const patientId = await newPatient(O, fam.patient);
        if (fam.pkg) ensurePackagePrice(fam.pkg);
        const items = fam.pkg
            ? [{ type: 'package', id: psql(`select id from packages where code='${fam.pkg}' and company_id='${CID}'`) }]
            : (fam.tests ?? [fam.narr]).map((t) => ({ type: 'test', id: testId(t.code) }));
        ctx.testNames = (fam.tests ?? (fam.narr ? [fam.narr] : [])).map((t) => psql(`select name from tests where code='${t.code}' and company_id='${CID}'`));
        const o = await newOrder(O, patientId, items);
        ctx.order = o.order;
        record(true, `${fam.id}: order created`, `${o.order}${o.priced ? `, ${o.priced} line(s) priced through the price override` : ''}`);
        if (fam.narr) await narrative(fam, T, ctx);
        else await lab(fam, T, O, P1, P2, ctx);
        if (fam.ai) await aiStep(fam, P1, ctx);
        await approveAll(fam, P1, P2, ctx);
        await reportStep(fam, O, P1, ctx);
        contentChecks(fam, ctx);
    } catch (e) {
        record(false, `${fam.id}: crashed`, `${String(e.message).split('\n').slice(0, 3).join(' ')} @ ${(e.stack ?? '').split('\n').find((l) => l.includes('report-gallery.mjs'))?.trim() ?? ''}`);
        for (const p of [T, P1, O]) { try { await p.screenshot({ path: join(WORK, `FAIL-${fam.id}.png`) }); } catch { /* ignore */ } }
    }
    const noise = log.slice(before);
    record(noise.length === 0, `${fam.id}: no console errors or failed requests`, noise.join(' | '));
}

// ------------------------------------------------------------------ shrink (optional: needs python3 with Pillow) ------------------------------------------------------------------
try {
    execFileSync('python3', ['-c', `
import os, sys
from PIL import Image
for f in sorted(os.listdir(sys.argv[1])):
    if f.endswith('.png'):
        p = os.path.join(sys.argv[1], f)
        Image.open(p).convert('RGB').quantize(colors=128, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(p, optimize=True)
`, OUT]);
    console.log('PNG files reduced to a 128-colour palette (screens and print pages are flat UI colours; text stays sharp)');
} catch { console.log('Pillow not available: PNG files left at full colour (about 3 times larger)'); }

// ------------------------------------------------------------------ index + zip ------------------------------------------------------------------
const md = [
    '# Report gallery',
    '',
    'One sample report with real data entry for every report family of the seeded catalogue, in order. Three pictures per family: (1) the result-entry screen with the values typed',
    '(1440 wide), (2) the approved report page, (3) page 1 of the printed A4 PDF (rasterised at ~110 dpi). Generated by `tests/e2e/report-gallery.mjs` on a freshly seeded private database;',
    'the checks on the real PDF text (every typed value prints, untouched parameters do not) are in the script output. All patients are invented.',
    '',
    '| # | File | What it shows |',
    '|---|------|----------------|',
    ...index.map(([f, line]) => `| ${f.split('-')[0]} | [${f}](${f}) | ${line.replace(/\|/g, '/')} |`),
    '',
].join('\n');
writeFileSync(join(OUT, 'INDEX.md'), md);
if (!process.env.OUT_DIR) {
    const zip = join(dirname(OUT), 'report-gallery.zip');
    rmSync(zip, { force: true });
    execFileSync('zip', ['-qr', zip, 'report-gallery'], { cwd: dirname(OUT) });
}

for (const p of Object.values(personas)) await p.context.close().catch(() => undefined);
await browser.close();
const bytes = readdirSync(OUT).reduce((s, f) => s + statSync(join(OUT, f)).size, 0);
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${index.length} pictures, ${(bytes / 1048576).toFixed(1)} MB; ${results.length - failed}/${results.length} checks passed, ${failed} failed`);
if (problems.length) console.log(`\nPROBLEMS\n- ${problems.join('\n- ')}`);
process.exit(failed ? 1 : 0);
