<?php

namespace App\Http\Controllers\Website;

use App\Enums\PageTemplate;
use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Search\DatabaseSearch;
use App\Services\Search\SearchEngine;
use App\Services\Search\SearchResult;
use App\Services\Website\Homepage;
use App\Support\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Search among the pages with the Documentation layout, for the dialog on
 * those pages (resources/js/website/docs-search.tsx). Like /search, it only
 * knows live, public pages.
 */
class DocsSearchController extends Controller
{
    private const LIMIT = 10;

    public function __invoke(Request $request, SearchEngine $engine, Homepage $homepage): JsonResponse
    {
        abort_unless(Features::enabled(Features::PUBLIC_SEARCH), 404);

        $query = $request->query('q');
        $query = is_string($query) ? trim(mb_substr($query, 0, DatabaseSearch::MAX_QUERY_LENGTH)) : '';
        $pages = DatabaseSearch::words($query) === [] ? [] : Page::query()->listed()
            ->whereHas('publishedVersion', fn ($version) => $version->where('content->template', PageTemplate::Docs->value))
            ->pluck('id')->all();
        $home = $homepage->configuredId();

        return response()->json([
            'results' => $engine->search($query, self::LIMIT, 1, ['page'], $pages)->getCollection()->map(fn (SearchResult $result) => [
                'title' => $result->title,
                'url' => $result->id === $home ? '/' : '/'.$result->slug,
                'snippet' => $result->snippet,
            ])->values()->all(),
        ])->header('X-Robots-Tag', 'noindex');
    }
}
