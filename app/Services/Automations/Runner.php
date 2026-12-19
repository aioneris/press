<?php

namespace App\Services\Automations;

use App\Jobs\RunAutomation;
use App\Models\AppEvent;
use App\Models\AppNotification;
use App\Models\AppRecord;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationStep;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Notifications\AutomationEmail;
use App\Services\Apps\Records;
use App\Services\Collections\EntryFields;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Turns events into runs and carries runs out, one action after another.
 *
 * Everything may be stopped halfway and started again: a run belongs to one
 * worker at a time (a lock that runs out), a change to a record is saved in
 * one transaction with the note that it was done, and each email is noted
 * before and after it is sent. An email interrupted in between is never
 * sent twice: it is reported to staff, who can send it again.
 *
 * An automation acts with what its definition says and nothing else, never
 * with the rights of whoever set it off.
 */
class Runner
{
    /** How many automations in a row may set each other off. */
    public const MAX_DEPTH = 5;

    /** Runs one first event may lead to in all. */
    public const MAX_CHAIN = 50;

    /** Minutes to wait before each new try. */
    private const RETRIES = [1, 5, 30];

    /** Times a run may be taken up, so one that kills its worker ends too. */
    private const MAX_ATTEMPTS = 10;

    private const LOCK_MINUTES = 5;

    /** A queue hands a job to somebody else after 90 seconds. */
    private const MAX_SECONDS = 45;

    public function __construct(
        private readonly Outbox $outbox,
        private readonly Conditions $conditions,
        private readonly Messages $messages,
        private readonly Records $records,
    ) {}

    /**
     * Start every automation an event concerns, once.
     */
    public function process(int $eventId): void
    {
        $runs = DB::transaction(function () use ($eventId): array {
            $event = AppEvent::query()->lockForUpdate()->find($eventId);

            if ($event === null || $event->processed_at !== null) {
                return [];
            }

            $event->forceFill(['processed_at' => now()])->save();
            $item = Features::apps() ? self::item($event->subject_type, $event->subject_id) : null;

            return $item === null ? [] : $this->start($event, $item);
        });

        foreach ($runs as $id) {
            $this->queue($id);
        }
    }

    /**
     * Carry out a run that is waiting, or one its worker left behind.
     */
    public function run(int $runId): void
    {
        $token = (string) Str::uuid();
        $claimed = AutomationRun::query()->whereKey($runId)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', AutomationRun::WAITING)->where('next_at', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', AutomationRun::RUNNING)->where('locked_until', '<', now())))
            ->update(['status' => AutomationRun::RUNNING, 'locked_by' => $token, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES), 'attempts' => DB::raw('attempts + 1')]);

        if ($claimed !== 1) {
            return;
        }

        $run = AutomationRun::query()->with(['event', 'version', 'automation'])->findOrFail($runId);

        try {
            $this->carryOut($run, hrtime(true));
        } catch (RunTakenOver) {
            // Another worker has it now.
        } catch (RunPaused $e) {
            $this->release($run, ['status' => AutomationRun::WAITING, 'next_at' => $e->held ? null : now(), 'attempts' => max(0, $run->attempts - 1)]);
            $e->held ?: $this->queue($run->getKey());
        } catch (ValidationException $e) {
            // Trying again would end the same way.
            $this->finish($run, AutomationRun::FAILED, (string) $e->validator->errors()->first());
        } catch (Throwable $e) {
            report($e);
            $message = $e instanceof StepFailed ? $e->getMessage() : 'Something went wrong. The details are in the application log.';
            $wait = $run->attempts >= self::MAX_ATTEMPTS ? null : (self::RETRIES[$run->attempts - 1] ?? null);

            $wait === null
                ? $this->finish($run, AutomationRun::FAILED, $message)
                : $this->release($run, ['status' => AutomationRun::WAITING, 'next_at' => now()->addMinutes($wait), 'error' => self::short($message)]);
        }
    }

    /**
     * Events and runs nobody took up: the queue was down, or a worker
     * stopped halfway. Also runs waiting for another try. Called by the
     * scheduler every minute, and does the work itself.
     */
    public function catchUp(int $seconds = 30): void
    {
        $until = now()->addSeconds($seconds);

        // Long enough for a worker to get there first.
        AppEvent::query()->whereNull('processed_at')->where('created_at', '<', now()->subMinutes(2))->orderBy('id')->limit(500)->pluck('id')
            ->each(function (int $id) use ($until): bool {
                try {
                    $this->process($id);
                } catch (Throwable $e) {
                    report($e);
                }

                return now()->lt($until);
            });

        AutomationRun::query()
            ->where(fn ($query) => $query
                // A first try is the queue's for two minutes; a later one is due when it is due.
                ->where(fn ($q) => $q->where('status', AutomationRun::WAITING)->where('next_at', '<=', now())
                    ->where(fn ($due) => $due->where('attempts', '>', 0)->orWhere('next_at', '<', now()->subMinutes(2))))
                ->orWhere(fn ($q) => $q->where('status', AutomationRun::RUNNING)->where('locked_until', '<', now())))
            ->orderBy('next_at')->orderBy('id')->limit(500)->pluck('id')
            ->each(function (int $id) use ($until): bool {
                $this->run($id);

                return now()->lt($until);
            });
    }

    public function queue(int $runId): void
    {
        DB::afterCommit(function () use ($runId): void {
            try {
                RunAutomation::dispatch($runId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    public static function item(string $type, int $id): AppRecord|Entry|null
    {
        return $type === AppRecord::TYPE
            ? AppRecord::query()->with(['collection.schema', 'files'])->find($id)
            : Entry::query()->with(['collection.schema', 'draftVersion', 'publishedVersion'])->find($id);
    }

    // ---------------------------------------------------------------------

    /**
     * @return list<int>
     */
    private function start(AppEvent $event, AppRecord|Entry $item): array
    {
        $started = [];
        $root = $event->root_id ?? $event->getKey();
        $automations = Automation::query()->enabled()->with('version')
            ->where('collection_id', $event->collection_id)
            ->where('trigger', $event->type)
            // What happened before it was switched on is none of its business.
            ->where('enabled_at', '<=', $event->created_at)
            ->when($event->automation_id !== null, fn ($query) => $query->whereKey($event->automation_id))
            ->orderBy('id')->get();

        foreach ($automations as $automation) {
            $definition = $automation->version?->definition;

            if ($definition === null || ! $this->concerns($definition['trigger'], $event) || ! $this->conditions->hold($definition['conditions'], $item)) {
                continue;
            }

            $tooFar = match (true) {
                $event->depth > self::MAX_DEPTH => 'Stopped: automations set each other off more than '.self::MAX_DEPTH.' times in a row.',
                AutomationRun::query()->where('root_id', $root)->count() >= self::MAX_CHAIN => 'Stopped: one change set off more than '.self::MAX_CHAIN.' automations.',
                default => null,
            };

            $run = AutomationRun::query()->create([
                'automation_id' => $automation->getKey(), 'version_id' => $automation->active_version_id, 'event_id' => $event->getKey(), 'root_id' => $root,
                'subject_type' => $event->subject_type, 'subject_id' => $event->subject_id,
                'status' => $tooFar === null ? AutomationRun::WAITING : AutomationRun::STOPPED,
                'next_at' => $tooFar === null ? now() : null, 'error' => $tooFar, 'finished_at' => $tooFar === null ? null : now(),
            ]);

            if ($tooFar !== null) {
                // One note says enough.
                break;
            }

            $started[] = $run->getKey();
        }

        return $started;
    }

    /**
     * @param  array<string, mixed>  $trigger
     */
    private function concerns(array $trigger, AppEvent $event): bool
    {
        $details = (array) $event->details;

        return match ($event->type) {
            Definition::STATUS_CHANGED => ($trigger['from'] === [] || in_array($details['from'] ?? null, $trigger['from'], true))
                && ($trigger['to'] === [] || in_array($details['to'] ?? null, $trigger['to'], true)),
            Definition::PUBLISHED => $trigger['again'] || ($details['first'] ?? false),
            default => true,
        };
    }

    private function carryOut(AutomationRun $run, int $since): void
    {
        $definition = $run->version->definition;

        foreach ($definition['actions'] as $position => $action) {
            $item = $this->ready($run, $since);

            if ($item === null) {
                return;
            }

            $done = $run->steps()->where('position', $position)->where('user_id', 0)->whereIn('status', [AutomationStep::DONE, AutomationStep::SKIPPED])->exists();

            if ($done) {
                continue;
            }

            // It may have changed since it was set off, or since the last try.
            if ($position === 0 && ! $run->steps()->exists() && ! $this->conditions->hold($definition['conditions'], $item)) {
                $this->finish($run, AutomationRun::STOPPED, 'It no longer matched the conditions.');

                return;
            }

            $this->outbox->during($run, function () use ($run, $action, $position, $item, $since): void {
                $action['type'] === 'email'
                    ? $this->email($run, $position, $action, $item, $since)
                    : $this->once($run, $position, $action, $item);
            });
        }

        $unsure = $run->steps()->where('status', AutomationStep::UNSURE)->count();
        $unsure > 0
            ? $this->finish($run, AutomationRun::FAILED, $unsure.($unsure === 1 ? ' email' : ' emails').' may not have arrived: the worker stopped while sending. Try again to send '.($unsure === 1 ? 'it' : 'them').' once more.')
            : $this->finish($run, AutomationRun::DONE);
    }

    /**
     * Checks right before something is done. Null: the run has ended.
     *
     * @throws RunPaused|RunTakenOver
     */
    private function ready(AutomationRun $run, int $since): AppRecord|Entry|null
    {
        $this->renew($run);

        if (! Automation::query()->enabled()->whereKey($run->automation_id)->exists()) {
            throw new RunPaused(held: true);
        }

        $this->pauseAfter($since);
        $item = self::item($run->subject_type, $run->subject_id);

        if (! Features::apps() || $item === null) {
            $this->finish($run, AutomationRun::STOPPED, $item === null ? 'What it was about was deleted.' : 'Apps were switched off.');

            return null;
        }

        return $item;
    }

    private function pauseAfter(int $since): void
    {
        if ((hrtime(true) - $since) / 1e9 > self::MAX_SECONDS) {
            throw new RunPaused(held: false);
        }
    }

    /**
     * An action that only touches the database: done and noted together.
     *
     * @param  array<string, mixed>  $action
     */
    private function once(AutomationRun $run, int $position, array $action, AppRecord|Entry $item): void
    {
        try {
            DB::transaction(function () use ($run, $position, $action, $item): void {
                $this->renew($run);
                [$status, $note] = match ($action['type']) {
                    'notify' => $this->notify($run, $position, $action, $item),
                    'status' => $this->records->moveByAutomation($this->record($item), $action['status']) ? [AutomationStep::DONE, null] : [AutomationStep::SKIPPED, 'It had this status already.'],
                    'set_field' => $this->setField($this->record($item), $action),
                    'create' => $this->createRecord($action, $item),
                    default => throw new RuntimeException("Unknown action [{$action['type']}]."),
                };
                $this->note($run, $position, 0, $action['type'], $status, $note);
            });
        } catch (ValidationException $e) {
            $this->note($run, $position, 0, $action['type'], AutomationStep::FAILED, (string) $e->validator->errors()->first());

            throw $e;
        } catch (RunTakenOver $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->note($run, $position, 0, $action['type'], AutomationStep::FAILED, 'Something went wrong. The details are in the application log.');

            throw $e;
        }
    }

    /**
     * One email each, so a retry only goes to people it did not reach.
     *
     * @param  array<string, mixed>  $action
     */
    private function email(AutomationRun $run, int $position, array $action, AppRecord|Entry $item, int $since): void
    {
        if (! Features::mailConfigured()) {
            $this->note($run, $position, 0, 'email', AutomationStep::FAILED, $error = 'Email is not set up. Do that under Site Settings › Email Clients.');

            throw new StepFailed($error);
        }

        $people = $this->messages->recipients($action['to'], $item);
        $failed = 0;

        foreach ($people as $id => ['user' => $user, 'staff' => $staff]) {
            $step = $run->steps()->where('position', $position)->where('user_id', $id)->first();

            if ($step?->status === AutomationStep::SENDING) {
                $step->update(['status' => AutomationStep::UNSURE, 'note' => 'The worker stopped while sending it.']);
            }

            if (in_array($step?->status, [AutomationStep::DONE, AutomationStep::UNSURE], true)) {
                continue;
            }

            $this->pauseAfter($since);
            $this->renew($run);
            $link = $this->messages->link($action['page_id'], $item, $staff);
            $email = new AutomationEmail(
                (string) preg_replace('/\s+/u', ' ', $this->messages->fill($action['subject'], $item, $user, $staff)),
                $this->messages->fill($action['message'], $item, $user, $staff),
                $link === null ? null : url($link),
            );
            $this->note($run, $position, $id, 'email', AutomationStep::SENDING);

            try {
                $user->notifyNow($email);
                $this->note($run, $position, $id, 'email', AutomationStep::DONE);
            } catch (Throwable $e) {
                report($e);
                $failed++;
                // The mail server's own words can hold addresses, so they stay in the log.
                $this->note($run, $position, $id, 'email', AutomationStep::FAILED, 'It could not be sent.');
            }
        }

        if ($failed > 0) {
            throw new StepFailed(($failed === 1 ? 'An email' : "{$failed} emails").' could not be sent. Check Site Settings › Email Clients.');
        }

        $people === []
            ? $this->note($run, $position, 0, 'email', AutomationStep::SKIPPED, 'There was nobody to send it to.')
            : $this->note($run, $position, 0, 'email', AutomationStep::DONE);
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array{string, string|null}
     */
    private function notify(AutomationRun $run, int $position, array $action, AppRecord|Entry $item): array
    {
        $people = $this->messages->recipients($action['to'], $item);

        foreach ($people as $id => ['user' => $user, 'staff' => $staff]) {
            AppNotification::query()->insertOrIgnore([
                'user_id' => $id, 'run_id' => $run->getKey(), 'position' => $position,
                'subject_type' => $run->subject_type, 'subject_id' => $run->subject_id,
                'text' => Str::limit($this->messages->fill($action['message'], $item, $user, $staff), 1000),
                'url' => $this->messages->link($action['page_id'], $item, $staff),
                'created_at' => now(),
            ]);
        }

        return $people === [] ? [AutomationStep::SKIPPED, 'There was nobody to tell.'] : [AutomationStep::DONE, count($people) === 1 ? null : count($people).' people'];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array{string, string|null}
     */
    private function setField(AppRecord $record, array $action): array
    {
        $field = array_column($record->collection->fields(), null, 'key')[$action['field']] ?? throw ValidationException::withMessages(['field' => 'The field it fills in is gone.']);

        return $this->records->setByAutomation($record, [$action['field'] => $this->now($field, $action['value'])])
            ? [AutomationStep::DONE, null]
            : [AutomationStep::SKIPPED, 'It was filled in like this already.'];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array{string, string|null}
     */
    private function createRecord(array $action, AppRecord|Entry $item): array
    {
        $target = ContentCollection::query()->with('schema')->where('key', $action['collection'])->first() ?? throw ValidationException::withMessages(['collection' => 'The collection it adds to is gone.']);
        $into = array_column($target->fields(), null, 'key');
        $from = $item instanceof AppRecord ? $item->values : (array) ($item->publishedVersion ?? $item->draftVersion)?->get('values', []);
        $values = [];

        foreach ($action['values'] as ['field' => $key, 'source' => $source, 'value' => $value]) {
            if (! isset($into[$key])) {
                throw ValidationException::withMessages(['field' => 'A field it fills in is gone.']);
            }

            $values[$key] = match ($source) {
                null => $this->now($into[$key], $value),
                '@item' => [$item->getKey()],
                '@title' => $item instanceof AppRecord ? $item->name() : (string) ($item->published_title ?? $item->draft_title),
                default => $from[$source] ?? null,
            };
        }

        $owner = $action['owner'] === 'same' ? ($item instanceof AppRecord ? $item->owner : User::query()->find($item->author_id)) : null;
        $record = $this->records->createByAutomation($target, $values, $owner);

        return [AutomationStep::DONE, $target->singular.' '.$record->getKey()];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function now(array $field, mixed $value): mixed
    {
        return match (true) {
            $value !== 'now' => $value,
            $field['type'] === 'date' => now(EntryFields::timezone())->format('Y-m-d'),
            $field['type'] === 'datetime' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            default => $value,
        };
    }

    private function record(AppRecord|Entry $item): AppRecord
    {
        return $item instanceof AppRecord ? $item : throw new RuntimeException('Only records have a status and fields of their own.');
    }

    private function note(AutomationRun $run, int $position, int $userId, string $action, string $status, ?string $note = null): void
    {
        AutomationStep::query()->updateOrCreate(
            ['run_id' => $run->getKey(), 'position' => $position, 'user_id' => $userId],
            ['action' => $action, 'status' => $status, 'note' => $note === null ? null : self::short($note)],
        );
    }

    /**
     * Keep the run, or stop when another worker took it over.
     */
    private function renew(AutomationRun $run): void
    {
        if ($this->mine($run)->update(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)->addSeconds(random_int(0, 5))]) !== 1 && ! $this->mine($run)->exists()) {
            throw new RunTakenOver;
        }
    }

    private function finish(AutomationRun $run, string $status, ?string $error = null): void
    {
        $this->release($run, ['status' => $status, 'next_at' => null, 'finished_at' => now(), 'error' => $error === null ? null : self::short($error)]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function release(AutomationRun $run, array $state): void
    {
        $this->mine($run)->update($state + ['locked_by' => null, 'locked_until' => null]);
    }

    /**
     * @return Builder<AutomationRun>
     */
    private function mine(AutomationRun $run): Builder
    {
        return AutomationRun::query()->whereKey($run->getKey())->where('status', AutomationRun::RUNNING)->where('locked_by', $run->locked_by);
    }

    private static function short(string $text): string
    {
        return Str::limit($text, 250, '…');
    }
}
