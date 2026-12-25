import { type SharedData } from '@/types';
import PublicLayout from '@/website/public-layout';
import { usePage } from '@inertiajs/react';

/**
 * Shown at "/" only when the site has no homepage: the starter page was
 * deleted or unpublished and no other page was chosen. The homepage itself
 * is always an ordinary page, edited under Publish › Pages.
 */
export default function NoHomepage() {
    const { auth, site } = usePage<SharedData>().props;

    return (
        <PublicLayout title={site.name}>
            <section className="max-w-site mx-auto px-6 py-24 text-center md:py-32">
                <h1 className="font-site-heading text-4xl font-bold tracking-tight text-balance md:text-5xl">{site.name}</h1>
                {site.description && <p className="text-site-text-muted mx-auto mt-4 max-w-xl text-lg">{site.description}</p>}

                {auth.can_access_admin && (
                    <div className="mx-auto mt-10 max-w-lg rounded-xl border border-amber-200 bg-amber-50 p-5 text-left text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
                        <p className="font-semibold">This site has no homepage yet</p>
                        <p className="mt-1">
                            Choose a published page as the homepage in{' '}
                            <a href="/admin/settings" className="font-medium underline underline-offset-2">
                                Site Settings
                            </a>
                            , or add the Starter homepage from{' '}
                            <a href="/admin/import-export" className="font-medium underline underline-offset-2">
                                Templates, import and export
                            </a>
                            . Only staff see this note.
                        </p>
                    </div>
                )}
            </section>
        </PublicLayout>
    );
}
