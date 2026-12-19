<?php

namespace App\Services\Website;

use App\Models\Entry;
use App\Models\Redirect;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\ReservedSlugs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Redirect management (brief §14.6).
 *
 * Redirects only answer requests that would otherwise be a 404 (see
 * RedirectMissingPages), so a live page always wins over a stale redirect.
 * Chains are collapsed when saved: A → B plus B → C is stored as A → C and
 * B → C, so every redirect is a single hop.
 */
class Redirects
{
    public const CACHE = 'website:redirects';

    public const STATUSES = [301 => '301 Permanent', 302 => '302 Temporary'];

    /** Content areas that live under a reserved first segment. */
    private const CONTENT_PREFIXES = ['blog'];

    public function __construct(
        private readonly ReservedSlugs $reserved,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Drop the cached table now and again once the transaction commits, so
     * a request in between cannot keep the old table cached for good.
     */
    public static function flush(): void
    {
        Cache::forget(self::CACHE);
        DB::afterCommit(fn () => Cache::forget(self::CACHE));
    }

    // ---------------------------------------------------------------------
    // Lookup
    // ---------------------------------------------------------------------

    /**
     * The enabled redirect for a request path, from a cached table.
     *
     * @return array{id: int, destination: string, status: int}|null
     */
    public function find(string $path): ?array
    {
        /** @var array<string, array{id: int, destination: string, status: int}> $table */
        $table = Cache::rememberForever(self::CACHE, fn () => Redirect::query()
            ->where('is_enabled', true)
            ->get(['id', 'source_path', 'destination', 'status_code'])
            ->mapWithKeys(fn (Redirect $redirect) => [$redirect->source_path => [
                'id' => $redirect->id,
                'destination' => $redirect->destination,
                'status' => $redirect->status_code,
            ]])
            ->all());

        return $table[$this->normalizePath($path)] ?? null;
    }

    public function recordHit(int $id): void
    {
        // A plain query: no model events, so the cached table stays put.
        Redirect::query()->whereKey($id)->update(['hits' => DB::raw('hits + 1'), 'last_hit_at' => now()]);
    }

    // ---------------------------------------------------------------------
    // Saving
    // ---------------------------------------------------------------------

    /**
     * @param  array{source_path?: mixed, destination?: mixed, status_code?: mixed, is_enabled?: mixed}  $data
     *
     * @throws ValidationException
     */
    public function save(User $actor, array $data, ?Redirect $redirect = null): Redirect
    {
        Gate::forUser($actor)->authorize($redirect ? 'update' : 'create', $redirect ?? Redirect::class);

        $errors = $this->errors($data, $redirect);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $source = $this->normalizePath((string) $data['source_path']);
        $destination = $this->finalDestination($this->normalizeDestination((string) $data['destination']));

        return DB::transaction(function () use ($actor, $data, $redirect, $source, $destination) {
            $redirect ??= new Redirect(['created_by' => $actor->getKey()]);
            $redirect->fill([
                'source_path' => $source,
                'destination' => $destination,
                'status_code' => (int) ($data['status_code'] ?? 301),
                'is_enabled' => (bool) ($data['is_enabled'] ?? true),
            ])->save();

            $this->collapseInto($source, $destination, $redirect->id);
            $this->audit->record('redirect.saved', $actor, $redirect, ['source' => $source, 'destination' => $destination]);

            return $redirect;
        });
    }

    public function delete(User $actor, Redirect $redirect): void
    {
        Gate::forUser($actor)->authorize('delete', $redirect);

        $redirect->delete();
        $this->audit->record('redirect.deleted', $actor, null, ['source' => $redirect->source_path, 'destination' => $redirect->destination]);
    }

    /**
     * Problems with a redirect, keyed by field. Empty when it can be saved.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public function errors(array $data, ?Redirect $redirect = null): array
    {
        $errors = [];
        $source = $this->normalizePath((string) ($data['source_path'] ?? ''));
        $destination = $this->normalizeDestination((string) ($data['destination'] ?? ''));

        if (trim((string) ($data['source_path'] ?? '')) === '' || $source === '/') {
            $errors['source_path'] = 'Enter the old address, such as /old-page.';
        } elseif (! $this->isOwnAddress((string) $data['source_path'])) {
            $errors['source_path'] = 'Only addresses on this website can be redirected.';
        } elseif ($this->isReserved($source)) {
            $errors['source_path'] = 'This address belongs to the application and cannot be redirected.';
        } elseif (Redirect::query()->where('source_path', $source)->when($redirect, fn ($q) => $q->whereKeyNot($redirect->id))->exists()) {
            $errors['source_path'] = 'A redirect from this address already exists.';
        }

        if ($destination === null) {
            $errors['destination'] = 'Enter a path on this site (/new-page) or a full https:// address.';
        } elseif (! isset($errors['source_path']) && $this->createsLoop($source, $destination)) {
            $errors['destination'] = 'This would send visitors in a loop back to the old address.';
        }

        if (! in_array((int) ($data['status_code'] ?? 301), array_keys(self::STATUSES), true)) {
            $errors['status_code'] = 'Choose 301 or 302.';
        }

        return $errors;
    }

    // ---------------------------------------------------------------------
    // Slug changes
    // ---------------------------------------------------------------------

    /**
     * After a published page, post or entry moves to a new slug, its old address
     * redirects permanently to the new one (and so do older redirects that
     * pointed at the old address).
     */
    public function forSlugChange(string $contentType, ?string $previousSlug, string $slug, ?int $contentId = null): void
    {
        if ($previousSlug === null || $previousSlug === $slug) {
            return;
        }

        $old = $this->contentPath($contentType, $previousSlug, $contentId);
        $new = $this->contentPath($contentType, $slug, $contentId);

        // An entry of a collection without pages has no address to redirect.
        if ($old === null || $new === null) {
            return;
        }

        DB::transaction(function () use ($old, $new) {
            // The content lives at the new address now; a redirect from there would only build chains.
            Redirect::query()->where('source_path', $new)->delete();

            Redirect::query()->updateOrCreate(
                ['source_path' => $old],
                ['destination' => $new, 'status_code' => 301, 'is_enabled' => true, 'automatic' => true],
            );

            $this->collapseInto($old, $new);
        });
    }

    public function contentPath(string $contentType, string $slug, ?int $contentId = null): ?string
    {
        if ($contentType === Entry::contentType()) {
            $path = Entry::query()->withTrashed()->with('collection')->find($contentId)?->collection->entryPath($slug);

            return $path === null ? null : '/'.$path;
        }

        return $contentType === 'post' ? '/blog/'.$slug : '/'.$slug;
    }

    // ---------------------------------------------------------------------
    // Paths
    // ---------------------------------------------------------------------

    /**
     * "/Old-Page/" and "https://this-site/old-page?x" both become "/old-page".
     */
    public function normalizePath(string $value): string
    {
        $path = (string) (parse_url(trim($value), PHP_URL_PATH) ?? '');
        $path = rawurldecode($path);
        $path = '/'.trim((string) preg_replace('#/+#', '/', $path), '/');

        return mb_strtolower($path);
    }

    /**
     * A path on this site (kept with its query string) or an http(s) URL.
     * Null for anything else: javascript:, data:, protocol-relative //host.
     */
    public function normalizeDestination(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 2048 || preg_match('/[\s<>"]/', $value)) {
            return null;
        }

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            $query = parse_url($value, PHP_URL_QUERY);
            $fragment = parse_url($value, PHP_URL_FRAGMENT);

            return $this->normalizePath($value).($query ? '?'.$query : '').($fragment ? '#'.$fragment : '');
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        // A full address on this site is stored as a path.
        if ($this->isOwnHost((string) parse_url($value, PHP_URL_HOST))) {
            $query = parse_url($value, PHP_URL_QUERY);

            return $this->normalizePath($value).($query ? '?'.$query : '');
        }

        return $value;
    }

    private function isOwnAddress(string $value): bool
    {
        $host = parse_url(trim($value), PHP_URL_HOST);

        return $host === null || $host === false || $this->isOwnHost($host);
    }

    private function isOwnHost(string $host): bool
    {
        return strcasecmp($host, (string) parse_url((string) config('app.url'), PHP_URL_HOST)) === 0
            || (! app()->runningInConsole() && strcasecmp($host, request()->getHost()) === 0);
    }

    private function isReserved(string $path): bool
    {
        $first = explode('/', ltrim($path, '/'))[0];

        return ! in_array($first, self::CONTENT_PREFIXES, true) && $this->reserved->isReserved($first);
    }

    // ---------------------------------------------------------------------
    // Chains and loops
    // ---------------------------------------------------------------------

    private function pathOf(string $destination): ?string
    {
        return str_starts_with($destination, '/') ? $this->normalizePath($destination) : null;
    }

    /**
     * Follows existing redirects from $destination; true when they lead
     * back to $source.
     */
    private function createsLoop(string $source, string $destination): bool
    {
        $seen = [];
        $path = $this->pathOf($destination);

        while ($path !== null && ! isset($seen[$path])) {
            if ($path === $source) {
                return true;
            }

            $seen[$path] = true;
            $next = Redirect::query()->where('source_path', $path)->value('destination');
            $path = is_string($next) ? $this->pathOf($next) : null;
        }

        return false;
    }

    /**
     * The end of the chain that starts at $destination.
     */
    private function finalDestination(string $destination): string
    {
        $seen = [];

        while (($path = $this->pathOf($destination)) !== null && ! isset($seen[$path])) {
            $seen[$path] = true;
            $next = Redirect::query()->where('source_path', $path)->value('destination');

            if (! is_string($next)) {
                break;
            }

            $destination = $next;
        }

        return $destination;
    }

    /**
     * Redirects that pointed at $source now point straight at $destination.
     */
    private function collapseInto(string $source, string $destination, ?int $except = null): void
    {
        Redirect::query()
            ->where('destination', $source)
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->where('source_path', '!=', $this->pathOf($destination) ?? '')
            ->get()
            ->each(fn (Redirect $redirect) => $redirect->update(['destination' => $destination]));
    }
}
