<?php

namespace App\Http\Controllers\Website;

use App\Enums\ContentVisibility;
use App\Http\Controllers\Controller;
use App\Models\ContentVersion;
use App\Models\Page;
use App\Services\Content\ContentValidator;
use App\Services\Website\ContentAccess;
use App\Services\Website\ContentPresenter;
use App\Services\Website\Homepage;
use App\Services\Website\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The homepage and pages served at /{slug}. Page URLs are matched last
 * (Route::fallback), after every application route.
 */
class PageController extends Controller
{
    use RendersContent;

    public function __construct(
        private readonly Homepage $homepage,
        private readonly ContentPresenter $presenter,
        private readonly Seo $seo,
    ) {}

    public function home(Request $request): Response
    {
        $page = $this->homepage->page();

        if ($page) {
            return $this->render($request, $page, $page->publishedVersion, isHome: true);
        }

        // Only when no page is the homepage: the starter homepage is an ordinary page.
        return Inertia::render('website/no-homepage')
            ->withViewData(['seo' => $this->seo->page(['canonical' => url('/')])->toArray()])
            ->toResponse($request);
    }

    public function show(Request $request, string $fallbackPlaceholder): Response
    {
        $slug = $fallbackPlaceholder;

        if (! preg_match(ContentValidator::PAGE_SLUG_PATTERN, $slug)) {
            abort(404);
        }

        $page = Page::query()->live()->with('publishedVersion')->where('published_slug', $slug)->first();

        if (! $page || ! $page->publishedVersion) {
            // No page has this address: it may be an entry of a collection.
            return app(EntryController::class)->at($request, $slug) ?? abort(404);
        }

        if ($this->homepage->isHomepage($page) && $this->homepage->isEligible($page)) {
            return redirect('/', 301);
        }

        return $this->render($request, $page, $page->publishedVersion);
    }

    public function render(Request $request, Page $page, ContentVersion $version, bool $isHome = false, bool $preview = false): Response
    {
        if (! $preview && ($denied = $this->guard($request, $page, $version))) {
            return $denied;
        }

        $data = $this->presenter->page($page, $version);
        $seo = $this->seoFor($page, $version, $data, $isHome, $preview);

        $response = Inertia::render('website/page', [
            'page' => $data,
            'preview' => $preview,
            'document_title' => $seo->title(),
        ])->withViewData(['seo' => $seo->toArray()]);

        return $preview ? $this->private($request, $response->toResponse($request)) : $this->respond($request, $response, $version, $page);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seoFor(Page $page, ContentVersion $version, array $data, bool $isHome, bool $preview): Seo
    {
        $seo = (array) $version->get('seo', []);
        $canonical = $isHome ? url('/') : url('/'.$version->get('slug'));
        $image = $this->presenter->imageUrl($seo['og_image_id'] ?? null) ?? $data['featured_image']['url'] ?? null;

        $this->seo->page([
            'title' => $isHome && blank($seo['title'] ?? null) ? '' : ($seo['title'] ?? $data['title']),
            'document_title' => filled($seo['title'] ?? null) ? $seo['title'] : null,
            'description' => $seo['description'] ?? null,
            'og_title' => $seo['og_title'] ?? null,
            'og_description' => $seo['og_description'] ?? null,
            'canonical' => $seo['canonical_url'] ?? $canonical,
            'image' => $image,
            'noindex' => $preview || ($seo['noindex'] ?? false) || app(ContentAccess::class)->visibility($version) !== ContentVisibility::Public
                || app(ContentAccess::class)->needsSubscription($page, $version),
        ]);

        $this->seo->addSchema(array_filter([
            '@type' => 'WebPage',
            'name' => $data['title'],
            'url' => $canonical,
            'description' => $seo['description'] ?? null,
            'isPartOf' => ['@id' => url('/').'#website'],
        ]));

        if (! $isHome) {
            $this->seo->breadcrumbs([
                ['name' => __('Home'), 'url' => url('/')],
                ['name' => $data['title'], 'url' => $canonical],
            ]);
        }

        return $this->seo;
    }
}
