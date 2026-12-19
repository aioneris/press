<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\ReusableSection;
use App\Services\Collections\EntryContext;
use App\Services\Content\ReusableSections;
use App\Services\Website\BlockPresenter;
use App\Services\Website\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows a reusable section's draft on its own, for people who may edit it.
 * Never cached or indexed.
 */
class SectionPreviewController extends Controller
{
    public function __invoke(Request $request, ReusableSection $section, BlockPresenter $presenter, Seo $seo): Response
    {
        abort_unless($request->user()?->can(ReusableSections::ABILITY), 403);

        $request->attributes->set(BlockPresenter::PREVIEW, true);
        $section->loadMissing(['draftVersion', 'publishedVersion']);
        $blocks = ($section->draftVersion ?? $section->publishedVersion)?->get('blocks', []);

        $entry = $this->entry($request, $section);

        $seo->page(['title' => 'Preview: '.$section->name, 'noindex' => true, 'canonical' => url('/')]);

        $response = Inertia::render('website/section-preview', [
            'name' => $section->name,
            'entry' => $entry?->version->get('title'),
            'blocks' => $presenter->present($blocks, ['reusable_section' => $section->getKey()] + ($entry === null ? [] : [
                'path' => (string) $entry->collection->entryPath((string) $entry->version->get('slug')),
                'title' => (string) $entry->version->get('title'),
            ]), $entry),
            'document_title' => $seo->title(),
        ])->withViewData(['seo' => $seo->toArray()])->toResponse($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The entry a collection's page layout is previewed with: the one asked
     * for, or the last one edited.
     */
    private function entry(Request $request, ReusableSection $section): ?EntryContext
    {
        $collection = ContentCollection::query()->with('schema')->where('layout_section_id', $section->getKey())->first();

        if ($collection === null || ! $request->user()?->can('viewAny', Entry::class)) {
            return null;
        }

        $entry = $collection->entries()->with(['draftVersion', 'publishedVersion'])
            ->when($request->integer('entry') ?: null, fn ($query, int $id) => $query->whereKey($id))
            ->latest('updated_at')->first();

        if ($entry === null) {
            return null;
        }

        $version = $entry->publishedVersion ?? $entry->draftVersion;

        return $version === null ? null : EntryContext::make($entry->setRelation('collection', $collection), $version);
    }
}
