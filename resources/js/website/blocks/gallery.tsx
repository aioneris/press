import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { BlockHeading, BlockShell } from '../block-shell';
import { GRID_SIZES, SiteImage } from '../image';
import { FOCUS_RING } from '../links';
import type { BlockProps } from './types';

const COLUMNS = { 2: 'sm:grid-cols-2', 3: 'sm:grid-cols-2 lg:grid-cols-3', 4: 'sm:grid-cols-2 lg:grid-cols-4' };

export default function GalleryBlock({ block, nested }: BlockProps<'gallery'>) {
    const { heading, columns, lightbox, images } = block.data;
    const [open, setOpen] = useState<number | null>(null);
    const current = open === null ? null : images[open];

    const move = (step: number) => setOpen((index) => (index === null ? null : (index + step + images.length) % images.length));

    return (
        <BlockShell settings={block.settings} nested={nested}>
            {heading && <BlockHeading className="mb-8">{heading}</BlockHeading>}
            <ul className={cn('grid gap-4', COLUMNS[columns])}>
                {images.map((item, index) => (
                    <li key={index}>
                        <figure>
                            {lightbox ? (
                                <button
                                    type="button"
                                    onClick={() => setOpen(index)}
                                    className={cn('rounded-site block w-full overflow-hidden', FOCUS_RING)}
                                    aria-label={item.image.alt ? `View larger: ${item.image.alt}` : `View image ${index + 1} of ${images.length}`}
                                >
                                    <SiteImage
                                        image={item.image}
                                        sizes={GRID_SIZES}
                                        className="aspect-[4/3] w-full object-cover transition duration-300 hover:scale-105"
                                    />
                                </button>
                            ) : (
                                <SiteImage image={item.image} sizes={GRID_SIZES} className="rounded-site aspect-[4/3] w-full object-cover" />
                            )}
                            {item.caption && <figcaption className="text-site-text-muted mt-2 text-sm">{item.caption}</figcaption>}
                        </figure>
                    </li>
                ))}
            </ul>

            {lightbox && (
                <Dialog open={current !== null} onOpenChange={(value) => !value && setOpen(null)}>
                    <DialogContent
                        className="max-w-5xl border-0 bg-black p-0 text-white sm:max-w-5xl"
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowRight') move(1);
                            if (event.key === 'ArrowLeft') move(-1);
                        }}
                    >
                        <DialogTitle className="sr-only">
                            Image {(open ?? 0) + 1} of {images.length}
                        </DialogTitle>
                        <DialogDescription className="sr-only">Use the left and right arrow keys to move between images.</DialogDescription>
                        {current && (
                            <figure>
                                <img src={current.image.url} alt={current.image.alt} className="max-h-[80vh] w-full object-contain" />
                                {current.caption && <figcaption className="px-4 py-3 text-sm text-white/80">{current.caption}</figcaption>}
                            </figure>
                        )}
                        {images.length > 1 && (
                            <div className="flex justify-between px-3 pb-3">
                                <button
                                    type="button"
                                    onClick={() => move(-1)}
                                    className="rounded-full p-2 outline-none hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-white"
                                    aria-label="Previous image"
                                >
                                    <ChevronLeft className="size-6" />
                                </button>
                                <button
                                    type="button"
                                    onClick={() => move(1)}
                                    className="rounded-full p-2 outline-none hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-white"
                                    aria-label="Next image"
                                >
                                    <ChevronRight className="size-6" />
                                </button>
                            </div>
                        )}
                    </DialogContent>
                </Dialog>
            )}
        </BlockShell>
    );
}
