import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight, PenLine } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Avatar, Badge, LinkButton, SelectBox, SettingRow, SettingsGroup, Switch, controlClass, useToast } from '@/components/ui';
import { useConfirm } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Signer { id: string; name: string; designation: string | null; has_image: boolean; auto: boolean; active: boolean; mine: boolean }
interface Slot { signature_id: string; active: boolean }
interface Props {
    settings: { one_step_approval: boolean; verifier_can_approve: boolean; allow_self_verification: boolean; allow_self_approval: boolean };
    signature: { allowed: boolean };
    signers: Signer[];
    slots: Slot[];
    can: { workflow: boolean; signature: boolean; signoff: boolean };
}
type Rule = keyof Props['settings'];
/** How many signatures a report has room for (ReportSignatories::MAX). */
const PLACES = 3;
const DESIGNER = '/branding?tab=signatures';

/** Who gives the final approval, and whose signature is printed under a report. Each switch saves at once. */
export default function Approval(props: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const [rules, setRules] = useState(props.settings);
    const [signature, setSignature] = useState(props.signature.allowed);

    const [places, setPlaces] = useState<Slot[]>(() => Array.from({ length: PLACES }, (_, i) => props.slots[i] ?? { signature_id: '', active: false }));

    const run = async (request: () => Promise<unknown>, revert: () => void) => {
        try {
            await request();
            toast.success(t('st.saved'));
        } catch (e) {
            revert();
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        }
    };
    const setRule = async (key: Rule, on: boolean) => {
        // loosening a clinical check is confirmed, tightening it is not
        if (on && !(await confirm({ title: t(`st.app.${key}` as MessageKey), description: t(`st.app.${key}.confirm` as MessageKey), confirmLabel: t('st.app.allow') })).confirmed) return;
        setRules((r) => ({ ...r, [key]: on }));
        await run(() => api.put('/settings/approval', { [key]: on }), () => setRules((r) => ({ ...r, [key]: !on })));
    };
    // an empty place is not stored; picking a person switches the place on
    const setPlace = (i: number, change: Partial<Slot>) => {
        const before = places;
        const next = places.map((p, n) => (n === i ? { ...p, ...change } : p));
        setPlaces(next);
        void run(() => api.put('/branding/signatures/places', { slots: next.filter((p) => p.signature_id !== '') }), () => setPlaces(before));
    };
    const rule = (key: Rule) => (
        <SettingRow inline label={t(`st.app.${key}` as MessageKey)} help={t(`st.app.${key}.help` as MessageKey)}>
            <Switch label={t(`st.app.${key}` as MessageKey)} checked={rules[key]} disabled={!props.can.workflow} onChange={(v) => void setRule(key, v)} data-testid={`st-${key}`} />
        </SettingRow>
    );
    const more = (href: string, label: string, help: string) => (
        <Link href={href} className="flex items-center gap-4 px-4 py-3 transition hover:bg-hover sm:px-5">
            <span className="min-w-0 flex-1"><span className="block text-[14px] font-medium text-ink">{label}</span><span className="mt-0.5 block text-[12.5px] text-ink-3">{help}</span></span>
            <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
        </Link>
    );

    return (
        <AppLayout title={t('nav.s.results')}>
            <div className="grid items-start gap-6 xl:grid-cols-2">
                <SettingsGroup title={t('st.app.rules')} footer={props.can.workflow ? undefined : t('st.app.readOnly')}>
                    {rule('one_step_approval')}
                    {rule('verifier_can_approve')}
                    {rule('allow_self_verification')}
                    {rule('allow_self_approval')}
                    {props.can.workflow ? more('/catalog/workflow', t('st.app.dept'), t('st.app.dept.help')) : null}
                    {props.can.signoff ? more('/settings/clinical-signoff', t('ad.settings.i.signoff'), t('st.app.signoff.help')) : null}
                </SettingsGroup>
                <SettingsGroup title={t('st.app.signature')} actions={<LinkButton size="sm" href={DESIGNER} icon={<PenLine className="size-4" aria-hidden />}>{t('st.app.setup')}</LinkButton>}>
                    <SettingRow inline label={t('st.app.digital')} help={t('st.app.digital.help')}>
                        <Switch
                            label={t('st.app.digital')} checked={signature} disabled={!props.can.signature} data-testid="st-digital-signature"
                            onChange={(v) => { setSignature(v); void run(() => api.put('/branding/signatures/settings', { allowed: v }), () => setSignature(!v)); }}
                        />
                    </SettingRow>
                    {props.signers.length === 0 ? <p className="px-5 py-6 text-center text-[13px] text-ink-3">{t('st.app.noSigners')}</p> : props.signers.map((s) => (
                        <div key={s.id} className="flex items-center gap-3 px-4 py-3 sm:px-5">
                            <Avatar name={s.name} />
                            <span className="min-w-0 flex-1"><span className="block truncate text-[14px] font-medium text-ink">{s.name}{s.mine ? ` (${t('st.app.you')})` : ''}</span>{s.designation ? <span className="block truncate text-[12.5px] text-ink-3">{s.designation}</span> : null}</span>
                            {!s.active ? <Badge>{t('st.app.off')}</Badge> : !s.has_image ? <Badge tone="warning">{t('st.app.noImage')}</Badge> : s.auto ? <Badge tone="success">{t('st.app.auto')}</Badge> : <Badge>{t('st.app.manual')}</Badge>}
                        </div>
                    ))}
                </SettingsGroup>
                {props.can.signature && props.signers.length > 0 ? (
                    <SettingsGroup title={t('st.app.places')} footer={t(places.some((p) => p.active) ? 'st.app.places.note' : 'st.app.places.none')} className="xl:col-span-2">
                        {places.map((p, i) => {
                            const label = t('st.app.place', { n: i + 1 });
                            return (
                                <SettingRow key={i} label={label}>
                                    <div className="flex items-center gap-3">
                                        <SelectBox aria-label={label} className={`${controlClass} min-w-0 flex-1`} value={p.signature_id} onChange={(e) => setPlace(i, { signature_id: e.target.value, active: e.target.value !== '' })} data-testid={`st-place-${i + 1}`}>
                                            <option value="">{t('st.app.place.empty')}</option>
                                            {props.signers.filter((s) => s.id === p.signature_id || (s.active && !places.some((o) => o.signature_id === s.id))).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                        </SelectBox>
                                        <Switch label={t('st.app.place.show', { n: i + 1 })} checked={p.active} disabled={p.signature_id === ''} onChange={(v) => setPlace(i, { active: v })} data-testid={`st-place-${i + 1}-on`} />
                                    </div>
                                </SettingRow>
                            );
                        })}
                    </SettingsGroup>
                ) : null}
            </div>
        </AppLayout>
    );
}
