import { Link, router } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { Card, Switch } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import type { DoctorProfile, StageCounts } from '@/components/doctor/types';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

function Row({ label, value }: { label: string; value: string | null | undefined }) {
    return <div className="flex flex-col gap-0.5 py-2.5 sm:flex-row sm:gap-4"><dt className="w-44 shrink-0 text-[13px] text-ink-3">{label}</dt><dd className="min-w-0 break-words text-[14px] text-ink">{value || '-'}</dd></div>;
}

export default function DoctorProfilePage({ referrer, counts }: { referrer: DoctorProfile; counts: StageCounts }) {
    const { t } = useI18n();
    return (
        <DoctorShell title={t('dp.nav.profile')} active="profile" width="max-w-[720px]">
            <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('dp.profile.title')}</h1>
            <Card className="mt-4 p-5">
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
                <p className="mt-3 text-[12px] text-ink-3">{t('dp.profile.hint')}</p>
            </Card>
            <Card className="mt-4 p-5">
                <div className="flex items-center justify-between gap-4">
                    <span className="text-[14px] font-medium text-ink">{t('dp.profile.notifyEmail')}</span>
                    <Switch label={t('dp.profile.notifyEmail')} checked={referrer.notify_email} disabled={!referrer.email} onChange={(v) => router.patch('/doctor/profile', { notify_email: v }, { preserveScroll: true })} data-testid="doctor-notify-email" />
                </div>
                <p className="mt-2 text-[12px] text-ink-3">{referrer.email ? t('dp.profile.notifyHint') : t('dp.profile.notifyNoEmail')}</p>
            </Card>
            <Link href="/doctor/password" className="mt-4 inline-flex h-11 items-center gap-2 rounded-[10px] bg-surface px-4 text-[14px] font-medium text-ink shadow-sm hover:bg-hover"><KeyRound className="size-4" aria-hidden />{t('dp.profile.changePassword')}</Link>
        </DoctorShell>
    );
}
