import { useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle, DatabaseBackup, Download, ShieldCheck } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, Button, Card, EmptyState, SettingRow, SettingsGroup, Table, useToast, type Column } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

interface BackupRow {
    id: string;
    status: 'running' | 'succeeded' | 'failed';
    source: 'cli' | 'schedule' | 'ui' | 'upgrade';
    started_at: string | null;
    finished_at: string | null;
    size_bytes: number | null;
    encrypted: boolean;
    verified_at: string | null;
    error: string | null;
    downloadable: boolean;
}

interface Props {
    backups: BackupRow[];
    config: { enabled: boolean; time: string; passphrase_set: boolean; disk: string; disk_driver: string; keep: { daily: number; weekly: number; monthly: number }; version: string };
    last_success_at: string | null;
    last_verified_at: string | null;
    running: boolean;
}

const size = (b: number | null): string => (b === null ? '' : b >= 1073741824 ? `${(b / 1073741824).toFixed(2)} GB` : `${(b / 1048576).toFixed(1)} MB`);

/** Settings > Backups (Owner only): when it last worked, run one now, download a copy. */
export default function BackupsPage({ backups, config, last_success_at, last_verified_at, running }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [busy, setBusy] = useState(false);
    const [dl, setDl] = useState<string | null>(null);

    const runNow = async () => {
        setBusy(true);
        try {
            await api.post('/settings/backups/run');
            toast.success(t('bk.started'));
            window.setTimeout(() => router.reload(), 1500);
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const download = async (id: string) => {
        setDl(id);
        try {
            const { url } = await api.post<{ url: string }>(`/settings/backups/${id}/link`);
            window.location.assign(url);
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setDl(null);
        }
    };

    const columns: Column<BackupRow>[] = [
        { key: 'when', header: t('bk.colWhen'), cell: (b) => <span className="ltr-iso">{formatDate(b.started_at, true)}</span> },
        {
            key: 'status',
            header: t('bk.colStatus'),
            cell: (b) => (
                <span className="flex flex-col items-start gap-1">
                    <Badge tone={b.status === 'succeeded' ? 'success' : b.status === 'failed' ? 'danger' : 'accent'} dot>
                        {t(b.status === 'succeeded' ? 'bk.statusSucceeded' : b.status === 'failed' ? 'bk.statusFailed' : 'bk.statusRunning')}
                    </Badge>
                    {b.error ? <span className="line-clamp-2 max-w-[16rem] text-xs break-all whitespace-normal text-danger" title={b.error}>{b.error}</span> : null}
                    {b.status === 'succeeded' && !b.encrypted ? <Badge tone="warning">{t('bk.unencrypted')}</Badge> : null}
                </span>
            ),
        },
        { key: 'size', header: t('bk.colSize'), align: 'right', cell: (b) => <span className="ltr-iso">{size(b.size_bytes)}</span> },
        { key: 'src', header: t('bk.colBy'), cell: (b) => t(`bk.src${b.source[0]!.toUpperCase()}${b.source.slice(1)}` as MessageKey) },
        {
            key: 'tested',
            header: t('bk.colTested'),
            cell: (b) => (b.status !== 'succeeded' ? '' : b.verified_at ? <Badge tone="success" dot>{t('bk.tested')}</Badge> : <Badge tone="neutral">{t('bk.notTested')}</Badge>),
        },
        {
            key: 'dl',
            header: '',
            align: 'right',
            cell: (b) =>
                b.downloadable ? (
                    <Button size="sm" variant="ghost" icon={<Download className="size-4" aria-hidden />} loading={dl === b.id} onClick={() => void download(b.id)} data-testid={`bk-download-${b.id}`}>
                        {t('bk.download')}
                    </Button>
                ) : null,
        },
    ];

    const fact = 'text-[14px] text-ink-2 sm:text-end';
    return (
        <SettingsLayout
            title={t('bk.title')}
            actions={
                <Button variant="primary" icon={<DatabaseBackup className="size-4" aria-hidden />} loading={busy} disabled={running} onClick={() => void runNow()} data-testid="bk-run">
                    {running ? t('bk.running') : t('bk.runNow')}
                </Button>
            }
        >
            <div className="flex flex-col gap-6">
                <div role="note" className="flex gap-3 rounded-2xl bg-warning-soft px-4 py-3 text-[14px] text-warning" data-testid="bk-key-warning">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <div className="min-w-0">
                        <p className="font-medium">{t('bx.keyShort')}</p>
                        <details className="mt-1 text-[13px]"><summary className="cursor-pointer underline underline-offset-2">{t('bx.why')}</summary><p className="mt-1 max-w-3xl">{t('bk.keyWarning')}</p></details>
                    </div>
                </div>

                <SettingsGroup title={t('bx.status')}>
                    <SettingRow label={t('bk.lastGood')}><p className={fact}>{last_success_at ? formatDate(last_success_at, true) : t('bk.never')}</p></SettingRow>
                    <SettingRow label={t('bk.lastVerified')}>
                        <p className={`flex items-center gap-1.5 sm:justify-end ${fact}`}>{last_verified_at ? <ShieldCheck className="size-4 text-success" aria-hidden /> : null}{last_verified_at ? formatDate(last_verified_at, true) : t('bk.never')}</p>
                    </SettingRow>
                    <SettingRow label={t('bk.schedule')} help={t('bk.keep', { daily: config.keep.daily, weekly: config.keep.weekly, monthly: config.keep.monthly })}><p className={fact}>{config.enabled ? t('bk.scheduleOn', { time: config.time }) : t('bk.scheduleOff')}</p></SettingRow>
                    <SettingRow label={t('bk.passphrase')}><p className={config.passphrase_set ? fact : 'text-[14px] text-danger sm:text-end'}>{config.passphrase_set ? t('bk.passphraseSet') : t('bk.passphraseMissing')}</p></SettingRow>
                    <SettingRow label={t('bk.destination')}><p className={fact}><span className="ltr-iso">{config.disk_driver === 's3' ? 'S3' : config.disk}</span></p></SettingRow>
                </SettingsGroup>

                <section aria-labelledby="bk-history">
                    <h2 id="bk-history" className="px-1 text-[15px] font-semibold text-ink">{t('bx.history')}</h2>
                    <p className="mt-0.5 mb-2 px-1 text-[13px] text-ink-3">{t('bk.downloadHint')}</p>
                    <Card className="overflow-hidden">
                        {backups.length === 0 ? (
                            <EmptyState icon={DatabaseBackup} title={t('bk.empty')} description={t('bk.emptyHint')} />
                        ) : (
                            <Table columns={columns} rows={backups} rowKey={(b) => b.id} caption={t('bx.history')} />
                        )}
                    </Card>
                </section>
            </div>
        </SettingsLayout>
    );
}
