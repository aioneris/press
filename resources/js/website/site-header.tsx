import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { NavLink, SiteCta, SiteHeader as SiteHeaderConfig } from '@/types/website';
import { Link, usePage } from '@inertiajs/react';
import { ArrowRight, ChevronDown, Menu, Search, X } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { FOCUS_RING, SmartLink } from './links';
import { SECTION_LINK_EVENT } from './section-links';
import { socialNetwork, socialNetworkForUrl } from './social';
import { ThemeToggle } from './theme-toggle';

function SearchButton() {
    return (
        <Link
            href={route('website.search', undefined, false)}
            className={cn(
                'text-site-text-muted hover:bg-site-muted hover:text-site-text inline-flex size-10 items-center justify-center rounded-lg transition',
                FOCUS_RING,
            )}
            aria-label="Search"
        >
            <Search className="size-5" aria-hidden="true" />
        </Link>
    );
}

/** Menu links to GitHub, X and other networks, shown as icons after the header buttons. */
function IconLinks({ items }: { items: NavLink[] }) {
    return (
        <ul className="site-header-icons ms-2 flex items-center gap-1.5 sm:ms-3">
            {items.map((item, index) => {
                const network = socialNetwork(socialNetworkForUrl(item.url) ?? 'website');
                const Icon = network.icon;

                return (
                    <li key={index}>
                        <a
                            href={item.url}
                            target="_blank"
                            rel="noopener"
                            title={item.label || network.label}
                            className={cn(
                                'bg-site-text text-site-background inline-flex size-10 items-center justify-center rounded-lg shadow-sm transition hover:opacity-85',
                                FOCUS_RING,
                            )}
                        >
                            <Icon className="size-5" aria-hidden="true" />
                            <span className="sr-only">{item.label || network.label}</span>
                        </a>
                    </li>
                );
            })}
        </ul>
    );
}

const NAV_LINK = cn('text-site-text-muted hover:text-site-text rounded-md px-3 py-2 text-sm font-medium transition', FOCUS_RING);

function MenuLink({ link, className, children }: { link: NavLink | SiteCta; className?: string; children?: ReactNode }) {
    const newTab = 'new_tab' in link && link.new_tab;

    if (newTab) {
        return (
            <a href={link.url} target="_blank" rel="noopener" className={className}>
                {children ?? link.label}
                <span className="sr-only"> (opens in a new tab)</span>
            </a>
        );
    }

    return (
        <SmartLink href={link.url} className={className}>
            {children ?? link.label}
        </SmartLink>
    );
}

/** A top-level item with children opens a small panel (click or keyboard). */
function Dropdown({ link }: { link: NavLink }) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLLIElement>(null);
    const id = useId();

    useEffect(() => {
        if (!open) return;

        const close = (event: MouseEvent | KeyboardEvent) => {
            if (event instanceof KeyboardEvent ? event.key === 'Escape' : !ref.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);
        document.addEventListener('keydown', close);

        return () => {
            document.removeEventListener('mousedown', close);
            document.removeEventListener('keydown', close);
        };
    }, [open]);

    return (
        <li ref={ref} className="relative">
            <button
                type="button"
                className={cn(NAV_LINK, 'inline-flex items-center gap-1')}
                aria-expanded={open}
                aria-controls={id}
                onClick={() => setOpen(!open)}
            >
                {link.label}
                <ChevronDown className={cn('size-4 transition', open && 'rotate-180')} aria-hidden="true" />
            </button>
            <ul
                id={id}
                hidden={!open}
                className="border-site-border bg-site-background absolute top-full left-0 z-50 mt-2 min-w-56 rounded-xl border p-1.5 shadow-xl shadow-slate-900/10"
            >
                {link.url && (
                    <li>
                        <MenuLink link={link} className={cn('hover:bg-site-muted block rounded-lg px-3 py-2 text-sm font-medium', FOCUS_RING)} />
                    </li>
                )}
                {link.children?.map((child, index) => (
                    <li key={index}>
                        <MenuLink
                            link={child}
                            className={cn(
                                'text-site-text-muted hover:bg-site-muted hover:text-site-text block rounded-lg px-3 py-2 text-sm',
                                FOCUS_RING,
                            )}
                        />
                    </li>
                ))}
            </ul>
        </li>
    );
}

function DesktopNav({ items, className, label = 'Main' }: { items: NavLink[]; className?: string; label?: string }) {
    if (items.length === 0) return null;

    return (
        <nav aria-label={label} className={className}>
            <ul className="flex items-center gap-1">
                {items.map((item, index) =>
                    item.children && item.children.length > 0 ? (
                        <Dropdown key={index} link={item} />
                    ) : (
                        <li key={index}>
                            <MenuLink link={item} className={NAV_LINK} />
                        </li>
                    ),
                )}
            </ul>
        </nav>
    );
}

function Cta({ cta, primary }: { cta: SiteCta; primary?: boolean }) {
    return (
        <MenuLink
            link={cta}
            className={cn(
                'rounded-site-button inline-flex min-h-10 items-center justify-center gap-1.5 px-4 text-sm font-semibold whitespace-nowrap transition',
                primary
                    ? 'bg-site-primary text-site-primary-contrast shadow-sm hover:opacity-90'
                    : 'border-site-border text-site-text hover:bg-site-muted border',
                FOCUS_RING,
            )}
        >
            {cta.label}
            {primary && <ArrowRight className="size-4" aria-hidden="true" />}
        </MenuLink>
    );
}

function Brand({ name }: { name: string }) {
    return (
        <Link href="/" className={cn('flex shrink-0 items-center gap-2.5 rounded-lg', FOCUS_RING)}>
            <AppLogoIcon className="size-8 object-contain" alt="" />
            <span className="font-site-heading text-site-text text-base font-bold tracking-tight">{name}</span>
        </Link>
    );
}

/** Account links (log in / sign up, or the member area and admin). */
function useAccountLinks(header: SiteHeaderConfig): SiteCta[] {
    const { auth, unreadMessages = 0 } = usePage<SharedData>().props;
    const links: SiteCta[] = [];

    if (auth?.can_access_admin) {
        links.push({ label: 'Admin', url: '/admin' });
    }

    if (auth?.user) {
        if (header.show_login)
            links.push({ label: unreadMessages > 0 ? `Dashboard (${unreadMessages} new)` : 'Dashboard', url: route('dashboard', undefined, false) });
    } else if (header.show_login) {
        links.push({ label: 'Log in', url: route('login', undefined, false) });
    }

    return links;
}

/**
 * The site header. fullWidth spans the whole window instead of the page
 * column, for layouts that start at the window's edge (Documentation).
 */
export function SiteHeader({ header, name, fullWidth = false }: { header: SiteHeaderConfig; name: string; fullWidth?: boolean }) {
    const container = fullWidth ? 'mx-auto max-w-none px-5' : 'max-w-site mx-auto px-6';
    const { auth } = usePage<SharedData>().props;
    const [mobileOpen, setMobileOpen] = useState(false);
    const account = useAccountLinks(header);
    const register = header.show_register && !auth?.user ? { label: 'Sign up', url: route('register', undefined, false) } : null;
    const primary = header.primary_cta ?? register;
    // Top-level links to GitHub, X and the like show as icons after the buttons.
    const isIcon = (item: NavLink) => !!item.url && !item.children?.length && socialNetworkForUrl(item.url) !== null;
    const icons = header.layout === 'minimal' ? [] : header.menu.filter(isIcon);
    const textMenu = header.menu.filter((item) => !isIcon(item));
    const menu = header.layout === 'minimal' ? [] : textMenu;
    const half = Math.ceil(menu.length / 2);
    const hasMobileMenu = textMenu.length > 0 || account.length > 0 || !!header.secondary_cta || (!!register && !!header.primary_cta);

    const menuButton = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        document.body.style.overflow = mobileOpen && header.mobile_navigation === 'fullscreen' ? 'hidden' : '';
        return () => {
            document.body.style.overflow = '';
        };
    }, [mobileOpen, header.mobile_navigation]);

    // Following a link to a section of this page closes the mobile menu, so the section is in view.
    useEffect(() => {
        const close = () => setMobileOpen(false);

        window.addEventListener(SECTION_LINK_EVENT, close);
        return () => window.removeEventListener(SECTION_LINK_EVENT, close);
    }, []);

    // Escape closes the mobile menu and puts focus back on its button, so
    // keyboard users are never left inside a menu they cannot see out of.
    useEffect(() => {
        if (!mobileOpen) {
            return;
        }

        const close = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setMobileOpen(false);
                menuButton.current?.focus();
            }
        };

        document.addEventListener('keydown', close);
        return () => document.removeEventListener('keydown', close);
    }, [mobileOpen]);

    const actions = (
        <div className="flex items-center gap-1.5">
            {header.show_search && <SearchButton />}
            {header.show_theme_toggle && <ThemeToggle />}
            <div className="hidden items-center gap-1 lg:flex">
                {account.map((link) => (
                    <MenuLink key={link.url} link={link} className={NAV_LINK} />
                ))}
                {register && header.primary_cta && <MenuLink link={register} className={NAV_LINK} />}
                {header.secondary_cta && <Cta cta={header.secondary_cta} />}
            </div>
            {primary && (
                <div className="hidden sm:block">
                    <Cta cta={primary} primary />
                </div>
            )}
            {icons.length > 0 && <IconLinks items={icons} />}
            {hasMobileMenu && (
                <button
                    ref={menuButton}
                    type="button"
                    className={cn(
                        'text-site-text hover:bg-site-muted inline-flex size-10 items-center justify-center rounded-lg lg:hidden',
                        FOCUS_RING,
                    )}
                    aria-expanded={mobileOpen}
                    aria-controls="site-mobile-menu"
                    onClick={() => setMobileOpen(!mobileOpen)}
                >
                    {mobileOpen ? <X className="size-5" aria-hidden="true" /> : <Menu className="size-5" aria-hidden="true" />}
                    <span className="sr-only">{mobileOpen ? 'Close menu' : 'Open menu'}</span>
                </button>
            )}
        </div>
    );

    return (
        <header className={cn('site-header border-site-border bg-site-background/90 z-40 border-b backdrop-blur', header.sticky && 'sticky top-0')}>
            {header.announcement && (
                <div className="bg-site-primary text-site-primary-contrast px-6 py-2 text-center text-sm font-medium">
                    {header.announcement.text}
                    {header.announcement.link && (
                        <>
                            {' '}
                            <MenuLink
                                link={header.announcement.link}
                                className="underline decoration-current/40 underline-offset-4 hover:decoration-current"
                            >
                                {header.announcement.link.label} <span aria-hidden="true">→</span>
                            </MenuLink>
                        </>
                    )}
                </div>
            )}

            {header.layout === 'centered' ? (
                <div className={container}>
                    <div className="grid h-16 grid-cols-[1fr_auto_1fr] items-center gap-4">
                        <div />
                        <Brand name={name} />
                        <div className="flex justify-end">{actions}</div>
                    </div>
                    <DesktopNav items={menu} className="hidden justify-center pb-3 lg:flex" />
                </div>
            ) : header.layout === 'split' ? (
                <div className={cn(container, 'grid h-16 grid-cols-[1fr_auto_1fr] items-center gap-4')}>
                    <DesktopNav items={menu.slice(0, half)} className="hidden lg:flex" />
                    <div className="lg:hidden" />
                    <Brand name={name} />
                    <div className="flex items-center justify-end gap-2">
                        <DesktopNav items={menu.slice(half)} label="More" className="hidden lg:flex" />
                        {actions}
                    </div>
                </div>
            ) : (
                <div className={cn(container, 'flex h-16 items-center justify-between gap-6')}>
                    <Brand name={name} />
                    <div className="flex items-center gap-3">
                        <DesktopNav items={menu} className="hidden lg:flex" />
                        {actions}
                    </div>
                </div>
            )}

            {mobileOpen && (
                <div
                    id="site-mobile-menu"
                    className={cn(
                        'bg-site-background lg:hidden',
                        header.mobile_navigation === 'fullscreen'
                            ? 'fixed inset-x-0 top-16 bottom-0 z-50 overflow-y-auto'
                            : 'border-site-border border-t',
                    )}
                >
                    <nav aria-label="Mobile" className={cn(container, 'py-4')}>
                        <ul className="flex flex-col">
                            {textMenu.map((item, index) => (
                                <li key={index} className="border-site-border border-b last:border-0">
                                    {item.url ? (
                                        <MenuLink link={item} className={cn('block py-3 font-medium', FOCUS_RING)} />
                                    ) : (
                                        <span className="block py-3 font-medium">{item.label}</span>
                                    )}
                                    {item.children && item.children.length > 0 && (
                                        <ul className="mb-3 ml-3 flex flex-col">
                                            {item.children.map((child, childIndex) => (
                                                <li key={childIndex}>
                                                    <MenuLink link={child} className={cn('text-site-text-muted block py-2 text-sm', FOCUS_RING)} />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </li>
                            ))}
                        </ul>
                        <div className="mt-4 flex flex-wrap items-center gap-2">
                            {account.map((link) => (
                                <MenuLink key={link.url} link={link} className={NAV_LINK} />
                            ))}
                            {register && header.primary_cta && <MenuLink link={register} className={NAV_LINK} />}
                            {header.secondary_cta && <Cta cta={header.secondary_cta} />}
                            {primary && (
                                <span className="sm:hidden">
                                    <Cta cta={primary} primary />
                                </span>
                            )}
                        </div>
                    </nav>
                </div>
            )}
        </header>
    );
}
