import { useEffect } from 'react';

/** Sent after a link to a section of this page was followed, so menus can close. */
export const SECTION_LINK_EVENT = 'site:section-link';

function prefersReducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * The element a link points at, when the link is to a section of the page
 * already open ("#about", "/#about" on the homepage, "/services#prices" on
 * /services). Null for anything else, which is left to the browser or Inertia.
 */
function sectionTarget(link: HTMLAnchorElement): HTMLElement | null {
    if (link.target && link.target !== '_self') {
        return null;
    }

    const href = link.getAttribute('href') ?? '';

    if (!href.includes('#') || link.hasAttribute('download')) {
        return null;
    }

    const url = new URL(link.href, window.location.href);
    const trim = (path: string) => path.replace(/\/+$/, '') || '/';

    if (url.origin !== window.location.origin || trim(url.pathname) !== trim(window.location.pathname) || url.hash.length < 2) {
        return null;
    }

    // "?city=lagos#homes" asks for other content, not only another place on this page.
    if (url.search !== '' && url.search !== window.location.search) {
        return null;
    }

    return document.getElementById(decodeURIComponent(url.hash.slice(1)));
}

/** Glide to a section, put it in the address bar and give it keyboard focus. */
export function scrollToSection(target: HTMLElement, hash: string): void {
    target.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' });

    // Keep Inertia's own history state: only the address's #part changes.
    window.history.replaceState(window.history.state, '', hash);

    // Screen reader and keyboard users continue from the section, not the link.
    if (!target.hasAttribute('tabindex')) {
        target.setAttribute('tabindex', '-1');
    }
    target.focus({ preventScroll: true });

    window.dispatchEvent(new Event(SECTION_LINK_EVENT));
}

/**
 * Links to a section of the current page scroll smoothly instead of jumping.
 * Covers every link on the website (menus, buttons, footer, text), and runs
 * before Inertia's links so a same-page link never reloads the page. Page
 * changes still start at the top straight away: only these links glide.
 */
export function useSmoothSectionLinks(): void {
    useEffect(() => {
        const onClick = (event: MouseEvent) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }

            const link = (event.target as Element | null)?.closest?.('a[href]');

            if (!(link instanceof HTMLAnchorElement)) {
                return;
            }

            const target = sectionTarget(link);

            if (target) {
                event.preventDefault();
                scrollToSection(target, new URL(link.href, window.location.href).hash);
            }
        };

        // Capture phase: ahead of Inertia's <Link>, which would otherwise make a visit.
        document.addEventListener('click', onClick, true);

        return () => document.removeEventListener('click', onClick, true);
    }, []);
}
