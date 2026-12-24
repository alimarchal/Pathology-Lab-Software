import { Banknote, Boxes, CalendarCheck, CalendarClock, CalendarX2, ClipboardCheck, ClipboardList, Clock, FileCheck, FileClock, HandCoins, Home, Keyboard, PackageCheck, PhoneCall, Receipt, Repeat2, ShieldAlert, ShoppingCart, TestTubes, Truck, Wallet, type LucideIcon } from 'lucide-react';
import { formatCount, isolate, useCompactMoney } from '@/components/dashboard/format';
import type { Tile, TileKey } from '@/components/dashboard/types';
import { Stat, type Tone } from '@/components/ui';
import { useI18n } from '@/lib/i18n';

/** Icon and colour per number. `alarm` numbers are quiet at zero and coloured only when there is something to do. */
const LOOK: Record<TileKey, { icon: LucideIcon; tone: Tone; alarm?: boolean }> = {
    orders_today: { icon: ClipboardList, tone: 'accent' },
    reports_pending: { icon: FileClock, tone: 'info' },
    collected_today: { icon: Banknote, tone: 'success' },
    expenses_month: { icon: Receipt, tone: 'neutral' },
    dues_total: { icon: HandCoins, tone: 'warning' },
    open_shifts: { icon: Wallet, tone: 'info' },
    to_collect: { icon: TestTubes, tone: 'accent' },
    to_receive: { icon: PackageCheck, tone: 'accent' },
    to_enter: { icon: Keyboard, tone: 'accent' },
    overdue: { icon: Clock, tone: 'danger', alarm: true },
    to_verify: { icon: ClipboardCheck, tone: 'accent' },
    to_approve: { icon: ClipboardCheck, tone: 'accent' },
    critical_calls: { icon: PhoneCall, tone: 'danger', alarm: true },
    issued_today: { icon: FileCheck, tone: 'success' },
    appointments_today: { icon: CalendarCheck, tone: 'info' },
    no_shows_today: { icon: CalendarX2, tone: 'neutral' },
    home_pending: { icon: Home, tone: 'info' },
    transfers_incoming: { icon: Truck, tone: 'accent' },
    transfers_outgoing: { icon: Truck, tone: 'accent' },
    low_stock: { icon: Boxes, tone: 'warning', alarm: true },
    expiring: { icon: CalendarClock, tone: 'warning', alarm: true },
    open_pos: { icon: ShoppingCart, tone: 'info' },
    qc_attention: { icon: ShieldAlert, tone: 'warning', alarm: true },
    repeat_tests_today: { icon: Repeat2, tone: 'neutral' },
};

/** Up to four numbers, each opening the list it counts. */
export function Tiles({ tiles }: { tiles: Tile[] }) {
    const { t } = useI18n();
    const amount = useCompactMoney();
    if (tiles.length === 0) return null;

    const hint = (tile: Tile): string | undefined => {
        if (tile.hint === null) return undefined;
        if (tile.key === 'orders_today') return Number(tile.hint) > 0 ? t('dash.hint.patients', { n: formatCount(Number(tile.hint)) }) : undefined;
        if (tile.key === 'collected_today') return t('dash.hint.billed', { amount: isolate(amount(tile.hint)) });
        return Number(tile.hint) > 0 ? t('dash.hint.overdue', { n: formatCount(Number(tile.hint)) }) : undefined;
    };

    return (
        <section aria-labelledby="dash-tiles">
            <h2 id="dash-tiles" className="sr-only">{t('dash.numbers')}</h2>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4" data-testid="dash-tiles">
                {tiles.map((tile) => {
                    const look = LOOK[tile.key];
                    return (
                        <Stat
                            key={tile.key}
                            label={t(`dash.t.${tile.key}`)}
                            value={tile.money ? <span className="ltr-iso">{amount(tile.value)}</span> : formatCount(Number(tile.value))}
                            hint={hint(tile)}
                            icon={<look.icon className="size-4" aria-hidden />}
                            tone={look.alarm && Number(tile.value) === 0 ? 'neutral' : look.tone}
                            href={tile.href ?? undefined}
                        />
                    );
                })}
            </div>
        </section>
    );
}
