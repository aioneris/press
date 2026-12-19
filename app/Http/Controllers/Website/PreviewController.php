<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Services\Content\PreviewTokenService;
use App\Services\Website\BlockPresenter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shareable preview links. A token shows exactly one version, through the
 * same renderer as the live site, and is never cached or indexed.
 */
class PreviewController extends Controller
{
    public function __invoke(
        Request $request,
        PreviewTokenService $tokens,
        PageController $pages,
        BlogController $posts,
        EntryController $entries,
        string $token,
    ): Response {
        abort_unless((bool) preg_match('/^[A-Za-z0-9]{20,100}$/', $token), 404);

        $version = $tokens->resolve($token);
        $content = $version?->versionable;

        abort_if(! $version || ! $content || ($content->trashed()), 404);

        $request->attributes->set(BlockPresenter::PREVIEW, true);

        $response = match (true) {
            $content instanceof Page => $pages->render($request, $content, $version, preview: true),
            $content instanceof Entry => $entries->render($request, $content, $version, preview: true),
            $content instanceof Post => $posts->render($request, $this->withDraftRelations($content, $version), $version, preview: true),
            default => abort(404),
        };

        // The token is in the URL: never leak it to embedded third parties.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Show the author and terms chosen in the previewed version, not the
     * ones of the live version.
     */
    private function withDraftRelations(Post $post, ContentVersion $version): Post
    {
        return $post
            ->setRelation('author', User::query()->find($version->get('author_id')))
            ->setRelation('categories', Category::query()->whereIn('id', (array) $version->get('category_ids', []))->orderBy('name')->get())
            ->setRelation('tags', Tag::query()->whereIn('id', (array) $version->get('tag_ids', []))->orderBy('name')->get());
    }
}
