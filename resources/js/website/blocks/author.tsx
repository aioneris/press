import { BlockShell } from '../block-shell';
import { SiteImage } from '../image';
import { ArrowLink } from './intro';
import type { BlockProps } from './types';

export default function AuthorBlock({ block, nested }: BlockProps<'author'>) {
    const { heading, name, role, bio, image, link } = block.data;

    return (
        <BlockShell settings={block.settings} nested={nested} defaultWidth="narrow">
            <div className="site-card flex flex-col gap-6 text-left sm:flex-row sm:items-start">
                {image ? (
                    <SiteImage image={{ ...image, alt: '' }} sizes="96px" className="size-24 shrink-0 rounded-full object-cover" />
                ) : (
                    <span
                        className="bg-site-primary/10 text-site-primary font-site-heading flex size-24 shrink-0 items-center justify-center rounded-full text-3xl font-semibold"
                        aria-hidden="true"
                    >
                        {name.charAt(0)}
                    </span>
                )}
                <div>
                    {heading && <p className="text-site-text-muted text-sm font-semibold tracking-wide uppercase">{heading}</p>}
                    <h2 className="font-site-heading mt-1 text-xl font-semibold">{name}</h2>
                    {role && <p className="text-site-primary text-sm font-medium">{role}</p>}
                    {bio && <p className="text-site-text-muted mt-3 leading-relaxed whitespace-pre-line">{bio}</p>}
                    {link && (
                        <ArrowLink href={link.url} className="mt-4">
                            {link.label}
                        </ArrowLink>
                    )}
                </div>
            </div>
        </BlockShell>
    );
}
