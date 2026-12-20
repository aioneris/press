import { cn } from '@/lib/utils';
import { CircleAlert, Info, Lightbulb, TriangleAlert, type LucideIcon } from 'lucide-react';
import { BlockShell } from '../block-shell';
import type { BlockProps } from './types';

const KINDS: Record<'note' | 'tip' | 'warning' | 'danger', { label: string; icon: LucideIcon; box: string; title: string }> = {
    note: {
        label: 'Note',
        icon: Info,
        box: 'border-site-border bg-site-surface',
        title: 'text-site-text',
    },
    tip: {
        label: 'Tip',
        icon: Lightbulb,
        box: 'border-site-primary/25 bg-site-primary/5',
        title: 'text-site-primary',
    },
    warning: {
        label: 'Warning',
        icon: TriangleAlert,
        box: 'border-amber-300 bg-amber-50 dark:border-amber-500/40 dark:bg-amber-500/10',
        title: 'text-amber-800 dark:text-amber-300',
    },
    danger: {
        label: 'Danger',
        icon: CircleAlert,
        box: 'border-red-200 bg-red-50 dark:border-red-500/40 dark:bg-red-500/10',
        title: 'text-red-800 dark:text-red-300',
    },
};

export default function CalloutBlock({ block, nested }: BlockProps<'callout'>) {
    const { variant, title, html } = block.data;
    const kind = KINDS[variant] ?? KINDS.note;
    const Icon = kind.icon;

    return (
        <BlockShell settings={block.settings} nested={nested} defaultWidth="narrow" defaultPadding="none">
            <div role="note" className={cn('site-callout rounded-site my-6 border px-5 py-4 text-left', kind.box)} data-kind={variant}>
                <p className={cn('mb-1.5 flex items-center gap-2 text-xs font-bold tracking-wider uppercase', kind.title)}>
                    <Icon className="size-4 shrink-0" aria-hidden="true" />
                    {title || kind.label}
                </p>
                <div
                    className="prose site-prose prose-sm md:prose-base max-w-none [&>*:first-child]:mt-0 [&>*:last-child]:mb-0"
                    dangerouslySetInnerHTML={{ __html: html }}
                />
            </div>
        </BlockShell>
    );
}
