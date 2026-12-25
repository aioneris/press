import { cn } from '@/lib/utils';
import { Quote } from 'lucide-react';
import { BlockHeading, BlockShell } from '../block-shell';
import { SiteImage } from '../image';
import type { BlockProps } from './types';

type Item = BlockProps<'testimonials'>['block']['data']['items'][number];

function Person({ item }: { item: Item }) {
    const role = [item.position, item.company].filter(Boolean).join(', ');

    return (
        <figcaption className="mt-6 flex items-center gap-3">
            {item.image ? (
                <SiteImage image={{ ...item.image, alt: '' }} sizes="44px" className="size-11 rounded-full object-cover" />
            ) : (
                <span
                    className="bg-site-primary/10 text-site-primary flex size-11 items-center justify-center rounded-full font-semibold"
                    aria-hidden="true"
                >
                    {item.name.charAt(0)}
                </span>
            )}
            <span className="text-left">
                <span className="block font-semibold">{item.name}</span>
                {role && <span className="text-site-text-muted block text-sm">{role}</span>}
            </span>
        </figcaption>
    );
}

export default function TestimonialsBlock({ block, nested }: BlockProps<'testimonials'>) {
    const { variant, heading, items } = block.data;

    if (variant === 'featured') {
        return (
            <BlockShell settings={block.settings} nested={nested} defaultWidth="narrow">
                {heading && <BlockHeading className="mb-10 text-center">{heading}</BlockHeading>}
                <div className="space-y-14">
                    {items.map((item, index) => (
                        <figure key={index} className="flex flex-col items-center text-center">
                            <Quote className="text-site-primary size-8" aria-hidden="true" />
                            <blockquote className="font-site-heading mt-4 text-2xl leading-snug font-medium text-balance">“{item.quote}”</blockquote>
                            <Person item={item} />
                        </figure>
                    ))}
                </div>
            </BlockShell>
        );
    }

    return (
        <BlockShell settings={block.settings} nested={nested}>
            {heading && <BlockHeading className="mb-10">{heading}</BlockHeading>}
            <div className={cn('grid gap-6', items.length > 1 && 'md:grid-cols-2', items.length > 2 && 'lg:grid-cols-3')}>
                {items.map((item, index) => (
                    <figure key={index} className="site-card flex flex-col text-left">
                        <blockquote className="flex-1 leading-relaxed">“{item.quote}”</blockquote>
                        <Person item={item} />
                    </figure>
                ))}
            </div>
        </BlockShell>
    );
}
