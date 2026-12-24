import { Plus, Trash2 } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Button, IconButton, Input, SettingRow, SettingsGroup, Switch } from '@/components/ui';
import type { DiscountType } from '@/components/counter/DiscountFields';
import { SaveBar, useSettingsForm } from '@/components/settings/form';
import { useI18n } from '@/lib/i18n';

interface Limit { role: string; approves: boolean; max_percent: number; max_amount: number | null }
interface Props { types: DiscountType[]; limits: Limit[] }
interface TypeRow { key: string | null; id: string; name: string; name_ur: string; mode: 'percent' | 'amount'; value: string; max_percent: string; active: boolean }
interface Values { types: TypeRow[]; limits: LimitRow[] }
interface LimitRow { role: string; approves: boolean; max_percent: string; max_amount: string }

const toTypes = (l: DiscountType[]): TypeRow[] => l.map((x) => ({ ...x, id: x.key, value: String(x.value), max_percent: String(x.max_percent) }));
const toLimits = (l: Limit[]): LimitRow[] => l.map((x) => ({ ...x, max_percent: String(x.max_percent), max_amount: x.max_amount === null ? '' : String(x.max_amount) }));
const digits = (v: string) => v.replace(/[^\d.]/g, '');

/** The lab's kinds of discount and how much each role gives without asking. */
export default function DiscountSettings(props: Props) {
    const { t } = useI18n();
    const form = useSettingsForm<Values>('/settings/discounts', { types: toTypes(props.types), limits: toLimits(props.limits) },
        (d) => ({ types: toTypes((d as unknown as Props).types), limits: toLimits((d as unknown as Props).limits) }),
        ({ types, limits }) => ({
            ...(types ? { types: types.map(({ id: _, ...x }) => ({ ...x, value: Number(x.value), max_percent: Number(x.max_percent) })) } : {}),
            ...(limits ? { limits: limits.filter((l) => !l.approves).map((l) => ({ role: l.role, max_percent: Number(l.max_percent), max_amount: l.max_amount === '' ? null : Number(l.max_amount) })) } : {}),
        }));
    const { values: { types, limits }, errors } = form;
    const setTypes = (change: (l: TypeRow[]) => TypeRow[]) => form.set('types', change(types));
    const setLimits = (change: (l: LimitRow[]) => LimitRow[]) => form.set('limits', change(limits));
    const setType = (i: number, change: Partial<TypeRow>) => setTypes((l) => l.map((x, n) => (n === i ? { ...x, ...change } : x)));
    const setLimit = (role: string, change: Partial<LimitRow>) => setLimits((l) => l.map((x) => (x.role === role ? { ...x, ...change } : x)));

    return (
        <SettingsLayout title={t('ad.settings.i.discounts')}>
            <div className="flex max-w-5xl flex-col gap-6">
                <SettingsGroup id="types" title={t('dsc.set.types')} description={t('dsc.set.typesHelp')}
                    actions={<Button size="sm" icon={<Plus className="size-4" aria-hidden />} disabled={types.length >= 20} onClick={() => setTypes((l) => [...l, { key: null, id: `new-${Date.now()}`, name: '', name_ur: '', mode: 'percent', value: '10', max_percent: '10', active: true }])} data-testid="dsc-add">{t('dsc.set.add')}</Button>}>
                    {types.map((x, i) => (
                        <div key={x.id} className="grid grid-cols-2 items-end gap-3 px-4 py-3 sm:px-5 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1.3fr)_7rem_7rem_auto]" data-testid="dsc-type">
                            <Input label={t('dsc.set.name')} value={x.name} maxLength={80} onChange={(e) => setType(i, { name: e.target.value })} error={errors[`types.${i}.name`]} />
                            <Input label={t('dsc.set.nameUr')} dir="rtl" value={x.name_ur} maxLength={80} onChange={(e) => setType(i, { name_ur: e.target.value })} />
                            <Input label={t(x.mode === 'amount' ? 'dsc.set.usualAmount' : 'dsc.set.usual')} inputMode="decimal" dir="ltr" value={x.value} onChange={(e) => setType(i, { value: digits(e.target.value) })} error={errors[`types.${i}.value`]} />
                            <Input label={t('dsc.set.max')} inputMode="decimal" dir="ltr" value={x.max_percent} onChange={(e) => setType(i, { max_percent: digits(e.target.value) })} error={errors[`types.${i}.max_percent`]} />
                            <span className="col-span-2 flex h-10 items-center justify-end gap-2 lg:col-span-1">
                                <Switch label={`${t('dsc.set.on')}: ${x.name}`} checked={x.active} onChange={(v) => setType(i, { active: v })} />
                                <IconButton label={t('dsc.set.remove', { name: x.name })} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setTypes((l) => l.filter((_, n) => n !== i))} />
                            </span>
                        </div>
                    ))}
                </SettingsGroup>
                <SettingsGroup id="limits" title={t('dsc.set.limits')} description={t('dsc.set.limitsHelp')} footer={t('dsc.set.person')}>
                    {limits.map((l) => l.approves ? (
                        <SettingRow key={l.role} inline label={l.role}><span className="text-[13px] text-ink-3">{t('dsc.set.approver')}</span></SettingRow>
                    ) : (
                        <div key={l.role} className="grid grid-cols-2 items-end gap-3 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_8rem_11rem] sm:px-5">
                            <p className="self-center text-[14px] font-medium text-ink max-sm:col-span-2">{l.role}</p>
                            <Input label={t('dsc.set.pct')} inputMode="decimal" dir="ltr" value={l.max_percent} onChange={(e) => setLimit(l.role, { max_percent: digits(e.target.value) })} data-testid={`dsc-limit-${l.role}`} />
                            <Input label={t('dsc.set.amount')} inputMode="decimal" dir="ltr" placeholder={t('dsc.set.noAmount')} value={l.max_amount} onChange={(e) => setLimit(l.role, { max_amount: digits(e.target.value) })} />
                        </div>
                    ))}
                </SettingsGroup>
            </div>
            <SaveBar form={form} testId="dsc-save" />
        </SettingsLayout>
    );
}
