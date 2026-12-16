<?php

namespace Chikaima\PressAi\Models;

use App\Models\User;
use Chikaima\PressAi\Pictures\Pictures;
use Chikaima\PressAi\SiteBuilder\Usage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One "Build with AI" run: what was asked, how far it got, what it made and
 * what it used, so the site owner sees exactly what their provider was asked
 * for and what it cost them.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $description
 * @property bool $publish
 * @property string $pictures Pictures::DRAWN, STOCK or GENERATED
 * @property string $status
 * @property string|null $step
 * @property int $progress
 * @property array<string, mixed>|null $result
 * @property string|null $error
 * @property string|null $provider
 * @property string|null $model
 * @property int $requests
 * @property int $input_tokens
 * @property int $cached_input_tokens
 * @property int $output_tokens
 * @property int $pictures_generated
 * @property string|null $picture_model
 * @property int $stock_photos
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
class Generation extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    protected $table = 'press_ai_generations';

    protected $fillable = ['user_id', 'description', 'publish', 'pictures', 'status'];

    protected $attributes = ['status' => self::QUEUED, 'progress' => 0, 'publish' => false, 'pictures' => Pictures::DRAWN];

    protected function casts(): array
    {
        return [
            'publish' => 'boolean',
            'result' => 'array',
            'progress' => 'integer',
            'pictures_generated' => 'integer',
            'stock_photos' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereIn('status', [self::QUEUED, self::RUNNING]);
    }

    public function inProgress(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    public function recordUsage(Usage $usage): void
    {
        $this->forceFill([
            'provider' => $usage->provider,
            'model' => $usage->model,
            'requests' => $usage->requests,
            'input_tokens' => $usage->inputTokens,
            'cached_input_tokens' => $usage->cachedInputTokens,
            'output_tokens' => $usage->outputTokens,
            'pictures_generated' => $usage->picturesGenerated,
            'picture_model' => $usage->pictureModel,
            'stock_photos' => $usage->stockPhotos,
        ]);
    }
}
