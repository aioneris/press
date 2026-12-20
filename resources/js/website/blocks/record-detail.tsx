import type { SharedData } from '@/types';
import type { AppItem } from '@/types/website';
import { router, usePage } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { AppForm, DANGER_BUTTON, Notice, PLAIN_BUTTON, PRIMARY_BUTTON } from '../app-form';
import { BlockHeading, BlockShell } from '../block-shell';
import { SmartLink } from '../links';
import { formatDate } from '../post-card';
import { FieldGrid } from './entry-fields';
import { StatusLabel } from './record-list';
import type { BlockProps } from './types';

function Item({ item, as }: { item: AppItem; as: 'h2' | 'h3' }) {
    const { site } = usePage<SharedData>().props;
    const [editing, setEditing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const during = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setError(null);
        },
        onFinish: () => setBusy(false),
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? null),
    };

    const remove = () => {
        if (item.delete_action && window.confirm(`Delete “${item.title}”? This cannot be undone.`)) {
            router.delete(item.delete_action, during);
        }
    };

    return (
        <div className="text-left">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <BlockHeading as={as}>{item.title}</BlockHeading>
                {item.status && <StatusLabel status={item.status} />}
            </div>
            <p className="text-site-text-muted mt-2 flex flex-wrap gap-x-4 text-sm">
                {item.date && <time dateTime={item.date}>{formatDate(item.date, site?.timezone)}</time>}
                {item.live_url && (
                    <SmartLink href={item.live_url} className="text-site-primary font-semibold hover:underline">
                        See it on the website
                    </SmartLink>
                )}
            </p>

            {item.note && (
                <div className="border-site-warning/40 rounded-site mt-6 border p-5">
                    <p className="text-sm font-semibold">Message from the editor</p>
                    <p className="mt-1 whitespace-pre-line">{item.note}</p>
                </div>
            )}

            {error && (
                <p role="alert" className="text-site-error mt-6 font-medium">
                    {error}
                </p>
            )}

            <div className="mt-8">
                {editing && item.edit ? (
                    <div className="max-w-site-content">
                        <AppForm form={item.edit} onDone={() => setEditing(false)} onCancel={() => setEditing(false)} />
                    </div>
                ) : (
                    <>
                        <FieldGrid fields={item.fields} />
                        {(item.moves.length > 0 || item.edit || item.delete_action) && (
                            <div className="mt-8 flex flex-wrap gap-3">
                                {item.moves.map((move) => (
                                    <button
                                        key={move.key}
                                        type="button"
                                        disabled={busy}
                                        onClick={() => {
                                            if (!move.closes || window.confirm(`${move.label}? You cannot undo this.`)) {
                                                router.post(item.move_action, { move: move.key, lock_version: item.lock_version }, during);
                                            }
                                        }}
                                        className={move.closes ? DANGER_BUTTON : PRIMARY_BUTTON}
                                    >
                                        {move.label}
                                    </button>
                                ))}
                                {item.edit && (
                                    <button type="button" disabled={busy} onClick={() => setEditing(true)} className={PLAIN_BUTTON}>
                                        <Pencil className="size-4" aria-hidden="true" />
                                        Edit
                                    </button>
                                )}
                                {item.delete_action && (
                                    <button type="button" disabled={busy} onClick={remove} className={DANGER_BUTTON}>
                                        <Trash2 className="size-4" aria-hidden="true" />
                                        Delete
                                    </button>
                                )}
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}

/** One item, opened from a list, with what this visitor can do to it. */
export default function RecordDetailBlock({ block, nested }: BlockProps<'record_detail'>) {
    const { heading, back_url, item } = block.data;
    const { appNotice } = usePage<SharedData>().props;

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <p className="mb-6 text-left">
                <SmartLink href={back_url} className="hover:text-site-primary text-sm font-semibold">
                    ← Back
                </SmartLink>
            </p>
            {heading && <BlockHeading className="mb-8">{heading}</BlockHeading>}
            {appNotice?.block === block.id && <Notice>{appNotice.message}</Notice>}
            {item ? (
                <Item key={item.id} item={item} as={heading ? 'h3' : 'h2'} />
            ) : (
                <p className="text-site-text-muted border-site-border rounded-site border border-dashed px-6 py-12 text-center">
                    This is not here. It may have been deleted, or it belongs to another account.
                </p>
            )}
        </BlockShell>
    );
}
