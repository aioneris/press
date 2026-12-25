<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An address newsletters no longer go to, because the mail service said it
 * bounced for good or its owner marked a newsletter as spam.
 *
 * @property int $id
 * @property string $email
 * @property string $reason BOUNCE or COMPLAINT
 * @property string|null $provider
 * @property string|null $detail
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class NewsletterSuppression extends Model
{
    public const BOUNCE = 'bounce';

    public const COMPLAINT = 'complaint';

    public const REASONS = [
        self::BOUNCE => 'Bounced',
        self::COMPLAINT => 'Marked as spam',
    ];

    protected $guarded = ['id'];
}
