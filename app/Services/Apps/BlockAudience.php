<?php

namespace App\Services\Apps;

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\ContentCollection;
use App\Services\Collections\EntryContext;
use Illuminate\Http\Request;

/**
 * Who a block is for (BlockControls::AUDIENCE): guests, anyone signed in,
 * members with a role, the owner of the item the page is about, or items
 * with a status. The item is the entry whose page this is, or the record
 * opened by an item block on the page.
 */
class BlockAudience
{
    public function __construct(
        private readonly AccessRules $access,
        private readonly AppBlocks $blocks,
    ) {}

    /**
     * @param  list<string>  $opens  Collections the page opens single items of.
     */
    public function includes(string $audience, Request $request, ?EntryContext $entry, array $opens): bool
    {
        $user = $request->user();

        if ($audience === 'guests') {
            return $user === null;
        }

        if ($audience === 'members') {
            // Works without the app too: a greeting for whoever is signed in.
            return $user !== null;
        }

        if (str_starts_with($audience, 'role:')) {
            return in_array(substr($audience, 5), $this->access->roles($user), true);
        }

        $items = $entry === null ? [] : [$entry->entry];

        foreach ($entry === null ? $opens : [] as $key) {
            $collection = $this->blocks->collection($key);
            $items[] = $collection === null ? null : $this->blocks->opened($collection, $user, $request);
        }

        foreach (array_filter($items) as $item) {
            if ($audience === 'owner' ? $this->access->owns($user, $item) : $item instanceof AppRecord && $item->status === substr($audience, 7)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        // Every block in the editor asks for these.
        return once(fn () => self::choices());
    }

    /**
     * @return array<string, string>
     */
    private static function choices(): array
    {
        $options = ['guests' => 'People who are not signed in', 'members' => 'People who are signed in'];

        foreach (AppRole::query()->orderBy('name')->pluck('name', 'key') as $key => $name) {
            $options["role:{$key}"] = "Role: {$name}";
        }

        $options['owner'] = 'The owner of the item shown';

        foreach (ContentCollection::query()->where('kind', ContentCollection::KIND_RECORD)->orderBy('name')->get() as $collection) {
            foreach ($collection->app()['statuses'] as $status) {
                $options["status:{$status['key']}"] ??= "Item is “{$status['label']}”";
            }
        }

        return $options;
    }
}
