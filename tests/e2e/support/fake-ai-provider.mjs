/**
 * Local stand-in for the AI providers (never any real network). OpenAI-style chat completions on /openai/v1/chat/completions and
 * /deepseek/chat/completions. Reads the de-identified <lab_data> the app sends and answers with a schema-valid bilingual analysis.
 *
 *   node tests/e2e/support/fake-ai-provider.mjs 9808
 *
 * Control:  POST /__mode {"mode":"ok|disagree|down|http503|slow|badurdu|huge"}   GET /__stats
 */
import { createServer } from 'node:http';

const PORT = Number(process.argv[2] ?? 9808);
let mode = 'ok';
let calls = 0;
const seen = [];

const CLUSTER = { HB: 'microcytic_anaemia', HGB: 'microcytic_anaemia', MCV: 'microcytic_anaemia', MCH: 'microcytic_anaemia', RBC: 'microcytic_anaemia', WBC: 'infection_inflammation', NEUT: 'infection_inflammation', GLU: 'dysglycaemia', FBS: 'dysglycaemia', HBA1C: 'dysglycaemia', ALT: 'liver_injury', AST: 'liver_injury', ALP: 'cholestasis', CREAT: 'renal_impairment', UREA: 'renal_impairment', LDL: 'dyslipidaemia', CHOL: 'dyslipidaemia', TG: 'dyslipidaemia', TSH: 'thyroid_dysfunction' };
const DIR = { low: 'low', high: 'high', critical_low: 'critical_low', critical_high: 'critical_high', abnormal: 'abnormal' };

function answer(lab, who) {
    const rows = (lab.results ?? []).filter((r) => DIR[r.flag]);
    let use = rows.slice(0, 6);
    if (mode === 'disagree' && who === 'deepseek') use = use.slice(0, Math.max(1, Math.floor(use.length / 2)));
    const findings = use.map((r) => {
        const d = DIR[r.flag];
        const lowish = d.includes('low');
        const val = `${r.value} ${r.unit ?? ''}`.trim();
        return {
            parameter_code: r.code,
            direction: d,
            value: String(r.value),
            finding: {
                en: `${r.name} is ${lowish ? 'below' : 'above'} the reference range (${val}).`,
                ur: `${r.code} کی قدر ${val} ہے جو معمول کی حد سے ${lowish ? 'کم' : 'زیادہ'} ہے، اس لیے اس کا طبی جائزہ ضروری ہے۔`,
            },
            evidence: `${r.code} ${val} (${r.ref_low ?? ''}-${r.ref_high ?? ''})`,
            cluster: CLUSTER[String(r.code).toUpperCase()] ?? 'other',
            urgency: d.startsWith('critical') ? 'critical' : 'soon',
            certainty: who === 'deepseek' ? 0.7 : 0.85,
            followup_test_codes: [],
        };
    });
    const codes = use.map((r) => r.code).join(', ') || 'none';
    const urdu = mode === 'badurdu' ? 'this is not urdu at all just english words repeated here' : `${codes} میں غیر معمولی اقدار نظر آتی ہیں؛ ان کا مریض کی طبی صورتِ حال کے ساتھ جائزہ لینا ضروری ہے۔`;
    return {
        summary_en: use.length ? `Abnormal values: ${codes}. The pattern should be read together with the clinical context.` : 'No abnormal values were found in the entered results.',
        summary_ur: urdu,
        urgency: findings.some((f) => f.urgency === 'critical') ? 'critical' : use.length ? 'soon' : 'routine',
        urgency_text: { en: use.length ? 'Review within days.' : 'No action needed.', ur: use.length ? 'چند دنوں میں جائزہ لیں۔' : 'کسی فوری اقدام کی ضرورت نہیں۔' },
        findings,
        interpretations: use.length ? [{ rank: 1, text: { en: 'The abnormal values may reflect one underlying condition.', ur: 'غیر معمولی اقدار کسی ایک بنیادی کیفیت کی عکاسی کر سکتی ہیں۔' }, supporting_parameter_codes: use.map((r) => r.code) }] : [],
        also_consider: [{ en: 'Medication, hydration and sample handling can change these values.', ur: 'دوائیں، پانی کی کمی اور نمونے کی ہینڈلنگ ان اقدار کو بدل سکتی ہیں۔' }],
        could_be_wrong: [{ en: 'This is a single time point and only de-identified data was available.', ur: 'یہ صرف ایک وقت کا ٹیسٹ ہے اور صرف شناخت ہٹایا گیا ڈیٹا دستیاب تھا۔' }],
        follow_up: [],
    };
}

createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
        const json = (code, obj) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(obj)); };
        if (req.method === 'POST' && req.url === '/__mode') { mode = JSON.parse(body).mode; return json(200, { mode }); }
        if (req.url === '/__stats') return json(200, { mode, calls, seen });
        const who = req.url.startsWith('/deepseek') ? 'deepseek' : 'openai';
        if (!/chat\/completions$/.test(req.url.split('?')[0])) return json(404, { error: { message: 'not found' } });
        calls++;
        if (mode === 'down') { req.socket.destroy(); return; }
        if (mode === 'http503') return json(503, { error: { message: 'overloaded' } });
        const send = () => {
            let lab = {};
            try {
                const msgs = JSON.parse(body).messages ?? [];
                const user = String(msgs[msgs.length - 1]?.content ?? '');
                const m = /<lab_data>\n([\s\S]*?)\n<\/lab_data>/.exec(user);
                lab = m ? JSON.parse(m[1]) : {};
            } catch { /* answer with the empty analysis */ }
            seen.push({ who, mode, results: (lab.results ?? []).length });
            json(200, { choices: [{ message: { role: 'assistant', content: JSON.stringify(answer(lab, who)) }, finish_reason: 'stop' }], usage: mode === 'huge' ? { prompt_tokens: 600000, completion_tokens: 150000 } : { prompt_tokens: 1400, completion_tokens: 520 } });
        };
        mode === 'slow' ? setTimeout(send, 2500) : send();
    });
}).listen(PORT, '127.0.0.1', () => console.log(`fake AI provider on ${PORT}`));
