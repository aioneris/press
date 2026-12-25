import { cn } from '@/lib/utils';
import { BlockShell } from '../block-shell';
import { SiteImage } from '../image';
import { FOCUS_RING } from '../links';
import type { BlockProps } from './types';

export default function LogosBlock({ block, nested }: BlockProps<'logos'>) {
    const { variant, heading, grayscale, logos } = block.data;

    return (
        <BlockShell settings={block.settings} nested={nested}>
            {heading && <h2 className="text-site-text-muted mb-8 text-center text-sm font-semibold tracking-wide uppercase">{heading}</h2>}
            <ul
                className={cn(
                    'items-center',
                    variant === 'row' ? 'flex flex-wrap justify-center gap-x-12 gap-y-8' : 'grid grid-cols-2 gap-8 sm:grid-cols-3 lg:grid-cols-6',
                )}
            >
                {logos.map((logo, index) => {
                    const image = (
                        <SiteImage
                            image={{ ...logo.image, alt: logo.url ? '' : logo.name }}
                            sizes="10rem"
                            className={cn(
                                'mx-auto h-10 w-auto max-w-40 object-contain md:h-12',
                                grayscale && 'opacity-70 grayscale transition hover:opacity-100 hover:grayscale-0',
                            )}
                        />
                    );

                    return (
                        <li key={index}>
                            {logo.url ? (
                                <a href={logo.url} rel="noopener" className={cn('block rounded-sm', FOCUS_RING)}>
                                    {image}
                                    <span className="sr-only">{logo.name}</span>
                                </a>
                            ) : (
                                image
                            )}
                        </li>
                    );
                })}
            </ul>
        </BlockShell>
    );
}
