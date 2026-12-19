<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\Entry;
use App\Services\Search\DatabaseSearch;
use App\Services\Search\SearchEngine;
use App\Services\Search\SearchResult;
use App\Services\Website\Homepage;
use App\Services\Website\Seo;
use App\Support\Features;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * /search: public site search over live, public pages, posts and entries. Results
 * pages are not indexed by search engines.
 */
class SearchController extends Controller
{
    private const PER_PAGE = 10;

    public function __construct(
        private readonly SearchEngine $engine,
        private readonly Homepage $homepage,
        private readonly Seo $seo,
    ) {}

    public function __invoke(Request $request): Response
    {
        $query = trim(mb_substr((string) $request->query('q', ''), 0, DatabaseSearch::MAX_QUERY_LENGTH));
        $page = max(1, (int) $request->query('page', 1));
        $types = ['page', ...(Features::module('blog') ? ['post'] : []), ...(Features::module('collections') ? ['entry'] : [])];
        $results = $this->engine->search($query, self::PER_PAGE, $page, $types)->withPath(route('website.search'))->appends(['q' => $query]);
        $homeId = $this->homepage->configuredId();
        $entries = Entry::query()->with('collection')->whereKey($results->getCollection()->where('type', 'entry')->pluck('id'))->get()->keyBy('id');

        $this->seo->page([
            'title' => $query === '' ? __('Search') : __('Search results for “:query”', ['query' => $query]),
            'canonical' => route('website.search'),
            'noindex' => true,
        ]);

        return Inertia::render('website/search', [
            'query' => $query,
            'document_title' => $this->seo->title(),
            'results' => [
                'data' => $results->getCollection()->map(fn (SearchResult $result) => [
                    'id' => $result->type.'-'.$result->id,
                    'type' => match ($result->type) {
                        'post' => __('Post'),
                        'entry' => $entries->get($result->id)->collection->singular ?? __('Page'),
                        default => __('Page'),
                    },
                    'title' => $result->title,
                    'url' => match (true) {
                        $result->type === 'post' => route('blog.show', ['slug' => $result->slug]),
                        $result->type === 'page' && $result->id === $homeId => url('/'),
                        default => url('/'.$result->slug),
                    },
                    'snippet' => $result->snippet,
                    'published_at' => $result->type === 'post' ? $result->publishedAt?->toIso8601String() : null,
                ])->values()->all(),
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'total' => $results->total(),
                'prev_url' => $results->previousPageUrl(),
                'next_url' => $results->nextPageUrl(),
            ],
        ])->withViewData(['seo' => $this->seo->toArray()])->toResponse($request);
    }
}
