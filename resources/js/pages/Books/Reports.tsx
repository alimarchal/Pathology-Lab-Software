import { Link } from '@inertiajs/react';
import { BookOpen, Building2, CalendarClock, ChevronRight, FileSpreadsheet, Layers, Scale, ScrollText, TrendingUp, Wallet, type LucideIcon } from 'lucide-react';
import { BooksPage } from '@/components/books/kit';
import { SettingsGroup } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Item {
    key: string;
    href: string;
    icon: LucideIcon;
}

const GROUPS: Array<{ title: MessageKey; items: Item[] }> = [
    {
        title: 'acc.rep.group.statements',
        items: [
            { key: 'income-statement', href: '/books/reports/income-statement', icon: TrendingUp },
            { key: 'balance-sheet', href: '/books/reports/balance-sheet', icon: Scale },
            { key: 'cash-flow', href: '/books/reports/cash-flow', icon: Wallet },
            { key: 'equity-changes', href: '/books/reports/equity-changes', icon: Layers },
        ],
    },
    {
        title: 'acc.rep.group.ledgers',
        items: [
            { key: 'trial-balance', href: '/books/reports/trial-balance', icon: FileSpreadsheet },
            { key: 'general-ledger', href: '/books/ledger?mode=gl', icon: BookOpen },
            { key: 'account-statement', href: '/books/ledger', icon: ScrollText },
        ],
    },
    {
        title: 'acc.rep.group.parties',
        items: [
            { key: 'ageing-receivables', href: '/books/reports/ageing-receivables', icon: CalendarClock },
            { key: 'ageing-payables', href: '/books/reports/ageing-payables', icon: CalendarClock },
        ],
    },
    {
        title: 'acc.rep.group.performance',
        items: [
            { key: 'branch-pnl', href: '/books/reports/branch-pnl', icon: Building2 },
            { key: 'department-pnl', href: '/books/reports/department-pnl', icon: Layers },
        ],
    },
];

/** Report centre: every financial report, grouped the way an accountant looks for them. */
export default function Reports() {
    const { t } = useI18n();
    return (
        <BooksPage title={t('acc.nav.reports')} crumbs={[{ label: t('acc.nav.reports') }]}>
            <div className="grid items-start gap-6 lg:grid-cols-2">
                {GROUPS.map((g) => (
                    <SettingsGroup key={g.title} title={t(g.title)}>
                        {g.items.map((i) => (
                            <Link key={i.key} href={i.href} className="flex items-center gap-3.5 px-4 py-3 transition first:rounded-t-2xl last:rounded-b-2xl hover:bg-hover sm:px-5">
                                <i.icon className="size-5 shrink-0 text-ink-3" strokeWidth={1.75} aria-hidden />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[14px] font-medium text-ink">{t(`acc.rep.${i.key}` as MessageKey)}</span>
                                    <span className="mt-0.5 block text-[12.5px] text-ink-3">{t(`acc.rep.${i.key}.d` as MessageKey)}</span>
                                </span>
                                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                            </Link>
                        ))}
                    </SettingsGroup>
                ))}
            </div>
        </BooksPage>
    );
}
