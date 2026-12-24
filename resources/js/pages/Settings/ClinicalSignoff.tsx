import { useState } from 'react';
import { ShieldCheck, ShieldAlert } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, SettingRow, SettingsGroup, Sheet, Stat, Switch, Textarea, useToast } from '@/components/ui';
import { cn } from '@/lib/cn';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Row { department_id: string | null; name: string; code: string | null; ranges_total: number; ranges_unreviewed: number; critical_unreviewed: number; templates_total: number; templates_unreviewed: number }
interface Entry { id: string; scope: 'all' | 'department' | 'unassigned'; department: string | null; signed_by: string; signed_at: string; catalog_hash: string; ranges_signed: number; templates_signed: number; note: string | null }
interface Props {
    departments: Row[];
    totals: { ranges_total: number; ranges_unreviewed: number; critical_unreviewed: number; templates_total: number; templates_unreviewed: number };
    last: Entry | null; history: Entry[]; catalog_hash: string; matches_last_signoff: boolean | null;
    block_unreviewed_ranges: boolean; can_sign: boolean; can_block: boolean;
}
type Target = { scope: 'all' | 'department' | 'unassigned'; department_id: string | null; label: string; ranges: number; templates: number };

/** Settings > Clinical sign-off: what is not clinically reviewed yet, per department, and the pathologist's sign-off. */
export default function ClinicalSignoffPage(initial: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [p, setP] = useState<Props>(initial);
    const [target, setTarget] = useState<Target | null>(null);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);

    const pending = p.totals.ranges_unreviewed + p.totals.templates_unreviewed;
    const open = (x: Target) => { setTarget(x); setNote(''); setErr(null); };

    const sign = async () => {
        if (!target) return;
        setBusy(true);
        setErr(null);
        try {
            const r = await api.post<Props & { signed: { ranges: number; templates: number } }>('/settings/clinical-signoff', { scope: target.scope, department_id: target.department_id, note: note.trim() || undefined });
            setP(r);
            setTarget(null);
            toast.success(t('cso.signed', { ranges: r.signed.ranges, templates: r.signed.templates }));
        } catch (e) {
            setErr(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const flipBlock = async (enabled: boolean) => {
        setP((x) => ({ ...x, block_unreviewed_ranges: enabled }));
        try {
            setP(await api.put<Props>('/settings/clinical-signoff/block', { enabled }));
            toast.success(t('ft.saved'));
        } catch {
            setP((x) => ({ ...x, block_unreviewed_ranges: !enabled }));
            toast.error(t('common.error'));
        }
    };

    const stats = [
        { key: 'ranges', label: t('cso.s.ranges'), n: p.totals.ranges_unreviewed },
        { key: 'critical', label: t('cso.s.critical'), n: p.totals.critical_unreviewed },
        { key: 'templates', label: t('cso.s.templates'), n: p.totals.templates_unreviewed },
    ];

    return (
        <AppLayout
            title={t('cso.title')}
            subtitle={
                <span role="status" data-testid="cso-status" className={`flex items-center gap-1.5 ${pending > 0 ? 'text-warning' : 'text-success'}`}>
                    {pending > 0 ? <ShieldAlert className="size-4 shrink-0" aria-hidden /> : <ShieldCheck className="size-4 shrink-0" aria-hidden />}
                    {pending > 0 ? t('cso.pending', { n: pending }) : t('cso.allDone')}
                </span>
            }
            actions={p.can_sign && pending > 0 ? <Button variant="primary" onClick={() => open({ scope: 'all', department_id: null, label: t('cso.everything'), ranges: p.totals.ranges_unreviewed, templates: p.totals.templates_unreviewed })} data-testid="cso-sign-all">{t('cso.signAll')}</Button> : undefined}
        >
            <div className="flex flex-col gap-6">
                {!p.can_sign ? <p role="note" className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('cso.pathologistOnly')}</p> : null}

                {pending > 0 ? (
                    <div className="grid grid-cols-1 gap-3 min-[480px]:grid-cols-3">
                        {stats.map((x) => <div key={x.key} data-testid="cso-stat"><Stat label={x.label} value={<span className="ltr-iso">{x.n}</span>} tone={x.n > 0 ? 'warning' : undefined} /></div>)}
                    </div>
                ) : null}

                <Card className="overflow-hidden p-0" data-testid="cso-departments">
                    <div className="hidden grid-cols-[1.4fr_repeat(3,minmax(0,1fr))_9rem] gap-3 border-b border-line px-5 py-3 text-[13px] font-medium text-ink-3 md:grid">
                        <span>{t('cso.c.department')}</span><span>{t('cso.s.ranges')}</span><span>{t('cso.s.critical')}</span><span>{t('cso.s.templates')}</span><span className="sr-only">{t('cso.c.action')}</span>
                    </div>
                    <ul>
                        {p.departments.map((d) => {
                            const un = d.ranges_unreviewed + d.templates_unreviewed;
                            const scope = d.department_id === null ? 'unassigned' : 'department';
                            return (
                                <li key={d.department_id ?? 'none'} className="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-5 py-3 last:border-b-0 md:grid md:grid-cols-[1.4fr_repeat(3,minmax(0,1fr))_9rem] md:gap-y-0" data-testid="cso-row">
                                    <span className="min-w-0 flex-1 text-[14px] font-medium text-ink">{d.name}</span>
                                    <Cell label={t('cso.s.ranges')} un={d.ranges_unreviewed} total={d.ranges_total} />
                                    <Cell label={t('cso.s.critical')} un={d.critical_unreviewed} />
                                    <Cell label={t('cso.s.templates')} un={d.templates_unreviewed} total={d.templates_total} />
                                    <span className="max-md:order-1 md:text-end">
                                        {un === 0 ? <Badge tone="success" dot>{t('cso.reviewed')}</Badge> : p.can_sign ? (
                                            <Button size="sm" onClick={() => open({ scope, department_id: d.department_id, label: d.name, ranges: d.ranges_unreviewed, templates: d.templates_unreviewed })} data-testid="cso-sign-dept">{t('cso.sign')}</Button>
                                        ) : <Badge tone="warning" dot>{t('cso.notReviewed')}</Badge>}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </Card>

                <div data-testid="cso-block">
                    <SettingsGroup>
                        <SettingRow inline label={t('cso.block.title')} help={t('cso.block.hint')} error={!p.can_block ? t('ft.ownerOnly') : undefined}>
                            <Switch checked={p.block_unreviewed_ranges} onChange={(v) => void flipBlock(v)} label={t('cso.block.title')} disabled={!p.can_block} data-testid="cso-block-switch" />
                        </SettingRow>
                    </SettingsGroup>
                </div>

                <div data-testid="cso-history">
                    <SettingsGroup
                        title={t('cso.history')}
                        footer={<>{t('cso.h.now')} <code className="ltr-iso">{p.catalog_hash.slice(0, 10)}</code>{p.matches_last_signoff === null ? null : ` · ${t(p.matches_last_signoff ? 'cso.h.same' : 'cso.h.changed')}`}</>}
                    >
                        {p.history.length === 0 ? <p className="px-4 py-3 text-[14px] text-ink-3 sm:px-5">{t('cso.noHistory')}</p> : p.history.map((h) => (
                            <div key={h.id} className="flex flex-col gap-0.5 px-4 py-3 text-[14px] sm:px-5">
                                <span className="text-ink">{t('cso.h.line', { who: h.signed_by, scope: h.scope === 'all' ? t('cso.everything') : h.department ?? t('cso.noDepartment'), ranges: h.ranges_signed, templates: h.templates_signed })}</span>
                                <span className="text-[13px] text-ink-3"><span className="ltr-iso">{formatDate(h.signed_at, true)}</span> · {t('cso.h.hash')} <code className="ltr-iso">{h.catalog_hash.slice(0, 10)}</code>{h.note ? ` · ${h.note}` : ''}</span>
                            </div>
                        ))}
                    </SettingsGroup>
                </div>
            </div>

            <Sheet open={target !== null} onClose={() => setTarget(null)} placement="center" title={t('cso.confirm.title')} description={target ? t('cso.confirm.body', { scope: target.label, ranges: target.ranges, templates: target.templates }) : undefined}
                footer={<><Button variant="ghost" onClick={() => setTarget(null)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void sign()} data-testid="cso-confirm">{t('cso.confirm.go')}</Button></>}>
                <div className="flex flex-col gap-3">
                    <p className="text-[14px] text-ink-2">{t('cso.confirm.warn')}</p>
                    <Textarea label={t('cso.note')} hint={t('cso.noteHint')} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} data-testid="cso-note" />
                    {err ? <p role="alert" className="text-[14px] text-danger">{err}</p> : null}
                </div>
            </Sheet>
        </AppLayout>
    );
}

function Cell({ label, un, total }: { label: string; un: number; total?: number }) {
    return (
        <span className={cn('max-md:order-2 max-md:w-full max-md:items-baseline max-md:gap-2 md:block', un > 0 ? 'flex' : 'hidden')}>
            <span className="text-[13px] text-ink-3 md:hidden">{label}</span>
            <span className={`text-[14px] ltr-iso ${un > 0 ? 'font-semibold text-warning' : 'text-ink-2'}`}>{un}{total !== undefined ? <span className="text-ink-3"> / {total}</span> : null}</span>
        </span>
    );
}
