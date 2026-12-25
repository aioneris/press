import { cn } from '@/lib/utils';
import type { EntryCard } from '@/types/website';
import { Link } from '@inertiajs/react';
import { BlockShell, useBlockAttributes } from '../block-shell';
import { GRID_SIZES, LIST_SIZES, SiteImage } from '../image';
import { FOCUS_RING } from '../links';
import { EntryFieldValue } from './entry-fields';
import { BlockIntro, GRID_COLUMNS, itemHeadingTag } from './intro';
import { ListingControls, ListingPages } from './listing';
import type { BlockProps } from './types';

function Card({ entry, layout, as: Title }: { entry: EntryCard; layout: 'grid' | 'list'; as: 'h2' | 'h3' }) {
    return (
        <article className={cn('group relative flex min-w-0 gap-5', layout === 'grid' ? 'flex-col' : 'flex-col sm:flex-row sm:items-start')}>
            {entry.image && (
                <SiteImage
                    image={{ ...entry.image, alt: '' }}
                    sizes={layout === 'grid' ? GRID_SIZES : LIST_SIZES}
                    className={cn('rounded-site aspect-[16/10] object-cover', layout === 'grid' ? 'w-full' : 'w-full sm:w-64 sm:shrink-0')}
                />
            )}
            <div className="min-w-0 flex-1">
                <Title className="font-site-heading text-xl font-semibold text-balance break-words">
                    {entry.url ? (
                        <Link href={entry.url} className={cn('group-hover:text-site-primary rounded-sm after:absolute after:inset-0', FOCUS_RING)}>
                            {entry.title}
                        </Link>
                    ) : (
                        entry.title
                    )}
                </Title>
                {entry.summary && <p className="text-site-text-muted mt-2 line-clamp-3 leading-relaxed">{entry.summary}</p>}
                {entry.fields.length > 0 && (
                    <dl className="mt-3 space-y-1 text-sm">
                        {entry.fields.map((field) => (
                            <div key={field.key} className={cn('flex flex-wrap gap-x-2', field.url && 'relative z-10')}>
                                <dt className="text-site-text-muted">{field.label}</dt>
                                <dd className="min-w-0 font-medium">
                                    <EntryFieldValue field={field} />
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </div>
        </article>
    );
}

export default function CollectionListBlock({ block, nested }: BlockProps<'collection_list'>) {
    const { variant, heading, intro, columns, entries, empty_text, total, filtered, param, controls, pages } = block.data;
    const { id: anchor } = useBlockAttributes(block.settings);

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} />

            <ListingControls param={param} controls={controls} total={total} filtered={filtered} label={heading} />

            {entries.length > 0 ? (
                <div className={cn(variant === 'grid' ? cn('grid gap-x-8 gap-y-12', GRID_COLUMNS[columns]) : 'space-y-10')}>
                    {entries.map((entry) => (
                        <Card key={entry.id} entry={entry} layout={variant} as={itemHeadingTag(heading)} />
                    ))}
                </div>
            ) : (
                <p className="text-site-text-muted border-site-border rounded-site border border-dashed px-6 py-12 text-center">{empty_text}</p>
            )}

            <ListingPages param={param} controls={controls} pages={pages} label={heading} anchor={anchor} />
        </BlockShell>
    );
}
