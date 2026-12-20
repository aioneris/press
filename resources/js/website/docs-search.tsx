import { cn } from '@/lib/utils';
import type { NavLink } from '@/types/website';
import { router } from '@inertiajs/react';
import { FileText, Search } from 'lucide-react';
import { Fragment, useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { FOCUS_RING, pathOf } from './links';

interface Hit {
    title: string;
    url: string;
    snippet: string | null;
}

type State = { query: string; hits: Hit[]; failed: boolean };

const NOTHING: State = { query: '', hits: [], failed: false };

/** The words searched for, marked wherever they appear. */
function Marked({ text, query }: { text: string; query: string }): ReactNode {
    const words = query
        .split(/[\s,]+/)
        .filter((word) => word.length >= 2)
        .map((word) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

    if (words.length === 0) return text;

    return text.split(new RegExp(`(${words.join('|')})`, 'gi')).map((part, index) =>
        index % 2 === 1 ? (
            <mark key={index} className="text-site-primary bg-transparent font-semibold">
                {part}
            </mark>
        ) : (
            <Fragment key={index}>{part}</Fragment>
        ),
    );
}

/** A shortcut as this computer writes it. Empty until the browser is known, so the server and browser agree. */
function useShortcut(): string {
    const [label, setLabel] = useState('');

    useEffect(() => setLabel(/mac|iphone|ipad/i.test(navigator.userAgent) ? '⌘K' : 'Ctrl K'), []);

    return label;
}

function SearchDialog({ sectionOf, onClose }: { sectionOf: (url: string) => string | null; onClose: () => void }) {
    const id = useId();
    const dialog = useRef<HTMLDialogElement>(null);
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<State>(NOTHING);
    const [active, setActive] = useState(0);
    const wanted = query.trim();
    const waiting = wanted.length >= 2 && found.query !== wanted;

    // The browser keeps the focus inside, closes on Escape and gives the focus back.
    useEffect(() => {
        if (!dialog.current?.open) dialog.current?.showModal();
    }, []);

    useEffect(() => {
        if (wanted.length < 2) {
            setFound(NOTHING);

            return;
        }

        const request = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`${route('website.docs-search', undefined, false)}?${new URLSearchParams({ q: wanted })}`, {
                    headers: { Accept: 'application/json' },
                    signal: request.signal,
                });

                if (!response.ok) throw new Error(String(response.status));

                setFound({ query: wanted, hits: (await response.json()).results, failed: false });
            } catch {
                if (!request.signal.aborted) setFound({ query: wanted, hits: [], failed: true });
            }

            if (!request.signal.aborted) setActive(0);
        }, 200);

        return () => {
            clearTimeout(timer);
            request.abort();
        };
    }, [wanted]);

    const open = (hit: Hit) => {
        onClose();
        router.visit(hit.url);
    };

    const keys = (event: KeyboardEvent<HTMLInputElement>) => {
        const { hits } = found;

        if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && hits.length > 0) {
            event.preventDefault();
            const next = (active + (event.key === 'ArrowDown' ? 1 : -1) + hits.length) % hits.length;
            setActive(next);
            document.getElementById(`${id}-${next}`)?.scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && !event.nativeEvent.isComposing && !waiting && hits[active]) {
            event.preventDefault();
            open(hits[active]);
        }
    };

    const message = found.failed
        ? 'The search did not work. Try again in a moment.'
        : wanted.length < 2
          ? 'Type at least two letters.'
          : found.query !== '' && found.hits.length === 0 && !waiting
            ? `Nothing found for “${found.query}”. Try fewer or different words.`
            : null;

    return (
        <dialog
            ref={dialog}
            aria-label="Search the documentation"
            onClose={onClose}
            // Only the backdrop is the dialog itself; everything in it is inside the div.
            onClick={(event) => event.target === dialog.current && dialog.current?.close()}
            className="text-site-text mx-auto mt-[12vh] mb-auto w-[calc(100%-2rem)] max-w-xl bg-transparent p-0 backdrop:bg-black/50"
        >
            <div className="border-site-border bg-site-background rounded-site overflow-hidden border shadow-2xl">
                <div className="border-site-border flex items-center gap-3 border-b px-4">
                    <Search className="text-site-text-muted size-5 shrink-0" aria-hidden="true" />
                    <input
                        type="text"
                        role="combobox"
                        autoFocus
                        autoComplete="off"
                        spellCheck={false}
                        enterKeyHint="go"
                        maxLength={100}
                        aria-label="Search the documentation"
                        aria-autocomplete="list"
                        aria-expanded={found.hits.length > 0}
                        aria-controls={`${id}-list`}
                        aria-activedescendant={found.hits.length > 0 ? `${id}-${active}` : undefined}
                        placeholder="Search the documentation"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={keys}
                        className="placeholder:text-site-text-muted min-w-0 flex-1 bg-transparent py-4 text-base outline-none"
                    />
                    <button
                        type="button"
                        onClick={() => dialog.current?.close()}
                        className={cn(
                            'border-site-border text-site-text-muted hover:text-site-text rounded border px-1.5 py-0.5 text-xs',
                            FOCUS_RING,
                        )}
                    >
                        Close
                    </button>
                </div>

                <ul
                    id={`${id}-list`}
                    role="listbox"
                    aria-label="Pages found"
                    className={cn('max-h-[55vh] overflow-y-auto', found.hits.length > 0 && 'p-2', waiting && 'opacity-60')}
                >
                    {found.hits.map((hit, index) => {
                        const section = sectionOf(hit.url);

                        return (
                            <li
                                key={hit.url}
                                id={`${id}-${index}`}
                                role="option"
                                aria-selected={index === active}
                                onMouseMove={() => setActive(index)}
                                onClick={() => open(hit)}
                                className={cn('rounded-site flex cursor-pointer gap-3 px-3 py-2.5', index === active && 'bg-site-muted')}
                            >
                                <FileText className="text-site-text-muted mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                <span className="min-w-0">
                                    <span className="block text-sm font-semibold">
                                        <Marked text={hit.title} query={found.query} />
                                        {section && <span className="text-site-text-muted font-normal"> · {section}</span>}
                                    </span>
                                    {hit.snippet && (
                                        <span className="text-site-text-muted mt-0.5 line-clamp-2 text-sm">
                                            <Marked text={hit.snippet} query={found.query} />
                                        </span>
                                    )}
                                </span>
                            </li>
                        );
                    })}
                </ul>

                <p role="status" className={message === null ? 'sr-only' : 'text-site-text-muted px-4 py-6 text-center text-sm'}>
                    {message ?? (waiting ? '' : `${found.hits.length} ${found.hits.length === 1 ? 'page' : 'pages'} found`)}
                </p>
            </div>
        </dialog>
    );
}

/** Opens the search; looks like the field it leads to. */
export function DocsSearchButton({ onOpen, className }: { onOpen: () => void; className?: string }) {
    const shortcut = useShortcut();

    return (
        <button
            type="button"
            onClick={onOpen}
            aria-haspopup="dialog"
            className={cn(
                'border-site-border bg-site-background text-site-text-muted hover:border-site-text-muted rounded-site flex items-center gap-2 border px-3 py-2 text-sm transition',
                FOCUS_RING,
                className,
            )}
        >
            <Search className="size-4 shrink-0" aria-hidden="true" />
            <span className="flex-1 text-left">Search docs</span>
            <kbd className="hidden font-sans text-xs lg:inline" aria-hidden="true">
                {shortcut}
            </kbd>
        </button>
    );
}

/** Search of the documentation alone, opened with a button, ⌘K or Ctrl K. */
export function DocsSearch({ menu, open, setOpen }: { menu: NavLink[]; open: boolean; setOpen: (open: boolean) => void }) {
    useEffect(() => {
        const listen = (event: globalThis.KeyboardEvent) => {
            if ((event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                setOpen(true);
            }
        };

        window.addEventListener('keydown', listen);

        return () => window.removeEventListener('keydown', listen);
    }, [setOpen]);

    const sectionOf = (url: string) => menu.find((item) => item.children?.some((child) => pathOf(child.url) === url))?.label ?? null;

    return open ? <SearchDialog sectionOf={sectionOf} onClose={() => setOpen(false)} /> : null;
}
