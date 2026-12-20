<?php

namespace App\Services\Search;

use App\Models\SearchDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Search with plain SQL on search_documents, so it works the same on SQLite,
 * MySQL and PostgreSQL. Every word must appear in the title, excerpt,
 * categories and tags, or text; title matches come first.
 */
class DatabaseSearch implements SearchEngine
{
    public const MAX_QUERY_LENGTH = 100;

    private const MAX_WORDS = 6;

    private const SNIPPET_LENGTH = 180;

    public function search(string $query, int $perPage, int $page, array $types, ?array $only = null): LengthAwarePaginator
    {
        $words = self::words($query);

        if ($words === [] || $types === [] || $only === []) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $search = SearchDocument::query()->whereIn('content_type', $types)->when($only !== null, fn (Builder $q) => $q->whereIn('content_id', $only));

        foreach ($words as $word) {
            $like = '%'.self::escape($word).'%';

            $search->where(function (Builder $q) use ($like): void {
                foreach (['title', 'excerpt', 'terms', 'body'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $phrase = '%'.self::escape(implode(' ', $words)).'%';
        $first = '%'.self::escape($words[0]).'%';

        $results = $search
            ->select(['id', 'content_type', 'content_id', 'slug', 'title', 'excerpt', 'body', 'published_at'])
            ->orderByRaw("CASE WHEN LOWER(title) LIKE ? ESCAPE '!' THEN 0 WHEN LOWER(title) LIKE ? ESCAPE '!' THEN 1 WHEN LOWER(terms) LIKE ? ESCAPE '!' THEN 2 ELSE 3 END", [$phrase, $first, $first])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($perPage, page: $page);

        $results->setCollection($results->getCollection()->map(fn (SearchDocument $doc) => new SearchResult(
            type: $doc->content_type,
            id: $doc->content_id,
            slug: $doc->slug,
            title: $doc->title,
            snippet: $this->snippet($doc, $words),
            publishedAt: $doc->published_at,
        )));

        return $results;
    }

    /**
     * The lower-case words of a query (two letters or more, up to six).
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        $query = mb_strtolower(Str::limit(trim($query), self::MAX_QUERY_LENGTH, ''));
        $words = preg_split('/[\s,]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique(array_filter($words, fn (string $w) => mb_strlen($w) >= 2))), 0, self::MAX_WORDS);
    }

    /**
     * The excerpt, or the text around the first matching word.
     *
     * @param  list<string>  $words
     */
    private function snippet(SearchDocument $doc, array $words): ?string
    {
        if (filled($doc->excerpt)) {
            return Str::limit((string) $doc->excerpt, self::SNIPPET_LENGTH);
        }

        $body = (string) $doc->body;

        if ($body === '') {
            return null;
        }

        $position = null;

        foreach ($words as $word) {
            $found = mb_stripos($body, $word);

            if ($found !== false) {
                $position = $found;
                break;
            }
        }

        $start = max(0, ($position ?? 0) - 60);
        $snippet = mb_substr($body, $start, self::SNIPPET_LENGTH);

        return ($start > 0 ? '…' : '').trim($snippet).($start + self::SNIPPET_LENGTH < mb_strlen($body) ? '…' : '');
    }

    /**
     * Treat %, _ and the escape character itself as plain text in LIKE.
     */
    private static function escape(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
