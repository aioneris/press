import type { PublicImage } from '@/types/website';

/** How wide a picture in a grid of cards is shown: one, two, then three or more across. */
export const GRID_SIZES = '(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw';

/** A card picture beside its text in a list (sm:w-64), or full width on a phone. */
export const LIST_SIZES = '(min-width: 640px) 16rem, 100vw';

export function SiteImage({
    image,
    className,
    sizes,
    priority = false,
}: {
    image: PublicImage;
    className?: string;
    sizes?: string;
    priority?: boolean;
}) {
    return (
        <img
            src={image.url}
            srcSet={image.srcset ?? undefined}
            alt={image.alt}
            width={image.width ?? undefined}
            height={image.height ?? undefined}
            sizes={sizes}
            loading={priority ? 'eager' : 'lazy'}
            fetchPriority={priority ? 'high' : undefined}
            decoding="async"
            className={className}
        />
    );
}
