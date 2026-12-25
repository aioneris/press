<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One newsletter: written in the admin, or pointing to a published post,
 * sent to the subscribers of its audience (App\Services\Newsletter\Newsletters).
 *
 * @property int $id
 * @property string $subject
 * @property string|null $preheader
 * @property string|null $body Markdown
 * @property int|null $post_id
 * @property string $audience One of AUDIENCES
 * @property string $status One of STATUSES
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property int $recipients
 * @property int $sent
 * @property int $failed
 * @property string|null $error
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Post|null $post
 * @property-read User|null $author
 */
class NewsletterIssue extends Model
{
    public const DRAFT = 'draft';

    public const SCHEDULED = 'scheduled';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::SCHEDULED => 'Scheduled',
        self::SENDING => 'Sending',
        self::SENT => 'Sent',
        self::FAILED => 'Could not be sent',
    ];

    public const ALL = 'all';

    public const FREE = 'free';

    public const PAID = 'paid';

    /** Who gets it. Paid: subscribers whose address belongs to an account with a plan that is paid or on trial. */
    public const AUDIENCES = [
        self::ALL => 'Every subscriber',
        self::FREE => 'Subscribers without a paid plan',
        self::PAID => 'Subscribers with a paid plan',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['audience' => self::ALL, 'status' => self::DRAFT, 'recipients' => 0, 'sent' => 0, 'failed' => 0];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'recipients' => 'integer',
            'sent' => 'integer',
            'failed' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<NewsletterDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NewsletterDelivery::class, 'issue_id');
    }

    /** Whether it can still be changed: not sent, and not on its way. */
    public function editable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SCHEDULED], true);
    }
}
