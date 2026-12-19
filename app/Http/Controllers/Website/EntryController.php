<?php

namespace App\Http\Controllers\Website;

use App\Enums\ContentVisibility;
use App\Http\Controllers\Controller;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Services\Collections\CollectionPaths;
use App\Services\Collections\EntryPresenter;
use App\Services\Website\Breadcrumbs;
use App\Services\Website\ContentAccess;
use App\Services\Website\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages of collection entries. They have no route of their own:
 * PageController asks for one when no page has the address.
 */
class EntryController extends Controller
{
    use RendersContent;

    public function __construct(
        private readonly CollectionPaths $paths,
        private readonly EntryPresenter $presenter,
        private readonly ContentAccess $access,
        private readonly Seo $seo,
    ) {}

    /**
     * The entry at an address, or null when there is none.
     */
    public function at(Request $request, string $path): ?Response
    {
        $entry = $this->paths->entry($path);

        if ($entry !== null && $entry->publishedVersion !== null) {
            return $this->render($request, $entry, $entry->publishedVersion);
        }

        $moved = $this->paths->movedTo($path);

        return $moved === null ? null : redirect($moved.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 301);
    }

    public function render(Request $request, Entry $entry, ContentVersion $version, bool $preview = false): Response
    {
        if (! $preview && ($denied = $this->guard($request, $entry, $version))) {
            return $denied;
        }

        $data = $this->presenter->page($entry, $version);
        $this->describe($entry, $version, $data, $preview);

        $response = Inertia::render('website/page', [
            'page' => $data,
            'preview' => $preview,
            'document_title' => $this->seo->title(),
        ])->withViewData(['seo' => $this->seo->toArray()]);

        return $preview ? $this->private($request, $response->toResponse($request)) : $this->respond($request, $response, $version, $entry);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function describe(Entry $entry, ContentVersion $version, array $data, bool $preview): void
    {
        $seo = (array) $version->get('seo', []);
        $description = ($seo['description'] ?? null) ?: $version->get('excerpt');

        $this->seo->page([
            'title' => ($seo['title'] ?? null) ?: $data['title'],
            'document_title' => filled($seo['title'] ?? null) ? $seo['title'] : null,
            'description' => $description,
            'og_title' => $seo['og_title'] ?? null,
            'og_description' => $seo['og_description'] ?? null,
            'canonical' => $seo['canonical_url'] ?? $data['url'],
            'image' => $this->presenter->imageUrl($seo['og_image_id'] ?? null) ?? $data['featured_image']['url'] ?? null,
            'noindex' => $preview || ($seo['noindex'] ?? false)
                || $this->access->visibility($version) !== ContentVisibility::Public || $this->access->needsSubscription($entry, $version),
        ]);

        $this->seo->addSchema(array_filter([
            '@type' => 'WebPage',
            'name' => $data['title'],
            'url' => $data['url'],
            'description' => $description,
            'isPartOf' => ['@id' => url('/').'#website'],
        ]));

        $trail = app(Breadcrumbs::class)->trail((string) parse_url($data['url'], PHP_URL_PATH), $data['title']);
        $this->seo->breadcrumbs(array_map(fn (array $item) => ['name' => $item['name'], 'url' => $item['url'] === null ? $data['url'] : url($item['url'])], $trail));
    }
}
