import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { NavLink, PublicPage, TocHeading } from '@/types/website';
import { usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, ChevronDown, Menu } from 'lucide-react';
import { useEffect, useId, useState, type ReactNode } from 'react';
import { DocsSearch, DocsSearchButton } from './docs-search';
import { FOCUS_RING, pathOf, SmartLink } from './links';
import { BlockList, PreviewContext } from './page-renderer';

/** Every page in the sidebar, in reading order, for previous and next. */
function readingOrder(menu: NavLink[]): NavLink[] {
    return menu
        .flatMap((item) => (item.children && item.children.length > 0 ? item.children : item.url ? [item] : []))
        .filter((link) => !link.new_tab);
}

function SidebarLink({ link, current, railed }: { link: NavLink; current: boolean; railed?: boolean }) {
    return (
        <SmartLink
            href={link.url}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'block py-1.5 text-[0.9rem] leading-snug transition',
                railed ? '-ml-px border-l pr-2 pl-4' : 'rounded-sm',
                current
                    ? cn('text-site-primary font-semibold', railed && 'border-site-primary')
                    : cn('text-site-text-muted hover:text-site-text', railed && 'hover:border-site-text-muted border-transparent'),
                FOCUS_RING,
            )}
        >
            {link.label}
        </SmartLink>
    );
}

function SidebarSection({ item, path, open, onToggle }: { item: NavLink; path: string; open: boolean; onToggle: () => void }) {
    const id = useId();

    return (
        <li className="mt-1.5">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={id}
                onClick={onToggle}
                className={cn(
                    'flex w-full items-center justify-between gap-2 rounded-sm py-2 text-left text-[0.72rem] font-bold tracking-[0.08em] uppercase transition',
                    open ? 'text-site-text' : 'text-site-text-muted hover:text-site-text',
                    FOCUS_RING,
                )}
            >
                {item.label}
                <ChevronDown className={cn('size-4 shrink-0 opacity-60 transition', open ? 'rotate-0' : '-rotate-90')} aria-hidden="true" />
            </button>
            <ul id={id} hidden={!open} className="border-site-border mb-2 border-l">
                {item.children?.map((child) => (
                    <li key={child.url + child.label}>
                        <SidebarLink link={child} current={pathOf(child.url) === path} railed />
                    </li>
                ))}
            </ul>
        </li>
    );
}

function Sidebar({ menu, path }: { menu: NavLink[]; path: string }) {
    const holding = menu.findIndex((item) => item.children?.some((child) => pathOf(child.url) === path));
    // One section open at a time: the one holding this page to start with.
    const [open, setOpen] = useState<number | null>(holding === -1 ? null : holding);

    useEffect(() => setOpen(holding === -1 ? null : holding), [holding]);

    return (
        <ul>
            {menu.map((item, index) =>
                item.children && item.children.length > 0 ? (
                    <SidebarSection
                        key={index}
                        item={item}
                        path={path}
                        open={open === index}
                        onToggle={() => setOpen(open === index ? null : index)}
                    />
                ) : item.url ? (
                    <li key={index}>
                        <SidebarLink link={item} current={pathOf(item.url) === path} />
                    </li>
                ) : null,
            )}
        </ul>
    );
}

/** "On this page", marking the heading being read. */
function Contents({ headings }: { headings: TocHeading[] }) {
    const [active, setActive] = useState<string | null>(headings[0]?.id ?? null);

    useEffect(() => {
        const targets = headings.map((heading) => document.getElementById(heading.id)).filter((el): el is HTMLElement => el !== null);

        if (targets.length === 0 || typeof IntersectionObserver === 'undefined') return;

        const observer = new IntersectionObserver(
            (entries) => {
                const visible = entries.filter((entry) => entry.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);

                if (visible[0]) setActive(visible[0].target.id);
            },
            { rootMargin: '-80px 0px -70% 0px' },
        );

        targets.forEach((target) => observer.observe(target));

        return () => observer.disconnect();
    }, [headings]);

    return (
        <nav aria-labelledby="docs-contents-title" className="text-[0.84rem]">
            <p id="docs-contents-title" className="text-site-text mb-3 text-[0.72rem] font-bold tracking-[0.08em] uppercase">
                On this page
            </p>
            <ul className="border-site-border border-l">
                {headings.map((heading) => (
                    <li key={heading.id}>
                        <a
                            href={`#${heading.id}`}
                            className={cn(
                                '-ml-px block border-l py-1 transition',
                                heading.level > 2 ? 'pl-6' : 'pl-3.5',
                                active === heading.id
                                    ? 'border-site-primary text-site-primary font-semibold'
                                    : 'text-site-text-muted hover:text-site-text border-transparent',
                                FOCUS_RING,
                            )}
                        >
                            {heading.text}
                        </a>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

function Pager({ previous, next }: { previous?: NavLink; next?: NavLink }) {
    if (!previous && !next) return null;

    const card = (link: NavLink, label: string, icon: ReactNode, align: 'left' | 'right') => (
        <SmartLink
            href={link.url}
            className={cn(
                'rounded-site border-site-border hover:border-site-primary group block border px-5 py-4 transition',
                align === 'right' && 'text-right sm:col-start-2',
                FOCUS_RING,
            )}
        >
            <span className={cn('text-site-text-muted flex items-center gap-1.5 text-xs font-medium', align === 'right' && 'justify-end')}>
                {align === 'left' && icon}
                {label}
                {align === 'right' && icon}
            </span>
            <span className="text-site-text group-hover:text-site-primary mt-1 block font-semibold transition">{link.label}</span>
        </SmartLink>
    );

    return (
        <nav aria-label="Documentation pages" className="border-site-border mt-14 grid gap-4 border-t pt-8 sm:grid-cols-2">
            {previous && card(previous, 'Previous', <ArrowLeft className="size-3.5" aria-hidden="true" />, 'left')}
            {next && card(next, 'Next', <ArrowRight className="size-3.5" aria-hidden="true" />, 'right')}
        </nav>
    );
}

/**
 * The Documentation page layout: the design's documentation menu beside
 * the page, the page's headings on the other side, and links to the
 * previous and next pages in the menu.
 */
export function DocsLayout({ page, menu, preview }: { page: PublicPage; menu: NavLink[]; preview: boolean }) {
    const { url, props } = usePage<SharedData>();
    const path = pathOf(page.url || url);
    const order = readingOrder(menu);
    const position = order.findIndex((link) => pathOf(link.url) === path);
    const section = menu.find((item) => item.children?.some((child) => pathOf(child.url) === path));
    const headings = page.toc ?? [];
    const [menuOpen, setMenuOpen] = useState(false);
    const [searching, setSearching] = useState(false);
    const searchable = props.features.public_search;

    return (
        <div className="site-docs flex w-full">
            {searchable && <DocsSearch menu={menu} open={searching} setOpen={setSearching} />}
            {menu.length > 0 && (
                <aside className="site-docs-sidebar border-site-border hidden w-[17.5rem] shrink-0 border-r lg:block" aria-label="Documentation">
                    <div className="sticky top-16 max-h-[calc(100vh-4rem)] overflow-y-auto px-5 pt-6 pb-10">
                        {searchable && <DocsSearchButton onOpen={() => setSearching(true)} className="mb-4 w-full" />}
                        <Sidebar menu={menu} path={path} />
                    </div>
                </aside>
            )}

            <div className="min-w-0 flex-1 px-5 pt-8 pb-14 sm:px-8 lg:px-12 lg:pt-12">
                <div className="flex gap-12">
                    <article className="site-docs-content min-w-0 flex-1 xl:max-w-[46rem]">
                        {searchable && (
                            <DocsSearchButton onOpen={() => setSearching(true)} className={cn('mb-3 w-full', menu.length > 0 && 'lg:hidden')} />
                        )}
                        {menu.length > 0 && (
                            <div className="mb-6 lg:hidden">
                                <button
                                    type="button"
                                    aria-expanded={menuOpen}
                                    aria-controls="docs-mobile-menu"
                                    onClick={() => setMenuOpen(!menuOpen)}
                                    className={cn(
                                        'rounded-site border-site-border text-site-text inline-flex items-center gap-2 border px-3 py-2 text-sm font-medium',
                                        FOCUS_RING,
                                    )}
                                >
                                    <Menu className="size-4" aria-hidden="true" />
                                    Documentation menu
                                </button>
                                <div id="docs-mobile-menu" hidden={!menuOpen} className="border-site-border mt-3 border-b pb-4">
                                    <Sidebar menu={menu} path={path} />
                                </div>
                            </div>
                        )}

                        <header className="mb-7">
                            {section && <p className="text-site-primary mb-2 text-sm font-semibold">{section.label}</p>}
                            <h1 className="font-site-heading text-[clamp(2rem,3vw,2.5rem)] leading-tight font-bold tracking-tight">{page.title}</h1>
                        </header>

                        <PreviewContext.Provider value={preview}>
                            <BlockList blocks={page.blocks} nested startsPage={false} />
                        </PreviewContext.Provider>

                        <Pager previous={position > 0 ? order[position - 1] : undefined} next={position !== -1 ? order[position + 1] : undefined} />
                    </article>

                    {headings.length > 1 && (
                        <div className="hidden w-56 shrink-0 xl:block">
                            <div className="sticky top-24 max-h-[calc(100vh-7rem)] overflow-y-auto pb-6">
                                <Contents headings={headings} />
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
