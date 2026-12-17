/**
 * Seeds a believable lab-books scenario through the app's own endpoints (so every posting rule runs for real):
 * paid / part-paid / credit orders on three branches, a supplier with a received purchase order, a referrer, manual entries.
 * `call(method, url, body)` must run inside a logged-in page (owner of the company with the 10-branch scenario).
 */
export async function seedBooks({ call, ids }) {
    const out = { orders: 0, errors: [] };
    const must = (r, what) => {
        if (r.status >= 300) out.errors.push(`${what}: ${r.status} ${JSON.stringify(r.json).slice(0, 160)}`);
        return r;
    };
    const tests = ['CBC', 'LIPID', 'HBA1C', 'LFT', 'RFT', 'TSH'];
    const testIds = [];
    for (const code of tests) {
        const id = ids.test(code);
        if (id) testIds.push(id);
    }
    const names = ['Ayesha Khan', 'Bilal Ahmed', 'Sadia Noor', 'Usman Ali', 'Hina Malik', 'Farhan Raza', 'Zainab Iqbal', 'Omar Siddiqui', 'Mehwish Tariq', 'Kashif Hussain', 'Rabia Anwar', 'Tahir Mehmood'];
    let n = 0;
    for (const branch of ids.branches.slice(0, 3)) {
        must(await call('POST', '/branch/switch', { branch_id: branch }), 'switch branch');
        const cur = (await call('GET', '/lab/shifts/current')).json?.data;
        const curId = cur?.shift_id ?? cur?.id;
        if (curId) must(await call('POST', `/lab/shifts/${curId}/close`, { counted_cash: '1000', notes: 'seed close' }), 'close shift');
        const opened = must(await call('POST', '/lab/shifts/open', { opening_cash: '1000' }), 'open shift');
        const openedId = opened.json?.data?.shift_id ?? opened.json?.shift_id ?? (await call('GET', '/lab/shifts/current')).json?.data?.shift_id;
        for (let i = 0; i < 4; i++) {
            const name = names[n % names.length];
            const p = must(await call('POST', '/lab/patients', { name: `${name} ${String.fromCharCode(65 + (n % 26))}${n}`, sex: n % 2 ? 'male' : 'female', dob: `19${60 + (n % 35)}-0${(n % 8) + 1}-1${n % 9}`, phone: `0300 55${String(n).padStart(5, '0')}` }), 'patient');
            const pid = p.json?.data?.id;
            if (!pid) continue;
            const items = testIds.slice(0, 1 + (n % 3)).map((id) => ({ type: 'test', id }));
            // total unknown up front: quote first
            const q = await call('POST', '/lab/orders/quote', { patient_id: pid, items });
            const total = Number(q.json?.data?.total ?? q.json?.total ?? q.json?.data?.quote?.total ?? 0);
            const pay = [];
            if (n % 4 === 0 && total) pay.push({ method: 'cash', amount: total.toFixed(2) });
            if (n % 4 === 1 && total) pay.push({ method: 'card', amount: total.toFixed(2), reference: `POS-${n}` });
            if (n % 4 === 2 && total) pay.push({ method: 'cash', amount: Math.max(1, Math.round(total / 2)).toFixed(2) });
            const o = must(await call('POST', '/lab/orders', { patient_id: pid, items, ...(pay.length ? { payments: pay } : {}) }), `order ${n}`);
            if (o.status === 201) out.orders++;
            n++;
        }
        if (openedId) must(await call('POST', `/lab/shifts/${openedId}/close`, { counted_cash: '1000', notes: 'seed close' }), 'close shift (end of branch)');
    }

    // supplier + a received purchase order (goods receipt: Dr inventory, Cr payables) on the first branch
    must(await call('POST', '/branch/switch', { branch_id: ids.branches[0] }), 'switch branch');
    const sup = must(await call('POST', '/admin/api/masters/suppliers', { code: 'ALSHIFA', name: 'Al-Shifa Reagents Pvt Ltd', phone: '0321 1234567', payment_terms_days: 30 }), 'supplier');
    const item = must(await call('POST', '/admin/api/masters/items', { sku: 'RGT-CBC-01', name: 'CBC Reagent Pack', category: 'reagent', uom: 'box', standard_cost: 18500 }), 'item');
    const supId = sup.json?.data?.id;
    const itemId = item.json?.data?.id;
    if (supId && itemId) {
        const po = must(await call('POST', '/admin/api/inventory/purchase-orders', { supplier_id: supId, lines: [{ item_id: itemId, qty_ordered: 10, unit_cost: 18500 }] }), 'po');
        const poId = po.json?.data?.id;
        if (poId) {
            must(await call('POST', `/admin/api/inventory/purchase-orders/${poId}/send`), 'po send');
            const det = await call('GET', `/admin/api/inventory/purchase-orders/${poId}`);
            const line = det.json?.data?.lines?.[0]?.id;
            if (line) must(await call('POST', `/admin/api/inventory/purchase-orders/${poId}/receive`, { supplier_invoice_no: 'INV-7741', lines: [{ line_id: line, qty: 10, batch_no: 'B-2026-12', unit_cost: 18500 }] }), 'po receive');
        }
    }
    must(await call('POST', '/admin/api/masters/referrers', { code: 'DRNAVEED', name: 'Dr. Naveed Akhtar', kind: 'doctor' }), 'referrer');

    // manual journal: owner capital into the bank, a posted rent expense, an open draft
    const acc = async (code) => (await call('GET', `/accounting/accounts?filter[code]=${code}&per_page=5`)).json?.data?.[0]?.id;
    const bank = (await call('GET', '/accounting/accounts?filter[type]=ASSET&filter[is_group]=0&per_page=200')).json?.data ?? [];
    const equity = (await call('GET', '/accounting/accounts?filter[type]=EQUITY&filter[is_group]=0&per_page=200')).json?.data ?? [];
    const expense = (await call('GET', '/accounting/accounts?filter[type]=EXPENSE&filter[is_group]=0&per_page=200')).json?.data ?? [];
    const cashLike = bank.find((a) => /bank/i.test(a.name)) ?? bank[0];
    const cap = equity[0];
    const rent = expense.find((a) => /rent/i.test(a.name)) ?? expense[0];
    out.accounts = { cashLike, cap, rent };
    const today = new Date().toISOString().slice(0, 10);
    if (cashLike && cap && rent) {
        must(await call('POST', '/accounting/journal-entries', { branch_id: ids.branches[0], entry_date: today, voucher_type: 'JV', description: 'Owner capital introduced', post: true, lines: [{ account_id: cashLike.id, debit: '500000' }, { account_id: cap.id, credit: '500000' }] }), 'capital');
        must(await call('POST', '/accounting/journal-entries', { branch_id: ids.branches[0], entry_date: today, voucher_type: 'JV', description: 'Rent for December', reference: 'RENT-12', post: true, lines: [{ account_id: rent.id, debit: '85000' }, { account_id: cashLike.id, credit: '85000' }] }), 'rent');
        must(await call('POST', '/accounting/journal-entries', { branch_id: ids.branches[0], entry_date: today, voucher_type: 'JV', description: 'Courier charges (draft)', lines: [{ account_id: rent.id, debit: '2500' }, { account_id: cashLike.id, credit: '2500' }] }), 'draft');
    }
    return out;
}
