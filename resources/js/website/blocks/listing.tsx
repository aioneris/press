import { cn } from '@/lib/utils';
import type { EntryFilter, ListingControlsData, ListingPagesData } from '@/types/website';
import { Link, router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useId, useRef, type FormEvent } from 'react';
import { FOCUS_RING } from '../links';

/*
 * What every list on the website has around it: search, filters, sorting
 * and pages, kept in the address under the list's own prefix so two lists
 * on one page do not get in each other's way.
 */

const INPUT = cn(
    'border-site-border bg-site-background text-site-text placeholder:text-site-text-muted rounded-site block h-12 w-full min-w-0 border px-3 text-base',
    FOCUS_RING,
);
const LABEL = 'mb-1.5 block text-sm font-semibold';

/** The current address with this list's parameters replaced; other lists and parameters stay. */
function addressWith(url: string, prefix: string, values: Record<string, string>): string {
    const [path, query = ''] = url.split('#')[0].split('?');
    const kept = [...new URLSearchParams(query)].filter(([name]) => !name.startsWith(prefix));
    const next = new URLSearchParams([
        ...kept,
        ...Object.entries(values)
            .filter(([, value]) => value !== '')
            .map(([name, value]) => [prefix + name, value]),
    ]).toString();

    return next === '' ? path : `${path}?${next}`;
}

function Filter({ filter, prefix, id, onPick }: { filter: EntryFilter; prefix: string; id: string; onPick: () => void }) {
    const name = `${prefix}${filter.key}`;

    if (filter.control === 'select') {
        return (
            <div className="min-w-0">
                <label htmlFor={`${id}-${filter.key}`} className={LABEL}>
                    {filter.label}
                </label>
                <select id={`${id}-${filter.key}`} name={name} defaultValue={filter.value ?? ''} onChange={onPick} className={INPUT}>
                    <option value="">Any</option>
                    {filter.options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
            </div>
        );
    }

    const date = filter.control === 'date_range';

    return (
        <fieldset className="min-w-0">
            <legend className={LABEL}>{filter.label}</legend>
            <div className="flex items-center gap-2">
                {(['min', 'max'] as const).map((end) => (
                    <input
                        key={end}
                        type={date ? 'date' : 'number'}
                        step={date ? undefined : 'any'}
                        name={`${name}_${end}`}
                        defaultValue={filter[end] ?? ''}
                        aria-label={`${filter.label}, ${date ? (end === 'min' ? 'from' : 'until') : end === 'min' ? 'at least' : 'at most'}`}
                        placeholder={date ? undefined : end === 'min' ? 'Min' : 'Max'}
                        className={INPUT}
                    />
                ))}
            </div>
        </fieldset>
    );
}

/** What is chosen now, without the page: any change starts again from the first one. */
function chosenNow(url: string, prefix: string, controls: ListingControlsData): Record<string, string> {
    return {
        ...(controls.search?.value ? { q: controls.search.value } : {}),
        ...Object.fromEntries(
            controls.filters.flatMap((filter) => [
                [filter.key, filter.value ?? ''],
                [`${filter.key}_min`, filter.min ?? ''],
                [`${filter.key}_max`, filter.max ?? ''],
            ]),
        ),
        ...(controls.sort && new URLSearchParams(url.split('?')[1] ?? '').has(`${prefix}sort`) ? { sort: controls.sort.value } : {}),
    };
}

export function ListingControls({
    param,
    controls,
    total,
    filtered,
    label,
}: {
    /** Start of the list's query parameters, such as "homes_". */
    param: string;
    controls: ListingControlsData;
    total: number;
    filtered: boolean;
    label: string | null;
}) {
    const { url } = usePage();
    const id = useId();
    const form = useRef<HTMLFormElement>(null);

    if (controls.search === null && controls.filters.length === 0 && controls.sort === null) {
        return null;
    }

    const visit = (event?: FormEvent<HTMLFormElement>) => {
        event?.preventDefault();

        if (form.current) {
            const values = Object.fromEntries(
                [...new FormData(form.current)]
                    .filter(([name]) => name.startsWith(param))
                    .map(([name, value]) => [name.slice(param.length), String(value).trim()]),
            );
            router.get(addressWith(url, param, values), {}, { preserveScroll: true, preserveState: true });
        }
    };

    const cleared = addressWith(url, param, {});
    const otherParams = [...new URLSearchParams(url.split('#')[0].split('?')[1] ?? '')].filter(([name]) => !name.startsWith(param));

    return (
        // A plain GET form underneath, so it also works before or without JavaScript. The
        // key fills the fields again after going back or clearing the filters.
        <form
            ref={form}
            key={JSON.stringify(chosenNow(url, param, controls))}
            action={url.split('#')[0].split('?')[0]}
            method="get"
            role="search"
            aria-label={label ?? undefined}
            onSubmit={visit}
            className="border-site-border bg-site-surface rounded-site mb-10 border p-5 text-left"
        >
            {otherParams.map(([name, value], index) => (
                <input key={index} type="hidden" name={name} value={value} />
            ))}
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                {controls.search && (
                    <div className="min-w-0 sm:col-span-2">
                        <label htmlFor={`${id}-q`} className={LABEL}>
                            Search
                        </label>
                        <input
                            id={`${id}-q`}
                            type="search"
                            name={`${param}q`}
                            defaultValue={controls.search.value}
                            maxLength={100}
                            className={INPUT}
                        />
                    </div>
                )}
                {controls.filters.map((filter) => (
                    <Filter key={filter.key} filter={filter} prefix={param} id={id} onPick={() => visit()} />
                ))}
            </div>
            <div className="mt-4 flex flex-wrap items-center gap-x-5 gap-y-3">
                <button
                    type="submit"
                    className={cn(
                        'bg-site-primary text-site-primary-contrast inline-flex items-center gap-2 rounded-[var(--site-button-radius)] px-4 py-2.5 text-sm font-semibold shadow-sm hover:opacity-90',
                        FOCUS_RING,
                    )}
                >
                    <Search className="size-4" aria-hidden="true" />
                    Search
                </button>
                <p className="text-site-text-muted text-sm" aria-live="polite">
                    {total === 1 ? '1 result' : `${total} results`}
                </p>
                {filtered && (
                    <Link
                        href={cleared}
                        preserveScroll
                        className={cn('text-site-primary rounded-sm text-sm font-semibold hover:underline', FOCUS_RING)}
                    >
                        Clear
                    </Link>
                )}
                {controls.sort && (
                    <div className="flex min-w-0 items-center gap-3 sm:ml-auto">
                        <label htmlFor={`${id}-sort`} className="shrink-0 text-sm font-semibold">
                            Sort by
                        </label>
                        <select id={`${id}-sort`} name={`${param}sort`} defaultValue={controls.sort.value} onChange={() => visit()} className={INPUT}>
                            {controls.sort.options.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
            </div>
        </form>
    );
}

export function ListingPages({
    param,
    controls,
    pages,
    label,
    anchor,
}: {
    param: string;
    controls: ListingControlsData;
    pages: ListingPagesData;
    label: string | null;
    /** The list's own id, to go back to its start on another page. */
    anchor: string | undefined;
}) {
    const { url } = usePage();

    if (!pages) {
        return null;
    }

    const pageUrl = (page: number) => addressWith(url, param, { ...chosenNow(url, param, controls), page: page === 1 ? '' : String(page) });
    const toStart = () => document.getElementById(anchor ?? '')?.scrollIntoView({ block: 'start' });

    return (
        <nav
            aria-label={label ? `${label}, pages` : 'Pages'}
            className="border-site-border mt-10 flex items-center justify-between gap-4 border-t pt-6 text-sm"
        >
            {pages.current > 1 ? (
                <Link
                    href={pageUrl(pages.current - 1)}
                    preserveScroll
                    onSuccess={toStart}
                    className={cn('hover:text-site-primary rounded-md font-semibold', FOCUS_RING)}
                >
                    ← Previous
                </Link>
            ) : (
                <span />
            )}
            <span className="text-site-text-muted">
                Page {pages.current} of {pages.last}
            </span>
            {pages.current < pages.last ? (
                <Link
                    href={pageUrl(pages.current + 1)}
                    preserveScroll
                    onSuccess={toStart}
                    className={cn('hover:text-site-primary rounded-md font-semibold', FOCUS_RING)}
                >
                    Next →
                </Link>
            ) : (
                <span />
            )}
        </nav>
    );
}
