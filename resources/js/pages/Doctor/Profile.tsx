import { Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import type { DoctorProfile, StageCounts } from '@/components/doctor/types';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

function Row({ label, value }: { label: string; value: string | null | undefined }) {
    if (!value) return null;
    return <div className="flex items-baseline justify-between gap-4 px-4 py-3 text-[14px] sm:px-5"><dt className="shrink-0 text-ink-3">{label}</dt><dd className="min-w-0 text-end break-words text-ink">{value}</dd></div>;
}

export default function DoctorProfilePage({ referrer, counts }: { referrer: DoctorProfile; counts: StageCounts }) {
    const { t } = useI18n();
    return (
        <DoctorShell title={t('dp.nav.profile')} active="profile" width="max-w-[720px]">
            <h1 className="text-[24px] leading-8 font-bold tracking-tight text-ink">{t('dp.profile.title')}</h1>
            <div className="mt-4 flex flex-col gap-6">
                <SettingsGroup footer={t('dp.profile.hint')}>
                    <dl className="divide-y divide-line" data-testid="doctor-profile">
                        <Row label={t('dp.profile.name')} value={referrer.name} />
                        <Row label={t('dp.profile.code')} value={referrer.code} />
                        <Row label={t('dp.profile.kind')} value={t(`dp.kind.${referrer.kind}` as 'dp.kind.doctor')} />
                        <Row label={t('dp.profile.specialization')} value={referrer.specialization} />
                        <Row label={t('dp.profile.qualification')} value={referrer.qualification} />
                        <Row label={t('dp.profile.pmdc')} value={referrer.pmdc_no} />
                        <Row label={t('dp.profile.phone')} value={referrer.phone} />
                        <Row label={t('dp.profile.email')} value={referrer.email} />
                        <Row label={t('dp.profile.referrals')} value={t('dp.profile.referralsValue', { orders: counts.total, patients: counts.patients })} />
                        <Row label={t('dp.profile.lastLogin')} value={referrer.last_login_at ? formatDate(referrer.last_login_at, true) : null} />
                    </dl>
                </SettingsGroup>
                <SettingsGroup>
                    <SettingRow inline label={t('dp.profile.notifyEmail')} help={referrer.email ? t('dp.profile.notifyHint') : t('dp.profile.notifyNoEmail')}>
                        <Switch label={t('dp.profile.notifyEmail')} checked={referrer.notify_email} disabled={!referrer.email} onChange={(v) => router.patch('/doctor/profile', { notify_email: v }, { preserveScroll: true })} data-testid="doctor-notify-email" />
                    </SettingRow>
                    <Link href="/doctor/password" className="flex min-h-12 items-center gap-3 px-4 text-[14px] font-medium text-ink hover:bg-hover sm:px-5"><span className="flex-1">{t('dp.profile.changePassword')}</span><ChevronRight className="size-4 text-ink-3 rtl:rotate-180" aria-hidden /></Link>
                </SettingsGroup>
            </div>
        </DoctorShell>
    );
}
