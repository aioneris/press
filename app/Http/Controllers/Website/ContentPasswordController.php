<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Services\Content\ContentLinks;
use App\Services\Website\ContentAccess;
use App\Services\Website\Homepage;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Unlocks password-protected pages, posts and entries. Rate limited per visitor
 * and item (see the "content-password" limiter).
 */
class ContentPasswordController extends Controller
{
    public function __invoke(Request $request, ContentAccess $access, string $type, int $id): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'max:200']]);

        $class = match ($type) {
            'page' => Page::class,
            'post' => Post::class,
            'entry' => Features::module('collections') ? Entry::class : abort(404),
            default => abort(404),
        };

        $content = $class::query()->live()->with('publishedVersion')->find($id);

        abort_if(! $content || ! $content->publishedVersion, 404);

        if (! $access->attempt($request, $content, $content->publishedVersion, (string) $request->input('password'))) {
            throw ValidationException::withMessages(['password' => __('That password is not correct.')]);
        }

        $request->session()->regenerate();

        return redirect()->to(match (true) {
            $content instanceof Page => app(Homepage::class)->isHomepage($content) ? url('/') : url('/'.$content->published_slug),
            default => ContentLinks::live($content) ?? url('/'),
        });
    }
}
