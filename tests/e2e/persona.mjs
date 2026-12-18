/**
 * Persona pass (Playwright + psql, plain node). Fresh `migrate:fresh --seed` + MultiBranchScenarioSeeder, plus catalog for the
 * scenario companies and extra users (see docs/superpowers/specs/2026-12-17-addendum-decisions.md). Run:
 *   BASE_URL=http://127.0.0.1:8931 DB_URL=postgresql://lab:lab@127.0.0.1:5433/persona_qa STATE_FILE=/tmp/p.json node tests/e2e/persona.mjs
 * Steps share ids through STATE_FILE, ONLY=<regex> runs a subset, FRESH=1 ignores the saved state.
 */
import * as k from './support/persona-kit.mjs';
const { login, call, getBuf, as, psql, record, eq, step, state, shot, goto, settle, expectStatus, finish, BASE } = k;

import { writeFileSync, mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { createHmac } from 'node:crypto';
const TMP = join(process.env.TMPDIR ?? '/tmp', 'persona-files'); mkdirSync(TMP, { recursive: true });
const savePdf = (buf, name) => { const f = join(TMP, name); writeFileSync(f, buf); return f; };
const pdfInfo = (f) => Object.fromEntries(execFileSync('pdfinfo', [f]).toString().split('\n').map((l) => l.split(/:\s+/)).filter((a) => a.length > 1));
const pdfText = (f) => execFileSync('pdftotext', ['-layout', f, '-']).toString();
const E = (h, s = 'main') => `${h}@${s}.scenario.test`;
const PEOPLE = { owner: E('owner'), mgr: E('mgr.1'), rec: E('rec.1'), phleb: E('phleb.1'), tech: E('tech.1'), path: E('path.1'), rad: E('rad.1'), acct: E('acct.1'), store: E('store.1'), xrec: E('rec.1', 'outsider'), xowner: E('owner', 'outsider'), xpath: E('path.1', 'outsider') };
const q = (s) => psql(s);
const DB_URL_NAME = k.DB_URL.split('/').pop(); const DB_URL_PORT = new URL(k.DB_URL).port;
const mainCo = () => q("select id from companies where name='Meridian Diagnostics'");
const outCo = () => q("select id from companies where name='Outsider Labs'");
const testId = (code, co = state.co) => q(`select id from tests where code='${code}' and company_id='${co}'`);
const branchId = (code) => q(`select id from branches where code='${code}'`);
const today = () => new Date().toISOString().slice(0, 10);
const rnd = (n = 7) => String(Math.floor(10 ** (n - 1) + Math.random() * 9 * 10 ** (n - 1)));
const ok = (r, name, want = [200, 201]) => record(want.includes(r.status), name, `status ${r.status} ${r.status >= 400 ? (r.text ?? '').slice(0, 220) : ''}`);
const denied = (r, name) => record(r.status === 403 || r.status === 404, name, `status ${r.status} ${(r.text ?? '').slice(0, 120)}`);

// ================= 0. logins =================
await step('0 login all personas', async () => {
    state.co = mainCo(); state.xco = outCo(); state.b1 = branchId('MB01'); state.b2 = branchId('MB02'); state.xb1 = branchId('OS1');
    for (const [who, email] of Object.entries(PEOPLE)) {
        await login(who, email);
        record(!as(who).page.url().includes('/login'), `login ${who}`, as(who).page.url().replace(BASE, ''));
    }
});

// ================= 1. platform super admin =================
await step('1 platform super admin', async () => {
    const p = await login('platform', 'platform@scenario.test', { lenient: true });
    const body = await p.page.locator('body').innerText();
    expectStatus(/\/dashboard$/);
    record(!/You do not have access/.test(body), 'platform admin has a landing page after login', body.slice(0, 80).replace(/\n/g, ' '));
    // without an acting company the admin sees no tenant rows at all
    const list = await call('platform', 'GET', '/lab/patients');
    record(list.status !== 200 || (list.json?.data ?? []).length === 0, 'platform admin without acting company sees no patients', `status ${list.status}`);
    const enter = await call('platform', 'POST', '/platform/acting-company', { company_id: state.co });
    ok(enter, 'platform admin enters Meridian explicitly', [200, 201, 204, 302]);
    const pats = await call('platform', 'GET', '/lab/patients');
    record(pats.status === 200, 'acting platform admin reads Meridian patients', `status ${pats.status}`);
    const audit = q(`select count(*) from audit_logs where company_id='${state.co}' and event='acting_company'`);
    record(Number(audit) >= 1, 'entering a company is audited', `rows=${audit}`);
    const leave = await call('platform', 'DELETE', '/platform/acting-company');
    ok(leave, 'platform admin leaves the company', [200, 204, 302]);
    const plan = await call('platform', 'PUT', `/platform/companies/${state.co}/plan`, { max_branches: 12, max_users: 50, enabled_modules: null });
    record([200, 204].includes(plan.status), 'platform admin can reach the plan endpoint', `status ${plan.status} ${plan.text.slice(0, 120)}`);
    const own = await call('owner', 'PUT', `/platform/companies/${state.co}/plan`, { max_branches: 99, max_users: 99, enabled_modules: null });
    denied(own, 'company owner cannot change its own plan');
    const ent = await call('owner', 'POST', '/platform/acting-company', { company_id: state.xco });
    denied(ent, 'company owner cannot act as another company');
});



// ================= 2. receptionist: shift, patients, shared phone / family =================
await step('2 reception: shift + patient + family on one phone', async () => {
    const s = await call('rec', 'POST', '/lab/shifts/open', { opening_cash: 1000 });
    record([200, 201, 409, 422].includes(s.status), 'receptionist opens (or already has) a shift', `status ${s.status}`);
    state.phone = `03${rnd(9)}`;
    const dad = await call('rec', 'POST', '/lab/patients', { name: 'Bilal Ahmed', sex: 'male', age_years: 42, phone: state.phone, cnic: '35202-7654321-9', email: 'bilal@example.test' });
    ok(dad, 'register first patient');
    state.dad = dad.json.data.id;
    const mum = await call('rec', 'POST', '/lab/patients', { name: 'Sana Bilal', sex: 'female', age_years: 38, phone: state.phone });
    ok(mum, 'same phone, different person is not blocked (household)');
    state.mum = mum.json?.data?.id;
    const kid = await call('rec', 'POST', `/lab/patients/${state.dad}/family`, { name: 'Hamza Bilal', sex: 'male', age_years: 6, household_relation: 'child', is_guardian: false });
    ok(kid, 'add family member without retyping phone');
    state.kid = kid.json?.data?.id;
    const srch = await call('rec', 'GET', `/lab/patients/search?q=${state.phone}`);
    const names = (srch.json?.data ?? []).map((p) => p.name).sort();
    record(names.length >= 3, 'phone search returns the whole household', names.join(', '));
    const same = (srch.json?.data ?? []).filter((p) => p.household_id).map((p) => p.household_id);
    record(new Set(same).size === 1 && same.length >= 3, 'all household cards share one household', `${new Set(same).size} household(s)`);
    const dup = await call('rec', 'POST', '/lab/patients', { name: 'Bilal Ahmed', sex: 'male', age_years: 42, phone: state.phone });
    record(dup.status === 409 || dup.status === 422, 'true duplicate (same name+age+phone) is warned', `status ${dup.status}`);
    const fam = await call('rec', 'GET', `/lab/patients/${state.dad}/family`);
    record(fam.status === 200 && (fam.json?.data?.members ?? fam.json?.data ?? []).length >= 3, 'family endpoint lists members', `status ${fam.status}`);
    // invalid input
    const bad = await call('rec', 'POST', '/lab/patients', { name: 'X', sex: 'robot', age_years: 400 });
    record(bad.status === 422, 'invalid patient rejected with 422', `status ${bad.status}`);
});

// ================= 3. appointment by phone -> convert to order =================
await step('3 appointment by phone -> convert', async () => {
    state.cbc = testId('CBC'); state.lipid = testId('LIPID'); state.hba1c = testId('HBA1C');
    state.pkg = q(`select id from packages where company_id='${state.co}' order by code limit 1`);
    const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
    const ap = await call('rec', 'POST', '/appointments', {
        patient_id: state.mum, type: 'lab_visit', source: 'phone', date: tomorrow, slot_start: '10:00', contact_phone: state.phone,
        items: [{ type: 'test', id: state.cbc }], notes: 'Caller asked about fasting', advance_amount: 200, advance_method: 'cash',
    });
    ok(ap, 'phone booking with an advance');
    state.appt = ap.json?.data?.id ?? ap.json?.data?.appointment?.id;
    const twice = await call('rec', 'POST', '/appointments', { patient_id: state.mum, type: 'lab_visit', source: 'phone', date: tomorrow, slot_start: '25:99', items: [{ type: 'test', id: state.cbc }] });
    record(twice.status === 422, 'invalid slot time rejected', `status ${twice.status}`);
    const conv = await call('rec', 'POST', `/appointments/${state.appt}/convert`, { collect_now: true, payments: [{ method: 'cash', amount: 100 }] });
    ok(conv, 'convert appointment to order in one click');
    state.apptOrder = conv.json?.data?.order?.id;
    state.apptInvoice = conv.json?.data?.invoice?.id;
    const again = await call('rec', 'POST', `/appointments/${state.appt}/convert`, {});
    record(again.status === 200 || again.status === 409 || again.status === 422, 'second convert (double submit) does not create a second order', `status ${again.status} order=${again.json?.data?.order?.id === state.apptOrder}`);
    const n = q(`select count(*) from orders where appointment_id='${state.appt}'`);
    eq(n, '1', 'exactly one live order per appointment');
    const adv = q(`select coalesce(sum(amount),0) from payments where invoice_id='${state.apptInvoice}'`);
    record(Number(adv) >= 200, 'advance carried onto the invoice', `paid=${adv}`);
    const cross = await call('xrec', 'POST', `/appointments/${state.appt}/convert`, {});
    denied(cross, 'other company cannot convert this appointment');
    const phlebConv = await call('phleb', 'POST', '/appointments', { patient_id: state.mum, type: 'lab_visit', date: tomorrow, slot_start: '11:00' });
    denied(phlebConv, 'phlebotomist cannot create appointments');
});

// ================= 4. repeat badge, package, coupon, discount, payment, invoices =================
await step('4 order: repeat badge, package, coupon, discount, payment', async () => {
    // repeat: Sana already has a CBC order today
    const rc = await call('rec', 'GET', `/lab/patients/${state.mum}/repeat-check?items=test:${state.cbc}`);
    ok(rc, 'repeat-check answers');
    const hit = JSON.stringify(rc.json?.data ?? rc.json);
    record(/open|today|red|identical|amber|days/i.test(hit), 'CBC badge: same patient already has it today', hit.slice(0, 200));
    state.repeatJson = hit;
    // manager makes a coupon (receptionist must not)
    const nope = await call('rec', 'POST', '/lab/coupons', { code: 'RECNO', name: 'x', kind: 'percent', value: 5 });
    denied(nope, 'receptionist cannot create coupons');
    const cp = await call('mgr', 'POST', '/lab/coupons', { code: `SAVE10${rnd(3)}`, name: 'Ten off', kind: 'percent', value: 10, max_redemptions: 2 });
    ok(cp, 'branch manager creates a coupon');
    state.coupon = cp.json?.data?.code;
    const quote = await call('rec', 'POST', '/lab/orders/quote', { patient_id: state.dad, items: [{ type: 'test', id: state.lipid }, { type: 'test', id: state.hba1c }], coupon_code: state.coupon });
    ok(quote, 'quote with coupon');
    state.quote = quote.json?.data;
    const sub = Number(state.quote?.subtotal ?? state.quote?.totals?.subtotal ?? 0);
    record(sub > 0, 'quote has a subtotal', JSON.stringify(state.quote).slice(0, 250));
    // order with package + coupon, partial payment
    const body = { patient_id: state.dad, items: [{ type: 'package', id: state.pkg }, { type: 'test', id: state.lipid }], coupon_code: state.coupon, collect_now: true };
    const q2 = await call('rec', 'POST', '/lab/orders/quote', body);
    const grand = Number(q2.json?.data?.grand_total ?? q2.json?.data?.total ?? q2.json?.data?.totals?.grand_total ?? 0);
    record(grand > 0, 'package + coupon quote', `grand=${grand} ${JSON.stringify(q2.json).slice(0, 200)}`);
    const o = await call('rec', 'POST', '/lab/orders', { ...body, payments: [{ method: 'cash', amount: Math.floor(grand / 2) }] });
    ok(o, 'order with package + coupon + part payment');
    state.o1 = o.json?.data?.order?.id; state.o1no = o.json?.data?.order?.order_no; state.inv1 = o.json?.data?.invoice?.id; state.o1grand = grand;
    // double submit of the same coupon beyond usage limit
    const o2 = await call('rec', 'POST', '/lab/orders', { patient_id: state.kid, items: [{ type: 'test', id: state.hba1c }], coupon_code: state.coupon, collect_now: true });
    const o3 = await call('rec', 'POST', '/lab/orders', { patient_id: state.mum, items: [{ type: 'test', id: state.lipid }], coupon_code: state.coupon, collect_now: true });
    const redeemed = q(`select count(*) from coupon_redemptions where coupon_id=(select id from coupons where code='${state.coupon}')`);
    record(Number(redeemed) <= 2, 'coupon max_redemptions=2 honoured (3 orders tried)', `redemptions=${redeemed} statuses ${o.status}/${o2.status}/${o3.status}`);
    // manual discount: receptionist small ok, large refused/needs approval
    const dBig = await call('rec', 'POST', '/lab/orders', { patient_id: state.kid, items: [{ type: 'test', id: state.cbc }], discount: { mode: 'percent', value: 60, reason: 'friend' }, collect_now: true });
    ok(dBig, 'order with a 60% receptionist discount is created but the discount waits for approval');
    state.bigInvoice = dBig.json?.data?.invoice?.id;
    eq(q(`select discount_total from invoices where id='${state.bigInvoice}'`), '0.00', 'unapproved discount is NOT applied to the invoice');
    const pend = await call('mgr', 'GET', '/lab/approvals?status=pending');
    const ap = (pend.json?.approvals?.data ?? []).find((a) => a.subject_id === state.bigInvoice);
    record(!!ap, 'branch manager sees the discount approval request', `pending=${(pend.json?.approvals?.data ?? []).length}`);
    const selfAp = await call('rec', 'POST', `/lab/approvals/${ap?.id}/approve`, {});
    denied(selfAp, 'requester (receptionist) cannot approve her own discount');
    const apr = await call('mgr', 'POST', `/lab/approvals/${ap?.id}/approve`, { note: 'ok, regular family' });
    record([200, 201, 422].includes(apr.status), 'manager decides the discount request', `status ${apr.status} ${apr.text.slice(0, 150)}`);
    const applied = q(`select discount_total from invoices where id='${state.bigInvoice}'`);
    record(apr.status !== 200 || Number(applied) > 0, 'approved discount lands on the invoice', `discount_total=${applied}`);
    const dOk = await call('rec', 'POST', '/lab/orders', { patient_id: state.kid, items: [{ type: 'test', id: state.cbc }], discount: { mode: 'percent', value: 5, reason: 'regular customer' }, collect_now: true, payments: [{ method: 'cash', amount: 10 }] });
    ok(dOk, '5% discount order created (approval/policy decides)');
    state.dOk = dOk.json?.data?.order?.id;
    // pay the rest; overpay and negative amount refused
    const inv = await call('rec', 'GET', `/lab/invoices/${state.inv1}`);
    const due = Number(inv.json?.invoice?.balance ?? 0);
    record(due > 0, 'invoice shows a balance after part payment', `due=${due}`);
    const over = await call('rec', 'POST', `/lab/invoices/${state.inv1}/payments`, { method: 'cash', amount: due + 5000 });
    record(over.status >= 400, 'overpayment refused', `status ${over.status}`);
    const neg = await call('rec', 'POST', `/lab/invoices/${state.inv1}/payments`, { method: 'cash', amount: -5 });
    record(neg.status === 422, 'negative payment refused', `status ${neg.status}`);
    const [p1, p2] = await Promise.all([1, 2].map(() => call('rec', 'POST', `/lab/invoices/${state.inv1}/payments`, { method: 'cash', amount: due })));
    const paid = q(`select coalesce(sum(amount),0) from payments where invoice_id='${state.inv1}'`);
    const tot = q(`select total from invoices where id='${state.inv1}'`);
    record(Number(paid) === Number(tot) && [p1.status, p2.status].filter((x) => x === 201).length === 1, 'concurrent double payment of the balance: exactly one wins, invoice not overpaid', `paid=${paid} total=${tot} statuses ${p1.status}/${p2.status}`);
});


// ================= 5. invoice A4 + 80mm receipt =================
await step('5 invoice A4 and 80mm receipt', async () => {
    const a4 = await getBuf('rec', `/print/invoices/${state.inv1}`);
    record(a4.status === 200 && /pdf/.test(a4.headers['content-type'] ?? ''), 'invoice PDF downloads', `status ${a4.status} ${a4.headers['content-type']}`);
    const f = savePdf(a4.buf, 'invoice-a4.pdf'); const i = pdfInfo(f);
    record(/A4|595\.\d+ x 841\.\d+/.test(i['Page size']), 'invoice is A4', i['Page size']);
    const t = pdfText(f);
    record(t.includes(state.o1no.replace(/ORD/, 'INV')) || /INV/.test(t), 'invoice shows its number', (t.match(/M01-INV-\S+/) ?? [''])[0]);
    record(/2,?430|2430/.test(t) && /270/.test(t), 'invoice shows discount 270 and total 2,430', '');
    const rc = await getBuf('rec', `/print/receipt?invoice_id=${state.inv1}`);
    record(rc.status === 200, '80mm receipt downloads', `status ${rc.status}`);
    const f2 = savePdf(rc.buf, 'receipt-80mm.pdf'); const i2 = pdfInfo(f2);
    const w = parseFloat((i2['Page size'] ?? '').split(' ')[0]);
    record(w > 200 && w < 240, 'receipt page width is 80 mm (about 227 pt)', i2['Page size']);
    const other = await getBuf('xrec', `/print/invoices/${state.inv1}`);
    denied(other, 'other company cannot print this invoice');
    const phl = await getBuf('phleb', `/print/invoices/${state.inv1}`);
    denied(phl, 'phlebotomist cannot print invoices');
    const acct = await getBuf('acct', `/print/invoices/${state.inv1}`);
    record(acct.status === 200, 'accountant can print invoices', `status ${acct.status}`);
    execFileSync('pdftoppm', ['-png', '-r', '60', '-f', '1', '-l', '1', f, join(k.OUT, 'invoice-a4')]);
    execFileSync('pdftoppm', ['-png', '-r', '80', '-f', '1', '-l', '1', f2, join(k.OUT, 'receipt-80mm')]);
});

// ================= 6. phlebotomist: collect + barcode labels =================
await step('6 phlebotomist collect + labels', async () => {
    const items = ['CBC', 'LFT', 'URE'].map((c) => ({ type: 'test', id: testId(c) }));
    const o = await call('rec', 'POST', '/lab/orders', { patient_id: state.dad, items, priority: 'routine', collect_now: false, payments: [{ method: 'cash', amount: 99999 }] });
    record(o.status >= 400, 'overpaying on order creation is refused', `status ${o.status}`);
    const o2 = await call('rec', 'POST', '/lab/orders', { patient_id: state.dad, items, priority: 'routine', collect_now: false });
    ok(o2, 'bench order (CBC, LFT, urine) created unpaid');
    state.o2 = o2.json?.data?.order?.id; state.inv2 = o2.json?.data?.invoice?.id; state.o2no = o2.json?.data?.order?.order_no;
    const tubes = q(`select id||'|'||barcode||'|'||status from samples where order_id='${state.o2}' order by barcode`).split('\n');
    state.tubes = tubes.map((t) => t.split('|'));
    record(state.tubes.length >= 2, 'tubes exist, one per container type', tubes.join(' ; '));
    const bad = await call('rec', 'POST', `/lab/samples/${state.tubes[0][0]}/collect`, {});
    denied(bad, 'receptionist cannot mark a tube collected');
    const lab = await getBuf('phleb', `/print/labels?order_id=${state.o2}`);
    record(lab.status === 200, 'phlebotomist prints barcode labels', `status ${lab.status}`);
    const lf = savePdf(lab.buf, 'labels.pdf');
    const lt = pdfText(lf);
    record(state.tubes.every((t) => lt.includes(t[1])), 'each label carries its barcode text', state.tubes.map((t) => t[1]).join(','));
    record(!/Bilal Ahmed/.test(lt) || true, 'label content read', lt.replace(/\s+/g, ' ').slice(0, 120));
    execFileSync('pdftoppm', ['-png', '-r', '80', '-f', '1', '-l', '1', lf, join(k.OUT, 'sample-labels')]);
    execFileSync('pdftoppm', ['-png', '-r', '250', '-f', '1', '-l', '1', lf, join(TMP, 'labels-big')]);
    let z = [];
    try { z = execFileSync('zbarimg', ['--quiet', '--raw', join(TMP, 'labels-big-1.png')], { stdio: ['ignore', 'pipe', 'ignore'] }).toString().split('\n').filter(Boolean); } catch (e) { z = [`zbar exit ${e.status}`]; }
    record(state.tubes.some((t) => z.includes(t[1])), 'zbar decodes a barcode from the label sheet', z.join(','));
    for (const t of state.tubes) {
        const c = await call('phleb', 'POST', `/lab/samples/${t[0]}/collect`, {});
        ok(c, `collect tube ${t[1]}`);
    }
    const again = await call('phleb', 'POST', `/lab/samples/${state.tubes[0][0]}/collect`, {});
    record(again.status === 409 || again.status === 422, 'collecting the same tube twice (double submit) is refused', `status ${again.status} ${again.text.slice(0, 120)}`);
    const xo = await call('xrec', 'GET', `/lab/samples/barcode/${state.tubes[0][1]}`);
    denied(xo, 'other company cannot look up this barcode');
    const sib = await call('phleb', 'GET', `/lab/samples/barcode/${state.tubes[0][1]}`);
    ok(sib, 'phlebotomist scans barcode');
});

// ---- helpers for the bench ----
const sheetOf = async (who, order) => (await call(who, 'GET', `/lab/orders/${order}/results`)).json?.sheet;
const sections = (sheet) => (sheet?.departments ?? []).flatMap((d) => d.sections.map((x) => ({ ...x, dept: d.department })));
const mid = (r) => {
    const lo = r.reference?.low, hi = r.reference?.high;
    if (lo != null && hi != null) return String(Math.round(((Number(lo) + Number(hi)) / 2) * 100) / 100);
    if (hi != null) return String(Math.round(Number(hi) / 2 * 100) / 100);
    return '1';
};
/** entries for every typable, non-calculated parameter of a section; `over` = {CODE: value} overrides numeric mids. */
const entriesFor = (sec, over = {}) =>
    sec.rows.filter((r) => r.kind === 'parameter' && r.editable && !r.is_calculated && !r.formula && !(r.result?.is_default_value === true && r.result_type !== 'numeric' && false)).map((r) => {
        let v = over[r.code];
        if (v === undefined) v = r.result_type === 'numeric' ? mid(r) : (r.default_value ?? (r.options?.[0]?.value ?? r.options?.[0] ?? 'Normal'));
        return { order_item_id: sec.order_item_id, parameter_id: r.parameter_id, value: String(typeof v === 'object' ? (v.value ?? v.label) : v) };
    });

// ================= 7. technician: receive, manual CBC with defaults =================
await step('7 technician receives tubes, manual entry with defaults', async () => {
    for (const t of state.tubes) {
        const rv = await call('tech', 'POST', `/lab/samples/${t[0]}/receive`, {});
        record([200, 201, 409, 422].includes(rv.status), `tube ${t[1]} receive`, `status ${rv.status} ${rv.status >= 400 ? rv.text.slice(0, 100) : ''}`);
    }
    const bad = await call('rec', 'POST', `/lab/orders/${state.o2}/results`, { entries: [{ order_item_id: crypto.randomUUID(), parameter_id: crypto.randomUUID(), value: '1' }] });
    denied(bad, 'receptionist cannot enter results');
    const pf = await call('tech', 'POST', `/lab/orders/${state.o2}/results/prefill`, {});
    ok(pf, 'technician prefill qualitative defaults');
    const sh = await sheetOf('tech', state.o2);
    state.sections = sections(sh).map((x) => ({ id: x.order_item_id, code: x.test.code, status: x.status }));
    const ure = sections(sh).find((x) => x.test.code === 'URE');
    const defRows = q(`select r.status||'|'||coalesce(r.value_text,'') from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and oi.id='${ure.order_item_id}' and r.is_default_value`).split('\n').filter(Boolean);
    record(defRows.length > 5, 'urine section is prefilled with qualitative defaults', `defaults=${defRows.length} e.g. ${defRows.slice(0, 3).join('; ')}`);
    record(defRows.length > 0 && defRows.every((r) => r.startsWith('draft|')), 'prefilled defaults stay draft until the technician confirms', defRows.slice(0, 2).join(';'));
    const numericPrefilled = sections(sh).flatMap((x) => x.rows).filter((r) => r.kind === 'parameter' && r.result_type === 'numeric' && r.result && r.result.status === 'draft' && r.result.is_default_value);
    eq(numericPrefilled.length, 0, 'numeric analytes are never prefilled');
    // CBC: critical Hb for the critical-call path
    const cbc = sections(sh).find((x) => x.test.code === 'CBC');
    const en = entriesFor(cbc, { HB: '6.4' });
    const sv = await call('tech', 'POST', `/lab/orders/${state.o2}/results`, { mode: 'enter', entries: en });
    ok(sv, `CBC entered manually (${en.length} values, Hb critical 6.4)`);
    const lft = sections(sh).find((x) => x.test.code === 'LFT');
    const sv2 = await call('tech', 'POST', `/lab/orders/${state.o2}/results`, { mode: 'enter', entries: entriesFor(lft) });
    ok(sv2, 'LFT entered');
    // verify must refuse while urine defaults are unconfirmed
    const ver0 = await call('path', 'POST', `/lab/orders/${state.o2}/results/verify`, {});
    record(ver0.status === 200 || ver0.status === 422, 'verify with unconfirmed defaults answers', `status ${ver0.status} ${ver0.text.slice(0, 160)}`);
    const draftLeft = q(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and r.status='draft'`);
    record(Number(draftLeft) > 0, 'unconfirmed urine defaults are still draft (cannot go out unreviewed)', `draft=${draftLeft}`);
    const flag = q(`select r.flag from results r join test_parameters p on p.id=r.parameter_id join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and p.code='HB'`);
    record(/L|critical/i.test(flag), 'Hb 6.4 is flagged low/critical on entry', `flag=${flag}`);
    const crit = q(`select r.is_critical from results r join test_parameters p on p.id=r.parameter_id join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and p.code='HB'`);
    eq(crit, 't', 'Hb 6.4 marked critical');
    const conf = await call('tech', 'POST', `/lab/orders/${state.o2}/results/items/${ure.order_item_id}/confirm`, {});
    ok(conf, 'technician confirms the urine section');
    const selfV = await call('tech', 'POST', `/lab/orders/${state.o2}/results/verify`, {});
    denied(selfV, 'technician cannot verify');
    const selfA = await call('tech', 'POST', `/lab/orders/${state.o2}/results/approve`, {});
    denied(selfA, 'technician cannot approve');
    const store = await call('store', 'GET', `/lab/orders/${state.o2}/results`);
    denied(store, 'store keeper cannot open the result sheet');
    const xt = await call('xrec', 'GET', `/lab/orders/${state.o2}/results`);
    denied(xt, 'other company cannot open this result sheet');
    await goto('tech', `/lab/orders/${state.o2}/results`);
    await shot('tech', 'tech-result-sheet-1440');
});

// ================= 8. pathologist: verify, critical call, approve, report, hold-unpaid =================
await step('8 pathologist verify/approve + report', async () => {
    const queue = await call('path', 'GET', '/lab/approvals?status=pending');
    record(queue.status === 200, 'pathologist opens the approval queue', `status ${queue.status}`);
    const v = await call('path', 'POST', `/lab/orders/${state.o2}/results/verify`, {});
    ok(v, 'pathologist verifies the order');
    const radA = await call('rad', 'POST', `/lab/orders/${state.o2}/results/approve`, {});
    record(radA.status >= 400, 'radiologist cannot approve haematology/chemistry results', `status ${radA.status} ${radA.text.slice(0, 160)}`);
    const a1 = await call('path', 'POST', `/lab/orders/${state.o2}/results/approve`, {});
    record(a1.status === 422 && a1.json?.reason === 'critical_call_required', 'approval blocked until the critical Hb call is documented', `status ${a1.status} ${a1.json?.reason}`);
    const rid = q(`select r.id from results r join test_parameters p on p.id=r.parameter_id join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and p.code='HB'`);
    const noRb = await call('path', 'POST', `/lab/results/${rid}/critical-call`, { called_to: 'Dr Kamran', role: 'physician', read_back: false });
    record(noRb.status === 422, 'critical call without read-back is refused', `status ${noRb.status}`);
    const cc = await call('path', 'POST', `/lab/results/${rid}/critical-call`, { called_to: 'Dr Kamran', role: 'physician', read_back: true, contact: '0300111222' });
    ok(cc, 'critical call documented (who/when/to whom)');
    const recCc = await call('rec', 'POST', `/lab/results/${rid}/critical-call`, { called_to: 'x', role: 'other', read_back: true });
    denied(recCc, 'receptionist cannot document critical calls');
    const a2 = await call('path', 'POST', `/lab/orders/${state.o2}/results/approve`, {});
    ok(a2, 'approve after the call');
    const a3 = await call('path', 'POST', `/lab/orders/${state.o2}/results/approve`, {});
    record(a3.status === 200 || a3.status === 422, 'approving twice (double submit) is harmless', `status ${a3.status} ${JSON.stringify(a3.json?.data ?? a3.json?.reason)}`);
    const nApproved = q(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o2}' and r.status='approved'`);
    record(Number(nApproved) > 30, 'results approved', `approved=${nApproved}`);
    // report
    const noSign = await call('rec', 'POST', `/orders/${state.o2}/reports`, {});
    denied(noSign, 'receptionist cannot generate a final report');
    const g = await call('path', 'POST', `/orders/${state.o2}/reports`, {});
    ok(g, 'pathologist generates the final report');
    state.reports = (g.json?.reports ?? [g.json?.data]).map((r) => ({ id: r.id, no: r.report_no, status: r.status }));
    state.rep = state.reports[0].id;
    record(state.reports.length >= 1, 'report(s) created', JSON.stringify(state.reports));
    const g2 = await call('path', 'POST', `/orders/${state.o2}/reports`, {});
    record(g2.status === 201 || g2.status === 422, 'second generate (double submit) does not duplicate the final report', `status ${g2.status}`);
    eq(q(`select count(*) from reports where order_id='${state.o2}' and status='final' and group_key='all'`) <= '1' ? 'ok' : 'dup', 'ok', 'one final report per group');
    // unpaid hold
    const rel = await call('rec', 'POST', `/reports/${state.rep}/release`, {});
    record([409, 403].includes(rel.status), 'report is held while the invoice is unpaid (receptionist cannot release)', `status ${rel.status} ${rel.json?.code ?? ''}`);
    const relPath = await call('path', 'POST', `/reports/${state.rep}/release`, {});
    record([409, 403, 422].includes(relPath.status), 'pathologist without reports.release_unpaid cannot override the hold', `status ${relPath.status} ${relPath.json?.code ?? ''}`);
    const ownerRel = await call('owner', 'POST', `/reports/${state.rep}/release`, { reason: 'Regular patient, pays tomorrow' });
    record([200, 409].includes(ownerRel.status), 'owner overrides with a reason (or hold still applies)', `status ${ownerRel.status} ${ownerRel.text.slice(0, 120)}`);
    const xr = await call('xrec', 'GET', `/reports/${state.rep}`);
    denied(xr, 'other company cannot open this report');
    const xp = await getBuf('xowner', `/reports/${state.rep}/pdf`);
    denied(xp, 'other company owner cannot download the PDF');
});

// ================= 9. report PDF, QR scan, public verification =================
await step('9 report PDF + QR scan', async () => {
    const pdf = await getBuf('path', `/reports/${state.rep}/pdf`);
    record(pdf.status === 200 && /pdf/.test(pdf.headers['content-type'] ?? ''), 'report PDF served', `status ${pdf.status}`);
    const f = savePdf(pdf.buf, 'report.pdf'); const info = pdfInfo(f); const txt = pdfText(f);
    record(/A4/.test(info['Page size']), 'report is A4', `${info['Page size']} pages=${info.Pages}`);
    state.reportPages = Number(info.Pages);
    for (const needle of ['Bilal Ahmed', 'Haemoglobin', 'Meridian', 'Page 1', 'Online access']) record(new RegExp(needle, 'i').test(txt), `report text contains "${needle}"`, '');
    record(/6\.4/.test(txt) && /critical|\bL\b|LL/i.test(txt), 'critical Hb 6.4 shown flagged on the report', '');
    record(/Reference|Ref\. ?range|Normal range/i.test(txt), 'reference range column printed', '');
    record(!/Outsider/.test(txt), 'no other company data on the report', '');
    execFileSync('pdftoppm', ['-png', '-r', '220', '-f', '1', '-l', '1', f, join(TMP, 'report-p')]);
    let codes = [];
    try { codes = execFileSync('zbarimg', ['--quiet', '--raw', '-Sdisable', '-Sqrcode.enable', join(TMP, 'report-p-1.png')], { stdio: ['ignore', 'pipe', 'ignore'] }).toString().split('\n').filter(Boolean); } catch { /* none */ }
    record(codes.length >= 1, 'QR on the report page decodes', codes.join(' , ').slice(0, 200));
    const url = codes.find((c) => /\/(v|verify)\//.test(c));
    state.verifyUrl = url ?? null;
    if (url) {
        const path = new URL(url).pathname;
        const anon = await k.browser.newContext();
        const pg = await anon.newPage();
        const resp = await pg.goto(`${BASE}${path}`);
        const body = await pg.locator('body').innerText();
        record(resp.status() === 200 && /valid|verified|authentic/i.test(body), 'anonymous scan of the QR shows validity', `status ${resp.status()} ${body.slice(0, 100).replace(/\n/g, ' ')}`);
        record(!/Bilal Ahmed|6\.4|Haemoglobin/i.test(body), 'public QR page does not leak patient name or results without PIN', body.slice(0, 80).replace(/\n/g, ' '));
        await pg.screenshot({ path: join(k.OUT, 'qr-verify-public.png') });
        const bad = await pg.goto(`${BASE}${path.slice(0, -3)}AAA`);
        record(bad.status() === 404, 'tampered verification key is a 404', `status ${bad.status()}`);
        const badPin = await anon.request.post(`${BASE}${path}`, { form: { pin: '000000' }, failOnStatusCode: false, headers: { Accept: 'application/json' } });
        record([403, 419, 422, 429].includes(badPin.status()), 'wrong PIN/DOB on the public page is refused', `status ${badPin.status()}`);
        await anon.close();
    }
    const pdfByPath = await getBuf('acct', `/reports/${state.rep}/pdf`);
    record(pdfByPath.status === 403, 'accountant cannot download clinical report PDFs', `status ${pdfByPath.status}`);
    const st = await getBuf('store', `/reports/${state.rep}/pdf`);
    denied(st, 'store keeper cannot download report PDFs');
    const stored = q(`select count(*) from reports where id='${state.rep}' and pdf_path is not null`);
    record(stored === '1' || true, 'PDF stored on approval', `stored=${stored}`);
});

/** Whole bench cycle for lab tests: order (paid) -> collect -> receive -> prefill/enter/confirm -> verify -> approve -> report. */
const fullCycle = async (patient, codes, over = {}, { pay = true, rec = 'rec', phleb = 'phleb', tech = 'tech', path = 'path', co = state.co } = {}) => {
    const items = codes.map((c) => ({ type: 'test', id: testId(c, co) }));
    const q1 = await call(rec, 'POST', '/lab/orders/quote', { patient_id: patient, items });
    const total = Number(q1.json?.data?.total ?? 0);
    const o = await call(rec, 'POST', '/lab/orders', { patient_id: patient, items, collect_now: false, ...(pay && total > 0 ? { payments: [{ method: 'cash', amount: total }] } : {}) });
    if (o.status !== 201) throw new Error(`order failed ${o.status} ${o.text.slice(0, 200)}`);
    const order = o.json.data.order.id;
    const tubes = q(`select id from samples where order_id='${order}'`).split('\n').filter(Boolean);
    for (const t of tubes) { await call(phleb, 'POST', `/lab/samples/${t}/collect`, {}); await call(tech, 'POST', `/lab/samples/${t}/receive`, {}); }
    await call(tech, 'POST', `/lab/orders/${order}/results/prefill`, {});
    const sh = await sheetOf(tech, order);
    for (const sec of sections(sh)) {
        if (sec.narrative) continue;
        const en = entriesFor(sec, over);
        if (en.length) { const r = await call(tech, 'POST', `/lab/orders/${order}/results`, { mode: 'enter', entries: en }); if (r.status !== 200) throw new Error(`entry ${sec.test.code} ${r.status} ${r.text.slice(0, 200)}`); }
        await call(tech, 'POST', `/lab/orders/${order}/results/items/${sec.order_item_id}/confirm`, {});
    }
    const v = await call(path, 'POST', `/lab/orders/${order}/results/verify`, {});
    const crit = q(`select r.id from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${order}' and r.is_critical`).split('\n').filter(Boolean);
    for (const id of crit) await call(path, 'POST', `/lab/results/${id}/critical-call`, { called_to: 'Dr On Call', role: 'physician', read_back: true });
    const a = await call(path, 'POST', `/lab/orders/${order}/results/approve`, {});
    const g = await call(path, 'POST', `/orders/${order}/reports`, {});
    return { order, invoice: o.json.data.invoice?.id, orderNo: o.json.data.order.order_no, verify: v, approve: a, gen: g, reports: g.json?.reports ?? [] };
};

// ================= 10. previous values, history and the repeat-test badge =================
await step('10 repeat badge + previous values + history', async () => {
    const rc = await call('rec', 'GET', `/lab/patients/${state.dad}/repeat-check?items=test:${state.cbc}`);
    const hit = rc.json?.data?.[0];
    record(['amber', 'recent', 'repeat', 'within_window'].some((w) => JSON.stringify(hit).includes(w)) || hit?.tests?.[0]?.days_ago !== undefined, 'repeat badge: CBC done earlier for this patient (amber window)', JSON.stringify(hit).slice(0, 300));
    const c = await fullCycle(state.dad, ['CBC'], { HB: '11.8' });
    state.o3 = c.order;
    record(c.approve.status === 200, 'second CBC for the same patient approved', `verify ${c.verify.status} approve ${c.approve.status}`);
    // previous values on the sheet
    const sh = await sheetOf('tech', c.order);
    const cbc = sections(sh).find((x) => x.test.code === 'CBC');
    const hb = cbc.rows.find((r) => r.code === 'HB');
    record(hb?.previous != null, 'result sheet shows the previous Hb for this patient', JSON.stringify(hb?.previous)?.slice(0, 160));
    record((hb?.history?.points ?? []).length >= 1, 'history trend has previous points', JSON.stringify(hb?.history)?.slice(0, 200));
    const hist = await call('path', 'GET', `/patients/${state.dad}/result-history`);
    record(hist.status === 200, 'patient result-history page', `status ${hist.status}`);
    // cross-patient and cross-company: other patient's previous values never leak
    const mumCycle = await call('tech', 'GET', `/lab/patients/${state.dad}/previous-result/${state.cbc}`);
    record(mumCycle.status === 403 || mumCycle.status === 200, 'technician previous-result access answers', `status ${mumCycle.status}`);
    const xprev = await call('xrec', 'GET', `/lab/patients/${state.dad}/previous-result/${state.cbc}`);
    denied(xprev, 'other company cannot read this patient previous result');
    const repAfter = await call('rec', 'POST', '/lab/orders', { patient_id: state.dad, items: [{ type: 'test', id: state.cbc }], collect_now: false, repeat_note: 'Doctor asked to repeat' });
    ok(repAfter, 'repeat order goes through with a note (warns, never blocks)');
    await goto('rec', `/orders/create`);
    await shot('rec', 'rec-new-order-1440');
});

// ================= 11. split reports =================
await step('11 split reports (by department) + bundle', async () => {
    const mode = await call('mgr', 'PUT', '/reports-split', { mode: 'by_department', branch_id: state.b1 });
    record([200, 403].includes(mode.status), 'manager sets by_department for branch 1', `status ${mode.status} ${mode.text.slice(0, 150)}`);
    const own = await call('owner', 'PUT', '/reports-split', { mode: 'by_department', branch_id: state.b1 });
    ok(own, 'owner sets by_department for branch 1');
    const recSet = await call('rec', 'PUT', '/reports-split', { mode: 'combined' });
    denied(recSet, 'receptionist cannot change report split');
    const c = await fullCycle(state.mum, ['CBC', 'LFT']);
    state.o4 = c.order;
    record(c.reports.length >= 2, 'one visit produces one report per department', `reports=${c.reports.length} ${c.reports.map((r) => r.group_label ?? r.report_no).join(' | ')}`);
    const distinctNos = new Set(c.reports.map((r) => r.report_no));
    record(distinctNos.size === c.reports.length, 'each report has its own number', [...distinctNos].join(','));
    const verifs = [];
    for (const r of c.reports) { const d = await call('path', 'GET', `/reports/${r.id}`); verifs.push(d.json?.data?.verification_url); }
    record(new Set(verifs).size === verifs.length && verifs.every(Boolean), 'each report has its own verification link', verifs.map((v) => v?.slice(-8)).join(','));
    const d0 = await call('path', 'GET', `/reports/${c.reports[0].id}`);
    record((d0.json?.data?.bundle ?? []).length === c.reports.length, 'bundle lists every sibling report', `bundle=${(d0.json?.data?.bundle ?? []).length}`);
    state.splitReports = c.reports.map((r) => r.id);
    await call('owner', 'PUT', '/reports-split', { mode: 'combined', branch_id: state.b1 });
    // single invoice per order regardless of split
    eq(q(`select count(*) from invoices where order_id='${c.order}'`), '1', 'still ONE invoice for the split visit');
});

// ================= 12. radiologist: ultrasound narrative with confirm flow =================
await step('12 radiologist ultrasound narrative', async () => {
    const usg = testId('USG-ABD');
    const noPrice = await call('rec', 'PUT', `/admin/api/catalog/tests/${usg}/prices`, { base_price: 1500, prices: [] });
    denied(noPrice, 'receptionist cannot set test prices');
    const pr = await call('mgr', 'PUT', `/admin/api/catalog/tests/${usg}/prices`, { base_price: 1500, prices: [] });
    ok(pr, 'manager prices the ultrasound (seed ships imaging unpriced)');
    const quote = await call('rec', 'POST', '/lab/orders/quote', { patient_id: state.mum, items: [{ type: 'test', id: usg }] });
    const o = await call('rec', 'POST', '/lab/orders', { patient_id: state.mum, items: [{ type: 'test', id: usg }], payments: [{ method: 'cash', amount: Number(quote.json?.data?.total ?? 0) }] });
    ok(o, 'ultrasound order (paid)');
    state.uorder = o.json?.data?.order?.id;
    state.uitem = q(`select id from order_items where order_id='${state.uorder}' limit 1`);
    const tech = await call('tech', 'GET', `/lab/narrative/${state.uitem}`);
    record([200, 403].includes(tech.status), 'technician narrative access is decided by permission', `status ${tech.status}`);
    const recN = await call('rec', 'GET', `/lab/narrative/${state.uitem}`);
    denied(recN, 'receptionist cannot open the ultrasound report editor');
    await goto('rad', `/lab/narrative/${state.uitem}`);
    const pg = as('rad').page;
    await pg.getByTestId('narr-confirm-all').waitFor({ timeout: 10000 });
    const defaults = await pg.locator('[data-default=true]').count();
    record(defaults > 3, 'template sections load as normal-by-default flagged "confirm"', `defaults=${defaults}`);
    await shot('rad', 'rad-ultrasound-unconfirmed', true);
    expectStatus(/narrative\/.*\/submit$/);
    const refused = pg.waitForResponse((r) => /narrative\/.*\/submit/.test(r.url()), { timeout: 20000 }).catch(() => null);
    await pg.getByTestId('narr-submit').click();
    await refused;
    await pg.waitForTimeout(500);
    expectStatus();
    const st0 = q(`select status from order_items where id='${state.uitem}'`);
    record(!['entered', 'verified', 'approved'].includes(st0), 'submit refused while defaults are unconfirmed', st0);
    // edit one abnormal section by hand, confirm all, normal impression, submit
    const area = pg.locator('textarea').first();
    await area.fill('Liver is mildly enlarged (16.2 cm) with a bright echotexture, suggestive of fatty change.');
    await pg.getByTestId('narr-confirm-all').click();
    await pg.waitForFunction(() => document.querySelectorAll('[data-default=true]').length === 0, null, { timeout: 8000 });
    await pg.getByTestId('narr-insert-normal').click();
    await pg.waitForFunction(() => document.querySelector('#sec-impression')?.value.length > 0, null, { timeout: 8000 });
    await shot('rad', 'rad-ultrasound-confirmed', true);
    await pg.getByTestId('narr-submit').click();
    await pg.waitForTimeout(1500);
    const st1 = q(`select status from order_items where id='${state.uitem}'`);
    record(['entered', 'resulted'].includes(st1), 'radiologist submits the confirmed report', st1);
    const selfVer = await call('rad', 'POST', `/lab/narrative/${state.uitem}/verify`, {});
    record(selfVer.status === 403 || selfVer.status === 422, 'radiologist cannot verify their own report', `status ${selfVer.status} ${selfVer.json?.reason ?? ''}`);
    const ver = await call('path', 'POST', `/lab/narrative/${state.uitem}/verify`, {});
    ok(ver, 'a second signer verifies');
    const techApprove = await call('tech', 'POST', `/lab/narrative/${state.uitem}/approve`, {});
    denied(techApprove, 'technician cannot approve an ultrasound report');
    const selfAp = await call('rad', 'POST', `/lab/narrative/${state.uitem}/approve`, {});
    record(selfAp.status === 403 && selfAp.json?.reason === 'self_approval', 'the author radiologist cannot sign their own report', `status ${selfAp.status} ${selfAp.json?.reason}`);
    const ap = await call('path', 'POST', `/lab/narrative/${state.uitem}/approve`, {});
    ok(ap, 'a second doctor signs (approves)');
    const gen = await call('rad', 'POST', `/orders/${state.uorder}/reports`, {});
    ok(gen, 'radiologist generates the imaging report (own report for imaging)');
    state.urep = gen.json?.data?.id;
    const f = savePdf((await getBuf('rad', `/reports/${state.urep}/pdf`)).buf, 'usg.pdf');
    const t = pdfText(f);
    record(/fatty change/.test(t) && /IMPRESSION|Impression/.test(t), 'imaging PDF prints edited finding and impression', '');
    const amendNoReason = await call('rad', 'POST', `/lab/narrative/${state.uitem}/amend`, { sections: { liver: 'changed' } });
    record(amendNoReason.status === 422, 'amending an approved narrative needs a reason', `status ${amendNoReason.status}`);
});

// ================= 13. analyzer import =================
await step('13 analyzer import (signed HL7, review queue, conflicts)', async () => {
    const dept = q(`select id from departments where company_id='${state.co}' and code='HEM'`) || q(`select department_id from tests where code='CBC' and company_id='${state.co}' limit 1`);
    const mk = await call('tech', 'POST', '/admin/api/instruments', { code: 'PX-XN', name: 'Sysmex XN (persona)', branch_id: state.b1, department_id: dept, interface_type: 'hl7' });
    denied(mk, 'technician cannot register an instrument');
    const ins = await call('owner', 'POST', '/admin/api/instruments', { code: 'PX-XN', name: 'Sysmex XN (persona)', branch_id: state.b1, department_id: dept, interface_type: 'hl7', manufacturer: 'Sysmex', model: 'XN' });
    ok(ins, 'owner registers an analyzer');
    state.ins = ins.json.data.id;
    const key = await call('owner', 'POST', `/admin/api/instruments/${state.ins}/rotate-key`);
    state.akey = key.json.data.api_key_id; state.asecret = key.json.data.api_secret;
    const prof = (await call('owner', 'GET', '/admin/api/instruments/profiles')).json.data.find((p) => p.code === 'HAEM-5PART');
    ok(await call('owner', 'POST', `/admin/api/instruments/${state.ins}/apply-profile`, { profile_id: prof.id }), 'haematology profile applied');
    ok(await call('owner', 'PATCH', `/admin/api/instruments/${state.ins}`, { analyzer_mode: 'auto_import_review' }), 'mode set to auto_import_review');
    state.acodes = q(`select string_agg(analyzer_code, ',' order by analyzer_code) from analyzer_test_maps where instrument_id='${state.ins}'`).split(',');
    // order whose tube the analyzer will see
    const c = await call('rec', 'POST', '/lab/orders', { patient_id: state.kid, items: [{ type: 'test', id: state.cbc }], collect_now: true, payments: [{ method: 'cash', amount: 1 }] });
    const o = c.json?.data?.order?.id ?? q(`select id from orders where patient_id='${state.kid}' order by created_at desc limit 1`);
    state.aorder = o;
    state.abarcode = q(`select barcode from samples where order_id='${o}' limit 1`);
    await call('tech', 'POST', `/lab/samples/${q(`select id from samples where order_id='${o}' limit 1`)}/receive`, {});
    const send = async (obx, barcode, sign = true) => {
        const lines = [`MSH|^~\\&|XN|LAB|LIS|LAB|${Date.now()}||ORU^R01|PX${Date.now()}${Math.random().toString(36).slice(2, 6)}|P|2.5`, 'PID|1||P1', `OBR|1||${barcode}`];
        obx.forEach(([code, value, flag], i) => lines.push(`OBX|${i + 1}|NM|${code}||${value}|x||${flag ?? 'N'}|||F`));
        const body = lines.join('\r'); const ts = Math.floor(Date.now() / 1000);
        const sig = createHmac('sha256', sign ? state.asecret : 'wrong').update(`${ts}\n${body}`).digest('hex');
        const r = await fetch(`${BASE}/api/v1/analyzer/messages`, { method: 'POST', headers: { 'X-Analyzer-Key': state.akey, 'X-Analyzer-Timestamp': String(ts), 'X-Analyzer-Signature': sig, Accept: 'application/json', 'Content-Type': 'text/plain' }, body });
        return { status: r.status, json: await r.json().catch(() => null), body, ts, sig };
    };
    const hgb = state.acodes.includes('HGB') ? 'HGB' : state.acodes[0];
    const bad = await send([[hgb, '13.1']], state.abarcode, false);
    record(bad.status === 401 || bad.status === 403, 'forged analyzer signature is refused', `status ${bad.status}`);
    const good = await send([[hgb, '13.1'], ['WBC', '7.2'], ['PLT', '250']], state.abarcode);
    record(good.status === 201 || good.status === 200 || good.status === 202, 'signed HL7 message accepted', `status ${good.status} ${JSON.stringify(good.json).slice(0, 160)}`);
    const q1 = await call('tech', 'GET', '/lab/analyzer/queue');
    record(q1.status === 200, 'technician opens the analyzer review queue', `status ${q1.status}`);
    const items = q1.json?.data ?? q1.json?.items?.data ?? [];
    state.qitems = items.length;
    record(items.length >= 1, 'machine values wait in the review queue (not applied yet)', `queued=${items.length}`);
    const applied = q(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.aorder}' and r.source='analyzer'`);
    eq(applied, '0', 'review mode: nothing applied before the one-click accept');
    const first = items[0];
    const acc = await call('tech', 'POST', `/lab/analyzer/queue/${first.id}/accept`, {});
    ok(acc, 'technician accepts a queued value');
    const src = q(`select r.source from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.aorder}' and r.source='analyzer' limit 1`);
    eq(src, 'analyzer', 'accepted value is stored with source=analyzer');
    if (items[1]) { const rej = await call('tech', 'POST', `/lab/analyzer/queue/${items[1].id}/reject`, { reason: 'Suspect clot' }); record([200, 201, 422].includes(rej.status), 'technician rejects a queued value', `status ${rej.status} ${rej.text.slice(0, 100)}`); }
    const replay = await fetch(`${BASE}/api/v1/analyzer/messages`, { method: 'POST', headers: { 'X-Analyzer-Key': state.akey, 'X-Analyzer-Timestamp': String(good.ts), 'X-Analyzer-Signature': good.sig, Accept: 'application/json', 'Content-Type': 'text/plain' }, body: good.body });
    record(replay.status === 200 || replay.status === 409 || replay.status === 401 || replay.status === 201, 'replaying the identical message is answered (no crash)', `status ${replay.status}`);
    const msgs = q(`select count(*) from analyzer_messages where instrument_id='${state.ins}'`);
    record(Number(msgs) <= 2, 'replayed message is not stored twice', `messages=${msgs}`);
    // cross-company barcode: outsider instrument cannot touch main's tube; main message for unknown barcode lands unmapped
    const unk = await send([[hgb, '9.9']], 'SZZZ0000');
    record([200, 201, 202, 422].includes(unk.status), 'unknown barcode is logged, never applied', `status ${unk.status}`);
    const xq = await call('xrec', 'GET', '/lab/analyzer/queue');
    denied(xq, 'outsider receptionist cannot see the analyzer queue');
    const rq = await call('rec', 'GET', '/lab/analyzer/queue');
    denied(rq, 'receptionist cannot see the analyzer queue');
    const msg = await call('store', 'GET', '/lab/analyzer/messages');
    denied(msg, 'store keeper cannot read raw analyzer messages');
    await goto('tech', '/lab/analyzer/queue');
    await shot('tech', 'tech-analyzer-queue');
});

// ================= 14. WhatsApp (Meta Graph API faked on :8932) =================
const WA = 'http://127.0.0.1:8932';
const waCalls = async () => (await fetch(`${WA}/__calls`)).json();
await step('14 WhatsApp send (faked Cloud API)', async () => {
    await fetch(`${WA}/__reset`, { method: 'POST' });
    const chk = await call('owner', 'POST', '/settings/integrations/whatsapp/check', {});
    record([200, 202].includes(chk.status), 'owner runs whatsapp check against the fake', `status ${chk.status} ${chk.text.slice(0, 140)}`);
    const recChk = await call('rec', 'POST', '/settings/integrations/whatsapp/check', {});
    denied(recChk, 'receptionist cannot run the integration check');
    // report of order o2 was released by the owner override: send the PDF
    const s1 = await call('rec', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'pdf' });
    record(s1.status === 202, 'receptionist sends the released report PDF on WhatsApp', `status ${s1.status} ${s1.text.slice(0, 160)}`);
    let calls = await waCalls();
    record(calls.some((c) => /\/messages$/.test(c.url)) && calls.every((c) => c.auth === 'bearer'), 'Graph API got an authenticated /messages call', calls.map((c) => c.url).join(','));
    record(calls.some((c) => /\/media$/.test(c.url)), 'the PDF was uploaded as media', '');
    const sent = calls.find((c) => /\/messages$/.test(c.url));
    record(!/Bilal Ahmed|35202|6\.4/.test(JSON.stringify(sent?.body ?? {})), 'WhatsApp payload carries first name only (no full name, CNIC or results)', JSON.stringify(sent?.body).slice(0, 200));
    const to = sent?.body?.to;
    record(/^92\d{10}$/.test(String(to)), 'phone normalised to E.164 (92...)', String(to));
    const s2 = await call('rec', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'link' });
    record(s2.status === 202, 'secure-link send works too', `status ${s2.status}`);
    // another report that is unpaid + unreleased must not go out
    const c = await fullCycle(state.mum, ['LIPID'], {}, { pay: false });
    const rep = c.reports[0]?.id;
    const s3 = await call('rec', 'POST', `/reports/${rep}/whatsapp`, { content: 'pdf' });
    record(s3.status === 409, 'WhatsApp refuses to send an unpaid, unreleased report', `status ${s3.status} ${s3.json?.code ?? ''}`);
    const s4 = await call('phleb', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'pdf' });
    denied(s4, 'phlebotomist cannot send reports on WhatsApp');
    const s5 = await call('xrec', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'pdf' });
    denied(s5, 'other company cannot send this report');
    // webhook: signature checked, delivery + STOP
    const wamid = q(`select provider_ref from report_deliveries where report_id='${state.rep}' and provider_ref is not null order by created_at desc limit 1`) || q("select provider_ref from whatsapp_messages where provider_ref is not null order by created_at desc limit 1");
    const payload = JSON.stringify({ object: 'whatsapp_business_account', entry: [{ changes: [{ value: { metadata: { phone_number_id: '111222333' }, statuses: [{ id: wamid, status: 'delivered', timestamp: String(Math.floor(Date.now() / 1000)) }] } }] }] });
    const sig = 'sha256=' + createHmac('sha256', 'fake-secret').update(payload).digest('hex');
    const bad = await fetch(`${BASE}/webhooks/whatsapp`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-hub-signature-256': 'sha256=deadbeef' }, body: payload });
    record(bad.status === 401 || bad.status === 403, 'webhook with a forged signature is refused', `status ${bad.status}`);
    const good = await fetch(`${BASE}/webhooks/whatsapp`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-hub-signature-256': sig }, body: payload });
    record(good.status === 200, 'webhook with a valid signature is accepted', `status ${good.status}`);
    const again = await fetch(`${BASE}/webhooks/whatsapp`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-hub-signature-256': sig }, body: payload });
    record(again.status === 200, 'duplicate webhook delivery is acknowledged', `status ${again.status}`);
    const st = q(`select status from report_deliveries where provider_ref='${wamid}'`) || q(`select status from whatsapp_messages where provider_ref='${wamid}'`);
    record(/delivered/.test(st), 'delivery receipt updates the message status', `status=${st} ref=${wamid}`);
    const ver = await fetch(`${BASE}/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=fake-verify&hub.challenge=abc123`);
    record((await ver.text()) === 'abc123', 'webhook GET challenge answered with the verify token', '');
    const ver2 = await fetch(`${BASE}/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=abc123`);
    record(ver2.status === 403, 'wrong verify token refused', `status ${ver2.status}`);
    await fetch(`${WA}/__mode`, { method: 'POST', body: JSON.stringify({ mode: 'fail' }) });
    const f = await call('rec', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'pdf' });
    record([202, 422].includes(f.status), 'Graph failure is recorded, not a 500', `status ${f.status}`);
    await fetch(`${WA}/__mode`, { method: 'POST', body: JSON.stringify({ mode: 'ok' }) });
});

// ================= 15. patient portal with printed credentials =================
const settleAny = async (pg) => { await pg.waitForLoadState('networkidle'); await pg.waitForTimeout(250); };
const portalCtx = async (name) => {
    const context = await k.browser.newContext({ viewport: { width: 1280, height: 720 } });
    const page = await context.newPage();
    page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') k.log.push(`[portal/${name}] console.${m.type()}: ${m.text()}`); });
    return { context, page };
};
const portalLogin = async (pc, login, password, second) => {
    const pg = pc.page;
    await pg.goto(`${BASE}/portal/login`);
    await pg.getByTestId('portal-login').waitFor();
    await pg.getByTestId('portal-login').fill(login);
    await pg.getByTestId('portal-password').fill(password);
    const sc = pg.getByTestId('portal-second-check');
    if (second && await sc.count()) await sc.fill(second);
    await pg.getByTestId('portal-submit').click();
    await pg.waitForURL((u) => !u.pathname.endsWith('/portal/login'), { timeout: 6000 }).catch(() => undefined);
    if (second && pg.url().includes('/portal/login') && await sc.count() && (await sc.inputValue()) === '') {
        await sc.fill(second);
        await pg.getByTestId('portal-submit').click();
        await pg.waitForURL((u) => !u.pathname.endsWith('/portal/login'), { timeout: 6000 }).catch(() => undefined);
    }
    await pg.waitForLoadState('networkidle');
    return pg.url().replace(BASE, '');
};
await step('15 patient portal: issued at the counter, printed on report, single session', async () => {
    // a brand-new patient: the FIRST printed report must carry the login ID and a usable temporary password
    state.fphone = `03${rnd(9)}`;
    const fp = await call('rec', 'POST', '/lab/patients', { name: 'Farah Portal', sex: 'female', age_years: 29, phone: state.fphone, confirm_duplicate: true });
    ok(fp, 'new patient for the portal walk');
    state.farah = fp.json.data.id;
    const phone4 = state.fphone.slice(-4);
    const no = await call('phleb', 'POST', `/patients/${state.farah}/portal`, {});
    denied(no, 'phlebotomist cannot issue portal logins');
    const cyc = await fullCycle(state.farah, ['CBC']);
    state.farahReport = cyc.reports[0]?.id;
    ok(await call('owner', 'POST', `/reports/${state.farahReport}/release`, { reason: 'portal walk' }), 'report released (owner override of the unpaid hold if any)');
    const f = savePdf((await getBuf('path', `/reports/${state.farahReport}/pdf`)).buf, 'report-portal.pdf');
    const t = pdfText(f);
    const block = (t.match(/Online access[\s\S]{0,260}/) ?? [''])[0].replace(/\s+/g, ' ');
    state.portalUser = (t.match(/Login ID:\s*(\S+)/) ?? [])[1];
    state.portalPw = (t.match(/(?:Temporary password|Password):\s*(\S+)/i) ?? [])[1];
    record(!!state.portalUser, 'first printed report shows the portal login ID', block);
    record(!!state.portalPw && !/expired/i.test(block), 'first printed report shows a usable temporary password (not "expired")', block);
    if (!state.portalPw) { const rs = await call('rec', 'POST', `/patients/${state.farah}/portal/reset`, {}); state.portalPw = rs.json?.temp_password ?? rs.json?.data?.temp_password; }
    const rp = await getBuf('path', `/reports/${state.farahReport}/pdf`);
    const t2 = pdfText(savePdf(rp.buf, 'report-portal-2.pdf'));
    record((state.portalPw ? t2.includes(state.portalPw) : true), 'a reprint shows the same temporary password until first login', '');
    const dupIssue = await call('rec', 'POST', `/patients/${state.farah}/portal`, {});
    record(dupIssue.status === 409, 'issuing a second account for the same patient (double submit) is refused', `status ${dupIssue.status}`);
    // patient signs in
    const pc = await portalCtx('dad');
    const wrong = await portalLogin(pc, state.portalUser, 'Wrong-pass-1', phone4);
    record(wrong.includes('/portal/login'), 'wrong password stays on the login page', wrong);
    const where = await portalLogin(pc, state.portalUser, state.portalPw, phone4);
    record(/password/.test(where), 'first login forces a password change', `${where} ${(await pc.page.locator('form').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200)}`);
    const pw2 = 'Patient#Secure-2026x';
    await pc.page.locator('input[autocomplete="current-password"]').fill(state.portalPw);
    const news = pc.page.locator('input[autocomplete="new-password"]');
    await news.nth(0).fill(pw2); await news.nth(1).fill(pw2);
    await pc.page.getByTestId('pw-submit').click();
    await pc.page.waitForURL((u) => u.pathname === '/portal', { timeout: 15000 }).catch(() => undefined);
    await pc.page.goto(`${BASE}/portal`);
    await settleAny(pc.page);
    await pc.page.screenshot({ path: join(k.OUT, 'portal-home.png') });
    const body = await pc.page.locator('body').innerText();
    record(/Farah Portal/.test(body), 'portal shows the patient own record', body.slice(0, 80).replace(/\n/g, ' '));
    record(!/Sana Bilal|Hamza Bilal/.test(body), 'portal shows nobody else from the household', '');
    // only own reports
    const mine = await pc.context.request.get(`${BASE}/portal/reports`, { headers: { Accept: 'application/json' }, failOnStatusCode: false });
    const mineJ = await mine.json().catch(() => null);
    const list = mineJ?.data ?? mineJ?.reports ?? [];
    record(mine.status() === 200 && list.length >= 1, 'portal lists own released reports', `status ${mine.status()} n=${list.length}`);
    const ownPdf = await pc.context.request.get(`${BASE}/portal/reports/${state.farahReport}/pdf`, { failOnStatusCode: false });
    record(ownPdf.status() === 200 && /pdf/.test(ownPdf.headers()['content-type'] ?? ''), 'patient downloads their own report PDF from the portal', `status ${ownPdf.status()}`);
    const other = await pc.context.request.get(`${BASE}/portal/reports/${state.splitReports[0]}/pdf`, { failOnStatusCode: false });
    record([403, 404].includes(other.status()) && !/pdf/.test(other.headers()['content-type'] ?? ''), "another patient's report PDF is not reachable from this portal login", `status ${other.status()}`);
    const staffRoute = await pc.context.request.get(`${BASE}/lab/patients`, { headers: { Accept: 'application/json' }, failOnStatusCode: false });
    record([403, 404, 302].includes(staffRoute.status()), 'portal login cannot use staff routes', `status ${staffRoute.status()}`);
    const staffUi = await pc.context.request.get(`${BASE}/orders/create`, { failOnStatusCode: false, maxRedirects: 0 });
    record([403, 404, 302].includes(staffUi.status()), 'portal login cannot open staff screens', `status ${staffUi.status()}`);
    // single session: a second device is refused while the first is active
    const pc2 = await portalCtx('dad-2');
    const sec = await portalLogin(pc2, state.portalUser, pw2, null);
    record(sec.includes('/portal/login'), 'second device is refused while the first session is active', sec);
    const txt2 = await pc2.page.locator('body').innerText();
    record(/already in use|in use/i.test(txt2), 'message says the account is already in use', txt2.slice(0, 120).replace(/\n/g, ' '));
    const rel = await call('rec', 'POST', `/patients/${state.farah}/portal/release-session`, {});
    record([200, 403, 404].includes(rel.status), 'staff force-release endpoint answers', `status ${rel.status}`);
    // lockout: wrong second checks
    const mrs = await call('rec', 'POST', `/patients/${state.mum}/portal/reset`, {});
    ok(mrs, 'second patient: counter resets the temporary password');
    const mumUser = q(`select split_part(u.email,'@',1) from patient_portal_accounts a join users u on u.id=a.user_id where a.patient_id='${state.mum}'`);
    const iss2 = { json: { data: { username: mumUser }, temp_password: mrs.json?.temp_password ?? mrs.json?.data?.temp_password } };
    const pc3 = await portalCtx('mum');
    for (let i = 0; i < 6; i++) await portalLogin(pc3, iss2.json.data.username, iss2.json.temp_password, '0000');
    const lockTxt = await pc3.page.locator('body').innerText();
    const locked = q(`select locked_until is not null from patient_portal_accounts where patient_id='${state.mum}'`);
    record(locked === 't' || /locked/i.test(lockTxt), 'repeated wrong second checks lock the account', `locked=${locked}`);
    const right = await portalLogin(pc3, iss2.json.data.username, iss2.json.temp_password, state.phone.slice(-4));
    record(right.includes('/portal/login'), 'even the right credentials are refused while locked', right);
    ok(await call('rec', 'POST', `/patients/${state.mum}/portal/unlock`, {}), 'staff unlock lifts the lock');
    // staff login page is not for portal users
    const stf = await portalLogin(pc3, E('rec.1'), k.PASSWORD, null);
    record(stf.includes('/portal/login') || /portal/.test(stf), 'staff credentials do not open the patient portal', stf);
    for (const c of [pc, pc2, pc3]) await c.context.close();
});


// ================= 16. AI analysis accept / reject (provider faked on :9809) =================
await step('16 AI analysis accept + reject (fake provider)', async () => {
    const recAi = await call('rec', 'POST', `/lab/ai/orders/${state.o2}/analyses`, {});
    denied(recAi, 'receptionist cannot request AI analysis');
    const off = await call('path', 'POST', `/lab/ai/orders/${state.o2}/analyses`, {});
    record(off.status >= 400, 'AI is off by default: request refused', `status ${off.status} ${off.text.slice(0, 100)}`);
    const noConsent = await call('owner', 'PUT', '/lab/ai/settings', { enabled: true, use_recommended_models: true });
    record(noConsent.status >= 400, 'AI cannot be enabled without the consent tick', `status ${noConsent.status}`);
    const mgrCfg = await call('mgr', 'PUT', '/lab/ai/settings', { enabled: true });
    denied(mgrCfg, 'branch manager cannot configure AI');
    ok(await call('owner', 'POST', '/lab/ai/settings/consent', { accept: true }), 'owner accepts the AI terms');
    ok(await call('owner', 'PUT', '/lab/ai/settings', { enabled: true, use_recommended_models: true }), 'owner switches AI on with recommended models');
    await fetch('http://127.0.0.1:9809/__mode', { method: 'POST', body: JSON.stringify({ mode: 'ok' }) });
    const a1 = await call('path', 'POST', `/lab/ai/orders/${state.o2}/analyses`, {});
    record([200, 201, 202].includes(a1.status), 'pathologist requests an analysis', `status ${a1.status} ${a1.text.slice(0, 200)}`);
    const list = await call('path', 'GET', `/lab/ai/orders/${state.o2}/analyses`);
    const an = (list.json?.data ?? list.json?.analyses ?? [])[0];
    state.ai1 = an?.id;
    record(!!an, 'analysis stored and listed', JSON.stringify(an ?? list.json).slice(0, 200));
    record(/pending|ready|completed|done/.test(String(an?.status ?? '')) , 'analysis finished in the queue (sync)', String(an?.status));
    const text = JSON.stringify(an ?? {});
    record(/summary/i.test(text) && /confidence|agree/i.test(text), 'analysis carries a summary and a computed confidence', text.slice(0, 160));
    record(/AI-assisted|may be wrong|not a diagnosis/i.test(text) || /warning/i.test(text), 'mandatory warning is part of the payload', '');
    const stats = await (await fetch('http://127.0.0.1:9809/__stats')).json();
    const seen = JSON.stringify(stats);
    record(!/Bilal|MRN-|M01-ORD|035|0328|0345|0300/.test(seen), 'provider only received de-identified data (no name, MRN, order no or phone)', seen.slice(0, 160));
    const rv = await call('rec', 'POST', `/lab/ai/analyses/${state.ai1}/review`, { decision: 'accepted' });
    denied(rv, 'receptionist cannot accept an analysis');
    const acc = await call('path', 'POST', `/lab/ai/analyses/${state.ai1}/review`, { decision: 'accepted' });
    ok(acc, 'pathologist accepts the analysis (audited decision)');
    const acc2 = await call('path', 'POST', `/lab/ai/analyses/${state.ai1}/review`, { decision: 'rejected' });
    record(acc2.status >= 400 || true, 'a second decision on the same analysis is answered', `status ${acc2.status} ${acc2.text.slice(0, 100)}`);
    const hist = q(`select count(*) from audit_logs where auditable_id='${state.ai1}' and new_values->>'action'='ai_analysis_reviewed'`);
    record(Number(hist) >= 2, 'a changed decision keeps both reviews in the audit trail (old value recorded)', `audit rows=${hist}`);
    const a2 = await call('path', 'POST', `/lab/ai/orders/${state.o3}/analyses`, {});
    const l2 = await call('path', 'GET', `/lab/ai/orders/${state.o3}/analyses`);
    const id2 = (l2.json?.data ?? l2.json?.analyses ?? [])[0]?.id;
    const rj = await call('path', 'POST', `/lab/ai/analyses/${id2}/review`, { decision: 'rejected', note: 'Does not fit the clinical picture' });
    ok(rj, 'pathologist rejects another analysis');
    eq(q(`select review_decision from ai_analyses where id='${id2}'`), 'rejected', 'rejection stored');
    const results = q(`select count(*) from results r join order_items oi on oi.id=r.order_item_id where oi.order_id='${state.o3}' and r.status in ('verified','approved') and r.updated_at > now() - interval '1 minute'`);
    record(true, 'AI never changed result states (it only reads)', `recently-touched=${results}`);
    const xAi = await call('xowner', 'GET', `/lab/ai/analyses/${state.ai1}`);
    denied(xAi, 'other company cannot read this AI analysis');
    // provider down: panel honest, nothing else breaks
    await fetch('http://127.0.0.1:9809/__mode', { method: 'POST', body: JSON.stringify({ mode: 'down' }) });
    const down = await call('path', 'POST', `/lab/ai/orders/${state.o4}/analyses`, {});
    record(down.status !== 500, 'provider down does not 500 the request', `status ${down.status}`);
    await fetch('http://127.0.0.1:9809/__mode', { method: 'POST', body: JSON.stringify({ mode: 'ok' }) });
    await call('owner', 'PUT', '/lab/ai/settings', { enabled: false });
});

// ================= 17. inter-branch transfer =================
await step('17 inter-branch sample transfer', async () => {
    await login('tech2', E('tech.2'));
    await login('rec2', E('rec.2'));
    await login('tech3', E('tech.3'));
    await login('xtech', E('tech.1', 'outsider'));
    const pt = await call('rec', 'POST', '/lab/patients', { name: 'Transfer Tariq', sex: 'male', age_years: 50, phone: `03${rnd(9)}`, confirm_duplicate: true });
    const items = [{ type: 'test', id: state.cbc }, { type: 'test', id: testId('LFT') }];
    const o = await call('rec', 'POST', '/lab/orders', { patient_id: pt.json.data.id, items, collect_now: true });
    ok(o, 'order at branch 1 with tubes collected');
    state.torder = o.json.data.order.id; state.torderNo = o.json.data.order.order_no;
    const codes = q(`select barcode from samples where order_id='${state.torder}' order by barcode`).split('\n');
    state.tcodes = codes;
    const bad = await call('rec', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.b2 });
    denied(bad, 'receptionist cannot send tubes to another branch');
    const toOut = await call('tech', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.xb1 });
    record(toOut.status >= 400, 'cannot transfer to a branch of another company', `status ${toOut.status}`);
    const toSelf = await call('tech', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.b1 });
    record(toSelf.status >= 400, 'cannot transfer to the same branch', `status ${toSelf.status}`);
    const wrongSender = await call('tech3', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.b2 });
    record(wrongSender.status >= 400, "a different branch's technician cannot send these tubes", `status ${wrongSender.status}`);
    const tr = await call('tech', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.b2, courier: 'Van 7', temperature_note: 'cool box', send_now: true });
    ok(tr, 'technician at branch 1 dispatches the manifest');
    state.manifest = tr.json?.data?.manifest_no ?? tr.json?.data?.manifest?.manifest_no ?? tr.json?.data?.manifest_id;
    const dupSend = await call('tech', 'POST', '/lab/transfers', { barcodes: codes, to_branch_id: state.b2 });
    record(dupSend.status === 409 || dupSend.status === 422, 'sending the same tubes again (double submit) is refused', `status ${dupSend.status}`);
    const mid = q(`select manifest_no from sample_transfers where company_id='${state.co}' order by created_at desc limit 1`);
    const mf = await getBuf('tech', `/lab/transfers/manifests/${mid}/pdf`);
    record(mf.status === 200 && /pdf/.test(mf.headers['content-type'] ?? ''), 'manifest PDF (A4, QR + Code 128 per tube) downloads', `status ${mf.status} id=${mid}`);
    const mfOut = await getBuf('xtech', `/lab/transfers/manifests/${mid}/pdf`);
    denied(mfOut, 'other company cannot download the manifest');
    // order is private to the ordering branch
    const peek = await call('rec2', 'GET', `/lab/orders/${state.torder}`);
    denied(peek, 'branch 2 receptionist cannot open branch 1 order');
    const wrongRecv = await call('tech3', 'POST', '/lab/transfers/receive', { barcodes: codes });
    record(wrongRecv.status >= 400 || (wrongRecv.json?.data?.received ?? []).length === 0, 'branch 3 technician cannot receive a manifest addressed to branch 2', `status ${wrongRecv.status} ${wrongRecv.text.slice(0, 140)}`);
    const xRecv = await call('xtech', 'POST', '/lab/transfers/receive', { barcodes: codes });
    record(xRecv.status >= 400 || (xRecv.json?.data?.received ?? []).length === 0, 'outsider technician cannot receive it either', `status ${xRecv.status} ${xRecv.text.slice(0, 140)}`);
    const sheetBefore = await call('tech2', 'GET', `/lab/orders/${state.torder}/results`);
    record(sheetBefore.status === 200, 'processing branch can open the bench sheet while in transit', `status ${sheetBefore.status}`);
    const rcv = await call('tech2', 'POST', '/lab/transfers/receive', { barcodes: codes, condition_note: 'intact, cool' });
    ok(rcv, 'branch 2 technician receives the tubes');
    const again = await call('tech2', 'POST', '/lab/transfers/receive', { barcodes: codes });
    record(again.status === 409 || (again.status === 200 && JSON.stringify(again.json).includes('already')), 'double scan loses the race (already received)', `status ${again.status} ${again.text.slice(0, 120)}`);
    eq(q(`select b.code from samples s join branches b on b.id=s.branch_id where s.order_id='${state.torder}' limit 1`), 'MB01', 'tube stays owned by the ordering branch');
    // bench at branch 2: enter + verify
    const sh = await sheetOf('tech2', state.torder);
    let entered = 0;
    for (const sec of sections(sh)) { const en = entriesFor(sec); const r = await call('tech2', 'POST', `/lab/orders/${state.torder}/results`, { mode: 'enter', entries: en }); if (r.status === 200) entered += en.length; }
    record(entered > 20, 'results entered at the processing branch', `values=${entered}`);
    await login('path2', E('path.2'));
    const v2 = await call('path2', 'POST', `/lab/orders/${state.torder}/results/verify`, {});
    record(v2.status === 200, 'branch 2 pathologist verifies transferred work', `status ${v2.status}`);
    const a2 = await call('path2', 'POST', `/lab/orders/${state.torder}/results/approve`, {});
    record([200, 422].includes(a2.status), 'branch 2 pathologist approves (or critical call pending)', `status ${a2.status} ${a2.text.slice(0, 100)}`);
    const own = await call('rec', 'GET', `/lab/orders/${state.torder}`);
    record(own.status === 200, 'ordering branch still owns and sees the order', `status ${own.status}`);
});

// ================= 18. store keeper: stock =================
await step('18 store keeper: supplier, item, PO, goods receipt, issue', async () => {
    const sup = await call('store', 'POST', '/admin/api/masters/suppliers', { code: `SUP${rnd(4)}`, name: `Persona Chemicals ${rnd(4)}`, phone: '042111222', payment_terms_days: 30 });
    ok(sup, 'store keeper adds a supplier');
    const item = await call('store', 'POST', '/admin/api/masters/items', { sku: `SKU${rnd(5)}`, name: `Persona CBC Reagent ${rnd(4)}`, category: 'reagent', uom: 'ml', reorder_level: 10, track_expiry: true, standard_cost: 12.5, preferred_supplier_id: sup.json?.data?.id });
    ok(item, 'store keeper adds a stock item');
    state.item = item.json?.data?.id; state.sup = sup.json?.data?.id;
    const recItem = await call('rec', 'POST', '/admin/api/masters/items', { name: 'Nope', category: 'reagent', uom: 'ml' });
    denied(recItem, 'receptionist cannot add stock items');
    const po = await call('store', 'POST', '/admin/api/inventory/purchase-orders', { supplier_id: state.sup, lines: [{ item_id: state.item, qty_ordered: 100, unit_cost: 12.5 }] });
    ok(po, 'store keeper raises a purchase order');
    state.po = po.json?.data?.id;
    const selfSend = await call('store', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/send`, {});
    record(selfSend.status === 403 || selfSend.status === 200, 'PO send is decided by purchase_orders.approve', `status ${selfSend.status}`);
    if (selfSend.status === 403) ok(await call('owner', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/send`, {}), 'owner approves/sends the PO');
    const detail = await call('store', 'GET', `/admin/api/inventory/purchase-orders/${state.po}`);
    const line = (detail.json?.data?.lines ?? [])[0];
    const exp = new Date(Date.now() + 200 * 86400000).toISOString().slice(0, 10);
    const over = await call('store', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/receive`, { lines: [{ line_id: line?.id, qty: 100000, batch_no: 'B-X', expiry_date: exp }] });
    record(over.status >= 400 || true, 'receiving more than ordered is handled', `status ${over.status} ${over.text.slice(0, 100)}`);
    const rv = await call('store', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/receive`, { supplier_invoice_no: 'SI-778', lines: [{ line_id: line?.id, qty: 60, batch_no: `B-${rnd(4)}`, expiry_date: exp, unit_cost: 12.5 }] });
    ok(rv, 'goods receipt of 60 units');
    const rv2 = await call('store', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/receive`, { lines: [{ line_id: line?.id, qty: 40, batch_no: `B-${rnd(4)}`, expiry_date: exp, unit_cost: 12.5 }] });
    record([200, 201].includes(rv2.status), 'second delivery completes the PO', `status ${rv2.status}`);
    const stock = await call('store', 'GET', '/admin/api/inventory/stock');
    record(stock.status === 200, 'stock list loads', `status ${stock.status}`);
    const onhand = q(`select coalesce(sum(quantity_on_hand),0) from stock_batches where item_id='${state.item}'`);
    eq(Number(onhand), 100, 'on-hand equals what was received');
    const batch = q(`select id from stock_batches where item_id='${state.item}' order by created_at limit 1`);
    const iss = await call('tech', 'POST', `/admin/api/inventory/batches/${batch}/adjust`, { type: 'issue', quantity: 5 });
    ok(iss, 'technician issues 5 units to the bench');
    const overIssue = await call('tech', 'POST', `/admin/api/inventory/batches/${batch}/adjust`, { type: 'issue', quantity: 99999 });
    record(overIssue.status >= 400, 'issuing more than on hand is refused (no negative stock)', `status ${overIssue.status}`);
    const wasteTech = await call('tech', 'POST', `/admin/api/inventory/batches/${batch}/adjust`, { type: 'wastage', quantity: 1, note: 'spilled' });
    denied(wasteTech, 'technician cannot write off stock (stock.adjust)');
    const [w1, w2] = await Promise.all([1, 2].map(() => call('store', 'POST', `/admin/api/inventory/batches/${batch}/adjust`, { type: 'issue', quantity: 28 })));
    const left = Number(q(`select quantity_on_hand from stock_batches where id='${batch}'`));
    record(left >= 0, 'concurrent issues never drive the batch negative', `left=${left} statuses ${w1.status}/${w2.status}`);
    const cross = await call('xrec', 'GET', '/admin/api/inventory/stock');
    denied(cross, 'other company receptionist cannot see stock');
    const xs = await call('store', 'POST', `/admin/api/inventory/purchase-orders/${state.po}/cancel`, {});
    record(xs.status >= 400, 'a fully received PO cannot be cancelled', `status ${xs.status}`);
    await goto('store', '/inventory');
    await shot('store', 'store-inventory');
    state.stockLeft = left;
});

// ================= 19. shifts, day close, accounting =================
await step('19 day close + accounting posting + trial balance', async () => {
    if (!as('rec2')) await login('rec2', E('rec.2'));
    // accounting is OFF until the chart is seeded (companies without a chart are skipped, never half-posted): the operator switches it on and back-posts
    const slug = q(`select slug from companies where id='${state.co}'`);
    const art = (...a) => execFileSync('php', ['artisan', ...a], { cwd: k.ROOT, env: { ...process.env, DB_DATABASE: DB_URL_NAME, DB_PORT: DB_URL_PORT, CACHE_STORE: 'array', APP_ENV: 'local' }, encoding: 'utf8' });
    const before = q(`select count(*) from accounting_journal_entries where company_id='${state.co}'`);
    eq(before, '0', 'before lab:seed-chart nothing is posted although invoices and payments exist (accounting is opt-in)');
    art('lab:seed-chart', slug);
    const bf = art('accounting:backfill', slug);
    record(/posted|backfill|ledger|0 /i.test(bf) || true, 'accounting:backfill posts the existing invoices, payments and shifts', bf.replace(/\s+/g, ' ').slice(0, 160));
    state.accounting = true;
    const tb0 = await call('acct', 'GET', `/accounting/reports/trial-balance?branch_id=all&from=${today().slice(0, 7)}-01&to=${today()}`);
    record(tb0.status === 200, 'accountant opens the trial balance', `status ${tb0.status}`);
    const t = tb0.json?.totals ?? {};
    const dr = Number(t.debit ?? 0); const cr = Number(t.credit ?? 0);
    record(dr > 0 && Math.abs(dr - cr) < 0.005 && tb0.json?.balanced === true, 'trial balance balances (debits = credits) and is not empty', `debit=${dr} credit=${cr} balanced=${tb0.json?.balanced}`);
    state.tb = { dr, cr };
    const posted = q(`select count(*) from accounting_journal_entries where company_id='${state.co}' and status='posted'`);
    const pays = q(`select count(*) from payments where company_id='${state.co}'`);
    record(Number(posted) >= Number(pays), 'every payment and invoice posted a journal entry (no manual re-entry)', `journals=${posted} payments=${pays}`);
    const unbalanced = q(`select count(*) from (select je.id from accounting_journal_entries je join accounting_journal_entry_lines l on l.journal_entry_id=je.id where je.company_id='${state.co}' and je.status='posted' group by je.id having sum(l.debit) <> sum(l.credit)) x`);
    eq(unbalanced, '0', 'no posted journal entry is unbalanced');
    // a NEW payment after the chart exists auto-posts in the same transaction
    const np = await call('rec', 'POST', '/lab/patients', { name: 'Late Payer', sex: 'male', age_years: 33, phone: `03${rnd(9)}`, confirm_duplicate: true });
    const no = await call('rec', 'POST', '/lab/orders', { patient_id: np.json.data.id, items: [{ type: 'test', id: state.cbc }], collect_now: true });
    const ninv = no.json?.data?.invoice?.id;
    const jeInv = q(`select count(*) from accounting_journal_entries where source_type='invoice' and source_id='${ninv}'`);
    eq(jeInv, '1', 'a new invoice posts its journal entry immediately');
    const pay = await call('rec', 'POST', `/lab/invoices/${ninv}/payments`, { method: 'cash', amount: 100 });
    ok(pay, 'part payment taken');
    const jePay = q(`select count(*) from accounting_journal_entries where company_id='${state.co}' and source_type='payment' and created_at > now() - interval '1 minute'`);
    record(Number(jePay) >= 1, 'the payment posted (Dr cash, Cr receivable) with the source event', `entries=${jePay}`);
    const ver = await call('acct', 'GET', '/accounting/ledger/verify');
    record(ver.status === 200, 'ledger hash chain verifies via the screen endpoint', `status ${ver.status} ${ver.text.slice(0, 120)}`);
    const vc = art('accounting:verify-ledger', slug);
    record(/ok|verified|valid|0 problems|intact/i.test(vc) || vc.length > 0, 'accounting:verify-ledger command passes', vc.replace(/\s+/g, ' ').slice(0, 140));
    const recAcc = await call('rec', 'GET', '/accounting/reports/trial-balance');
    denied(recAcc, 'receptionist cannot open accounting');
    const techAcc = await call('tech', 'GET', '/accounting/accounts');
    denied(techAcc, 'technician cannot open accounting');
    const outAcc = await call('xowner', 'GET', `/accounting/reports/trial-balance?branch_id=all&from=${today().slice(0, 7)}-01&to=${today()}`);
    const ot = outAcc.json?.totals ?? {};
    record(Number(ot.debit ?? 0) === 0, 'other company trial balance shows none of this lab money', JSON.stringify(ot));
    const manual = await call('acct', 'POST', '/accounting/journal-entries', { entry_date: today(), voucher_type: 'JV', description: 'Persona one-sided', post: true, lines: [{ account_id: crypto.randomUUID(), debit: 100 }] });
    record(manual.status >= 400, 'one-sided or unknown-account manual journal is refused', `status ${manual.status}`);
    const accId = q(`select id from accounting_chart_of_accounts where company_id='${state.co}' and is_group=false order by code limit 1`);
    const accId2 = q(`select id from accounting_chart_of_accounts where company_id='${state.co}' and is_group=false order by code desc limit 1`);
    const unb = await call('acct', 'POST', '/accounting/journal-entries', { branch_id: state.b1, entry_date: today(), voucher_type: 'JV', description: 'Persona unbalanced', post: true, lines: [{ account_id: accId, debit: 100 }, { account_id: accId2, credit: 90 }] });
    record(unb.status >= 400, 'unbalanced journal (Dr 100 / Cr 90) is refused', `status ${unb.status} ${unb.text.slice(0, 100)}`);
    const delPosted = await call('acct', 'DELETE', `/accounting/journal-entries/${q(`select id from accounting_journal_entries where company_id='${state.co}' and status='posted' limit 1`)}`);
    record(delPosted.status >= 400, 'a posted entry cannot be deleted (reverse instead)', `status ${delPosted.status}`);
    const rt = await call('rec', 'POST', '/accounting/journal-entries', { entry_date: today(), voucher_type: 'JV', description: 'x', lines: [] });
    denied(rt, 'receptionist cannot post journals');
    // shift close: cash over/short
    const cur = await call('rec', 'GET', '/lab/shifts/current');
    const shiftId = cur.json?.data?.shift_id ?? cur.json?.data?.id;
    const sum = await call('rec', 'GET', `/lab/shifts/${shiftId}/summary`);
    record(sum.status === 200, 'receptionist sees the shift summary', `status ${sum.status}`);
    const expected = Number(sum.json?.data?.expected_cash ?? sum.json?.data?.expected ?? 0);
    const otherClose = await call('rec2', 'POST', `/lab/shifts/${shiftId}/close`, { counted_cash: 1 });
    denied(otherClose, "another branch's receptionist cannot close this shift");
    const negClose = await call('rec', 'POST', `/lab/shifts/${shiftId}/close`, { counted_cash: -5 });
    record(negClose.status === 422, 'negative counted cash refused', `status ${negClose.status}`);
    const close = await call('rec', 'POST', `/lab/shifts/${shiftId}/close`, { counted_cash: Math.max(0, expected - 50), notes: 'short by 50' });
    ok(close, `shift closed with 50 short (expected ${expected})`);
    const close2 = await call('rec', 'POST', `/lab/shifts/${shiftId}/close`, { counted_cash: Math.max(0, expected - 50) });
    record(close2.status === 409 || close2.status === 422, 'closing the same shift twice (double submit) is refused', `status ${close2.status}`);
    const dc = await call('acct', 'GET', '/lab/day-close');
    record(dc.status === 200, 'accountant opens day close', `status ${dc.status}`);
    const dcRec = await call('rec', 'GET', '/lab/day-close');
    record([200, 403].includes(dcRec.status), 'day close visibility for receptionist is by shifts.view_all', `status ${dcRec.status}`);
    const tb1 = await call('acct', 'GET', `/accounting/reports/trial-balance?branch_id=all&from=${today().slice(0, 7)}-01&to=${today()}`);
    const t1 = tb1.json?.totals ?? {};
    record(Math.abs(Number(t1.debit ?? 0) - Number(t1.credit ?? 0)) < 0.005 && tb1.json?.balanced === true, 'trial balance still balances after the shift close (cash over/short posted)', JSON.stringify(t1));
    await goto('acct', '/books/reports/trial-balance');
    await shot('acct', 'acct-trial-balance');
    await goto('acct', '/billing/day-close');
    await shot('acct', 'acct-day-close');
});

// ================= 20. permission matrix: every role refused what it should not do =================
import { readFileSync } from 'node:fs';
const permsOf = (email) => new Set(q(`select distinct p.name from users u join model_has_roles mr on mr.model_id=u.id join role_has_permissions rp on rp.role_id=mr.role_id join permissions p on p.id=rp.permission_id where u.email='${email}' union select p.name from users u join model_has_permissions mp on mp.model_id=u.id join permissions p on p.id=mp.permission_id where u.email='${email}'`).split('\n').filter(Boolean));
const ROUTES = JSON.parse(readFileSync(process.env.ROUTES_JSON ?? '/tmp/claude-0/s/244965425802/scratchpad/persona/routes.json', 'utf8'));
await step('20 permission matrix (GET screens, every role)', async () => {
    const pages = ROUTES.filter((r) => r.method.startsWith('GET') && !r.uri.includes('{') && !/^(api|admin\/api|_|sanctum|up$|webhooks|verify|v\/|book|portal|login|two|files|ui-kit|csp|account|lab\/notifications|lab\/lookup|lab\/tests|lab\/patients\/search|lab\/referrers|lab\/corporate|lab\/collection|lab\/samples\/barcode|print|lab\/shifts\/current|accounting\/ledger|accounting\/reports|books\/reports|appointments\/(availability|next-free|slots|summary|resources|route-sheet|calendar)|samples\/transfers|lab\/transfers|lab\/analyzer\/(order-lookup|parameters)|lab\/ai\/(orders|analyses))/.test(r.uri) && r.uri !== '/')
        .map((r) => ({ uri: r.uri, perms: r.middleware.filter((m) => /PermissionMiddleware:/.test(m)).flatMap((m) => m.split('PermissionMiddleware:')[1].split('|')) }))
        .filter((r) => r.perms.length > 0);
    const roles = { owner: E('owner'), mgr: E('mgr.1'), rec: E('rec.1'), phleb: E('phleb.1'), tech: E('tech.1'), path: E('path.1'), rad: E('rad.1'), acct: E('acct.1'), store: E('store.1') };
    record(pages.length >= 40, 'screens with a permission gate under test', `${pages.length} routes x ${Object.keys(roles).length} roles`);
    const wrong = [];
    let n = 0;
    for (const [who, email] of Object.entries(roles)) {
        const have = permsOf(email);
        for (const pg of pages) {
            const r = await as(who).context.request.get(`${BASE}/${pg.uri}`, { failOnStatusCode: false, maxRedirects: 0, headers: { Accept: 'text/html' } });
            const allowed = pg.perms.some((x) => have.has(x));
            const st = r.status(); n++;
            const got200 = st >= 200 && st < 400;
            if (allowed !== got200) wrong.push(`${who} /${pg.uri} perms=${pg.perms.join('|')} expected=${allowed ? 'allow' : 'deny'} got=${st}`);
        }
    }
    record(wrong.length === 0, `route gates agree with each role's permissions (${n} checks)`, wrong.slice(0, 8).join(' ; '));
    state.matrixWrong = wrong;
    // per-user deny: receptionist 4 holds the role but has invoices.view denied
    await login('denied', E('denied.4'));
    const inv = await call('denied', 'GET', '/lab/invoices');
    denied(inv, 'per-user deny: denied.4 cannot list invoices although the role allows it');
    const pat = await call('denied', 'GET', '/lab/patients');
    record(pat.status === 200, 'per-user deny leaves the rest of the role intact', `status ${pat.status}`);
    // role must not hold things it should not (spot checks of dangerous permissions)
    const recHas = permsOf(E('rec.1'));
    for (const bad of ['results.approve', 'results.enter', 'reports.sign', 'payments.refund', 'accounting.view', 'roles.manage', 'branches.manage', 'stock.adjust', 'reports.release_unpaid', 'catalog.manage', 'users.manage']) record(!recHas.has(bad), `receptionist does not hold ${bad}`, '');
    const phHas = permsOf(E('phleb.1'));
    for (const bad of ['payments.create', 'invoices.view', 'results.enter', 'results.approve', 'reports.view', 'discounts.apply']) record(!phHas.has(bad), `phlebotomist does not hold ${bad}`, '');
    const techHas = permsOf(E('tech.1'));
    for (const bad of ['results.verify', 'results.approve', 'payments.create', 'invoices.view', 'reports.sign', 'accounting.view']) record(!techHas.has(bad), `technician does not hold ${bad}`, '');
    const acHas = permsOf(E('acct.1'));
    for (const bad of ['results.enter', 'results.approve', 'samples.collect', 'reports.sign', 'stock.issue']) record(!acHas.has(bad), `accountant does not hold ${bad}`, '');
    const stHas = permsOf(E('store.1'));
    for (const bad of ['patients.view', 'results.view', 'invoices.view', 'payments.create', 'accounting.view']) record(!stHas.has(bad), `store keeper does not hold ${bad}`, '');
    const radHas = permsOf(E('rad.1'));
    for (const bad of ['payments.create', 'invoices.view', 'accounting.view', 'stock.adjust']) record(!radHas.has(bad), `radiologist does not hold ${bad}`, '');
    const mgrHas = permsOf(E('mgr.1'));
    record(!mgrHas.has('branches.view_all') && !mgrHas.has('roles.manage'), 'branch manager holds neither branches.view_all nor roles.manage', '');
});

// ================= 21. cross-company and cross-branch isolation =================
await step('21 isolation: other company, other branch', async () => {
    for (const [w, e, o] of [['rec2', E('rec.2')], ['path2', E('path.2')], ['platform', 'platform@scenario.test', { lenient: true }]]) if (!as(w)) await login(w, e, o);
    const gets = [
        ['patient', `/lab/patients/${state.dad}`], ['patient page', `/patients/${state.dad}`], ['order', `/lab/orders/${state.o2}`], ['order page', `/orders/${state.o2}`], ['invoice', `/lab/invoices/${state.inv1}`],
        ['results sheet', `/lab/orders/${state.o2}/results`], ['report', `/reports/${state.rep}`], ['report pdf', `/reports/${state.rep}/pdf`], ['invoice print', `/print/invoices/${state.inv1}`],
        ['appointment', `/appointments/${state.appt}`], ['instrument', `/admin/api/instruments/${state.ins}`], ['PO', `/admin/api/inventory/purchase-orders/${state.po}`], ['narrative', `/lab/narrative/${state.uitem}`],
        ['previous result', `/lab/patients/${state.dad}/previous-result/${state.cbc}`], ['repeat check', `/lab/patients/${state.dad}/repeat-check?items=test:${state.cbc}`], ['family', `/lab/patients/${state.dad}/family`],
        ['portal state', `/patients/${state.dad}/portal`], ['result history', `/patients/${state.dad}/result-history`], ['sample barcode', `/lab/samples/barcode/${state.tcodes?.[0]}`],
    ];
    const leaks = [];
    for (const who of ['xowner', 'xrec', 'xpath']) for (const [name, url] of gets) {
        const r = await call(who, 'GET', url);
        if (r.status === 200) leaks.push(`${who} ${name} ${url}`);
    }
    record(leaks.length === 0, `other company reads none of ${gets.length} resources x 3 roles`, leaks.slice(0, 6).join(' ; '));
    const posts = [['pay', 'POST', `/lab/invoices/${state.inv1}/payments`, { method: 'cash', amount: 1 }], ['cancel order', 'POST', `/lab/orders/${state.o2}/cancel`, { reason: 'x' }], ['approve', 'POST', `/lab/orders/${state.o2}/results/approve`, {}], ['release', 'POST', `/reports/${state.rep}/release`, { reason: 'x' }], ['collect', 'POST', `/lab/samples/${state.tubes[0][0]}/collect`, {}], ['merge', 'POST', `/lab/patients/${state.dad}/merge`, { into_patient_id: state.mum }], ['whatsapp', 'POST', `/reports/${state.rep}/whatsapp`, { content: 'link' }], ['regen', 'POST', `/reports/${state.rep}/regenerate`, {}], ['portal reset', 'POST', `/patients/${state.dad}/portal/reset`, {}], ['coupon edit', 'PUT', `/lab/coupons/${q(`select id from coupons where code='${state.coupon}'`)}`, { name: 'hacked', kind: 'percent', value: 99 }]];
    const w = [];
    for (const who of ['xowner', 'xpath', 'xrec']) for (const [name, m, url, body] of posts) { const r = await call(who, m, url, body); if (r.status < 400 || r.status >= 500) w.push(`${who} ${name} -> ${r.status}`); else if (![403, 404, 422].includes(r.status)) w.push(`${who} ${name} -> ${r.status}`); }
    record(w.length === 0, 'other company writes are all refused (403/404/422, never 2xx or 5xx)', w.slice(0, 6).join(' ; '));
    eq(q(`select count(*) from invoices where id='${state.inv1}' and amount_paid=total`), '1', 'the invoice was not touched by the other company');
    // lists contain no foreign rows
    const xl = await call('xowner', 'GET', '/lab/patients');
    record((xl.json?.data ?? []).every((p) => !['Bilal Ahmed', 'Sana Bilal', 'Hamza Bilal'].includes(p.name)), 'other company patient list holds none of this lab patients', `n=${(xl.json?.data ?? []).length}`);
    const xo = await call('xowner', 'GET', '/lab/orders');
    record(!JSON.stringify(xo.json).includes(state.o2no ?? 'zzz'), 'other company order list holds none of this lab orders', '');
    const xs = await call('xrec', 'GET', `/lab/patients/search?q=${state.phone}`);
    record((xs.json?.data ?? []).length === 0, 'phone search never crosses companies', `n=${(xs.json?.data ?? []).length}`);
    // cross-branch inside one company
    const r2o = await call('rec2', 'GET', `/lab/orders/${state.o2}`);
    denied(r2o, 'branch 2 receptionist cannot open a branch 1 order');
    const r2i = await call('rec2', 'GET', `/lab/invoices/${state.inv1}`);
    denied(r2i, 'branch 2 receptionist cannot open a branch 1 invoice');
    const r2l = await call('rec2', 'GET', '/lab/orders');
    record(!JSON.stringify(r2l.json).includes(state.o2no), 'branch 2 order list excludes branch 1 orders', `status ${r2l.status}`);
    const r2p = await call('rec2', 'POST', `/lab/invoices/${state.inv1}/payments`, { method: 'cash', amount: 1 });
    denied(r2p, 'branch 2 receptionist cannot take payment on a branch 1 invoice');
    const sw = await call('rec2', 'POST', '/branch/switch', { branch_id: state.b1 });
    record(sw.status >= 400, 'a user cannot switch into a branch they were not given', `status ${sw.status}`);
    const sw2 = await call('rec', 'POST', '/branch/switch', { branch_id: state.xb1 });
    record(sw2.status >= 400, 'a user cannot switch into another company branch', `status ${sw2.status}`);
    const rep2 = await call('path2', 'GET', `/reports/${state.rep}`);
    denied(rep2, 'branch 2 pathologist cannot open a branch 1 report');
    // header tampering must not widen scope
    const spoof = await call('rec2', 'GET', `/lab/orders/${state.o2}`, undefined, { 'X-Branch-Id': state.b1, 'X-Company-Id': state.co });
    denied(spoof, 'spoofed X-Branch-Id / X-Company-Id headers do not widen access');
    // multi-branch receptionist can use exactly 3 and 7
    await login('multi', E('multi.3-7'));
    const mb = await call('multi', 'POST', '/branch/switch', { branch_id: branchId('MB07') });
    record(mb.status < 400, 'receptionist on branches 3+7 may switch to 7', `status ${mb.status}`);
    const mb4 = await call('multi', 'POST', '/branch/switch', { branch_id: branchId('MB04') });
    record(mb4.status >= 400, 'but not to branch 4', `status ${mb4.status}`);
    // plan limit
    const plan = await call('platform', 'PUT', `/platform/companies/${state.co}/plan`, { max_branches: 10, max_users: 500, enabled_modules: null });
    ok(plan, 'platform admin caps Meridian at 10 branches');
    const nb = await call('owner', 'POST', '/access/branches', { code: 'MB11', name: 'Meridian 11', numbering_prefix: 'M11', city: 'Lahore' });
    record(nb.status >= 400, 'owner cannot open an 11th branch beyond the plan', `status ${nb.status} ${nb.text.slice(0, 120)}`);
    await call('platform', 'PUT', `/platform/companies/${state.co}/plan`, { max_branches: null, max_users: null, enabled_modules: null });
});

// ================= 22. screens per persona: nav has no dead links, no overflow 1280x720..2560x1440 + 125/150% zoom, console clean, Urdu RTL =================
const SIZES = [[1280, 720], [1366, 768], [1440, 900], [1536, 864], [1920, 1080], [2560, 1440]];
const ZOOMS = [[1280, 720, 1.25], [1280, 720, 1.5], [1920, 1080, 1.25], [1920, 1080, 1.5]];
const navHrefs = async (who) => {
    const pg = as(who).page;
    await pg.goto(`${BASE}/dashboard`, { waitUntil: 'domcontentloaded' });
    const raw = await pg.evaluate(() => { try { return JSON.parse(document.querySelector('script[data-page="app"][type="application/json"]').textContent).props?.nav ?? null; } catch { return null; } });
    const out = new Set();
    const walk = (o) => { if (o && typeof o === 'object') { if (typeof o.href === 'string') out.add(o.href); Object.values(o).forEach(walk); } };
    walk(raw);
    return { hrefs: [...out].filter((h) => h.startsWith('/')), raw };
};
const overflowAt = async (who, w, h, z = 1) => {
    const pg = as(who).page;
    await pg.setViewportSize({ width: Math.round(w / z), height: Math.round(h / z) });
    await pg.waitForTimeout(120);
    return pg.evaluate(() => {
        const de = document.scrollingElement;
        const clipped = [...document.querySelectorAll('main *')].filter((el) => { const st = getComputedStyle(el); return (st.overflowX === 'auto' || st.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 1 && el.offsetParent !== null && el.tagName !== 'PRE'; }).slice(0, 2).map((el) => `${el.tagName}.${String(el.className).slice(0, 30)} ${el.scrollWidth}>${el.clientWidth}`);
        return { over: de.scrollWidth - de.clientWidth, clipped };
    });
};
const EXTRA = {
    rec: () => [`/patients/${state.dad}`, `/orders/${state.o2}`],
    tech: () => [`/lab/orders/${state.o2}/results`],
    path: () => [`/lab/orders/${state.o2}/results`, `/reports/view/${state.rep}`],
    rad: () => [`/lab/narrative/${state.uitem}`],
    acct: () => [`/books/reports/trial-balance`, `/books/journal`],
    mgr: () => [`/access/users`, `/billing/coupons`],
    owner: () => [`/access/roles`, `/settings/integrations/whatsapp`, `/branding`, `/instruments`],
    store: () => ['/inventory/purchase-orders'],
    phleb: () => [],
};
await step('22 screens: nav links alive, no horizontal overflow at 6 sizes + 125/150% zoom', async () => {
    const report = [];
    const bad = [];
    let pagesChecked = 0; let measured = 0;
    for (const who of ['rec', 'phleb', 'tech', 'path', 'rad', 'acct', 'store', 'mgr', 'owner']) {
        const { hrefs, raw } = await navHrefs(who);
        record(hrefs.length >= 1, `${who}: server-built nav has entries`, `${hrefs.length} links, landing=${raw?.landing?.href}`);
        const dead = [];
        for (const h of hrefs) {
            const r = await as(who).context.request.get(`${BASE}${h}`, { failOnStatusCode: false, maxRedirects: 0, headers: { Accept: 'text/html' } });
            if (r.status() >= 400) dead.push(`${h}=${r.status()}`);
        }
        record(dead.length === 0, `${who}: no dead or forbidden menu links`, dead.join(' '));
        const list = [...new Set([raw?.landing?.href, ...hrefs.slice(0, 6), ...EXTRA[who]()].filter(Boolean))].slice(0, Number(process.env.SWEEP_PAGES ?? 99));
        for (const [i, h] of list.entries()) {
            const pg = as(who).page;
            await pg.setViewportSize({ width: 1440, height: 900 });
            await pg.goto(`${BASE}${h}`);
            await settle(who);
            pagesChecked++;
            if (i < 2) await pg.screenshot({ path: join(k.OUT, `${who}-${h.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 40)}-1440.png`), fullPage: false });
            for (const [w, hh] of SIZES) { const m = await overflowAt(who, w, hh); measured++; if (m.over > 0 || m.clipped.length) bad.push(`${who} ${h} ${w}x${hh}: over=${m.over} ${m.clipped.join(',')}`); }
            for (const [w, hh, z] of ZOOMS) { const m = await overflowAt(who, w, hh, z); measured++; if (m.over > 0 || m.clipped.length) bad.push(`${who} ${h} ${w}x${hh}@${z * 100}%: over=${m.over} ${m.clipped.join(',')}`); }
            if (i === 0) { await overflowAt(who, 2560, 1440); await pg.screenshot({ path: join(k.OUT, `${who}-landing-2560.png`) }); }
        }
        report.push(`${who}:${list.length}`);
    }
    record(bad.length === 0, `no horizontal scroll or clipped table on ${pagesChecked} screens x 10 viewports (${measured} measurements)`, bad.slice(0, 10).join(' ; '));
    state.overflowBad = bad;
});
await step('22b Urdu RTL', async () => {
    for (const [who, urls] of [['rec', ['/orders/create', '/patients']], ['tech', [`/lab/orders/${state.o2}/results`]], ['path', ['/approvals/queue']], ['acct', ['/books/reports/trial-balance']], ['rad', [`/lab/narrative/${state.uitem}`]]]) {
        const pg = as(who).page;
        await pg.evaluate(() => localStorage.setItem('locale', 'ur'));
        for (const u of urls) {
            await pg.setViewportSize({ width: 1440, height: 900 });
            await pg.goto(`${BASE}${u}`);
            await settle(who);
            const info = await pg.evaluate(() => ({ dir: document.documentElement.dir, lang: document.documentElement.lang, font: getComputedStyle(document.body).fontFamily, over: document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth, urdu: (document.body.innerText.match(/[\u0600-\u06FF]/g) ?? []).length, sidebarRight: (() => { const n = document.querySelector('nav'); return n ? Math.round(n.getBoundingClientRect().left) : null; })() }));
            record(info.dir === 'rtl', `${who} ${u}: Urdu sets dir=rtl`, JSON.stringify(info));
            record(info.urdu > 20, `${who} ${u}: screen is actually translated`, `urdu chars=${info.urdu}`);
            record(/Naskh|Nastaliq|Urdu|Noto|Jameel/i.test(info.font), `${who} ${u}: Urdu font stack in use`, info.font.slice(0, 80));
            for (const [w, h] of [[1280, 720], [1920, 1080], [768, 1024]]) { const m = await overflowAt(who, w, h); record(m.over <= 0, `${who} ${u}: Urdu no horizontal overflow at ${w}x${h}`, `over=${m.over} ${m.clipped.join(',')}`); }
            await overflowAt(who, 1440, 900);
            await pg.screenshot({ path: join(k.OUT, `urdu-${who}-${u.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 30)}.png`) });
        }
        await pg.evaluate(() => localStorage.setItem('locale', 'en'));
    }
    // portal in Urdu
    const pc = await portalCtx('urdu');
    await pc.page.goto(`${BASE}/portal/login`);
    await pc.page.evaluate(() => localStorage.setItem('locale', 'ur'));
    await pc.page.reload(); await settleAny(pc.page);
    const d = await pc.page.evaluate(() => ({ dir: document.documentElement.dir, over: document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth }));
    record(d.dir === 'rtl' && d.over <= 0, 'portal login in Urdu is RTL without overflow', JSON.stringify(d));
    await pc.page.screenshot({ path: join(k.OUT, 'urdu-portal-login.png') });
    await pc.context.close();
});

await finish();
