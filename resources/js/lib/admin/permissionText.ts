import { t, type MessageKey } from '@/lib/i18n';

const humanise = (s: string): string => s.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());

/** `t()` returns the key itself when there is no such text: then use the readable form of the name. */
function text(key: string, fallback: string): string {
    const v = t(key as MessageKey);
    return v === key ? humanise(fallback) : v;
}

/** "purchase_orders" => "Purchase orders" (translated). Call it while rendering, so it follows the language. */
export const permissionGroup = (group: string): string => text(`perm.g.${group}`, group);

/** "price_override" => "Change prices". */
export const permissionAction = (action: string): string => text(`perm.a.${action}`, action);

/** "orders.price_override" => "Orders: Change prices". */
export function permissionLabel(name: string): string {
    const [group = '', ...rest] = name.split('.');
    return `${permissionGroup(group)}: ${permissionAction(rest.join('.'))}`;
}
