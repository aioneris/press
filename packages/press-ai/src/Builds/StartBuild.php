<?php

namespace Aioneris\PressAi\Builds;

use Aioneris\PressAi\Jobs\GenerateSite;
use Aioneris\PressAi\Models\Generation;
use Aioneris\PressAi\Pictures\Pictures;
use Aioneris\PressAi\PressAiServiceProvider;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Services\Design\DesignPreview;
use App\Support\Features;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Starts building this website from a description: the one way in, used by
 * Website › Build with AI in the admin and by the press-ai:build command.
 */
final class StartBuild
{
    public const MIN_DESCRIPTION = 30;

    public const MAX_DESCRIPTION = 3000;

    /**
     * @param  User|null  $owner  The account the site is built as; the first super admin when null.
     * @param  bool  $now  Build in this process instead of on the queue.
     * @param  string|null  $pictures  Pictures::DRAWN, STOCK or GENERATED; the configured default when null.
     *
     * @throws BuildRefused
     * @throws ValidationException
     */
    public function handle(string $description, bool $publish = false, ?User $owner = null, bool $now = false, ?string $pictures = null): Generation
    {
        $description = trim($description);
        $pictures ??= app(Pictures::class)->default();

        Validator::make(['description' => $description, 'pictures' => $pictures], [
            'description' => ['required', 'string', 'min:'.self::MIN_DESCRIPTION, 'max:'.self::MAX_DESCRIPTION],
            'pictures' => ['required', 'in:'.implode(',', Pictures::CHOICES)],
        ])->validate();

        if (! Features::entitled(PressAiServiceProvider::FEATURE)) {
            throw BuildRefused::notInPlan();
        }

        $owner ??= $this->defaultOwner();

        if ($owner === null || ! self::mayBuild($owner)) {
            throw BuildRefused::noOwner();
        }

        // Two requests at the same moment must not both start a paid build.
        $generation = Cache::lock('press-ai:start-build', 10)->block(5, function () use ($description, $publish, $pictures, $owner) {
            if (Generation::query()->inProgress()->exists()) {
                throw BuildRefused::busy();
            }

            return Generation::create([
                'user_id' => $owner->getKey(),
                'description' => $description,
                'publish' => $publish,
                'pictures' => $pictures,
                'status' => Generation::QUEUED,
            ]);
        });

        $now ? GenerateSite::dispatchSync($generation) : GenerateSite::dispatch($generation);

        return $generation->refresh();
    }

    /**
     * Installing a site creates pages, changes the design and changes settings.
     */
    public static function mayBuild(User $user): bool
    {
        return $user->can(DesignPreview::ABILITY)
            && $user->can('create', Page::class)
            && Gate::forUser($user)->allows('modify', Setting::class);
    }

    private function defaultOwner(): ?User
    {
        return User::query()->role(User::superAdminRoleName())->orderBy('id')->first();
    }
}
