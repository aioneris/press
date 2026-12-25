<?php

namespace App\Services\Apps;

use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Services\Collections\EntryContext;
use App\Services\Collections\EntryListings;
use App\Services\Collections\EntryQuery;
use App\Services\Forms\Captcha;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Data for the blocks an app is made of: a form to add something, a list
 * of it, one item with what can be done to it, and totals (RecordTotals). Everything comes from
 * the access rules, for the person asking, so nothing here may be cached.
 *
 * An item is opened by the collection's key in the address, such as
 * /my-applications?applications=12.
 */
class AppBlocks
{
    public const TYPES = ['record_form', 'record_list', 'record_detail', 'record_numbers', 'record_chart'];

    /** @var array<string, ContentCollection|null> */
    private array $collections = [];

    public function __construct(
        private readonly AccessRules $access,
        private readonly Records $records,
        private readonly RecordQuery $query,
        private readonly RecordTotals $totals,
        private readonly ItemPresenter $items,
        private readonly MemberFields $controls,
        private readonly EntryListings $listings,
        private readonly FormTokens $tokens,
        private readonly Captcha $captcha,
        private readonly Relationships $relationships,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The block's validated data.
     * @return array<string, mixed>|null
     */
    public function form(array $data, string $blockId, ?EntryContext $current, Request $request, bool $preview = false): ?array
    {
        $collection = $this->collection($data['collection']);

        if ($collection === null) {
            return null;
        }

        $user = $request->user();
        $shown = ['heading' => $data['heading'], 'intro' => $data['intro'], 'notice' => null, 'form' => null];

        if (! $preview && ! $this->access->canCreate($user, $collection)) {
            $notice = $this->notice($collection, $user);

            return $notice === null ? null : ['notice' => $notice] + $shown;
        }

        $fields = $collection->holdsRecords()
            ? $this->records->writable($user, $collection, null, $preview)
            : $collection->publicFields();
        $fields = array_filter($fields, fn (array $field) => $field['public']);
        $presets = [];

        // On an entry's own page, the form is about that entry.
        foreach ($current === null ? [] : $fields as $key => $field) {
            if ($field['target'] === $current->collection->key) {
                $presets[$key] = [$current->entry->getKey()];
                unset($fields[$key]);

                if (! $preview && ($member = AccessRules::member($user)) !== null && $this->relationships->taken($member->getKey(), $collection, $field, $presets[$key])) {
                    return ['notice' => ['text' => __('You have already sent one for this.'), 'link' => ['label' => __('Open my account'), 'url' => route('website.account', absolute: false)]]] + $shown;
                }
            }
        }

        return ['form' => $this->inputs($collection, $fields, $data['field_keys'], null, $user, [
            'presets' => $presets, 'block' => $blockId, 'message' => $data['success_message'], 'next' => $data['next_url'],
        ], $data['submit_label'] ?: ($collection->holdsRecords() ? __('Send') : __('Send for approval')), $preview)] + $shown;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $opens  Collections the same page shows single items of.
     * @return array<string, mixed>|null
     */
    public function list(array $data, string $listId, ?EntryContext $current, Request $request, array $opens): ?array
    {
        $collection = $this->collection($data['collection']);

        if ($collection === null) {
            return null;
        }

        $user = $request->user();
        $records = $collection->holdsRecords();
        $prefix = str_replace('-', '_', $listId).'_';
        $input = fn (string $name): ?string => is_string($value = $request->query($prefix.$name)) && trim($value) !== '' ? mb_substr(trim($value), 0, 100) : null;

        $search = $data['search'] ? $input('q') : null;
        $filters = $records ? $this->listings->filters($collection, $data['filter_keys'], $prefix, $input) : [];
        $active = [];

        foreach ($filters as $filter) {
            $active[$filter['key']] = array_filter(['is' => $filter['value'], 'min' => $filter['min'], 'max' => $filter['max']], fn ($value) => $value !== null);
        }

        $statuses = $records ? array_column($collection->app()['statuses'], 'label', 'key') : [];
        $status = $data['status'];

        if ($data['status_filter'] && $status === null && $statuses !== []) {
            $status = isset($statuses[$input('_status') ?? '']) ? $input('_status') : null;
            $filters = [['key' => '_status', 'label' => __('Status'), 'control' => 'select', 'options' => array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($statuses), $statuses), 'value' => $status, 'min' => null, 'max' => null], ...$filters];
        }

        $sorts = $records && $data['sort_choice'] ? $this->query->sorts($collection) : [];
        $sort = isset($sorts[$input('sort') ?? '']) ? $input('sort') : $data['sort'];
        $page = $data['paginate'] ? (int) ($input('page') ?? 1) : 1;

        $found = $records ? $this->query->paginate($collection, $user, [
            'mine' => $data['scope'] === 'mine',
            'status' => $status,
            'search' => $search,
            'filters' => $active,
            'sort' => $sort,
            'linked' => $data['linked'] && $current !== null ? ['type' => Entry::contentType(), 'id' => $current->entry->getKey()] : null,
        ], (int) $data['count'], $page) : $this->ownEntries($collection, $user, $search, $sort, (int) $data['count'], $page);

        $filtered = $search !== null || array_filter($active) !== [] || ($status !== null && $data['status'] === null);

        // Somebody who can have nothing here has no use for an empty list.
        if ($found->total() === 0 && ! $filtered && AccessRules::member($user) === null) {
            return null;
        }

        $detail = $data['detail_url'] ?: (in_array($collection->key, $opens, true) ? $this->here($request) : null);
        // One query for all rows, not one for each.
        $items = $records ? AppRecord::query()->getModel()->newCollection($found->items())->loadMissing('files') : Entry::query()->getModel()->newCollection($found->items())->loadMissing(['draftVersion', 'publishedVersion']);

        if ($data['field_keys'] !== []) {
            $this->items->prepare($collection, $items, $user, $data['field_keys']);
        }

        return [
            'variant' => $data['variant'],
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'items' => $items->map(fn (AppRecord|Entry $item) => [
                'id' => $item->getKey(),
                'title' => $this->items->name($item),
                'url' => $detail !== null ? self::address($detail, $collection, $item->getKey()) : $this->items->liveUrl($collection, $item),
                'status' => $data['show_status'] ? $this->items->status($item) : null,
                'date' => $data['show_date'] ? self::date($item) : null,
                'fields' => $data['field_keys'] === [] ? [] : $this->items->fields($item, $user, $data['field_keys']),
            ])->values()->all(),
            'empty_text' => $filtered ? __('Nothing matches. Try fewer filters or other words.') : ($data['empty_text'] ?: __('Nothing here yet.')),
            'total' => $found->total(),
            'filtered' => $filtered,
            'param' => $prefix,
            'controls' => [
                'search' => $data['search'] ? ['value' => $search ?? ''] : null,
                'filters' => $filters,
                'sort' => $sorts === [] ? null : ['value' => $sort, 'options' => array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($sorts), $sorts)],
            ],
            'pages' => $data['paginate'] && $found->lastPage() > 1 ? ['current' => $found->currentPage(), 'last' => $found->lastPage()] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function detail(array $data, string $blockId, Request $request): ?array
    {
        $collection = $this->collection($data['collection']);

        if ($collection === null || ! $request->query->has($collection->key)) {
            return null;
        }

        $user = $request->user();
        $item = $this->opened($collection, $user, $request);
        $back = $this->here($request);

        if ($item === null) {
            // The same answer whether it never existed or belongs to somebody else.
            return ['heading' => $data['heading'], 'back_url' => $back, 'item' => null];
        }

        $records = $item instanceof AppRecord;
        $can = fn (string $ability): bool => $user !== null && ($records ? $this->access->allows($user, $item, $ability) : $this->access->allowsEntry($user, $item, $ability));
        $edit = null;

        if ($data['allow_edit'] && $can('update')) {
            $fields = $records ? $this->records->writable($user, $collection, $item) : $collection->publicFields();
            $only = $data['field_keys'] === [] ? [] : [...($records ? [] : MemberEntries::BUILT_IN), ...$data['field_keys']];
            $edit = $this->inputs($collection, $fields, $only, $item, $user, [
                'item' => $item->getKey(), 'lock' => $item->lock_version, 'block' => $blockId,
            ], $records ? __('Save changes') : __('Send for approval'));
            $edit = $edit['fields'] === [] ? null : $edit;
        }

        $closed = array_column(array_filter($collection->app()['statuses'], fn (array $status) => $status['locked']), 'key');

        return ['heading' => $data['heading'], 'back_url' => $back, 'item' => [
            'id' => $item->getKey(),
            'title' => $this->items->name($item),
            'status' => $this->items->status($item),
            'date' => self::date($item),
            'note' => $item instanceof Entry && $this->access->owns($user, $item) ? MemberEntries::note($item) : null,
            'fields' => $this->items->fields($item, $user, $data['field_keys']),
            'live_url' => $this->items->liveUrl($collection, $item),
            'lock_version' => $item->lock_version,
            'moves' => $records ? array_map(fn (array $move) => ['key' => $move['key'], 'label' => $move['label'], 'closes' => $this->access->owns($user, $item) && in_array($move['to'], $closed, true)], $this->records->moves($user, $item)) : [],
            'move_action' => route('website.app.move', ['collection' => $collection->key, 'item' => $item->getKey()], false),
            'edit' => $edit,
            'delete_action' => $data['allow_delete'] && $can('delete') ? route('website.app.delete', ['collection' => $collection->key, 'item' => $item->getKey()], false) : null,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function numbers(array $data, ?EntryContext $current, Request $request): ?array
    {
        $collection = $this->collection($data['collection']);

        if ($collection === null || ! $collection->holdsRecords() || $this->seesNothing($collection, $request->user())) {
            return null;
        }

        $items = [];

        foreach ($data['items'] as $item) {
            $number = $this->totals->number($collection, $request->user(), $item, $this->within($data, $current));
            $number === null ?: $items[] = ['label' => $item['label']] + $number;
        }

        return $items === [] ? null : ['heading' => $data['heading'], 'intro' => $data['intro'], 'items' => $items];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function chart(array $data, ?EntryContext $current, Request $request): ?array
    {
        $collection = $this->collection($data['collection']);

        if ($collection === null || ! $collection->holdsRecords() || $this->seesNothing($collection, $request->user())) {
            return null;
        }

        $groups = $this->totals->groups($collection, $request->user(), $data, $this->within($data, $current));

        return $groups === null ? null : [
            // Only time runs on: a line between choices would mean nothing.
            'variant' => $data['variant'] === 'line' && ! $groups['dates'] ? 'bars' : $data['variant'],
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'empty_text' => $data['empty_text'] ?: __('Nothing here yet.'),
            'download' => $data['download'] ? $collection->key.'-'.trim($data['group'], '_') : null,
        ] + $groups;
    }

    /**
     * Which records a block's totals are about.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function within(array $data, ?EntryContext $current): array
    {
        return [
            'mine' => $data['scope'] === 'mine',
            'linked' => $data['linked'] && $current !== null ? ['type' => Entry::contentType(), 'id' => $current->entry->getKey()] : null,
        ];
    }

    /**
     * Guests a collection shows nothing to have no use for a row of zeros.
     */
    private function seesNothing(ContentCollection $collection, ?User $user): bool
    {
        return AccessRules::member($user) === null && ! $this->query->build($collection, $user)->exists();
    }

    /**
     * The item of a collection the address asks for, if this person may
     * see it. Entries only for their author and others who may change them.
     */
    public function opened(ContentCollection $collection, ?User $user, Request $request): AppRecord|Entry|null
    {
        $id = $request->query($collection->key);

        if (! is_string($id) || ! ctype_digit($id) || strlen($id) > 15) {
            return null;
        }

        if ($collection->holdsRecords()) {
            return $this->query->find($collection, $user, (int) $id);
        }

        $entry = $collection->entries()->whereKey((int) $id)->first()?->setRelation('collection', $collection);

        return $entry !== null && ($this->access->owns($user, $entry) || $this->access->allowsEntry($user, $entry, 'update')) ? $entry : null;
    }

    public function collection(?string $key): ?ContentCollection
    {
        if (! Features::apps() || $key === null) {
            return null;
        }

        return $this->collections[$key] ??= ContentCollection::query()->with('schema')->where('key', $key)->first();
    }

    // ---------------------------------------------------------------------

    /**
     * A form for an item, or a new one.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $only
     * @param  array<string, mixed>  $sealed
     * @return array<string, mixed>
     */
    private function inputs(ContentCollection $collection, array $fields, array $only, AppRecord|Entry|null $item, ?User $user, array $sealed, string $submit, bool $preview = false): array
    {
        $records = $collection->holdsRecords();
        $draft = $item instanceof Entry ? (array) $item->draftVersion?->content : [];
        $values = $item instanceof AppRecord ? (array) $item->values : (array) ($draft['values'] ?? []);

        if (! $records) {
            $fields = MemberFields::builtIn($collection) + $fields;
            $values += ['title' => $draft['title'] ?? null, 'summary' => $draft['excerpt'] ?? null, 'image' => $draft['featured_image_id'] ?? null];
        }

        if ($only !== []) {
            // A field that has to be filled in is always asked for, or the form could never be sent.
            $fields = array_filter($fields, fn (array $field) => $field['required'] || in_array($field['key'], $only, true));
            $fields = array_replace(array_intersect_key(array_flip($only), $fields), $fields);
        }

        $guest = $this->access->isGuest($user);

        return [
            'action' => route('website.app.save', absolute: false),
            'token' => $preview ? null : $this->tokens->seal(['collection' => $collection->key, 'fields' => array_keys($fields)] + $sealed, $user),
            'fields' => $this->controls->controls($fields, $values, $user, $records),
            'submit_label' => $submit,
            'guest' => $guest,
            'captcha_site_key' => $guest && $this->captcha->enabled() ? $this->captcha->siteKey() : null,
        ];
    }

    /**
     * What somebody who cannot use a form is told, or null when there is
     * nothing they could do about it.
     *
     * @return array{text: string, link: array{label: string, url: string}|null}|null
     */
    private function notice(ContentCollection $collection, ?User $user): ?array
    {
        $rules = $collection->app()['access']['create'];

        if ($rules === []) {
            return null;
        }

        if ($user === null) {
            return ['text' => __('Sign in to continue.'), 'link' => ['label' => __('Sign in'), 'url' => route('website.app.sign-in', ['to' => request()->getRequestUri()], false)]];
        }

        if (! $user->hasVerifiedEmail()) {
            return ['text' => __('Confirm your email address to continue.'), 'link' => ['label' => __('Confirm email'), 'url' => route('website.account', absolute: false)]];
        }

        $joinable = app(AppRoles::class)->joinable($user)->first(fn ($role) => in_array("role:{$role->key}", $rules, true));

        return $joinable === null ? null : ['text' => __('This is for members with the role “:role”. You can add it to your account.', ['role' => $joinable->name]), 'link' => ['label' => __('Open my account'), 'url' => route('website.account', absolute: false)]];
    }

    /**
     * @return LengthAwarePaginator<int, Entry>
     */
    private function ownEntries(ContentCollection $collection, ?User $user, ?string $search, string $sort, int $perPage, int $page): LengthAwarePaginator
    {
        $member = AccessRules::member($user);
        $perPage = max(1, min(EntryQuery::MAX_PER_PAGE, $perPage));
        $query = Entry::query()->where('collection_id', $collection->getKey())
            ->when($member === null, fn (Builder $q) => $q->whereRaw('1 = 0'), fn (Builder $q) => $q->where('author_id', $member?->getKey()))
            // ILIKE on PostgreSQL, whose LIKE minds capitals; MySQL's and SQLite's do not.
            ->when($search !== null, fn (Builder $q) => $q->whereRaw('draft_title '.($q->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE')." ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $search).'%']));
        $total = (clone $query)->count();
        $page = max(1, min($page, (int) ceil($total / $perPage)));

        return new LengthAwarePaginator(
            $query->orderBy('id', $sort === 'oldest' ? 'asc' : 'desc')->forPage($page, $perPage)->get()->each(fn (Entry $entry) => $entry->setRelation('collection', $collection)),
            $total, $perPage, $page,
        );
    }

    private function here(Request $request): string
    {
        return '/'.ltrim($request->path(), '/');
    }

    private static function address(string $url, ContentCollection $collection, int $id): string
    {
        [$path, $fragment] = [...explode('#', $url, 2), null];

        return $path.(str_contains($path, '?') ? '&' : '?').$collection->key.'='.$id.($fragment === null ? '' : '#'.$fragment);
    }

    private static function date(AppRecord|Entry $item): ?string
    {
        return $item->created_at?->toIso8601String();
    }
}
