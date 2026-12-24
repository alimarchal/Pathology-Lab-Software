import { useConfirm } from '@/components/form';
import { useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import type { UserRow } from '@/types/access';

type Target = Pick<UserRow, 'id' | 'is_active'>;

/** Reset password / activate / deactivate, with the same questions on the list and on the user page. */
export function useUserActions({ onSecret, onDone }: { onSecret: (password: string) => void; onDone: () => void }): { reset: (u: Target) => Promise<void>; toggleActive: (u: Target) => Promise<void> } {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const fail = (e: unknown) => toast.error(e instanceof HttpError ? e.message : t('common.error'));
    return {
        reset: async (u) => {
            const r = await confirm({ title: t('ad.acc.resetTitle'), description: t('ad.acc.resetBody'), confirmLabel: t('ad.acc.reset'), danger: true });
            if (!r.confirmed) return;
            try {
                const res = await api.post<{ data: { temp_password: string } }>(`/access/users/${u.id}/reset-password`);
                onSecret(res.data.temp_password);
                onDone();
            } catch (e) { fail(e); }
        },
        toggleActive: async (u) => {
            if (u.is_active) {
                const r = await confirm({ title: t('ad.acc.deactivateTitle'), description: t('ad.acc.deactivateBody'), confirmLabel: t('ad.acc.deactivate'), danger: true });
                if (!r.confirmed) return;
            }
            try {
                await api.post(`/access/users/${u.id}/${u.is_active ? 'deactivate' : 'activate'}`);
                toast.success(t('ad.saved'));
                onDone();
            } catch (e) { fail(e); }
        },
    };
}
