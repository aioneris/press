<?php

namespace App\Mail;

use App\Models\NewsletterIssue;
use App\Models\NewsletterSubscriber;
use App\Services\Website\ContentPresenter;
use App\Services\Website\SiteInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * A newsletter to one subscriber, with their own unsubscribe link. Mail apps
 * offer to unsubscribe with one click (RFC 8058): they post to the same
 * signed link, which the website accepts without a form.
 */
class NewsletterIssueMail extends Mailable
{
    use Queueable;

    /** Marks the email as a newsletter, with its number, for mail services and filters. */
    public const HEADER = 'X-Press-Newsletter';

    /**
     * @param  NewsletterSubscriber|null  $subscriber  Null for a test, which goes to staff.
     */
    public function __construct(public readonly NewsletterIssue $issue, public readonly ?NewsletterSubscriber $subscriber = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->subscriber === null ? '[Test] ' : '').$this->issue->subject);
    }

    public function headers(): Headers
    {
        $text = [self::HEADER => (string) $this->issue->getKey()];

        if ($this->subscriber !== null) {
            $text += [
                'List-Unsubscribe' => '<'.$this->subscriber->unsubscribeUrl().'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ];
        }

        return new Headers(text: $text);
    }

    public function content(): Content
    {
        $site = app(SiteInfo::class);
        $post = $this->issue->post?->published_slug === null ? null : app(ContentPresenter::class)->postSummary($this->issue->post->loadMissing('publishedVersion'));

        return new Content(
            view: 'emails.newsletter',
            text: 'emails.newsletter-text',
            with: [
                'siteName' => $site->name(),
                'siteUrl' => url('/'),
                'preheader' => $this->issue->preheader,
                'bodyHtml' => new HtmlString(self::bodyHtml($this->issue->body)),
                'bodyText' => trim((string) $this->issue->body),
                'post' => $post,
                'unsubscribeUrl' => $this->subscriber?->unsubscribeUrl(),
            ],
        );
    }

    /** Markdown as HTML. Raw HTML in it is dropped, and so are unsafe links. */
    public static function bodyHtml(?string $markdown): string
    {
        return blank($markdown) ? '' : Str::markdown((string) $markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }
}
