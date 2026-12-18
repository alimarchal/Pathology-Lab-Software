import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Copy, Lock, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { CatalogueGroup, RoleRow } from '@/types/access';

interface Props { roles?: RoleRow[]; catalogue?: CatalogueGroup[]; landings: Array<{ key: string; label: string }> }

export default function RolesIndex({ roles = [], landings }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [creating, setCreating] = useState<RoleRow | 'blank' | null>(null);
    const open = (r: RoleRow) => router.visit(`/access/roles/${r.id}`);   // a role is a page (grouped matrix), not a narrow sheet
    return (
        <AppLayout title={t('ad.settings.i.roles')} wide actions={can('roles.manage') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating('blank')} data-testid="role-new">{t('ad.new', { what: t('ad.acc.role') })}</Button> : undefined}>
            <p className="mb-4 max-w-3xl text-sm text-ink-3">{t('ad.acc.rolesHint')}</p>
            <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                {roles.filter((r) => r.name !== 'Patient' && r.name !== 'Referring Doctor').map((r) => (
                    <li key={r.id} className="flex flex-col gap-2 rounded-2xl bg-surface p-4 shadow-sm">
                        <div className="flex items-start justify-between gap-2">
                            <button type="button" className="min-w-0 text-start" onClick={() => open(r)}><span className="block truncate text-[15px] font-semibold text-ink hover:underline">{r.name}</span><span className="block text-[13px] text-ink-3">{t('ad.acc.nUsers', { n: r.users_count })} · {t('ad.acc.nPerms', { n: r.permissions.length })}</span></button>
                            {r.locked ? <Badge><Lock className="me-1 size-3" aria-hidden />{t('ad.acc.locked')}</Badge> : null}
                        </div>
                        {r.description ? <p className="line-clamp-2 text-[13px] text-ink-2">{r.description}</p> : null}
                        <div className="mt-auto flex gap-2 pt-1">
                            <Button size="sm" onClick={() => open(r)}>{r.locked || !can('roles.manage') ? t('ad.acc.view') : t('ad.edit')}</Button>
                            {can('roles.manage') ? <Button size="sm" variant="ghost" icon={<Copy className="size-4" aria-hidden />} onClick={() => setCreating(r)}>{t('ad.acc.clone')}</Button> : null}
                        </div>
                    </li>
                ))}
            </ul>
            {creating ? <NewRole base={creating === 'blank' ? null : creating} landings={landings} onClose={() => setCreating(null)} onCreated={() => { setCreating(null); router.reload(); }} /> : null}
        </AppLayout>
    );
}

function NewRole({ base, landings, onClose, onCreated }: { base: RoleRow | null; landings: Props['landings']; onClose: () => void; onCreated: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ name: base ? `${base.name} (copy)` : '', description: base?.description ?? '', landing: base?.landing ?? '' });
    const save = async () => {
        try { await form.submit('POST', '/access/roles', { description: form.data.description || null, landing: form.data.landing || null, ...(base ? { clone_from: base.id } : {}) }); toast.success(t('ad.saved')); onCreated(); } catch { /* in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={base ? t('ad.acc.cloneTitle', { name: base.name }) : t('ad.new', { what: t('ad.acc.role') })} description={base ? t('ad.acc.cloneHint') : t('ad.acc.newRoleHint')} placement="right" footer={<Button variant="primary" loading={form.processing} onClick={() => void save()}>{t('ad.save')}</Button>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <Input label={t('ad.f.name')} value={String(form.data.name)} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required />
                <Textarea label={t('ad.f.description')} value={String(form.data.description)} onChange={(e) => form.set('description', e.target.value)} error={form.errors.description} />
                <Select label={t('ad.acc.landing')} value={String(form.data.landing)} onChange={(e) => form.set('landing', e.target.value)} hint={t('ad.acc.landingHint')} options={[{ value: '', label: t('ad.acc.landingDefault') }, ...landings.map((l) => ({ value: l.key, label: l.label }))]} />
            </div>
        </Sheet>
    );
}
