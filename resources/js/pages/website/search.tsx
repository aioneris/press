import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { SearchPage } from '@/types/website';
import { FOCUS_RING } from '@/website/links';
import PublicLayout from '@/website/public-layout';
import { Link, router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import type { FormEvent } from 'react';

export default function WebsiteSearch({ query, results, document_title }: { query: string; results: SearchPage; document_title: string }) {
    const { site } = usePage<SharedData>().props;
    const date = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: site?.timezone || 'UTC' });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const q = String(new FormData(event.currentTarget).get('q') ?? '').trim();
        router.get(route('website.search', undefined, false), q === '' ? {} : { q });
    };

    return (
        <PublicLayout title={document_title}>
            <div className="max-w-site-content py-site-section mx-auto px-6">
                <h1 className="font-site-heading text-4xl font-bold tracking-tight md:text-5xl">Search</h1>

                <form action={route('website.search', undefined, false)} method="get" role="search" onSubmit={submit} className="mt-8 flex gap-2">
                    <label htmlFor="site-search" className="sr-only">
                        Search the website
                    </label>
                    <input
                        id="site-search"
                        name="q"
                        type="search"
                        defaultValue={query}
                        maxLength={100}
                        placeholder="Search pages and posts"
                        autoFocus={query === ''}
                        className={cn(
                            'border-site-field bg-site-background text-site-text placeholder:text-site-text-muted min-w-0 flex-1 rounded-lg border px-4 py-3 text-base',
                            FOCUS_RING,
                        )}
                    />
                    <button
                        type="submit"
                        className={cn(
                            'bg-site-primary text-site-primary-contrast inline-flex items-center gap-2 rounded-[var(--site-button-radius)] px-5 py-3 text-sm font-semibold shadow-sm hover:opacity-90',
                            FOCUS_RING,
                        )}
                    >
                        <Search className="size-4" aria-hidden="true" />
                        Search
                    </button>
                </form>

                {query !== '' && (
                    <p className="text-site-text-muted mt-6 text-sm" aria-live="polite">
                        {results.total === 0
                            ? `No results for “${query}”. Try fewer or different words.`
                            : `${results.total} ${results.total === 1 ? 'result' : 'results'} for “${query}”`}
                    </p>
                )}

                {results.data.length > 0 && (
                    <ol className="divide-site-border mt-6 divide-y">
                        {results.data.map((hit) => (
                            <li key={hit.id} className="py-6">
                                <p className="text-site-primary mb-1 text-xs font-semibold tracking-wide uppercase">
                                    {hit.type}
                                    {hit.published_at && <span className="text-site-text-muted"> · {date.format(new Date(hit.published_at))}</span>}
                                </p>
                                <h2 className="font-site-heading text-xl font-semibold">
                                    <Link href={hit.url} className={cn('hover:text-site-primary rounded-sm', FOCUS_RING)}>
                                        {hit.title}
                                    </Link>
                                </h2>
                                {hit.snippet && <p className="text-site-text-muted mt-2">{hit.snippet}</p>}
                            </li>
                        ))}
                    </ol>
                )}

                {results.last_page > 1 && (
                    <nav aria-label="Pagination" className="border-site-border mt-10 flex items-center justify-between border-t pt-6 text-sm">
                        {results.prev_url ? (
                            <Link href={results.prev_url} className={cn('hover:text-site-primary rounded-md font-semibold', FOCUS_RING)}>
                                ← Previous
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span className="text-site-text-muted">
                            Page {results.current_page} of {results.last_page}
                        </span>
                        {results.next_url ? (
                            <Link href={results.next_url} className={cn('hover:text-site-primary rounded-md font-semibold', FOCUS_RING)}>
                                Next →
                            </Link>
                        ) : (
                            <span />
                        )}
                    </nav>
                )}
            </div>
        </PublicLayout>
    );
}
