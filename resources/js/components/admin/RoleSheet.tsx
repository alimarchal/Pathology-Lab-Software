import type { FormEvent } from 'react';
import { FormAlert, useApiForm } from '@/components/form';
import { Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { RoleRow } from '@/types/access';

export interface Landing { key: string; label: string }

/** Name, description and first screen of a role: `edit` changes an existing one, `base` starts a copy, neither starts an empty role. */
export function RoleSheet({ edit, base, landings, onClose, onSaved }: { edit?: RoleRow; base?: RoleRow | null; landings: Landing[]; onClose: () => void; onSaved: (id: string) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const from = edit ?? base;
    const form = useApiForm<Record<string, unknown>>({ name: edit ? edit.name : base ? t('ro.copyName', { name: base.name }) : '', description: from?.description ?? '', landing: from?.landing ?? '' });
    const s = (k: string) => String(form.data[k] ?? '');
    const save = async (e?: FormEvent) => {
        e?.preventDefault();
        try {
            const r = await form.submit<{ data: { id?: string } }>(edit ? 'PATCH' : 'POST', edit ? `/access/roles/${edit.id}` : '/access/roles', { description: form.data.description || null, landing: form.data.landing || null, ...(base ? { clone_from: base.id } : {}) });
            toast.success(t('ad.saved'));
            onSaved(edit?.id ?? r.data.id ?? '');
        } catch { /* shown in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={edit ? t('rm.details') : base ? t('ad.acc.cloneTitle', { name: base.name }) : t('ro.new')} placement="right"
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="role-details-save">{t('ad.save')}</Button></>}>
            <form onSubmit={(e) => void save(e)} className="flex flex-col gap-4" noValidate>
                <FormAlert message={form.formError} />
                <Input label={t('ad.f.name')} value={s('name')} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required data-autofocus />
                <Textarea label={t('ad.f.description')} rows={2} value={s('description')} onChange={(e) => form.set('description', e.target.value)} error={form.errors.description} />
                <Select label={t('ad.acc.landing')} value={s('landing')} onChange={(e) => form.set('landing', e.target.value)} hint={t('ad.acc.landingHint')} options={[{ value: '', label: t('ad.acc.landingDefault') }, ...landings.map((l) => ({ value: l.key, label: l.label }))]} />
                <button type="submit" hidden />
            </form>
        </Sheet>
    );
}
