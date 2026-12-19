<?php

namespace App\Services\Automations;

use App\Jobs\RebuildCollectionIndex;
use App\Models\AppRecord;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationStep;
use App\Models\AutomationVersion;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Making, changing and switching automations, and what staff do with their
 * runs. New ones are off until somebody switches them on.
 */
class Automations
{
    /** Automations a website can have. */
    public const MAX = 100;

    /** Days that events and finished runs are kept. */
    public const KEEP_DAYS = 90;

    public function __construct(
        private readonly Definition $definition,
        private readonly Runner $runner,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     *
     * @throws ValidationException|AuthorizationException
     */
    public function create(User $actor, string $name, ContentCollection $collection, array $definition, ?string $key = null): Automation
    {
        Gate::forUser($actor)->authorize('create', Automation::class);

        if (Automation::query()->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => 'There can be '.self::MAX.' automations at most. Delete one first.']);
        }

        $automation = (new Automation)->forceFill(['key' => $key ?? (string) Str::ulid(), 'collection_id' => $collection->getKey()]);

        return $this->save($actor, $automation->setRelation('collection', $collection), $name, $definition);
    }

    /**
     * Runs that started already go on with the version they have.
     *
     * @param  array<string, mixed>  $definition
     *
     * @throws ValidationException|AuthorizationException
     */
    public function update(User $actor, Automation $automation, string $name, array $definition): Automation
    {
        Gate::forUser($actor)->authorize('update', $automation);

        return $this->save($actor, $automation, $name, $definition);
    }

    /**
     * @param  bool  $forget  Leave out runs that were held while it was off.
     *
     * @throws ValidationException|AuthorizationException
     */
    public function switchOn(User $actor, Automation $automation, bool $forget = false): void
    {
        Gate::forUser($actor)->authorize('update', $automation);

        if ($automation->isEnabled()) {
            return;
        }

        if (($problems = $this->problems($automation)) !== []) {
            throw ValidationException::withMessages(['automation' => $problems[0]]);
        }

        $this->assertMay($actor, (array) $automation->version?->definition);

        DB::transaction(function () use ($actor, $automation, $forget): void {
            $automation->forceFill(['enabled_at' => now(), 'checked_at' => null])->save();
            $forget
                ? $this->held($automation)->update(['status' => AutomationRun::STOPPED, 'error' => 'Left out when the automation was switched on again.', 'finished_at' => now()])
                : $this->held($automation)->pluck('id')->each(function (int $id): void {
                    AutomationRun::query()->whereKey($id)->update(['next_at' => now()]);
                    $this->runner->queue($id);
                });
            $this->audit->record('automation.switched_on', $actor, $automation, ['name' => $automation->name]);
        });

        $this->indexDates($automation);
    }

    /**
     * Nothing new starts, and runs that are not finished wait.
     */
    public function switchOff(User $actor, Automation $automation): void
    {
        Gate::forUser($actor)->authorize('update', $automation);

        if ($automation->isEnabled()) {
            $automation->forceFill(['enabled_at' => null])->save();
            AutomationRun::query()->where('automation_id', $automation->getKey())->where('status', AutomationRun::WAITING)->update(['next_at' => null]);
            $this->audit->record('automation.switched_off', $actor, $automation, ['name' => $automation->name]);
        }
    }

    public function delete(User $actor, Automation $automation): void
    {
        Gate::forUser($actor)->authorize('delete', $automation);
        $this->audit->record('automation.deleted', $actor, $automation, ['name' => $automation->name]);
        $automation->delete();
    }

    /**
     * Do what a failed run could not. What went well is not done again.
     */
    public function retry(User $actor, AutomationRun $run): bool
    {
        Gate::forUser($actor)->authorize('update', $run->automation);

        return DB::transaction(function () use ($actor, $run): bool {
            $waiting = ['status' => AutomationRun::WAITING, 'attempts' => 0, 'next_at' => $run->automation->isEnabled() ? now() : null, 'error' => null, 'finished_at' => null];

            if (AutomationRun::query()->whereKey($run->getKey())->where('status', AutomationRun::FAILED)->update($waiting) !== 1) {
                return false;
            }

            $open = $run->steps()->whereIn('status', [AutomationStep::FAILED, AutomationStep::UNSURE])->pluck('position')->unique();
            $run->steps()->whereIn('position', $open)->where(fn ($query) => $query->where('user_id', 0)->orWhereIn('status', [AutomationStep::FAILED, AutomationStep::UNSURE]))->delete();
            $this->audit->record('automation.retried', $actor, $run->automation, ['name' => $run->automation->name, 'run' => $run->getKey()]);
            $this->runner->queue($run->getKey());

            return true;
        });
    }

    /**
     * Give up on a run that is waiting.
     */
    public function stop(User $actor, AutomationRun $run): bool
    {
        Gate::forUser($actor)->authorize('update', $run->automation);

        return AutomationRun::query()->whereKey($run->getKey())->where('status', AutomationRun::WAITING)
            ->update(['status' => AutomationRun::STOPPED, 'next_at' => null, 'error' => 'Stopped by staff.', 'finished_at' => now()]) === 1;
    }

    /**
     * Runs waiting for the automation to be switched on.
     */
    public function waiting(Automation $automation): int
    {
        return $this->held($automation)->count();
    }

    /**
     * Why it cannot work (any more), such as a field or a person that is
     * gone. Empty when all is well.
     *
     * @return list<string>
     */
    public function problems(Automation $automation): array
    {
        try {
            $this->definition->check($automation->collection, (array) $automation->version?->definition);
        } catch (ValidationException $e) {
            return array_values(array_unique($e->validator->errors()->all()));
        }

        return [];
    }

    /**
     * Automations that name one of these fields, for a warning before the
     * field goes.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function using(ContentCollection $collection, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $pattern = '/[":{\s]('.implode('|', array_map(preg_quote(...), $keys)).')["|}\s]/';

        return Automation::query()->with(['version', 'collection'])->get()
            ->filter(fn (Automation $automation) => ($automation->collection_id === $collection->getKey() || str_contains((string) json_encode($automation->version?->definition), '"'.$collection->key.'"'))
                && preg_match($pattern, (string) json_encode($automation->version?->definition)) === 1)
            ->pluck('name')->values()->all();
    }

    /**
     * Forget old events and runs. Run daily by the scheduler.
     */
    public function prune(): int
    {
        $before = now()->subDays(self::KEEP_DAYS);
        $deleted = AutomationRun::query()->whereNotNull('finished_at')->where('finished_at', '<', $before)->delete();
        DB::table('app_events')->where('created_at', '<', $before)->whereNotNull('processed_at')
            ->whereNotExists(fn ($query) => $query->from('automation_runs')->whereColumn('automation_runs.event_id', 'app_events.id'))->delete();
        DB::table('app_notifications')->where('created_at', '<', now()->subDays(self::KEEP_DAYS * 2))->delete();

        return $deleted;
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(User $actor, Automation $automation, string $name, array $input): Automation
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Give it a name of up to 120 characters.']);
        }

        $definition = $this->definition->check($automation->collection, $input);
        $this->assertMay($actor, $definition);
        $new = ! $automation->exists;

        DB::transaction(function () use ($actor, $automation, $name, $definition, $new): void {
            $changed = $new || $automation->version?->definition != $definition;
            $automation->forceFill(['name' => $name, 'trigger' => $definition['trigger']['type']])->save();

            if ($changed) {
                $version = AutomationVersion::query()->create(['automation_id' => $automation->getKey(), 'created_by' => $actor->getKey(), 'definition' => $definition]);
                // Dates are counted the new way from now on.
                $automation->forceFill(['active_version_id' => $version->getKey(), 'checked_at' => $automation->isEnabled() ? now() : null])->save();
                $automation->setRelation('version', $version);
            }

            $this->audit->record($new ? 'automation.created' : 'automation.updated', $actor, $automation, ['name' => $name]);
        });

        if ($automation->isEnabled()) {
            $this->indexDates($automation);
        }

        return $automation;
    }

    /**
     * An automation does nothing its maker could not do themselves.
     *
     * @param  array<string, mixed>  $definition
     *
     * @throws ValidationException
     */
    private function assertMay(User $actor, array $definition): void
    {
        foreach ($definition['actions'] ?? [] as $index => $action) {
            $allowed = match ($action['type']) {
                'status', 'set_field' => $actor->hasPermissionSafely('update_record'),
                'create' => $actor->hasPermissionSafely('create_record'),
                default => true,
            };

            if (! $allowed) {
                throw ValidationException::withMessages(["actions.{$index}.type" => 'You do not have permission to change records, so an automation of yours cannot either.']);
            }
        }
    }

    /**
     * Records saved before dates were always kept for lists get theirs now.
     */
    private function indexDates(Automation $automation): void
    {
        $trigger = $automation->version?->definition['trigger'];

        if (($trigger['type'] ?? null) !== Definition::DATE || $trigger['field'] === Definition::MADE) {
            return;
        }

        $missing = AppRecord::query()->where('collection_id', $automation->collection_id)
            ->whereNotIn('id', DB::table('app_record_values')->where('collection_id', $automation->collection_id)->where('field_key', $trigger['field'])->select('record_id'))
            ->whereNotNull("values->{$trigger['field']}")->exists();

        if ($missing) {
            RebuildCollectionIndex::dispatch($automation->collection_id);
        }
    }

    /**
     * @return Builder<AutomationRun>
     */
    private function held(Automation $automation): Builder
    {
        return AutomationRun::query()->where('automation_id', $automation->getKey())->where('status', AutomationRun::WAITING)->whereNull('next_at');
    }
}
