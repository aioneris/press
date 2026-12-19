<?php

namespace App\Services\Apps;

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\CollectionLink;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see and change what members make in the app. Each collection
 * lists rules for each ability, and one that matches is enough:
 *
 *   everyone       guests too
 *   members        anyone signed in with a confirmed account
 *   role:employer  members with that app role
 *   owner          the member it belongs to
 *   linked:job     the owner of what the field "job" links to
 *
 * Staff with the matching permission (view_any_record and so on) always
 * pass. No rules, or a rule for a role or field that is gone, means staff
 * only. Rules run inside the query (constrain()), and a single record is
 * checked with that same query, so a list, a count and a page never differ.
 */
class AccessRules
{
    public const PATTERN = '/^(?:everyone|members|owner|(?:role|linked):[a-z][a-z0-9_]{0,39})$/';

    public const ABILITIES = ['view', 'create', 'update', 'delete'];

    private const PERMISSIONS = ['view' => 'view_any_record', 'create' => 'create_record', 'update' => 'update_record', 'delete' => 'delete_record'];

    /** @var array<int, list<string>> App role keys by user. */
    private array $roles = [];

    /**
     * The person the rules see: a signed-in account that is confirmed and
     * allowed in. Anyone else counts as a guest.
     */
    public static function member(?User $user): ?User
    {
        return $user !== null && Features::apps() && $user->hasVerifiedEmail() && Features::signInBlockedReason($user) === null ? $user : null;
    }

    /**
     * Whether what this person sends is checked like a stranger's: no
     * account, or one that is not confirmed yet.
     */
    public function isGuest(?User $user): bool
    {
        return self::member($user) === null && ! $this->staff($user, 'create');
    }

    /**
     * Whether the person works with every record because of their staff role.
     */
    public function staff(?User $user, string $ability): bool
    {
        return $user !== null && Gate::forUser($user)->allows(self::PERMISSIONS[$ability]);
    }

    public function canCreate(?User $user, ContentCollection $collection): bool
    {
        if (! Features::apps()) {
            return false;
        }

        if ($collection->holdsRecords() && $this->staff($user, 'create')) {
            return true;
        }

        foreach ($collection->app()['access']['create'] as $rule) {
            // An entry needs an author, so guests never make one.
            if ($this->general($rule, $user) && ($collection->holdsRecords() || self::member($user) !== null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Limit a query on app_records of one collection to those the person
     * may view, update or delete.
     *
     * @param  Builder<AppRecord>  $query
     * @return Builder<AppRecord>
     */
    public function constrain(Builder $query, ContentCollection $collection, ?User $user, string $ability = 'view'): Builder
    {
        $query->where('app_records.collection_id', $collection->getKey());

        if (! Features::apps()) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->staff($user, $ability)) {
            return $query;
        }

        // Some statuses close a record to everyone but staff.
        $locked = $ability === 'view' ? [] : array_column(array_filter($collection->app()['statuses'], fn (array $status) => $status['locked']), 'key');

        if ($locked !== []) {
            $query->where(fn (Builder $q) => $q->whereNull('app_records.status')->orWhereNotIn('app_records.status', $locked));
        }

        return $this->matching($query, $collection->app()['access'][$ability] ?? [], $user);
    }

    /**
     * Keep only the records for which one of these rules matches: what
     * matches() answers for a single record, inside the query.
     *
     * @param  Builder<AppRecord>  $query
     * @param  list<string>  $rules
     * @return Builder<AppRecord>
     */
    public function matching(Builder $query, array $rules, ?User $user): Builder
    {
        foreach ($rules as $rule) {
            if ($this->general($rule, $user)) {
                return $query;
            }
        }

        $member = self::member($user);
        $rows = array_filter($rules, fn (string $rule) => $rule === 'owner' || str_starts_with($rule, 'linked:'));

        if ($member === null || $rows === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $any) use ($rows, $member): void {
            foreach ($rows as $rule) {
                $rule === 'owner'
                    ? $any->orWhere('app_records.user_id', $member->getKey())
                    : $any->orWhereIn('app_records.id', $this->linkedTo($member, substr($rule, 7))->select('source_id'));
            }
        });
    }

    public function allows(?User $user, AppRecord $record, string $ability): bool
    {
        return $this->constrain(AppRecord::query()->whereKey($record->getKey()), $record->collection, $user, $ability)->exists();
    }

    /**
     * Whether a member may change or take down an entry. Staff use the
     * admin panel, so their permissions do not count here.
     */
    public function allowsEntry(?User $user, Entry $entry, string $ability): bool
    {
        if (! Features::apps() || ! in_array($ability, ['update', 'delete'], true) || $entry->trashed() || $entry->isArchived()) {
            return false;
        }

        foreach ($entry->collection->app()['access'][$ability] as $rule) {
            if ($this->general($rule, $user) || ($rule === 'owner' && $this->owns($user, $entry))) {
                return self::member($user) !== null;
            }
        }

        return false;
    }

    /**
     * Whether any of these rules matches for one record or entry: who sees a
     * field, who may change it, or who may move a status on.
     *
     * @param  list<string>  $rules
     */
    public function matches(array $rules, ?User $user, AppRecord|Entry|null $item): bool
    {
        foreach ($rules as $rule) {
            $matches = match (true) {
                $rule === 'owner' => $item !== null && $this->owns($user, $item),
                str_starts_with($rule, 'linked:') => $item instanceof AppRecord && ($member = self::member($user)) !== null
                    && $this->linkedTo($member, substr($rule, 7))->where('source_id', $item->getKey())->exists(),
                default => $this->general($rule, $user),
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    public function owns(?User $user, AppRecord|Entry $item): bool
    {
        $member = self::member($user);
        $owner = $item instanceof AppRecord ? $item->user_id : $item->author_id;

        return $member !== null && $owner !== null && (int) $owner === (int) $member->getKey();
    }

    /**
     * @return list<string>
     */
    public function roles(?User $user): array
    {
        $member = self::member($user);

        return $member === null ? [] : $this->roles[$member->getKey()] ??= $member->appRoles()->pluck('key')->all();
    }

    /**
     * Rules that do not depend on the record.
     */
    private function general(string $rule, ?User $user): bool
    {
        return match (true) {
            $rule === 'everyone' => true,
            $rule === 'members' => self::member($user) !== null,
            str_starts_with($rule, 'role:') => in_array(substr($rule, 5), $this->roles($user), true),
            default => false,
        };
    }

    /**
     * Links of a record's field to something this member owns.
     *
     * @return Builder<CollectionLink>
     */
    private function linkedTo(User $member, string $field): Builder
    {
        return CollectionLink::query()
            ->where('source_type', AppRecord::TYPE)
            ->where('field_key', $field)
            ->where(fn (Builder $target) => $target
                ->where(fn (Builder $q) => $q->where('target_type', Entry::contentType())
                    ->whereIn('target_id', Entry::query()->where('author_id', $member->getKey())->select('id')))
                ->orWhere(fn (Builder $q) => $q->where('target_type', AppRecord::TYPE)
                    ->whereIn('target_id', AppRecord::query()->where('user_id', $member->getKey())->select('id'))));
    }

    /**
     * Rules to choose from for one ability, in words.
     *
     * @param  list<array<string, mixed>>  $fields  Saved fields of the collection.
     * @param  'view'|'create'|'change'  $use
     * @return array<string, string>
     */
    public static function options(string $kind, array $fields, string $use): array
    {
        $records = $kind === ContentCollection::KIND_RECORD;
        $options = [];

        if ($records && $use !== 'change') {
            $options['everyone'] = 'Everyone, signed in or not';
        }

        if ($records || $use === 'create') {
            $options['members'] = 'Anyone signed in';
        }

        foreach (AppRole::query()->orderBy('name')->get() as $role) {
            $options["role:{$role->key}"] = "Role: {$role->name}";
        }

        if ($use === 'create') {
            return $options;
        }

        $options['owner'] = 'The person who made it';

        foreach ($records ? $fields : [] as $field) {
            if ($field['type'] === 'relationship') {
                $options["linked:{$field['key']}"] = "The owner of the linked “{$field['label']}”";
            }
        }

        return $options;
    }
}
