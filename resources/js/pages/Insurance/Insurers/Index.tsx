import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Building2, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Sheet, Tabs, Textarea } from '@/components/ui';
import { HeaderAction, Rows, Section, type Col } from '@/components/insurance/kit';
import { KINDS, useAct } from '@/lib/insurance';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Insurer { id: string; code: string; name: string; kind: string; contact_person: string | null; is_active: boolean; panels: number }
interface Reason { id: string; code: string; name: string; category: string; is_appealable: boolean; is_active: boolean }

export default function InsurersIndex({ insurers, denial_reasons }: { insurers: Insurer[]; kinds: string[]; denial_reasons: Reason[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'insurers' | 'reasons'>('insurers');
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState({ code: '', name: '', kind: 'private_insurer', contact_person: '', notes: '' });
    const { act, busy, errors } = useAct();
    const kindLabel = (k: string) => t(`ins.kind.${k}` as MessageKey);

    const save = async () => { if (await act('post', '/insurance/insurers', { ...form, contact_person: form.contact_person || null, notes: form.notes || null })) { setOpen(false); setForm({ code: '', name: '', kind: 'private_insurer', contact_person: '', notes: '' }); } };

    const cols: Col<Insurer>[] = [
        { key: 'name', header: t('ins.insurer'), primary: true, cell: (r) => <Link href={`/insurance/insurers/${r.id}`} className="font-medium text-accent hover:underline">{r.name}</Link> },
        { key: 'code', header: t('ins.code'), cell: (r) => <bdi dir="ltr">{r.code}</bdi> },
        { key: 'kind', header: t('ins.kind'), cell: (r) => kindLabel(r.kind) },
        { key: 'panels', header: t('ins.panels'), end: true, cell: (r) => r.panels },
        { key: 'on', header: t('ins.status'), end: true, cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('ins.active') : t('ins.inactive')}</Badge> },
    ];
    const rcols: Col<Reason>[] = [
        { key: 'code', header: t('ins.code'), primary: true, cell: (r) => <bdi dir="ltr">{r.code}</bdi> },
        { key: 'name', header: t('ins.reason'), cell: (r) => r.name },
        { key: 'cat', header: t('ins.category'), cell: (r) => t(`ins.cat.${r.category}` as MessageKey) },
        { key: 'app', header: t('ins.appealable'), end: true, cell: (r) => (r.is_appealable ? t('ins.yes') : t('ins.no')) },
    ];

    return (
        <AppLayout title={t('ins.insurers.title')} actions={can('insurance.manage') ? <HeaderAction label={t('ins.insurers.add')} icon={<Plus className="size-4" aria-hidden />} onClick={() => setOpen(true)} data-testid="add-insurer" /> : undefined}>
            <p className="mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.insurers.lead')}</p>
            <div className="mb-4"><Tabs items={[{ key: 'insurers', label: t('ins.insurers.title'), count: insurers.length }, { key: 'reasons', label: t('ins.reasons'), count: denial_reasons.length }]} value={tab} onChange={setTab} /></div>
            <Section title={tab === 'insurers' ? t('ins.insurers.title') : t('ins.reasons')}>
                {tab === 'insurers' ? (insurers.length === 0
                    ? <EmptyState icon={Building2} title={t('ins.insurers.empty')} description={t('ins.insurers.emptyHint')} action={can('insurance.manage') ? <Button variant="primary" onClick={() => setOpen(true)}>{t('ins.insurers.add')}</Button> : undefined} />
                    : <Rows cols={cols} rows={insurers} rowKey={(r) => r.id} label={t('ins.insurers.title')} onOpen={(r) => router.visit(`/insurance/insurers/${r.id}`)} />)
                    : <Rows cols={rcols} rows={denial_reasons} rowKey={(r) => r.id} label={t('ins.reasons')} />}
            </Section>
            <Sheet open={open} onClose={() => setOpen(false)} title={t('ins.insurers.add')} description={t('ins.insurers.addHint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="save-insurer">{t('ins.save')}</Button><Button onClick={() => setOpen(false)}>{t('ins.cancel')}</Button></div>}>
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
