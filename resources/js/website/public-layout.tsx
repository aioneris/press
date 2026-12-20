import { MaintenanceBar } from '@/components/maintenance-bar';
import { exactTitle } from '@/lib/document-title';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { DesignPreviewBanner, SiteDesign } from '@/types/website';
import { Head, usePage } from '@inertiajs/react';
import { Eye, Palette, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Analytics, type AnalyticsConfig } from './analytics';
import { useSmoothSectionLinks } from './section-links';
import { SiteFooter } from './site-footer';
import { SiteHeader } from './site-header';

/** Used when no design was shared (pages outside the website routes, such as some error pages). */
function fallbackDesign(blog: boolean): SiteDesign {
    return {
        header: {
            layout: 'logo_left',
            sticky: true,
            menu: blog ? [{ label: 'Blog', url: '/blog', new_tab: false, children: [] }] : [],
            announcement: null,
            primary_cta: null,
            secondary_cta: null,
            show_login: true,
            show_register: false,
            show_theme_toggle: true,
            show_search: true,
            mobile_navigation: 'dropdown',
        },
        footer: {
            columns: [],
            show_logo: false,
            description: null,
            contact: {},
            social: [],
            copyright: null,
            legal: [],
            show_powered_by: true,
            source_url: null,
        },
    };
}

/** What just happened in the website's app, in view wherever the page is scrolled to. Gone on the next visit. */
function AppNotice({ notice }: { notice: { message: string } }) {
    // Every visit brings a new notice, so closing one does not hide the next.
    const [closed, setClosed] = useState<{ message: string } | null>(null);

    return (
        <div role="status" className="pointer-events-none fixed inset-x-4 bottom-4 z-50 flex justify-center">
            {closed !== notice && (
                <p className="bg-site-dark rounded-site pointer-events-auto flex items-center gap-4 px-5 py-3 text-sm font-medium text-white shadow-lg">
                    {notice.message}
                    <button type="button" onClick={() => setClosed(notice)} aria-label="Close" className="rounded p-1 hover:bg-white/15">
                        <X className="size-4" aria-hidden="true" />
                    </button>
                </p>
            )}
        </div>
    );
}

/**
 * Header, footer and frame for every public page, built from the published
 * website design (or the draft, in a design preview). Pages may hide the
 * header or footer (page settings) and previews get a banner.
 */
export default function PublicLayout({
    title,
    children,
    showHeader = true,
    showFooter = true,
    preview = false,
    fullWidthHeader = false,
    cssId,
    cssClass,
}: {
    title: string;
    children: ReactNode;
    showHeader?: boolean;
    showFooter?: boolean;
    preview?: boolean;
    /** Span the header across the whole window (the Documentation layout). */
    fullWidthHeader?: boolean;
    /** HTML id for custom CSS: the editor's own or "page-12"/"post-7". */
    cssId?: string;
    /** The editor's CSS classes for this page or post. */
    cssClass?: string | null;
}) {
    const page = usePage<
        SharedData & { design?: SiteDesign | null; designPreview?: DesignPreviewBanner | null; analytics?: AnalyticsConfig | null }
    >();
    const { features, site, design: shared, designPreview, analytics, appNotice } = page.props;
    // Which kind of view this is ("page", "post", "blog", "search"...), for custom CSS: [data-view="blog"].
    const view = page.component.replace(/^website\//, '');
    // Previews are for editors: never count them or ask about analytics there.
    const analyticsOff = preview || !!designPreview;
    const siteName = site?.name || 'Press by C';
    const design = shared ?? fallbackDesign(!!features?.blog);

    useSmoothSectionLinks();

    return (
        <>
            <Head title={exactTitle(title)} />

            <div
                id={cssId}
                data-view={view}
                className={cn('site-root bg-site-background font-site-body text-site-text flex min-h-screen flex-col antialiased', cssClass)}
            >
                <a
                    href="#main"
                    className="bg-site-dark sr-only rounded-lg px-4 py-2 text-sm text-white focus:not-sr-only focus:fixed focus:top-4 focus:left-4 focus:z-50"
                >
                    Skip to content
                </a>

                <MaintenanceBar />

                {preview && (
                    <div
                        className="flex items-center justify-center gap-2 bg-amber-400 px-4 py-2 text-center text-sm font-medium text-amber-950"
                        role="status"
                    >
                        <Eye className="size-4" aria-hidden="true" />
                        Preview: this version is not live. Search engines never see preview links.
                    </div>
                )}

                {designPreview && !designPreview.live && (
                    <div
                        data-design-preview-banner
                        className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-violet-600 px-4 py-2 text-center text-sm font-medium text-white"
                        role="status"
                    >
                        <span className="inline-flex items-center gap-2">
                            <Palette className="size-4" aria-hidden="true" />
                            You are previewing {designPreview.label}. It is not live yet.
                        </span>
                        <a href={designPreview.exit_url} className="underline underline-offset-2 hover:no-underline">
                            Exit preview
                        </a>
                    </div>
                )}

                {showHeader && <SiteHeader header={design.header} name={siteName} fullWidth={fullWidthHeader} />}

                {appNotice && appNotice.block === null && <AppNotice notice={appNotice} />}

                <main id="main" className="flex-1">
                    {children}
                </main>

                {showFooter && <SiteFooter footer={design.footer} name={siteName} privacyChoices={!analyticsOff && !!analytics?.consent_required} />}
                <Analytics config={analytics} disabled={analyticsOff} />
            </div>
        </>
    );
}
