import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';
import type { SiteFooter as SiteFooterConfig } from '@/types/website';
import { Link } from '@inertiajs/react';
import { ArrowUpRight, Mail, MapPin, Phone } from 'lucide-react';
import { PrivacyChoicesButton } from './analytics';
import { FOCUS_RING, SmartLink } from './links';
import { socialNetwork } from './social';

const LINK = cn('text-site-text-muted hover:text-site-text rounded-sm text-sm transition', FOCUS_RING);

function FooterLink({ url, label, newTab }: { url: string; label: string; newTab: boolean }) {
    return newTab ? (
        <a href={url} target="_blank" rel="noopener" className={LINK}>
            {label}
            <span className="sr-only"> (opens in a new tab)</span>
        </a>
    ) : (
        <SmartLink href={url} className={LINK}>
            {label}
        </SmartLink>
    );
}

export function SiteFooter({ footer, name, privacyChoices = false }: { footer: SiteFooterConfig; name: string; privacyChoices?: boolean }) {
    const contact = footer.contact;
    const hasContact = !!(contact.email || contact.phone || contact.address);
    const hasTop = footer.show_logo || !!footer.description || footer.columns.length > 0 || hasContact || footer.social.length > 0;

    return (
        <footer className="site-footer border-site-border border-t">
            {hasTop && (
                <div className="max-w-site mx-auto grid gap-10 px-6 py-12 md:grid-cols-12">
                    <div className="space-y-4 md:col-span-4">
                        {footer.show_logo && (
                            <Link href="/" className={cn('inline-flex items-center gap-2.5 rounded-lg', FOCUS_RING)}>
                                <AppLogoIcon className="size-8 object-contain" alt="" />
                                <span className="font-site-heading text-base font-bold tracking-tight">{name}</span>
                            </Link>
                        )}
                        {footer.description && <p className="text-site-text-muted max-w-sm text-sm">{footer.description}</p>}
                        {hasContact && (
                            <ul className="text-site-text-muted space-y-2 text-sm">
                                {contact.email && (
                                    <li className="flex items-center gap-2">
                                        <Mail className="size-4 shrink-0" aria-hidden="true" />
                                        <a href={`mailto:${contact.email}`} className={LINK}>
                                            {contact.email}
                                        </a>
                                    </li>
                                )}
                                {contact.phone && (
                                    <li className="flex items-center gap-2">
                                        <Phone className="size-4 shrink-0" aria-hidden="true" />
                                        <a href={`tel:${contact.phone.replace(/[^0-9+]/g, '')}`} className={LINK}>
                                            {contact.phone}
                                        </a>
                                    </li>
                                )}
                                {contact.address && (
                                    <li className="flex items-start gap-2">
                                        <MapPin className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                        <span className="whitespace-pre-line">{contact.address}</span>
                                    </li>
                                )}
                            </ul>
                        )}
                        {footer.social.length > 0 && (
                            <ul className="flex flex-wrap gap-1" aria-label="Social media">
                                {footer.social.map((link, index) => {
                                    const network = socialNetwork(link.network);
                                    const Icon = network.icon;

                                    return (
                                        <li key={index}>
                                            <a
                                                href={link.url}
                                                target="_blank"
                                                rel="noopener"
                                                className={cn(
                                                    'text-site-text-muted hover:bg-site-muted hover:text-site-text inline-flex size-9 items-center justify-center rounded-lg transition',
                                                    FOCUS_RING,
                                                )}
                                            >
                                                <Icon className="size-4" aria-hidden="true" />
                                                <span className="sr-only">{network.label}</span>
                                            </a>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>

                    {footer.columns.length > 0 && (
                        <div
                            className={cn(
                                'grid gap-8 sm:grid-cols-2 md:col-span-8',
                                footer.columns.length >= 3 && 'lg:grid-cols-3',
                                footer.columns.length === 4 && 'lg:grid-cols-4',
                            )}
                        >
                            {footer.columns.map((column, index) => (
                                <nav key={index} aria-label={column.heading ?? `Footer ${index + 1}`}>
                                    {column.heading && (
                                        <h2 className="font-site-heading text-site-text mb-3 text-sm font-semibold">{column.heading}</h2>
                                    )}
                                    <ul className="space-y-2">
                                        {column.items
                                            .flatMap((item) => [item, ...(item.children ?? [])])
                                            .filter((item) => item.url)
                                            .map((item, itemIndex) => (
                                                <li key={itemIndex}>
                                                    <FooterLink url={item.url} label={item.label} newTab={item.new_tab} />
                                                </li>
                                            ))}
                                    </ul>
                                </nav>
                            ))}
                        </div>
                    )}
                </div>
            )}

            <div className={cn(hasTop && 'border-site-border border-t')}>
                <div className="max-w-site text-site-text-muted mx-auto flex flex-col gap-3 px-6 py-6 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        {footer.copyright && <p>{footer.copyright}</p>}
                        {footer.legal.length > 0 && (
                            <nav aria-label="Legal">
                                <ul className="flex flex-wrap gap-x-4 gap-y-1">
                                    {footer.legal
                                        .filter((item) => item.url)
                                        .map((item, index) => (
                                            <li key={index}>
                                                <FooterLink url={item.url} label={item.label} newTab={item.new_tab} />
                                            </li>
                                        ))}
                                </ul>
                            </nav>
                        )}
                        {privacyChoices && <PrivacyChoicesButton className={LINK} />}
                    </div>
                    {(footer.show_powered_by || footer.source_url) && (
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                            {footer.show_powered_by && (
                                <p>
                                    Powered by{' '}
                                    <a
                                        href="https://pressbyc.com"
                                        target="_blank"
                                        rel="noopener"
                                        className="text-site-text decoration-site-border hover:text-site-primary inline-flex items-center gap-0.5 font-semibold underline underline-offset-4"
                                    >
                                        Press by C
                                        <ArrowUpRight className="size-3.5" aria-hidden="true" />
                                    </a>
                                </p>
                            )}
                            {footer.source_url && <FooterLink url={footer.source_url} label="Source code" newTab />}
                        </div>
                    )}
                </div>
            </div>
        </footer>
    );
}
