import type { AsyncLoader } from '@/components/form';
import { api } from '@/lib/http';
import { accountName, ACC, type Account, type Paged } from '@/lib/accounting';

/** Typeahead over the chart: posting accounts (not groups) by code or name. */
export function accountLoader(opts: { groups?: boolean; type?: string } = {}): AsyncLoader {
    return async (q, signal) => {
        const query: Record<string, string | number> = { 'filter[search]': q, per_page: 20, sort: 'code' };
        if (!opts.groups) query['filter[is_group]'] = 0;
        query['filter[is_active]'] = 1;
        if (opts.type) query['filter[type]'] = opts.type;
        const res = await api.get<Paged<Account>>(`${ACC}/accounts`, query, signal);
        return res.data.map((a) => ({ value: a.id, label: `${a.code}  ${accountName(a)}`, description: a.section ?? undefined }));
    };
}

/** Parties for the payment forms: suppliers, referrers, corporate clients, patients. */
export const partyLoaders: Record<'supplier' | 'referrer' | 'corporate' | 'patient', AsyncLoader> = {
    supplier: async (q, signal) => (await api.get<{ data: Array<{ id: string; name: string; code: string | null }> }>('/admin/api/lookups/suppliers', { q, limit: 15 }, signal)).data.map((r) => ({ value: r.id, label: r.name, description: r.code ?? undefined })),
    referrer: async (q, signal) => (await api.get<{ data: Array<{ id: string; name: string; code: string | null }> }>('/admin/api/lookups/referrers', { q, limit: 15 }, signal)).data.map((r) => ({ value: r.id, label: r.name, description: r.code ?? undefined })),
    corporate: async (q, signal) => (await api.get<{ data: Array<{ id: string; name: string; code: string | null }> }>('/admin/api/lookups/corporate-clients', { q, limit: 15 }, signal)).data.map((r) => ({ value: r.id, label: r.name, description: r.code ?? undefined })),
    patient: async (q, signal) => (await api.get<{ data: Array<{ id: string; name: string; mrn: string }> }>('/lab/patients/search', { q, limit: 15 }, signal)).data.map((r) => ({ value: r.id, label: r.name, description: r.mrn })),
};
