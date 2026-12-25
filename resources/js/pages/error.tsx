import type { PublicImage } from '@/types/website';
import { SiteImage } from '@/website/image';
import { SmartLink } from '@/website/links';
import PublicLayout from '@/website/public-layout';

type ErrorStyle = 'centered' | 'split' | 'cover';

type ErrorContent = {
    heading: string;
    message: string;
    button_label: string | null;
    button_url: string | null;
    /** A picture from the media library, chosen under Publish › Error pages. */
    image?: PublicImage | null;
    /** How the words and the picture are laid out. */
    style?: ErrorStyle;
};

/** Used only if the server sends no text. The real words are edited under Publish › Error pages. */
const FALLBACK: ErrorContent = {
    heading: 'Something went wrong',
    message: 'An unexpected error occurred on our side. Please try again shortly.',
    button_label: 'Back to the homepage',
    button_url: '/',
};

function Words({ status, page, align, onPicture = false }: { status: number; page: ErrorContent; align: 'center' | 'start'; onPicture?: boolean }) {
    const centered = align === 'center';

    return (
        <div
            className={`flex max-w-full min-w-0 flex-col [overflow-wrap:anywhere] ${centered ? 'items-center text-center' : 'items-start text-start'}`}
        >
            <p className={`text-sm font-semibold ${onPicture ? 'text-white/80' : 'text-site-primary'}`}>{status}</p>
            <h1 className="font-site-heading mt-2 text-[clamp(1.5rem,4dvh,2.25rem)] leading-tight font-bold tracking-tight">{page.heading}</h1>
            <p className={`mt-2 text-base whitespace-pre-line sm:text-lg ${onPicture ? 'text-white/85' : 'text-site-text-muted'}`}>{page.message}</p>
            {page.button_label && page.button_url && (
                <SmartLink
                    href={page.button_url}
                    className="rounded-site bg-site-primary text-site-primary-contrast mt-[clamp(0.75rem,3dvh,2rem)] inline-flex min-h-11 max-w-full items-center px-5 py-2 text-center text-sm font-semibold hover:opacity-90"
                >
                    {page.button_label}
                </SmartLink>
            )}
        </div>
    );
}

/** Branded error page. Never shows exception details. */
export default function ErrorPage({ status, content, document_title }: { status: number; content?: ErrorContent; document_title?: string }) {
    const page = content ?? FALLBACK;
    const image = page.image ?? null;
    const style: ErrorStyle = image ? (page.style ?? 'centered') : 'centered';

    return (
        <PublicLayout title={document_title ?? page.heading} cssClass="min-h-dvh [&>main]:flex [&>main]:flex-col">
            {style === 'cover' && image ? (
                // The picture fills the page; the words sit on a dark wash so they can be read.
                <div className="relative isolate flex flex-1 items-center justify-center px-5 py-4 text-white">
                    <SiteImage image={image} sizes="100vw" priority className="absolute inset-0 -z-20 size-full object-cover" />
                    <div className="absolute inset-0 -z-10 bg-black/55" aria-hidden="true" />
                    <div className="max-w-xl">
                        <Words status={status} page={page} align="center" onPicture />
                    </div>
                </div>
            ) : style === 'split' && image ? (
                <div className="mx-auto grid w-full max-w-6xl flex-1 grid-rows-[1fr_auto] items-center gap-4 px-5 py-4 sm:grid-cols-2 sm:grid-rows-1 sm:gap-8">
                    <div className="relative h-full max-h-[35dvh] min-h-20 sm:max-h-[min(60dvh,26rem)]">
                        <SiteImage
                            image={image}
                            sizes="(min-width: 640px) 50vw, 100vw"
                            priority
                            className="rounded-site absolute inset-0 size-full object-cover"
                        />
                    </div>
                    <Words status={status} page={page} align="start" />
                </div>
            ) : (
                <div className="mx-auto flex w-full max-w-xl flex-1 flex-col items-center justify-center gap-4 px-5 py-4 text-center">
                    {image && (
                        <div className="relative max-h-[min(32dvh,16rem)] min-h-16 w-full max-w-xs flex-1">
                            <SiteImage
                                image={image}
                                sizes="(min-width: 640px) 20rem, 80vw"
                                priority
                                className="absolute inset-0 size-full object-contain"
                            />
                        </div>
                    )}
                    <Words status={status} page={page} align="center" />
                </div>
            )}
        </PublicLayout>
    );
}
