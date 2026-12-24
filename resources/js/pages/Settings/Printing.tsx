import { FileText, RectangleHorizontal, RectangleVertical, Receipt } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { Choice, SaveBar, useSettingsForm } from '@/components/settings/form';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { Link } from '@inertiajs/react';

type Values = { format: 'a4' | 'a5' | 'thermal'; orientation: 'portrait' | 'landscape'; thermal_width: number; colour_mode: 'colour' | 'mono'; print_sample_ids: boolean; show_range_source: boolean; show_unreviewed_note: boolean };

/** Paper of invoices, receipts and reports. The person printing can still pick another paper in the preview. */
export default function Printing({ settings }: { settings: Values }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const form = useSettingsForm<Values>('/settings/printing', settings, (d) => d.settings as Values);
    const { values: v, set } = form;
    const icon = 'size-4 max-sm:hidden';

    return (
        <SettingsLayout title={t('nav.s.printing')}>
            <div className="grid items-start gap-6 2xl:grid-cols-2">
                <SettingsGroup title={t('st.pr.paper')} footer={t('st.pr.paper.help')}>
                    <SettingRow id="format" label={t('st.pr.format')}>
                        <Choice label={t('st.pr.format')} testId="st-format" value={v.format} onChange={(x) => set('format', x)} options={[{ value: 'a4', label: 'A4', icon: <FileText className={icon} aria-hidden /> }, { value: 'a5', label: 'A5' }, { value: 'thermal', label: t('st.pr.thermal'), icon: <Receipt className={icon} aria-hidden /> }]} />
                    </SettingRow>
                    <SettingRow id="orientation" label={t('st.pr.orientation')} help={t('st.pr.orientation.help')}>
                        <Choice label={t('st.pr.orientation')} testId="st-orientation" value={v.orientation} onChange={(x) => set('orientation', x)} options={[{ value: 'portrait', label: t('print.portrait'), icon: <RectangleVertical className={icon} aria-hidden /> }, { value: 'landscape', label: t('print.landscape'), icon: <RectangleHorizontal className={icon} aria-hidden /> }]} />
                    </SettingRow>
                    <SettingRow id="thermal_width" label={t('st.pr.thermal_width')}>
                        <Choice label={t('st.pr.thermal_width')} testId="st-thermal" value={String(v.thermal_width)} onChange={(x) => set('thermal_width', Number(x))} options={[{ value: '80', label: '80 mm' }, { value: '58', label: '58 mm' }]} />
                    </SettingRow>
                    <SettingRow id="colour" label={t('st.pr.colour')} help={t('st.pr.colour.help')}>
                        <Choice label={t('st.pr.colour')} testId="st-colour" value={v.colour_mode} onChange={(x) => set('colour_mode', x)} options={[{ value: 'colour', label: t('cn.print.colour') }, { value: 'mono', label: t('cn.print.mono') }]} />
                    </SettingRow>
                </SettingsGroup>
                <SettingsGroup title={t('st.pr.content')} footer={can('branding.view') ? <Link href="/branding" className="font-medium text-accent hover:underline">{t('st.pr.design')}</Link> : undefined}>
                    <SettingRow id="samples" inline label={t('st.pr.samples')} help={t('st.pr.samples.help')}><Switch label={t('st.pr.samples')} checked={v.print_sample_ids} onChange={(x) => set('print_sample_ids', x)} data-testid="st-sample-ids" /></SettingRow>
                    <SettingRow id="unreviewed" inline label={t('st.pr.unreviewed')} help={t('st.pr.unreviewed.help')}><Switch label={t('st.pr.unreviewed')} checked={v.show_unreviewed_note} onChange={(x) => set('show_unreviewed_note', x)} data-testid="st-unreviewed-note" /></SettingRow>
                    <SettingRow id="source" inline label={t('st.pr.source')} help={t('st.pr.source.help')}><Switch label={t('st.pr.source')} checked={v.show_range_source} onChange={(x) => set('show_range_source', x)} data-testid="st-range-source" /></SettingRow>
                </SettingsGroup>
            </div>
            <SaveBar form={form} />
        </SettingsLayout>
    );
}
