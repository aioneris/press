import { cn } from '@/lib/utils';
import type { EntryField } from '@/types/website';
import { Download } from 'lucide-react';
import { BlockHeading, BlockShell } from '../block-shell';
import { SiteImage } from '../image';
import { FOCUS_RING, SmartLink } from '../links';
import type { BlockProps } from './types';

const LINK = cn('text-site-primary rounded-sm font-medium break-words hover:underline', FOCUS_RING);

/** A field's value in its natural form: text, a link, formatted text or a picture. */
export function EntryFieldValue({ field }: { field: EntryField }) {
    if (field.html !== null) {
        return <div className="prose site-prose max-w-none" dangerouslySetInnerHTML={{ __html: field.html }} />;
    }

    if (field.image) {
        return <SiteImage image={field.image} className="rounded-site w-full" sizes="(min-width: 1024px) 60rem, 100vw" />;
    }

    if (field.links) {
        return (
            <span className="break-words">
                {field.links.map((link, index) => (
                    <span key={index}>
                        {index > 0 && ', '}
                        {link.url ? (
                            <SmartLink href={link.url} className={LINK}>
                                {link.label}
                            </SmartLink>
                        ) : (
                            link.label
                        )}
                    </span>
                ))}
            </span>
        );
    }

    if (field.url) {
        return field.type === 'file' ? (
            <a href={field.url} download className={cn(LINK, 'inline-flex items-center gap-1.5')}>
                <Download className="size-4 shrink-0" aria-hidden="true" />
                {field.text}
            </a>
        ) : (
            <a href={field.url} rel={field.type === 'url' ? 'noopener nofollow' : undefined} className={LINK}>
                {field.text}
            </a>
        );
    }

    return <span className="break-words whitespace-pre-line">{field.text}</span>;
}

/** Fields that need the full width instead of a place in the grid. */
const isWide = (field: EntryField) => field.html !== null || field.image !== null;

/** Labels and values in columns, for an entry's details or one item of an app. */
export function FieldGrid({ fields }: { fields: EntryField[] }) {
    return (
        <dl className="grid gap-x-10 gap-y-6 sm:grid-cols-2 lg:grid-cols-3">
            {fields.map((field) => (
                <div key={field.key} className={cn('border-site-border min-w-0 border-t pt-4', isWide(field) && 'sm:col-span-2 lg:col-span-3')}>
                    <dt className="text-site-text-muted text-sm">{field.label}</dt>
                    <dd className={cn('mt-1', !isWide(field) && 'text-lg font-medium')}>
                        <EntryFieldValue field={field} />
                    </dd>
                </div>
            ))}
        </dl>
    );
}

export default function EntryFieldsBlock({ block, nested }: BlockProps<'entry_fields'>) {
    const { variant, heading, fields } = block.data;

    return (
        <BlockShell settings={block.settings} nested={nested}>
            {heading && <BlockHeading className="mb-8">{heading}</BlockHeading>}
            {variant === 'content' ? (
                <div className="space-y-8">
                    {fields.map((field) => (
                        <div key={field.key} className={cn(!isWide(field) && 'max-w-site-content text-lg leading-relaxed')}>
                            <EntryFieldValue field={field} />
                        </div>
                    ))}
                </div>
            ) : (
                <FieldGrid fields={fields} />
            )}
        </BlockShell>
    );
}
