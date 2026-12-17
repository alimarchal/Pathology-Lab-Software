import { useState } from 'react';
import { Bookmark, Trash2 } from 'lucide-react';
import { Button, Popover, useToast } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { SavedView } from '@/components/datalist/views';

interface Props {
    views: ReadonlyArray<SavedView>;
    onApply: (v: SavedView) => void;
    onSave: (name: string) => Promise<void>;
    onRemove: (id: string) => Promise<void>;
    canSave: boolean;
}

/** Saved views per user: apply, save the current filters/sort under a name, delete. */
export function ViewsMenu({ views, onApply, onSave, onRemove, canSave }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [name, setName] = useState('');

    return (
        <Popover
            label={t('views.title')}
            align="end"
            panelClassName="w-72 p-3"
            trigger={(p) => (
                <Button {...p} icon={<Bookmark className="size-4" aria-hidden />} title={t('views.title')}>
                    <span className="max-lg:sr-only">{t('views.title')}</span>
                </Button>
            )}
        >
            {({ close }) => (
                <div className="flex flex-col gap-3">
                    {views.length === 0 ? (
                        <p className="text-[13px] text-ink-3">{t('views.none')}</p>
                    ) : (
                        <ul className="flex flex-col gap-0.5">
                            {views.map((v) => (
                                <li key={v.id} className="group flex items-center gap-1">
                                    <button
                                        type="button"
                                        className="min-w-0 flex-1 truncate rounded-lg px-2.5 py-1.5 text-start text-[13px] font-medium text-ink hover:bg-hover"
                                        onClick={() => {
                                            onApply(v);
                                            close();
                                        }}
                                    >
                                        {v.name}
                                    </button>
                                    <button
                                        type="button"
                                        aria-label={t('views.delete', { name: v.name })}
                                        className="grid size-7 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-danger"
                                        onClick={() => void onRemove(v.id).catch(() => toast.error(t('common.error')))}
                                    >
                                        <Trash2 className="size-3.5" aria-hidden />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    <form
                        className="flex gap-2 border-t border-line pt-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            const n = name.trim();
                            if (!n) return;
                            void onSave(n)
                                .then(() => {
                                    setName('');
                                    toast.success(t('views.saved'));
                                })
                                .catch(() => toast.error(t('common.error')));
                        }}
                    >
                        <input
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            aria-label={t('views.name')}
                            placeholder={t('views.name')}
                            maxLength={60}
                            className="h-8 min-w-0 flex-1 rounded-lg bg-surface px-2.5 text-[13px] text-ink shadow-[0_0_0_1px_var(--border-strong)] placeholder:text-ink-3"
                        />
                        <Button size="sm" type="submit" variant="primary" disabled={!canSave || name.trim() === ''}>
                            {t('views.save')}
                        </Button>
                    </form>
                </div>
            )}
        </Popover>
    );
}
