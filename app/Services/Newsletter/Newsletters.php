<?php

namespace App\Services\Newsletter;

use App\Jobs\Newsletter\SendNewsletterBatch;
use App\Jobs\Newsletter\StartNewsletterIssue;
use App\Mail\NewsletterIssueMail;
use App\Models\CustomerSubscription;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterIssue;
use App\Models\NewsletterSubscriber;
use App\Models\NewsletterSuppression;
use App\Models\Post;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Features;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Newsletters to subscribers, sent with the website's own mail service
 * (Site Settings › Email Clients).
 * Each issue goes to each address once: a delivery row is written for
 * everyone first, then batches send what is still waiting, so a batch that
 * is tried again never sends twice.
 */
class Newsletters
{
    /** Emails in one queued job. */
    public const BATCH = 50;

    /** The longest a newsletter can be put off. */
    public const MAX_SCHEDULE_DAYS = 365;

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Subscribers an audience reaches now: confirmed, not suppressed, and for
     * "paid" or "free", matched to accounts by email address.
     *
     * @return Builder<NewsletterSubscriber>
     */
    public function audience(string $audience): Builder
    {
        $paid = fn () => User::query()->select(DB::raw('LOWER(email)'))->whereIn('id', CustomerSubscription::query()->entitled()->where('amount', '>', 0)->select('user_id'));

        return NewsletterSubscriber::query()
            ->where('status', NewsletterSubscriber::SUBSCRIBED)
            ->whereNotIn('email', NewsletterSuppression::query()->select('email'))
            ->when($audience === NewsletterIssue::PAID, fn (Builder $query) => $query->whereIn('email', $paid()))
            ->when($audience === NewsletterIssue::FREE, fn (Builder $query) => $query->whereNotIn('email', $paid()));
    }

    public function count(string $audience): int
    {
        return $this->audience($audience)->count();
    }

    /**
     * A new draft, or changes to one that has not gone out.
     *
     * @param  array<string, mixed>  $data  subject, preheader, body, post_id, audience
     *
     * @throws ValidationException|AuthorizationException
     */
    public function save(User $actor, array $data, ?NewsletterIssue $issue = null): NewsletterIssue
    {
        Gate::forUser($actor)->authorize($issue === null ? 'create' : 'update', $issue ?? NewsletterIssue::class);

        if ($issue !== null && ! $issue->editable()) {
            throw ValidationException::withMessages(['subject' => 'It has been sent already, so it cannot be changed.']);
        }

        $data = Validator::make($data, [
            'subject' => ['required', 'string', 'max:200'],
            'preheader' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:100000', 'required_without:post_id'],
            'post_id' => ['nullable', 'integer', Rule::exists('posts', 'id')->whereNotNull('published_slug')->whereNull('deleted_at')],
            'audience' => ['nullable', Rule::in(array_keys(NewsletterIssue::AUDIENCES))],
        ], [
            'body.required_without' => 'Write something, or choose a post to send.',
            'post_id.exists' => 'Choose a post that is published.',
        ])->validate();

        $issue ??= new NewsletterIssue(['created_by' => $actor->getKey()]);
        $issue->fill([
            'subject' => trim((string) $data['subject']),
            'preheader' => filled($data['preheader'] ?? null) ? trim((string) $data['preheader']) : null,
            'body' => filled($data['body'] ?? null) ? (string) $data['body'] : null,
            'post_id' => $data['post_id'] ?? null,
            'audience' => $data['audience'] ?? NewsletterIssue::ALL,
        ])->save();

        return $issue;
    }

    /**
     * Send it now, in the background.
     *
     * @throws ValidationException|AuthorizationException
     */
    public function send(User $actor, NewsletterIssue $issue): NewsletterIssue
    {
        Gate::forUser($actor)->authorize('send', $issue);
        $this->assertCanSend($issue);

        // Two clicks at once start it once.
        $started = NewsletterIssue::query()->whereKey($issue->getKey())->whereIn('status', [NewsletterIssue::DRAFT, NewsletterIssue::SCHEDULED])
            ->update(['status' => NewsletterIssue::SENDING, 'started_at' => now(), 'scheduled_at' => null, 'error' => null]);

        if ($started === 1) {
            app(AuditLogger::class)->record('newsletter.sent', $actor, $issue, ['subject' => $issue->subject, 'audience' => $issue->audience]);
            StartNewsletterIssue::dispatch($issue->getKey());
        }

        return $issue->refresh();
    }

    /**
     * @throws ValidationException|AuthorizationException
     */
    public function schedule(User $actor, NewsletterIssue $issue, CarbonInterface $at): NewsletterIssue
    {
        Gate::forUser($actor)->authorize('send', $issue);
        $this->assertCanSend($issue);

        if ($at->isPast() || $at->gt(now()->addDays(self::MAX_SCHEDULE_DAYS))) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a time in the coming year.']);
        }

        $issue->forceFill(['status' => NewsletterIssue::SCHEDULED, 'scheduled_at' => $at, 'error' => null])->save();

        return $issue;
    }

    /**
     * @throws AuthorizationException
     */
    public function unschedule(User $actor, NewsletterIssue $issue): NewsletterIssue
    {
        Gate::forUser($actor)->authorize('send', $issue);
        NewsletterIssue::query()->whereKey($issue->getKey())->where('status', NewsletterIssue::SCHEDULED)->update(['status' => NewsletterIssue::DRAFT, 'scheduled_at' => null]);

        return $issue->refresh();
    }

    /**
     * One copy to a member of staff, before it goes to everyone.
     *
     * @throws ValidationException|AuthorizationException
     */
    public function sendTest(User $actor, NewsletterIssue $issue, string $email): void
    {
        Gate::forUser($actor)->authorize('send', $issue);
        Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:254']])->validate();

        if (! Features::mailConfigured()) {
            throw ValidationException::withMessages(['email' => 'Email is not set up. Add a mail service under Site Settings › Email Clients.']);
        }

        Mail::to($email)->send(new NewsletterIssueMail($issue));
    }

    /**
     * @throws ValidationException|AuthorizationException
     */
    public function delete(User $actor, NewsletterIssue $issue): void
    {
        Gate::forUser($actor)->authorize('delete', $issue);

        if ($issue->status === NewsletterIssue::SENDING) {
            throw ValidationException::withMessages(['issue' => 'It is being sent. Delete it once it is done.']);
        }

        $issue->delete();
    }

    /** Scheduled issues whose time has come (every minute, from the scheduler). */
    public function startDue(): int
    {
        $due = NewsletterIssue::query()->where('status', NewsletterIssue::SCHEDULED)->where('scheduled_at', '<=', now())->pluck('id');

        foreach ($due as $id) {
            $started = NewsletterIssue::query()->whereKey($id)->where('status', NewsletterIssue::SCHEDULED)
                ->update(['status' => NewsletterIssue::SENDING, 'started_at' => now()]);

            if ($started === 1) {
                StartNewsletterIssue::dispatch($id);
            }
        }

        return $due->count();
    }

    /**
     * Write a delivery for everyone in the audience, then queue the batches
     * (StartNewsletterIssue). Safe to run again: nobody is added twice.
     */
    public function prepare(NewsletterIssue $issue): void
    {
        if ($issue->status !== NewsletterIssue::SENDING) {
            return;
        }

        if (! Features::enabled(Features::NEWSLETTER) || ! Features::mailConfigured()) {
            $issue->forceFill(['status' => NewsletterIssue::FAILED, 'error' => 'Newsletters or email were switched off before it went out.', 'finished_at' => now()])->save();

            return;
        }

        $this->audience($issue->audience)->select(['id', 'email'])->orderBy('id')->chunkById(1000, function ($subscribers) use ($issue): void {
            $now = now();
            NewsletterDelivery::query()->insertOrIgnore($subscribers->map(fn (NewsletterSubscriber $subscriber) => [
                'issue_id' => $issue->getKey(), 'subscriber_id' => $subscriber->getKey(), 'email' => $subscriber->email,
                'status' => NewsletterDelivery::QUEUED, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });

        $issue->forceFill(['recipients' => $issue->deliveries()->count()])->save();

        $issue->deliveries()->where('status', NewsletterDelivery::QUEUED)->orderBy('id')->select('id')
            ->chunkById(self::BATCH, fn ($deliveries) => SendNewsletterBatch::dispatch($issue->getKey(), $deliveries->modelKeys()));

        $this->finishIfDone($issue);
    }

    /**
     * Send one waiting delivery. Somebody who unsubscribed, bounced or
     * complained since it started is left out.
     */
    public function deliver(NewsletterDelivery $delivery): void
    {
        $subscriber = $delivery->subscriber;

        if ($subscriber === null || $subscriber->status !== NewsletterSubscriber::SUBSCRIBED || $this->suppressions->suppressed($delivery->email)) {
            $delivery->forceFill(['status' => NewsletterDelivery::SKIPPED])->save();

            return;
        }

        Mail::to($delivery->email)->send(new NewsletterIssueMail($delivery->issue, $subscriber));
        $delivery->forceFill(['status' => NewsletterDelivery::SENT, 'sent_at' => now(), 'error' => null])->save();
    }

    public function failed(NewsletterDelivery $delivery, string $error): void
    {
        // The reason, without anyone's address.
        $delivery->forceFill(['status' => NewsletterDelivery::FAILED, 'error' => Str::limit((string) preg_replace('/[^\s<>"\']+@[^\s<>"\']+/', '[address]', $error), 490)])->save();
    }

    /** Count what happened, and close the issue once nothing waits. */
    public function finishIfDone(NewsletterIssue $issue): void
    {
        $counts = $issue->deliveries()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $waiting = (int) ($counts[NewsletterDelivery::QUEUED] ?? 0);
        $sent = (int) ($counts[NewsletterDelivery::SENT] ?? 0);
        $failed = (int) ($counts[NewsletterDelivery::FAILED] ?? 0);
        $issue->forceFill(['sent' => $sent, 'failed' => $failed]);

        if ($waiting === 0 && $issue->status === NewsletterIssue::SENDING) {
            $issue->forceFill([
                'status' => $sent === 0 && $failed > 0 ? NewsletterIssue::FAILED : NewsletterIssue::SENT,
                'error' => $sent === 0 && $failed > 0 ? 'The mail service took none of them. See why under Deliveries.' : null,
                'finished_at' => now(),
            ]);
        }

        $issue->save();
    }

    /**
     * @throws ValidationException
     */
    private function assertCanSend(NewsletterIssue $issue): void
    {
        $why = match (true) {
            ! $issue->editable() => 'It has been sent already.',
            ! Features::enabled(Features::NEWSLETTER) => 'Newsletters are switched off. Switch them on under Site Settings › Features.',
            ! Features::mailConfigured() => 'Email is not set up. Add a mail service under Site Settings › Email Clients.',
            $issue->post_id !== null && Post::query()->whereKey($issue->post_id)->whereNotNull('published_slug')->doesntExist() => 'The post it sends is no longer published.',
            default => null,
        };

        if ($why !== null) {
            throw ValidationException::withMessages(['issue' => $why]);
        }
    }
}
