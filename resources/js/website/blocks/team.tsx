import { cn } from '@/lib/utils';
import { BlockShell } from '../block-shell';
import { SiteImage } from '../image';
import { BlockIntro, GRID_COLUMNS, itemHeadingTag } from './intro';
import { SocialIcons } from './social-icons';
import type { BlockProps } from './types';

export default function TeamBlock({ block, nested }: BlockProps<'team'>) {
    const { heading, intro, columns, members } = block.data;
    const Title = itemHeadingTag(heading);
    const centered = block.settings.alignment === 'center';

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} centered={centered} />
            <ul className={cn('grid gap-x-8 gap-y-12', GRID_COLUMNS[columns])}>
                {members.map((member, index) => (
                    <li key={index} className={cn('flex flex-col', centered && 'items-center')}>
                        {member.image ? (
                            <SiteImage
                                image={{ ...member.image, alt: '' }}
                                sizes="18rem"
                                className="rounded-site aspect-square w-full max-w-72 object-cover"
                            />
                        ) : (
                            <span
                                className="rounded-site bg-site-primary/10 text-site-primary font-site-heading flex aspect-square w-full max-w-72 items-center justify-center text-5xl font-semibold"
                                aria-hidden="true"
                            >
                                {member.name.charAt(0)}
                            </span>
                        )}
                        <Title className="font-site-heading mt-5 text-lg font-semibold">{member.name}</Title>
                        {member.role && <p className="text-site-primary text-sm font-medium">{member.role}</p>}
                        {member.bio && <p className="text-site-text-muted mt-3 leading-relaxed">{member.bio}</p>}
                        {member.links.length > 0 && (
                            <SocialIcons
                                links={member.links}
                                label={`${member.name} online`}
                                size="sm"
                                className={cn('mt-3 -ml-2', centered && 'ml-0 justify-center')}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </BlockShell>
    );
}
