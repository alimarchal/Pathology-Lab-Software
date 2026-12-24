import { useMemo, useState, type ReactNode } from 'react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { DataList, useFetchList, type DataListColumn, type FilterDef, type RowAction } from '@/components/datalist';
import { FormAlert, useApiForm, useConfirm } from '@/components/form';
import { Badge, Button, Sheet, useToast } from '@/components/ui';
import { SpecField, More, type FieldSpec } from '@/components/admin/kit';
import { A } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

export interface MasterSpec {
    slug: string;
    title: string;
    columns: DataListColumn<Row>[];
    fields: FieldSpec[];
    filters: FilterDef[];
    defaultSort: string;
    searchKey?: string;
    perms: { create: string; update: string; delete: string };
    /** extra node rendered under the form fields when editing (e.g. commission rules) */
    extra?: (row: Row, reload: () => void) => ReactNode;
    /** noun used in "New {noun}" */
    noun: string;
}

export type Row = Record<string, unknown> & { id: string };

export function activeBadge(t: (k: 'ad.active' | 'ad.inactive') => string, on: unknown) {
    return <Badge tone={on ? 'success' : 'neutral'}>{on ? t('ad.active') : t('ad.inactive')}</Badge>;
}

interface MasterListProps {
    spec: MasterSpec;
    toolbar?: ReactNode;
    /** Lay out the page yourself: receives the "New ..." button (for the page header) and the list. Without it the button sits in the list toolbar. */
    page?: (parts: { action: ReactNode; list: ReactNode }) => ReactNode;
    /** What a click on a row does (default: open the edit sheet). */
    onOpen?: (row: Row) => void;
    /** Extra "..." entries before Edit and Delete. */
    rowActions?: (row: Row) => RowAction[];
}

/** Generic list + create/edit sheet for one master (served by MasterController). */
export function MasterList({ spec, toolbar, page, onOpen, rowActions }: MasterListProps) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const confirm = useConfirm();
    const endpoint = `${A}/masters/${spec.slug}`;
    const defaults = useMemo(() => ({ sort: spec.defaultSort }), [spec.defaultSort]);
    const list = useFetchList<Row>(endpoint, { defaults, syncUrl: false });
    const [editing, setEditing] = useState<Row | 'new' | null>(null);
    const canCreate = can(spec.perms.create);
    const canUpdate = can(spec.perms.update);

    const initial = (row: Row | 'new'): Record<string, unknown> => {
        const o: Record<string, unknown> = {};
        for (const f of spec.fields) o[f.key] = row === 'new' ? (f.type === 'switch' ? f.key === 'is_active' : f.type === 'select' ? (f.options?.[0]?.value ?? '') : '') : (row[f.key] ?? (f.type === 'switch' ? false : ''));
        return o;
    };

    const remove = async (row: Row) => {
        const r = await confirm({ title: t('ad.delete.title', { what: spec.noun }), description: t('ad.delete.body'), danger: true, confirmLabel: t('ad.delete') });
        if (!r.confirmed) return;
        try {
            await api.delete(`${endpoint}/${row.id}`);
            toast.success(t('ad.deleted'));
            setEditing(null);
            list.reload();
        } catch (e) {
            toast.error(e instanceof HttpError && e.reason === 'in_use' ? t('ad.inUse') : e instanceof HttpError ? e.message : t('common.error'));
        }
    };
    const action = canCreate ? <Button variant={page ? 'primary' : 'secondary'} icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')} data-testid="master-new">{t('ad.new', { what: spec.noun })}</Button> : null;

    const body = (
        <>
            <DataList<Row>
                id={`master-${spec.slug}`}
                title={spec.title}
                list={list}
                rows={list.rows}
                meta={list.meta}
                error={list.error?.message ?? null}
                rowKey={(r) => r.id}
                filters={spec.filters}
                columns={spec.columns}
                searchKey={spec.searchKey ?? 'search'}
                onRowClick={onOpen ?? ((r) => setEditing(r))}
                rowActions={canUpdate || can(spec.perms.delete) || rowActions ? (r) => [
                    ...(rowActions?.(r) ?? []),
                    { key: 'edit', label: t('ad.edit'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, onClick: () => setEditing(r), hidden: !canUpdate },
                    { key: 'delete', label: t('ad.delete'), icon: <Trash2 className="size-4" aria-hidden />, danger: true, onClick: () => void remove(r), hidden: !can(spec.perms.delete) },
                ] : undefined}
                emptyTitle={t('ad.empty.title', { what: spec.title.toLowerCase() })}
                emptyDescription={canCreate ? t('ad.empty.hint') : undefined}
                emptyAction={canCreate ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>{t('ad.new', { what: spec.noun })}</Button> : undefined}
                toolbar={<>{toolbar}{page ? null : action}</>}
            />
            {editing ? (
                <MasterSheet
                    key={editing === 'new' ? 'new' : editing.id}
                    spec={spec}
                    row={editing}
                    initial={initial(editing)}
                    readOnly={editing !== 'new' && !canUpdate}
                    canDelete={editing !== 'new' && can(spec.perms.delete)}
                    onClose={() => setEditing(null)}
                    onSaved={() => {
                        setEditing(null);
                        list.reload();
                    }}
                    onDelete={() => { if (editing !== 'new') void remove(editing); }}
                    reload={list.reload}
                />
            ) : null}
        </>
    );
    return <>{page ? page({ action, list: body }) : body}</>;
}

function MasterSheet({ spec, row, initial, readOnly, canDelete, onClose, onSaved, onDelete, reload }: {
    spec: MasterSpec; row: Row | 'new'; initial: Record<string, unknown>; readOnly: boolean; canDelete: boolean; onClose: () => void; onSaved: () => void; onDelete: () => void; reload: () => void;
}) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm(initial);
    const isNew = row === 'new';
    const fields = spec.fields.filter((f) => !f.createOnly || isNew);
    const main = fields.filter((f) => !f.advanced);
    const adv = fields.filter((f) => f.advanced);
    const save = async () => {
        const payload: Record<string, unknown> = {};
        for (const f of fields) {
            const v = form.data[f.key];
            payload[f.key] = v === '' && f.type !== 'text' && f.type !== 'textarea' ? null : v;
        }
        try {
            await form.submit(isNew ? 'POST' : 'PATCH', isNew ? `${A}/masters/${spec.slug}` : `${A}/masters/${spec.slug}/${row.id}`, payload);
            toast.success(t('ad.saved'));
            onSaved();
        } catch {
            /* shown in form */
        }
    };
    const render = (f: FieldSpec) => (
        <div key={f.key} className={f.span === 2 || f.type === 'textarea' || f.type === 'switch' ? 'sm:col-span-2' : undefined}>
            <SpecField spec={f} value={form.data[f.key]} onChange={(v) => form.set(f.key, v)} error={form.errors[f.key]} disabled={readOnly} />
        </div>
    );
    return (
        <Sheet
            open
            onClose={onClose}
            title={isNew ? t('ad.new', { what: spec.noun }) : String(row.name ?? row.sku ?? spec.noun)}
            placement="right"
            footer={
                <>
                    {canDelete ? <Button variant="ghost" className="me-auto text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={onDelete}>{t('ad.delete')}</Button> : null}
                    <Button onClick={onClose}>{readOnly ? t('common.close') : t('common.cancel')}</Button>
                    {readOnly ? null : <Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="master-save">{t('common.save')}</Button>}
                </>
            }
        >
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    {main.map(render)}
                    {adv.length ? <More>{adv.map(render)}</More> : null}
                </div>
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
            {!isNew && spec.extra ? <div className="mt-6">{spec.extra(row, reload)}</div> : null}
        </Sheet>
    );
}
