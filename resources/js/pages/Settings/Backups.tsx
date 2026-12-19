import { useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle, DatabaseBackup, Download, ShieldCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { SettingsShell } from '@/components/settings';
import { Badge, Button, Card, CardHeader, EmptyState, Table, useToast, type Column } from '@/components/ui';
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
                    {b.error ? <span className="max-w-xs text-xs text-danger" title={b.error}>{b.error}</span> : null}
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

    return (
        <AppLayout title={t('bk.title')}>
            <SettingsShell
                title={t('bk.title')}
                description={t('bk.intro')}
                actions={(
                    <Button variant="primary" icon={<DatabaseBackup className="size-4" aria-hidden />} loading={busy} disabled={running} onClick={() => void runNow()} data-testid="bk-run">
                        {running ? t('bk.running') : t('bk.runNow')}
                    </Button>
                )}
            >

            <div role="note" className="flex gap-3 rounded-xl bg-warning-soft p-4 text-warning" data-testid="bk-key-warning">
                <AlertTriangle className="mt-0.5 size-5 shrink-0" aria-hidden />
                <div>
                    <p className="text-[15px] font-semibold">{t('bk.keyWarningTitle')}</p>
                    <p className="mt-1 text-[14px]">{t('bk.keyWarning')}</p>
                </div>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 2xl:grid-cols-4">
                <Card className="p-5">
                    <p className="text-[13px] text-ink-3">{t('bk.lastGood')}</p>
                    <p className="mt-1 text-[17px] font-semibold text-ink">{last_success_at ? formatDate(last_success_at, true) : t('bk.never')}</p>
                </Card>
                <Card className="p-5">
                    <p className="text-[13px] text-ink-3">{t('bk.lastVerified')}</p>
                    <p className="mt-1 flex items-center gap-2 text-[17px] font-semibold text-ink">
                        {last_verified_at ? <ShieldCheck className="size-5 text-success" aria-hidden /> : null}
                        {last_verified_at ? formatDate(last_verified_at, true) : t('bk.never')}
                    </p>
                </Card>
                <Card className="p-5">
                    <p className="text-[13px] text-ink-3">{t('bk.schedule')}</p>
                    <p className="mt-1 text-[15px] text-ink">{config.enabled ? t('bk.scheduleOn', { time: config.time }) : t('bk.scheduleOff')}</p>
                    <p className="mt-2 text-[13px] text-ink-3">{t('bk.keep', { daily: config.keep.daily, weekly: config.keep.weekly, monthly: config.keep.monthly })}</p>
                </Card>
                <Card className="p-5">
                    <p className="text-[13px] text-ink-3">{t('bk.passphrase')}</p>
                    <p className="mt-1">
                        <Badge tone={config.passphrase_set ? 'success' : 'danger'} dot>{config.passphrase_set ? t('bk.passphraseSet') : t('bk.passphraseMissing')}</Badge>
                    </p>
                    <p className="mt-2 text-[13px] text-ink-3">
                        {t('bk.destination')}: <span className="ltr-iso">{config.disk_driver === 's3' ? 'S3' : config.disk}</span>
                    </p>
                </Card>
            </div>

            <Card>
                <CardHeader title={t('bk.title')} description={t('bk.downloadHint')} />
                {backups.length === 0 ? (
                    <EmptyState icon={DatabaseBackup} title={t('bk.empty')} description={t('bk.emptyHint')} />
                ) : (
                    <Table columns={columns} rows={backups} rowKey={(b) => b.id} caption={t('bk.title')} />
                )}
            </Card>
            </SettingsShell>
        </AppLayout>
    );
}
