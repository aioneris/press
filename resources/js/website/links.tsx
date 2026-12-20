import { cn } from '@/lib/utils';
import type { PublicButton } from '@/types/website';
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

export const FOCUS_RING =
    'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-site-primary focus-visible:ring-offset-2 focus-visible:ring-offset-site-background';

/** The path of a menu link or page address, without origin, query or fragment. */
export function pathOf(url: string): string {
    const path = url.replace(/^[a-z]+:\/\/[^/]+/i, '').split(/[?#]/)[0];

    return path === '' ? '/' : path.replace(/(.)\/$/, '$1');
}

/**
 * Site-relative links navigate with Inertia; the admin, files, anchors,
 * e-mail, phone and external links are plain links (external ones without a
 * referrer leak).
 * URLs were validated on the server (App\Support\SafeUrl).
 */
/** Addresses on this site that are not website pages: the admin and files. */
const NOT_PAGES = /^\/(admin|storage|media|website-exports)(\/|$|\?|#)|^\/(feed\.xml|sitemap\.xml|robots\.txt)$/;

export function SmartLink({ href, className, children }: { href: string; className?: string; children: ReactNode }) {
    if (href.startsWith('/') && !href.startsWith('//') && !NOT_PAGES.test(href)) {
        return (
            <Link href={href} className={className}>
                {children}
            </Link>
        );
    }

    const external = /^https?:\/\//i.test(href);

    return (
        <a href={href} className={className} rel={external ? 'noopener' : undefined}>
            {children}
        </a>
    );
}

const BUTTON_STYLES: Record<PublicButton['style'], string> = {
    primary: 'bg-site-primary text-site-primary-contrast shadow-sm hover:opacity-90',
    secondary: 'bg-site-secondary text-site-secondary-contrast shadow-sm hover:opacity-90',
    outline: 'border border-current/30 text-site-text hover:bg-site-muted',
};

export function Buttons({ buttons, className }: { buttons: PublicButton[]; className?: string }) {
    if (buttons.length === 0) {
        return null;
    }

    return (
        <div className={cn('flex flex-wrap gap-3', className)}>
            {buttons.map((button, index) => (
                <SmartLink
                    key={index}
                    href={button.url}
                    className={cn(
                        'rounded-site-button inline-flex min-h-11 items-center justify-center px-5 py-2.5 text-sm font-semibold transition',
                        BUTTON_STYLES[button.style],
                        FOCUS_RING,
                    )}
                >
                    {button.label}
                </SmartLink>
            ))}
        </div>
    );
}
