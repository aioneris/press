import { cn } from '@/lib/utils';
import { BlockShell } from '../block-shell';
import { BlockIntro } from './intro';
import type { BlockProps } from './types';

/** Totals of the records the visitor may see. */
export default function RecordNumbersBlock({ block, nested }: BlockProps<'record_numbers'>) {
    const { heading, intro, items } = block.data;

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} />
            <dl
                className={cn(
                    'grid gap-4',
                    items.length > 1 && 'grid-cols-2',
                    items.length === 3 && 'lg:grid-cols-3',
                    items.length > 3 && 'lg:grid-cols-4',
                )}
            >
                {items.map((item, index) => (
                    <div key={index} className="border-site-border bg-site-surface rounded-site min-w-0 border p-5 text-left">
                        <dt className="text-site-text-muted text-sm">{item.label}</dt>
                        <dd className="font-site-heading mt-1 text-2xl font-semibold tracking-tight break-words md:text-3xl">{item.text}</dd>
                    </div>
                ))}
            </dl>
        </BlockShell>
    );
}
