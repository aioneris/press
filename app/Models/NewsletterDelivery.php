<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One newsletter to one address: kept so an issue never reaches anyone twice,
 * and so its owner sees who it reached.
 *
 * @property int $id
 * @property int $issue_id
 * @property int|null $subscriber_id
 * @property string $email
 * @property string $status One of STATUSES
 * @property string|null $error
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read NewsletterIssue $issue
 * @property-read NewsletterSubscriber|null $subscriber
 */
class NewsletterDelivery extends Model
{
    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** Unsubscribed, bounced or complained since the issue started. */
    public const SKIPPED = 'skipped';

    public const STATUSES = [
        self::QUEUED => 'Waiting',
        self::SENT => 'Sent',
        self::FAILED => 'Failed',
        self::SKIPPED => 'Left out',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<NewsletterIssue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(NewsletterIssue::class, 'issue_id');
    }

    /**
     * @return BelongsTo<NewsletterSubscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(NewsletterSubscriber::class, 'subscriber_id');
    }
}
