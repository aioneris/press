<?php

namespace App\Services\Automations;

use App\Models\AppEvent;
use App\Models\AppRecord;
use App\Models\AppRecordValue;
use App\Models\Automation;
use App\Services\Collections\EntryFields;
use App\Support\Features;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Finds records whose date came: "one day before it starts", "a week after
 * it was made". Looks at the time since the last look, so a short outage
 * misses nothing; after a longer one, what is over a day late is left out.
 */
class DateTriggers
{
    private const MAX_LATE_HOURS = 24;

    public function look(): void
    {
        if (! Features::apps()) {
            return;
        }

        foreach (Automation::query()->enabled()->where('trigger', Definition::DATE)->with(['version', 'collection.schema'])->orderBy('id')->get() as $automation) {
            try {
                $this->lookFor($automation);
            } catch (Throwable $e) {
                // One that fails must not hold up the others.
                report($e);
            }
        }
    }

    private function lookFor(Automation $automation): void
    {
        $trigger = $automation->version?->definition['trigger'];
        $until = CarbonImmutable::now('UTC')->startOfSecond();
        $since = CarbonImmutable::instance($automation->checked_at ?? $automation->enabled_at ?? $until)->utc()->max($until->subHours(self::MAX_LATE_HOURS));

        if ($trigger === null || $since->gte($until)) {
            return;
        }

        foreach ($this->due($automation, $trigger, $since, $until) as $date => $records) {
            $records->each(function (AppRecord $record) use ($automation, $date): void {
                $this->note($automation, $record, (string) $date);
            });
        }

        $automation->forceFill(['checked_at' => $until])->save();
    }

    /**
     * Records by the date that came for them.
     *
     * @param  array<string, mixed>  $trigger
     * @return iterable<string, LazyCollection<int, AppRecord>>
     */
    private function due(Automation $automation, array $trigger, CarbonImmutable $since, CarbonImmutable $until): iterable
    {
        $amount = ($trigger['when'] === 'before' ? -1 : 1) * $trigger['amount'];
        $collection = $automation->collection;

        if (! isset(Definition::dates($collection)[$trigger['field']])) {
            return;
        }

        $records = fn () => AppRecord::query()->where('app_records.collection_id', $collection->getKey());
        $with = fn (callable $dates) => $records()->whereIn('app_records.id', $dates(AppRecordValue::query()->where('collection_id', $collection->getKey())->where('field_key', $trigger['field']))->select('record_id'));

        if (Definition::isWholeDay($collection, $trigger['field'])) {
            $timezone = EntryFields::timezone();

            for ($day = $since->setTimezone($timezone)->startOfDay(); $day->lte($until); $day = $day->addDay()) {
                // The time on the clock there, whatever the season does to it.
                $moment = $day->setTimeFromTimeString((string) $trigger['at']);

                if ($moment->gt($since) && $moment->lte($until)) {
                    $date = $day->subDays($amount)->format('Y-m-d');
                    // Already past when the record was made: nothing to remind of.
                    yield $date => $with(fn ($query) => $query->where('date_value', $date.' 00:00:00'))->where('app_records.created_at', '<', $moment->utc())->lazyById(200);
                }
            }

            return;
        }

        $minutes = $amount * Definition::UNITS[$trigger['unit']];
        [$from, $to] = [$since->subMinutes($minutes), $until->subMinutes($minutes)];

        if ($trigger['field'] === Definition::MADE) {
            yield Definition::MADE => $records()->where('created_at', '>', $from)->where('created_at', '<=', $to)->lazyById(200);

            return;
        }

        $values = AppRecordValue::query()->where('collection_id', $collection->getKey())->where('field_key', $trigger['field'])
            ->where('date_value', '>', $from->format('Y-m-d H:i:s'))->where('date_value', '<=', $to->format('Y-m-d H:i:s'));

        foreach ((clone $values)->distinct()->orderBy('date_value')->toBase()->pluck('date_value') as $date) {
            $moment = CarbonImmutable::parse((string) $date, 'UTC')->addMinutes($minutes);
            yield (string) $date => $with(fn ($query) => $query->where('date_value', $date))->where('app_records.created_at', '<', $moment)->lazyById(200);
        }
    }

    /**
     * Once for each date a record has had.
     */
    private function note(Automation $automation, AppRecord $record, string $date): void
    {
        $made = AppEvent::query()->where('subject_type', AppRecord::TYPE)->where('subject_id', $record->getKey())->where('type', Definition::CREATED)->orderBy('id')->first();
        $once = "{$automation->getKey()}:{$record->getKey()}:".Carbon::make($date === Definition::MADE ? $record->created_at : $date)?->format('YmdHis');

        AppEvent::query()->insertOrIgnore([
            'type' => Definition::DATE, 'collection_id' => $record->collection_id, 'subject_type' => AppRecord::TYPE, 'subject_id' => $record->getKey(),
            'automation_id' => $automation->getKey(), 'once' => $once, 'created_at' => now(),
            // A record an automation made: what its dates set off is still that chain.
            'depth' => ($made->depth ?? 0) > 0 ? $made->depth + 1 : 0, 'root_id' => ($made->depth ?? 0) > 0 ? $made->root_id : null,
        ]);

        $event = AppEvent::query()->where('once', $once)->whereNull('processed_at')->value('id');
        $event === null ?: Outbox::queue((int) $event);
    }
}
