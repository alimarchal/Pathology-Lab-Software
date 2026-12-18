/** Local stand-in for the Meta Graph API (never any real network): records every call, answers like the Cloud API.  node tests/e2e/support/fake-whatsapp.mjs 8932
 *  GET /__calls -> everything received, POST /__reset, POST /__mode {"mode":"ok|fail"} */
import { createServer } from 'node:http';
const PORT = Number(process.argv[2] ?? 8932);
let calls = []; let mode = 'ok'; let n = 0;
createServer((req, res) => {
    const chunks = []; req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
        const raw = Buffer.concat(chunks); const ct = req.headers['content-type'] ?? '';
        const send = (code, obj) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(obj)); };
        if (req.url === '/__calls') return send(200, calls);
        if (req.url === '/__reset') { calls = []; return send(200, {}); }
        if (req.url === '/__mode') { try { mode = JSON.parse(raw.toString()).mode; } catch { /* keep */ } return send(200, { mode }); }
        let body = raw.toString();
        calls.push({ method: req.method, url: req.url, auth: req.headers.authorization ? 'bearer' : 'none', ct: ct.split(';')[0], body: ct.includes('json') ? JSON.parse(body || '{}') : `(${raw.length} bytes)` });
        if (mode === 'fail') return send(400, { error: { message: 'Recipient phone number not in allowed list', code: 131030 } });
        if (/\/media$/.test(req.url)) return send(200, { id: `media-${++n}` });
        if (/\/messages$/.test(req.url)) return send(200, { messaging_product: 'whatsapp', contacts: [{ input: 'x', wa_id: 'x' }], messages: [{ id: `wamid.FAKE${++n}` }] });
        return send(200, { data: [], id: '1', name: 'Fake', verified_name: 'Fake', display_phone_number: '+92 300 0000000', quality_rating: 'GREEN' });
    });
}).listen(PORT, '127.0.0.1', () => console.log(`fake WhatsApp on ${PORT}`));
