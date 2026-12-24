import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Building2, Check, ChevronsUpDown, FlaskConical, Layers } from 'lucide-react';
import { Popover, MenuItem, useToast } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

/** Sidebar header: lab name with the current branch below; for people with several branches the whole block is the switcher. POST /branch/switch. Only branches the user may use are listed (server-filtered); "All branches" needs branches.view_all. */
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
    const lab = auth.company?.name ?? '';

    const body = (
        <>
            <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-gradient-to-br from-[#0a84ff] to-[#5e5ce6] text-white shadow-sm"><FlaskConical className="size-5" aria-hidden /></span>
            {rail ? null : (
                <span className="grid min-w-0 flex-1 text-start leading-tight">
                    <span className="truncate text-[14px] font-semibold text-ink"><bdi>{lab}</bdi></span>{' '}
                    <span className="truncate text-[12px] text-ink-3"><bdi>{label}</bdi></span>
                </span>
            )}
        </>
    );
    const shell = cn('flex items-center gap-2.5 rounded-[12px]', rail ? 'size-10 justify-center' : 'min-h-12 w-full px-1.5 py-1');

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
            className={rail ? undefined : 'block w-full'}
            panelClassName="w-64 min-w-full"
            trigger={(p) => (
                <button {...p} disabled={busy} title={label} data-testid="branch-switcher" className={cn(shell, 'transition hover:bg-hover disabled:opacity-60')}>
                    {body}
                    <span className="sr-only">{rail ? `${lab} ${label} ` : ' '}{t('branch.switch')}</span>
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
