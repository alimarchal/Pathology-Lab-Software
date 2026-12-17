import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Building2, Check, ChevronsUpDown, Layers } from 'lucide-react';
import { Popover, MenuItem, useToast } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

/** Branch switcher: POST /branch/switch. Only branches the user may use are listed (server-filtered); "All branches" needs branches.view_all. */
export function BranchSwitcher({ rail }: { rail: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const auth = usePage<SharedProps>().props.auth;
    const [busy, setBusy] = useState(false);
    if (!auth) return null;

    const { current, available } = auth.branch;
    const canAll = can('branches.view_all');
    const label = current?.name ?? t('branch.all');
    const sub = current ? current.code : (auth.company?.name ?? '');

    const body = (
        <>
            <Building2 className="size-4 shrink-0 text-ink-3" aria-hidden />
            {rail ? null : (
                <span className="min-w-0 flex-1 text-start">
                    <span className="block truncate text-[13px] font-medium text-ink">{label}</span>
                    <span className="block truncate text-[11px] text-ink-3">{sub}</span>
                    <span className="sr-only">{t('branch.switch')}</span>
                </span>
            )}
        </>
    );
    const shell = cn('mb-3 flex h-12 w-full items-center gap-2.5 rounded-xl bg-surface px-2.5 shadow-sm', rail && 'justify-center');

    if (available.length <= 1 && !canAll) {
        return (
            <div className={shell} title={label}>
                {body}
            </div>
        );
    }

    const choose = (branchId: string | null, close: () => void) => {
        close();
        if ((branchId ?? null) === (current?.id ?? null)) return;
        setBusy(true);
        router.post(
            '/branch/switch',
            { branch_id: branchId },
            {
                preserveScroll: true,
                onSuccess: () => toast.success(t('branch.switched', { name: available.find((b) => b.id === branchId)?.name ?? t('branch.all') })),
                onError: (errors) => toast.error(Object.values(errors)[0] ?? t('common.error')),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Popover
            label={t('branch.switch')}
            role="menu"
            placement={rail ? 'bottom' : 'bottom'}
            className="block"
            panelClassName="w-64 min-w-full"
            trigger={(p) => (
                <button {...p} disabled={busy} title={label} aria-label={rail ? `${label}. ${t('branch.switch')}` : undefined} className={cn(shell, 'transition hover:bg-hover disabled:opacity-60')}>
                    {body}
                    {rail ? null : <ChevronsUpDown className="size-3.5 shrink-0 text-ink-3" aria-hidden />}
                </button>
            )}
        >
            {({ close }) => (
                <>
                    {canAll ? (
                        <MenuItem icon={<Layers className="size-4 text-ink-3" aria-hidden />} onClick={() => choose(null, close)}>
                            {t('branch.all')}
                            {current === null ? <Check className="ms-auto size-4 text-accent" aria-hidden /> : null}
                        </MenuItem>
                    ) : null}
                    {available.map((b) => (
                        <MenuItem key={b.id} icon={<Building2 className="size-4 text-ink-3" aria-hidden />} onClick={() => choose(b.id, close)}>
                            <span className="flex items-center gap-2">
                                <span className="truncate">{b.name}</span>
                                <span className="shrink-0 text-[11px] text-ink-3">{b.code}</span>
                                {current?.id === b.id ? <Check className="ms-auto size-4 shrink-0 text-accent" aria-hidden /> : null}
                            </span>
                        </MenuItem>
                    ))}
                </>
            )}
        </Popover>
    );
}
