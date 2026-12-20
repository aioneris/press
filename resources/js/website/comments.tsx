import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { PostComments, PublicComment } from '@/types/website';
import { router, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, Clock, LoaderCircle, MessageSquare, Reply, Trash2 } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { focusFirstError } from './focus-first-error';
import { FOCUS_RING } from './links';

const INPUT = cn(
    'border-site-field bg-site-background text-site-text placeholder:text-site-text-muted rounded-site block w-full border px-3.5 py-2.5 text-base',
    FOCUS_RING,
);

const BUTTON = cn(
    'rounded-site-button bg-site-primary text-site-primary-contrast inline-flex min-h-10 items-center gap-2 px-4 text-sm font-semibold hover:opacity-90 disabled:opacity-60',
    FOCUS_RING,
);

function when(iso: string, timeZone: string): string {
    const date = new Date(iso);
    const seconds = Math.round((Date.now() - date.getTime()) / 1000);

    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;

    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric', timeZone });
}

/** Write a comment or a reply. Visitors without an account also give a name and email. */
function CommentForm({
    comments,
    parentId,
    onDone,
    autoFocus,
}: {
    comments: PostComments;
    parentId?: number;
    onDone?: () => void;
    autoFocus?: boolean;
}) {
    const { status } = usePage<SharedData>().props;
    const [sent, setSent] = useState<string | null>(null);
    const ref = useRef<HTMLFormElement>(null);
    // website_url is the honeypot (App\Services\Forms\FormSubmitter::HONEYPOT).
    const { data, setData, post, processing, errors, reset } = useForm({
        body: '',
        parent_id: parentId ?? null,
        name: '',
        email: '',
        token: comments.token ?? '',
        website_url: '',
    });
    const id = parentId ? `reply-${parentId}` : 'comment';

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        post(comments.action, {
            preserveScroll: true,
            onSuccess: (page) => {
                reset('body');
                setSent(((page.props as unknown as SharedData).status as string | undefined) ?? status ?? null);
                onDone?.();
            },
            onError: () => focusFirstError(ref.current),
        });
    };

    return (
        <form ref={ref} onSubmit={submit} noValidate className="space-y-3" aria-label={parentId ? 'Write a reply' : 'Write a comment'}>
            {!comments.signed_in && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label htmlFor={`${id}-name`} className="mb-1.5 block text-sm font-semibold">
                            Name
                        </label>
                        <input
                            id={`${id}-name`}
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            autoComplete="name"
                            maxLength={80}
                            required
                            className={INPUT}
                            aria-invalid={errors.name ? true : undefined}
                            aria-describedby={errors.name ? `${id}-name-error` : undefined}
                        />
                        {errors.name && (
                            <p id={`${id}-name-error`} className="text-site-error mt-1 text-sm">
                                {errors.name}
                            </p>
                        )}
                    </div>
                    <div>
                        <label htmlFor={`${id}-email`} className="mb-1.5 block text-sm font-semibold">
                            Email <span className="text-site-text-muted font-normal">(not shown)</span>
                        </label>
                        <input
                            id={`${id}-email`}
                            type="email"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            autoComplete="email"
                            required
                            className={INPUT}
                            aria-invalid={errors.email ? true : undefined}
                            aria-describedby={errors.email ? `${id}-email-error` : undefined}
                        />
                        {errors.email && (
                            <p id={`${id}-email-error`} className="text-site-error mt-1 text-sm">
                                {errors.email}
                            </p>
                        )}
                    </div>
                </div>
            )}
            <div>
                <label htmlFor={`${id}-body`} className="sr-only">
                    {parentId ? 'Your reply' : 'Your comment'}
                </label>
                <textarea
                    id={`${id}-body`}
                    rows={parentId ? 3 : 4}
                    value={data.body}
                    onChange={(e) => setData('body', e.target.value)}
                    maxLength={comments.max_length}
                    placeholder={parentId ? 'Write a reply…' : 'Join the conversation…'}
                    required
                    autoFocus={autoFocus}
                    className={INPUT}
                    aria-invalid={errors.body ? true : undefined}
                    aria-describedby={errors.body || errors.parent_id ? `${id}-body-error` : undefined}
                />
                {(errors.body || errors.parent_id) && (
                    <p id={`${id}-body-error`} className="text-site-error mt-1 text-sm">
                        {errors.body ?? errors.parent_id}
                    </p>
                )}
            </div>
            {/* Hidden from people; bots fill it in. */}
            <input
                type="text"
                name="website_url"
                value={data.website_url}
                onChange={(e) => setData('website_url', e.target.value)}
                tabIndex={-1}
                autoComplete="off"
                aria-hidden="true"
                className="hidden"
            />
            <div className="flex flex-wrap items-center gap-3">
                <button type="submit" disabled={processing || data.body.trim().length < 2} className={BUTTON}>
                    {processing && <LoaderCircle className="size-4 animate-spin" aria-hidden="true" />}
                    {parentId ? 'Reply' : 'Post comment'}
                </button>
                {onDone && (
                    <button type="button" onClick={onDone} className={cn('text-site-text-muted hover:text-site-text text-sm', FOCUS_RING)}>
                        Cancel
                    </button>
                )}
                {comments.needs_approval && <span className="text-site-text-muted text-xs">Comments appear once they are approved.</span>}
            </div>
            {sent && !parentId && (
                <p role="status" className="text-site-success flex items-center gap-2 text-sm font-medium">
                    <CheckCircle2 className="size-4" aria-hidden="true" />
                    {sent}
                </p>
            )}
        </form>
    );
}

function CommentItem({
    comment,
    comments,
    timeZone,
    isReply,
}: {
    comment: PublicComment;
    comments: PostComments;
    timeZone: string;
    isReply?: boolean;
}) {
    const [replying, setReplying] = useState(false);

    const remove = () => {
        if (window.confirm('Remove your comment?')) {
            router.delete(`/comments/${comment.id}`, { preserveScroll: true });
        }
    };

    return (
        <li className={cn('flex gap-3', comment.pending && 'opacity-80')}>
            <span
                className={cn(
                    'bg-site-muted text-site-text flex shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                    isReply ? 'size-8' : 'size-10',
                    comment.is_author && 'bg-site-primary text-site-primary-contrast',
                )}
                aria-hidden="true"
            >
                {comment.initials || '?'}
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                    <span className="font-semibold">{comment.author}</span>
                    {comment.is_author && (
                        <span className="bg-site-primary/10 text-site-primary rounded-full px-2 py-0.5 text-xs font-semibold">Author</span>
                    )}
                    <time dateTime={comment.at} className="text-site-text-muted">
                        {when(comment.at, timeZone)}
                    </time>
                    {comment.pending && (
                        <span className="text-site-warning inline-flex items-center gap-1 text-xs font-semibold">
                            <Clock className="size-3.5" aria-hidden="true" />
                            Waiting for approval: only you can see it
                        </span>
                    )}
                </div>
                <p className="mt-1 break-words whitespace-pre-line">{comment.body}</p>
                <div className="mt-2 flex items-center gap-4 text-sm">
                    {!isReply && !comment.pending && comments.can_comment && (
                        <button
                            type="button"
                            onClick={() => setReplying((open) => !open)}
                            aria-expanded={replying}
                            className={cn('text-site-text-muted hover:text-site-primary inline-flex items-center gap-1.5', FOCUS_RING)}
                        >
                            <Reply className="size-4" aria-hidden="true" />
                            Reply
                        </button>
                    )}
                    {comment.can_delete && (
                        <button
                            type="button"
                            onClick={remove}
                            className={cn('text-site-text-muted hover:text-site-error inline-flex items-center gap-1.5', FOCUS_RING)}
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                            Remove
                        </button>
                    )}
                </div>
                {replying && (
                    <div className="mt-3">
                        <CommentForm comments={comments} parentId={comment.id} onDone={() => setReplying(false)} autoFocus />
                    </div>
                )}
                {comment.replies && comment.replies.length > 0 && (
                    <ul className="border-site-border mt-4 space-y-5 border-l-2 pl-4" aria-label={`Replies to ${comment.author}`}>
                        {comment.replies.map((reply) => (
                            <CommentItem key={reply.id} comment={reply} comments={comments} timeZone={timeZone} isReply />
                        ))}
                    </ul>
                )}
            </div>
        </li>
    );
}

/** The comment section under a post, in the site's own colours, fonts and corners. */
export default function Comments({ comments, timeZone }: { comments: PostComments; timeZone: string }) {
    return (
        <section
            id="comments"
            aria-labelledby="comments-heading"
            className="border-site-border max-w-site-content mx-auto scroll-mt-24 border-t px-6 py-12"
        >
            <h2 id="comments-heading" className="font-site-heading mb-6 flex items-center gap-2 text-2xl font-bold">
                <MessageSquare className="text-site-primary size-6" aria-hidden="true" />
                {comments.count === 0 ? 'Comments' : comments.count === 1 ? '1 comment' : `${comments.count} comments`}
            </h2>

            {comments.can_comment ? (
                <div className="border-site-border bg-site-surface rounded-site mb-10 border p-5">
                    <CommentForm comments={comments} />
                </div>
            ) : (
                <p className="border-site-border bg-site-surface rounded-site text-site-text-muted mb-10 border p-5 text-sm">
                    {comments.login_url ? (
                        <>
                            <a href={comments.login_url} className="text-site-primary font-semibold underline-offset-2 hover:underline">
                                Sign in
                            </a>{' '}
                            to join the conversation.
                        </>
                    ) : (
                        'Comments are open to members.'
                    )}
                </p>
            )}

            {comments.items.length === 0 ? (
                <p className="text-site-text-muted">No comments yet. Be the first to share your thoughts.</p>
            ) : (
                <ul className="space-y-8">
                    {comments.items.map((comment) => (
                        <CommentItem key={comment.id} comment={comment} comments={comments} timeZone={timeZone} />
                    ))}
                </ul>
            )}
        </section>
    );
}
