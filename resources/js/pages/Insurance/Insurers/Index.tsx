import { useState } from 'react';
import { Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Avatar, Badge, Button, Input, Select, Sheet, Tabs, Textarea } from '@/components/ui';
import { KINDS, useAct } from '@/lib/insurance';
import { useLocalList } from '@/lib/listController';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Insurer { id: string; code: string; name: string; kind: string; contact_person: string | null; is_active: boolean; panels: number }
interface Reason { id: string; code: string; name: string; category: string; is_appealable: boolean; is_active: boolean }

export default function InsurersIndex({ insurers, denial_reasons }: { insurers: Insurer[]; kinds: string[]; denial_reasons: Reason[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'insurers' | 'reasons'>('insurers');
    const insurerList = useLocalList();
    const reasonList = useLocalList();
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState({ code: '', name: '', kind: 'private_insurer', contact_person: '', notes: '' });
    const { act, busy, errors } = useAct();
    const kindLabel = (k: string) => t(`ins.kind.${k}` as MessageKey);

    const save = async () => { if (await act('post', '/insurance/insurers', { ...form, contact_person: form.contact_person || null, notes: form.notes || null })) { setOpen(false); setForm({ code: '', name: '', kind: 'private_insurer', contact_person: '', notes: '' }); } };

    const has = (q: string | undefined, ...parts: Array<string | null>) => !q || parts.some((x) => x?.toLowerCase().includes(q.trim().toLowerCase()));
    const iq = insurerList.query.filters;
    const shown = insurers.filter((i) => has(iq.q, i.name, i.code, i.contact_person) && (!iq.kind || i.kind === iq.kind));
    const rq = reasonList.query.filters;
    const reasons = denial_reasons.filter((r) => has(rq.q, r.name, r.code) && (!rq.category || r.category === rq.category));

    const insurerCols: DataListColumn<Insurer>[] = [
        { key: 'name', header: t('ins.insurer'), required: true, card: 'title', cell: (r) => <span className="flex items-center gap-3 py-1"><Avatar name={r.name} /><span className="font-medium">{r.name}</span></span>, value: (r) => r.name },
        { key: 'code', header: t('ins.code'), card: 'subtitle', cell: (r) => <bdi dir="ltr">{r.code}</bdi>, value: (r) => r.code },
        { key: 'kind', header: t('ins.kind'), cell: (r) => kindLabel(r.kind) },
        { key: 'contact', header: t('ins.contact'), show: 'lg', cell: (r) => r.contact_person ?? '-' },
        { key: 'panels', header: t('ins.panels'), align: 'end', cell: (r) => r.panels },
        { key: 'on', header: t('ins.status'), card: 'badge', cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('ins.active') : t('ins.inactive')}</Badge>, value: (r) => (r.is_active ? t('ins.active') : t('ins.inactive')) },
    ];
    const cat = (k: string) => t(`ins.cat.${k}` as MessageKey);
    const reasonCols: DataListColumn<Reason>[] = [
        { key: 'name', header: t('ins.reason'), required: true, card: 'title', cell: (r) => <span className="font-medium">{r.name}</span>, value: (r) => r.name },
        { key: 'code', header: t('ins.code'), card: 'subtitle', cell: (r) => <bdi dir="ltr">{r.code}</bdi>, value: (r) => r.code },
        { key: 'cat', header: t('ins.category'), cell: (r) => cat(r.category) },
        { key: 'app', header: t('ins.appealable'), cell: (r) => (r.is_appealable ? t('ins.yes') : t('ins.no')) },
    ];
    const search: FilterDef = { key: 'q', type: 'text', label: t('ins.search') };
    const add = can('insurance.manage') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setOpen(true)} data-testid="add-insurer">{t('ins.insurers.add')}</Button> : undefined;

    return (
        <AppLayout title={t('ins.insurers.title')} actions={add}>
            <div className="mb-4 [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs items={[{ key: 'insurers', label: t('ins.insurers.tab'), count: insurers.length }, { key: 'reasons', label: t('ins.reasons'), count: denial_reasons.length }]} value={tab} onChange={setTab} /></div>
            {tab === 'insurers' ? (
                <DataList<Insurer>
                    key="insurers" id="insurance-insurers" title={t('ins.insurers.title')} list={insurerList} rows={shown} meta={null} rowKey={(r) => r.id} rowHref={(r) => `/insurance/insurers/${r.id}`}
                    searchKey="q" columns={insurerCols} filters={[search, { key: 'kind', type: 'select', label: t('ins.kind'), options: KINDS.map((k) => ({ value: k, label: kindLabel(k) })) }]}
                    emptyTitle={t('ins.insurers.empty')} emptyDescription={t('ins.insurers.emptyHint')}
                />
            ) : (
                <DataList<Reason>
                    key="reasons" id="insurance-reasons" title={t('ins.reasons')} list={reasonList} rows={reasons} meta={null} rowKey={(r) => r.id}
                    searchKey="q" columns={reasonCols} filters={[search, { key: 'category', type: 'select', label: t('ins.category'), options: [...new Set(denial_reasons.map((r) => r.category))].map((k) => ({ value: k, label: cat(k) })) }]}
                />
            )}
            <Sheet open={open} onClose={() => setOpen(false)} title={t('ins.insurers.add')} description={t('ins.insurers.addHint')}
                footer={<div className="flex gap-2"><Button onClick={() => setOpen(false)}>{t('ins.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="save-insurer">{t('ins.save')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Input label={t('ins.name')} required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} autoFocus />
                    <Input label={t('ins.code')} required hint={t('ins.codeHint')} value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} error={errors.code} />
                    <Select label={t('ins.kind')} required value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })} options={KINDS.map((k) => ({ value: k, label: kindLabel(k) }))} error={errors.kind} />
                    <Input label={t('ins.contact')} value={form.contact_person} onChange={(e) => setForm({ ...form, contact_person: e.target.value })} error={errors.contact_person} />
                    <Textarea label={t('ins.notes')} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} error={errors.notes} />
                </div>
            </Sheet>
        </AppLayout>
    );
}
