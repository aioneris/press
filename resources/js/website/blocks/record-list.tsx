import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { BlockDataMap, EntryField, ItemStatus } from '@/types/website';
import { Link, usePage } from '@inertiajs/react';
import { BlockShell, useBlockAttributes } from '../block-shell';
import { FOCUS_RING } from '../links';
import { formatDate } from '../post-card';
import { EntryFieldValue } from './entry-fields';
import { BlockIntro, itemHeadingTag } from './intro';
import { ListingControls, ListingPages } from './listing';
import type { BlockProps } from './types';

type Item = BlockDataMap['record_list']['items'][number];

const TONES: Record<ItemStatus['tone'], string> = {
    plain: 'border-site-border',
    good: 'border-site-success/40 text-site-success',
    waiting: 'border-site-warning/40 text-site-warning',
};

export function StatusLabel({ status }: { status: ItemStatus }) {
    return (
        <span className={cn('inline-flex rounded-full border px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap', TONES[status.tone])}>
            {status.label}
        </span>
    );
}

/** Columns in the order the fields come in. An item without a value has no such field, so one row is not enough. */
function columnsOf(items: Item[]): EntryField[] {
    const columns: EntryField[] = [];

    for (const { fields } of items) {
        fields.forEach((field, index) => {
            if (columns.some((column) => column.key === field.key)) return;
            const next = columns.findIndex((column) => fields.slice(index + 1).some((later) => later.key === column.key));
            columns.splice(next === -1 ? columns.length : next, 0, field);
        });
    }

    return columns;
}

function Table({ items, label, timeZone }: { items: Item[]; label: string | null; timeZone?: string }) {
    const columns = columnsOf(items);
    const withStatus = items.some((item) => item.status);
    const withDate = items.some((item) => item.date);
    const head = 'text-site-text-muted px-4 py-3 text-left text-sm font-semibold first:pl-0 last:pr-0';
    const cell = 'px-4 py-3 text-left align-top first:pl-0 last:pr-0';

    return (
        <div role="region" aria-label={label ?? 'List'} tabIndex={0} className={cn('overflow-x-auto', FOCUS_RING)}>
            <table className="w-full min-w-max border-collapse">
                <thead>
                    <tr className="border-site-border border-b">
                        <th scope="col" className={head}>
                            Name
                        </th>
                        {columns.map((column) => (
                            <th key={column.key} scope="col" className={head}>
                                {column.label}
                            </th>
                        ))}
                        {withStatus && (
                            <th scope="col" className={head}>
                                Status
                            </th>
                        )}
                        {withDate && (
                            <th scope="col" className={head}>
                                Date
                            </th>
                        )}
                    </tr>
                </thead>
                <tbody>
                    {items.map((item) => (
                        <tr key={item.id} className="border-site-border border-b">
                            <th scope="row" className={cn(cell, 'max-w-xs font-semibold break-words')}>
                                <ItemTitle item={item} />
                            </th>
                            {columns.map((column) => {
                                const field = item.fields.find((own) => own.key === column.key);

                                return (
                                    <td key={column.key} className={cn(cell, 'max-w-xs')}>
                                        {field && <EntryFieldValue field={field} />}
                                    </td>
                                );
                            })}
                            {withStatus && <td className={cell}>{item.status && <StatusLabel status={item.status} />}</td>}
                            {withDate && <td className={cn(cell, 'whitespace-nowrap')}>{formatDate(item.date, timeZone)}</td>}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function ItemTitle({ item, className }: { item: Item; className?: string }) {
    return item.url ? (
        <Link href={item.url} className={cn('hover:text-site-primary rounded-sm underline-offset-4 hover:underline', FOCUS_RING, className)}>
            {item.title}
        </Link>
    ) : (
        item.title
    );
}

function Cards({ items, as: Title, timeZone }: { items: Item[]; as: 'h2' | 'h3'; timeZone?: string }) {
    return (
        <ul className="space-y-4">
            {items.map((item) => (
                <li key={item.id} className="border-site-border bg-site-surface rounded-site border p-5 text-left">
                    <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                        <Title className="font-site-heading min-w-0 text-lg font-semibold break-words">
                            <ItemTitle item={item} />
                        </Title>
                        {item.status && <StatusLabel status={item.status} />}
                    </div>
                    {item.date && <p className="text-site-text-muted mt-1 text-sm">{formatDate(item.date, timeZone)}</p>}
                    {item.fields.length > 0 && (
                        <dl className="mt-3 space-y-1 text-sm">
                            {item.fields.map((field) => (
                                <div key={field.key} className="flex flex-wrap gap-x-2">
                                    <dt className="text-site-text-muted">{field.label}</dt>
                                    <dd className="min-w-0 font-medium">
                                        <EntryFieldValue field={field} />
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    )}
                </li>
            ))}
        </ul>
    );
}

/** Records or entries the visitor may see: their own, or those they look after. */
export default function RecordListBlock({ block, nested }: BlockProps<'record_list'>) {
    const { variant, heading, intro, items, empty_text, total, filtered, param, controls, pages } = block.data;
    const { site } = usePage<SharedData>().props;
    const { id: anchor } = useBlockAttributes(block.settings);

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} />
            <ListingControls param={param} controls={controls} total={total} filtered={filtered} label={heading} />

            {items.length === 0 ? (
                <p className="text-site-text-muted border-site-border rounded-site border border-dashed px-6 py-12 text-center">{empty_text}</p>
            ) : variant === 'table' ? (
                <Table items={items} label={heading} timeZone={site?.timezone} />
            ) : (
                <Cards items={items} as={itemHeadingTag(heading)} timeZone={site?.timezone} />
            )}

            <ListingPages param={param} controls={controls} pages={pages} label={heading} anchor={anchor} />
        </BlockShell>
    );
}
