<?php

namespace App\Services\Automations;

use App\Enums\ContentVisibility;
use App\Filament\Resources\AppRecordResource;
use App\Filament\Resources\EntryResource;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\Records;
use App\Services\Apps\Relationships;
use App\Services\Collections\EntryFields;
use App\Services\Collections\Placeholders;
use App\Services\Website\Homepage;
use App\Services\Website\SiteInfo;
use Illuminate\Support\Collection;

/**
 * Who a message of an automation goes to and what it says to them. Each
 * person only ever reads what they could open themselves: a field they may
 * not see stays empty, whatever the message says.
 */
class Messages
{
    /** Characters of one value in a message. */
    private const MAX_VALUE = 1000;

    public function __construct(
        private readonly AccessRules $access,
        private readonly Records $records,
        private readonly Relationships $relationships,
        private readonly EntryFields $fields,
        private readonly Homepage $homepage,
        private readonly SiteInfo $site,
    ) {}

    /**
     * People as they are now: an account that is closed, not confirmed or
     * no longer staff gets nothing.
     *
     * @param  list<string>  $to
     * @return array<int, array{user: User, staff: bool}> By user ID.
     */
    public function recipients(array $to, AppRecord|Entry $item): array
    {
        $people = [];

        foreach ($to as $person) {
            $staff = str_starts_with($person, 'staff:');
            $users = match (true) {
                $staff => User::query()->whereKey((int) substr($person, 6))->get(),
                $person === 'owner' => User::query()->whereKey($item instanceof AppRecord ? $item->user_id : $item->author_id)->get(),
                default => $this->linked($item, substr($person, 7)),
            };

            foreach ($users as $user) {
                if (! isset($people[$user->getKey()]) && ($staff ? Definition::isStaffFor($user, $item->collection) : AccessRules::member($user) !== null)) {
                    $people[$user->getKey()] = ['user' => $user, 'staff' => $staff];
                }
            }
        }

        return $people;
    }

    public function fill(string $text, AppRecord|Entry $item, User $user, bool $staff): string
    {
        $values = null;

        return (string) preg_replace_callback(Placeholders::PATTERN, function (array $match) use ($item, $user, $staff, &$values): string {
            $values ??= $this->words($item, $user, $staff);
            $value = trim((string) ($values[$match[1]] ?? ''));

            return $value === '' ? trim($match[2] ?? '') : mb_strimwidth($value, 0, self::MAX_VALUE, '…');
        }, $text);
    }

    /**
     * Where somebody opens the item: staff in the admin panel, members on
     * the chosen page, or a live entry at its own address.
     */
    public function link(?int $pageId, AppRecord|Entry $item, bool $staff): ?string
    {
        if ($staff) {
            return $item instanceof AppRecord
                ? AppRecordResource::getUrl('edit', ['record' => $item], isAbsolute: false, panel: 'admin')
                : EntryResource::getUrl('edit', ['record' => $item], isAbsolute: false, panel: 'admin');
        }

        $page = $pageId === null ? null : Page::query()->live()->find($pageId);

        if ($page !== null) {
            return ($this->homepage->isHomepage($page) ? '/' : '/'.$page->published_slug).'?'.http_build_query([$item->collection->key => $item->getKey()]);
        }

        $path = $item instanceof Entry && $item->isLive() ? $item->collection->entryPath((string) $item->published_slug) : null;

        return $path === null ? null : '/'.$path;
    }

    /**
     * @return Collection<int, User>
     */
    private function linked(AppRecord|Entry $item, string $key): Collection
    {
        $field = array_column($item->collection->fields(), null, 'key')[$key] ?? null;
        $target = $field === null ? null : $this->relationships->target($field);
        $ids = (array) ($this->values($item)[$key] ?? []);

        if ($target === null || $ids === []) {
            return new Collection;
        }

        $owners = $target->holdsRecords()
            ? AppRecord::query()->where('collection_id', $target->getKey())->whereKey($ids)->pluck('user_id')
            : Entry::query()->where('collection_id', $target->getKey())->whereKey($ids)->pluck('author_id');

        return User::query()->whereKey($owners->filter()->unique())->get()->toBase();
    }

    /**
     * Everything a message may say to this person.
     *
     * @return array<string, string|null>
     */
    private function words(AppRecord|Entry $item, User $user, bool $staff): array
    {
        $collection = $item->collection;
        $fields = $this->visible($collection, $item, $user, $staff);
        $open = $staff || $fields !== null;
        $title = $item instanceof Entry ? ($item->isLive() ? $item->published_title : $item->draft_title) : $item->name();
        $words = [
            'title' => $open ? $title : $collection->singular,
            'item_status' => $open && $item instanceof AppRecord ? (array_column($collection->app()['statuses'], 'label', 'key')[$item->status ?? ''] ?? null) : null,
            'recipient_name' => $user->name,
            'site_name' => $this->site->name(),
        ];
        $values = $this->fields->resolve(array_values($fields ?? []), $this->values($item));

        foreach ($fields ?? [] as $key => $field) {
            $value = $values[$key];
            $words[$key] = match (true) {
                $value === null => null,
                $field['type'] === 'relationship' => implode(', ', array_column($this->relationships->visible($field, (array) $value, $user, $staff), 'label')),
                $item instanceof AppRecord && in_array($field['type'], ['image', 'file'], true) => $item->files->firstWhere('id', $value)?->filename,
                default => $this->fields->text($field, $value),
            };
        }

        return $words;
    }

    /**
     * Fields the person may see, or null when they may not open the item at all.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function visible(ContentCollection $collection, AppRecord|Entry $item, User $user, bool $staff): ?array
    {
        if ($staff) {
            return array_column($collection->fields(), null, 'key');
        }

        if ($item instanceof AppRecord) {
            return $this->access->allows($user, $item, 'view') ? $this->records->readable($user, $collection, $item) : null;
        }

        // An entry for paying or chosen visitors only is not shown to others this way either.
        $open = $item->isLive() && in_array($item->publishedVersion?->get('visibility'), [ContentVisibility::Public->value, ContentVisibility::Unlisted->value], true) && ! $item->plans()->exists();

        return $open || $this->access->owns($user, $item) ? $collection->publicFields() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(AppRecord|Entry $item): array
    {
        return $item instanceof AppRecord ? $item->values : (array) ($item->publishedVersion ?? $item->draftVersion)?->get('values', []);
    }
}
