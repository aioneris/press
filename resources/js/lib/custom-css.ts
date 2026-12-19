import type { SharedData } from '@/types';
import { router } from '@inertiajs/react';

/** Where a visitor's data is typed or kept. */
const FIELDS = 'input, textarea, select, [contenteditable]';

/**
 * Custom CSS that fetches files can send out what a page holds: attribute
 * selectors read it, and the address of the file carries it away. Every page
 * has that CSS without the parts that fetch; this adds them back on website
 * pages that have no fields, and takes them away as soon as one appears.
 */
export function guardCustomCss(): void {
    const css = document.querySelector<HTMLStyleElement>('#site-custom-css-full');

    if (!css) {
        return;
    }

    // Sign-in, account and checkout pages come without the website's design.
    let onWebsite = false;

    const update = () => {
        const media = onWebsite && !document.querySelector(FIELDS) ? 'all' : 'not all';

        if (css.media !== media) {
            css.media = media;
        }
    };

    const isWebsite = (props: object) => Boolean((props as Partial<SharedData>).design);

    // Before a page shows it can only be switched off; after, either way.
    router.on('beforeUpdate', (event) => {
        onWebsite = onWebsite && isWebsite(event.detail.page.props);
        update();
    });

    // Back and forward come without beforeUpdate; links within a page have no state.
    window.addEventListener('popstate', (event) => {
        if (event.state) {
            onWebsite = false;
            update();
        }
    });

    router.on('navigate', (event) => {
        onWebsite = isWebsite(event.detail.page.props);
        // The first page's data, with the visitor's name and email. Inertia has read it by now.
        document.getElementById('app')?.removeAttribute('data-page');
        update();
    });

    // React adds fields before they are painted, and this runs in between.
    new MutationObserver(update).observe(document.body, { childList: true, subtree: true });
}
