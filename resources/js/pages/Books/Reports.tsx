import { Link } from '@inertiajs/react';
import { ArrowUpRight, BookOpen, Building2, CalendarClock, FileSpreadsheet, Layers, Scale, ScrollText, TrendingUp, Wallet, type LucideIcon } from 'lucide-react';
import { BooksPage } from '@/components/books/kit';
import { Card } from '@/components/ui';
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
        <BooksPage title={t('acc.nav.reports')} subtitle={t('acc.rep.intro')} crumbs={[{ label: t('acc.nav.reports') }]}>
            <div className="flex flex-col gap-8">
                {GROUPS.map((g) => (
                    <section key={g.title} aria-labelledby={`g-${g.title}`}>
                        <h2 id={`g-${g.title}`} className="mb-3 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t(g.title)}</h2>
                        <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {g.items.map((i) => (
                                <li key={i.key}>
                                    <Link href={i.href} className="group block h-full rounded-2xl">
                                        <Card className="flex h-full items-start gap-4 p-5 transition group-hover:shadow-md">
                                            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-soft text-accent"><i.icon className="size-5" aria-hidden /></span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block text-[15px] font-semibold text-ink">{t(`acc.rep.${i.key}` as MessageKey)}</span>
                                                <span className="mt-0.5 block text-[13px] text-ink-3">{t(`acc.rep.${i.key}.d` as MessageKey)}</span>
                                            </span>
                                            <ArrowUpRight className="size-4 shrink-0 text-ink-3 transition group-hover:text-accent rtl:-scale-x-100" aria-hidden />
                                        </Card>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </BooksPage>
    );
}
