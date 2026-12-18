import { useMemo, type ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import type { SharedProps } from '@/types/shared';

export interface PermissionApi {
    /** True when the user holds ALL listed permissions. */
    can: (perm: string | ReadonlyArray<string>) => boolean;
    /** True when the user holds AT LEAST ONE of the permissions. */
    canAny: (perms: ReadonlyArray<string>) => boolean;
    hasRole: (role: string) => boolean;
    permissions: ReadonlySet<string>;
}

/** Effective permissions come from the server (`auth.permissions`). The UI hides controls; the server still enforces (handle 403). */
export function usePermission(): PermissionApi {
    const auth = usePage<SharedProps>().props.auth;
    const permissions = auth?.permissions;
    const roles = auth?.roles;
    return useMemo(() => {
        const set = new Set(permissions ?? []);
        const roleSet = new Set(roles ?? []);
        return {
            permissions: set,
            can: (perm) => (typeof perm === 'string' ? set.has(perm) : perm.every((p) => set.has(p))),
            canAny: (perms) => perms.some((p) => set.has(p)),
            hasRole: (role) => roleSet.has(role),
        };
    }, [permissions, roles]);
}

interface CanProps {
    /** Required permission(s) (all). */
    perm?: string | ReadonlyArray<string>;
    /** Alternatively: any one of these. */
    any?: ReadonlyArray<string>;
    fallback?: ReactNode;
    children: ReactNode;
}

/** Render children only when allowed: `<Can perm="orders.create"><Button>New order</Button></Can>`. */
export function Can({ perm, any, fallback = null, children }: CanProps) {
    const { can, canAny } = usePermission();
    const ok = (perm === undefined || can(perm)) && (any === undefined || canAny(any));
    return <>{ok ? children : fallback}</>;
}

/** Is this owner-switchable feature (or integration such as `whatsapp` / `ai`) really on for the company? Off means: render nothing for it. */
export function useFeature(key: string): boolean {
    const features = usePage<SharedProps>().props.features;
    return features?.[key] === true;
}
