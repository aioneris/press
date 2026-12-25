import { cn } from '@/lib/utils';
import { useState } from 'react';
import { BlockShell } from '../block-shell';
import { GRID_SIZES, SiteImage } from '../image';
import { FOCUS_RING, SmartLink } from '../links';
import { BlockIntro, GRID_COLUMNS, itemHeadingTag } from './intro';
import type { BlockProps } from './types';

export default function PortfolioBlock({ block, nested }: BlockProps<'portfolio'>) {
    const { heading, intro, columns, filters, projects } = block.data;
    const Title = itemHeadingTag(heading);
    const categories = [...new Set(projects.map((project) => project.category).filter((category): category is string => !!category))];
    const [active, setActive] = useState<string | null>(null);
    const shown = active ? projects.filter((project) => project.category === active) : projects;
    const centered = block.settings.alignment === 'center';

    const chip = (label: string, value: string | null) => (
        <button
            key={label}
            type="button"
            aria-pressed={active === value}
            onClick={() => setActive(value)}
            className={cn(
                'rounded-site-button min-h-10 border px-4 text-sm font-medium transition',
                active === value ? 'bg-site-primary text-site-primary-contrast border-transparent' : 'border-site-border hover:bg-site-muted',
                FOCUS_RING,
            )}
        >
            {label}
        </button>
    );

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} centered={centered} />
            {filters && categories.length > 1 && (
                <div role="group" aria-label="Filter projects" className={cn('mb-8 flex flex-wrap gap-2', centered && 'justify-center')}>
                    {chip('All', null)}
                    {categories.map((category) => chip(category, category))}
                </div>
            )}
            <ul className={cn('grid gap-8', GRID_COLUMNS[columns])} aria-live="polite">
                {shown.map((project, index) => (
                    <li key={`${project.title}-${index}`} className="group relative flex flex-col text-left">
                        <div className="rounded-site overflow-hidden">
                            <SiteImage
                                image={{ ...project.image, alt: '' }}
                                sizes={GRID_SIZES}
                                className="aspect-[4/3] w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                            />
                        </div>
                        {project.category && (
                            <p className="text-site-primary mt-4 text-xs font-semibold tracking-wide uppercase">{project.category}</p>
                        )}
                        <Title className={cn('font-site-heading text-lg font-semibold', !project.category && 'mt-4')}>
                            {project.url ? (
                                <SmartLink
                                    href={project.url}
                                    className={cn('rounded-sm group-hover:underline after:absolute after:inset-0', FOCUS_RING)}
                                >
                                    {project.title}
                                </SmartLink>
                            ) : (
                                project.title
                            )}
                        </Title>
                        {project.description && <p className="text-site-text-muted mt-2 leading-relaxed">{project.description}</p>}
                    </li>
                ))}
            </ul>
        </BlockShell>
    );
}
