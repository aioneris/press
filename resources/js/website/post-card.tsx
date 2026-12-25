import { cn } from '@/lib/utils';
import type { PostSummary } from '@/types/website';
import { Link } from '@inertiajs/react';
import { GRID_SIZES, LIST_SIZES, SiteImage } from './image';
import { FOCUS_RING } from './links';

export function formatDate(iso: string | null, timeZone = 'UTC'): string {
    if (!iso) {
        return '';
    }

    try {
        return new Intl.DateTimeFormat('en', { dateStyle: 'long', timeZone }).format(new Date(iso));
    } catch {
        return new Intl.DateTimeFormat('en', { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(iso));
    }
}

export function PostMeta({ post, timeZone, className }: { post: PostSummary; timeZone?: string; className?: string }) {
    return (
        <p className={cn('text-site-text-muted flex flex-wrap items-center gap-x-2 text-sm', className)}>
            {post.published_at && <time dateTime={post.published_at}>{formatDate(post.published_at, timeZone)}</time>}
            {post.author && (
                <>
                    <span aria-hidden="true">·</span>
                    <span>{post.author.name}</span>
                </>
            )}
            <span aria-hidden="true">·</span>
            <span>{post.reading_time_minutes} min read</span>
        </p>
    );
}

export default function PostCard({ post, layout = 'grid', timeZone }: { post: PostSummary; layout?: 'grid' | 'list'; timeZone?: string }) {
    return (
        <article className={cn('group relative flex gap-5', layout === 'grid' ? 'flex-col' : 'flex-col sm:flex-row sm:items-start')}>
            {post.featured_image && (
                <SiteImage
                    image={{ ...post.featured_image, alt: '' }}
                    sizes={layout === 'grid' ? GRID_SIZES : LIST_SIZES}
                    className={cn('rounded-site aspect-[16/10] object-cover', layout === 'grid' ? 'w-full' : 'w-full sm:w-64 sm:shrink-0')}
                />
            )}
            <div>
                {post.categories[0] && (
                    <p className="text-site-primary mb-2 text-xs font-semibold tracking-wide uppercase">{post.categories[0].name}</p>
                )}
                <h3 className="font-site-heading text-xl font-semibold text-balance">
                    <Link href={post.url} className={cn('group-hover:text-site-primary rounded-sm after:absolute after:inset-0', FOCUS_RING)}>
                        {post.title}
                    </Link>
                </h3>
                {post.excerpt && <p className="text-site-text-muted mt-2 line-clamp-3 leading-relaxed">{post.excerpt}</p>}
                <PostMeta post={post} timeZone={timeZone} className="mt-3" />
            </div>
        </article>
    );
}
