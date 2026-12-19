import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { BlockShell } from '../block-shell';
import { FOCUS_RING } from '../links';
import type { BlockProps } from './types';

export default function BreadcrumbsBlock({ block, nested }: BlockProps<'breadcrumbs'>) {
    return (
        <BlockShell settings={block.settings} nested={nested} defaultPadding="sm">
            <nav aria-label="Breadcrumb">
                <ol className="text-site-text-muted flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm">
                    {block.data.items.map((item, index) => (
                        <li key={index} className="flex min-w-0 items-center gap-1.5">
                            {index > 0 && <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />}
                            {item.url ? (
                                <Link href={item.url} className={cn('hover:text-site-primary rounded-sm hover:underline', FOCUS_RING)}>
                                    {item.name}
                                </Link>
                            ) : (
                                <span aria-current="page" className="text-site-text min-w-0 break-words">
                                    {item.name}
                                </span>
                            )}
                        </li>
                    ))}
                </ol>
            </nav>
        </BlockShell>
    );
}
