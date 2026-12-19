<?php

namespace App\Notifications;

use App\Services\Website\SiteInfo;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * An email an automation sends. Not queued itself: the run that sends it
 * keeps track of whether it went out (App\Services\Automations\Runner).
 */
class AutomationEmail extends Notification
{
    public function __construct(
        public readonly string $subject,
        public readonly string $message,
        public readonly ?string $url,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(Str::limit($this->subject, 200))->view('mail.automation', [
            'site' => app(SiteInfo::class)->name(),
            'heading' => $this->subject,
            'body' => $this->message,
            'url' => $this->url,
        ]);
    }
}
