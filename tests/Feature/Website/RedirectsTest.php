<?php

use App\Filament\Resources\RedirectResource;
use App\Filament\Resources\RedirectResource\Pages\ManageRedirects;
use App\Models\Page;
use App\Models\Post;
use App\Models\Redirect;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Website\Redirects;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = cmsUser('administrator');
    $this->redirects = app(Redirects::class);
});

function redirectFrom(string $source, string $destination, int $status = 301): Redirect
{
    return app(Redirects::class)->save(test()->admin, ['source_path' => $source, 'destination' => $destination, 'status_code' => $status]);
}

test('a missing address redirects and keeps the query string', function () {
    redirectFrom('/old-pricing', '/pricing-plans', 302);

    $this->get('/old-pricing?utm_source=mail')->assertRedirect('/pricing-plans?utm_source=mail')->assertStatus(302);

    expect(Redirect::sole())->hits->toBe(1)->last_hit_at->not->toBeNull();
});

test('paths are matched without case or trailing slashes', function () {
    redirectFrom('Old-Page/', '/new-page');

    expect(Redirect::sole()->source_path)->toBe('/old-page');
    $this->get('/OLD-PAGE/')->assertRedirect('/new-page');
});

test('a live page always wins over a redirect from its address', function () {
    publishContent(Page::class, pageInput(['slug' => 'about-us']));
    redirectFrom('/about-us', '/somewhere-else');

    $this->get('/about-us')->assertOk();
});

test('disabled redirects are ignored', function () {
    redirectFrom('/gone', '/here')->update(['is_enabled' => false]);

    $this->get('/gone')->assertNotFound();
});

test('loops, reserved addresses, duplicates and unsafe destinations are rejected', function (array $data, string $field) {
    redirectFrom('/a', '/b');

    expect(fn () => $this->redirects->save($this->admin, $data + ['status_code' => 301]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));
})->with([
    'loop' => [['source_path' => '/b', 'destination' => '/a'], 'destination'],
    'to itself' => [['source_path' => '/c', 'destination' => '/c/'], 'destination'],
    'admin area' => [['source_path' => '/admin/users', 'destination' => '/x'], 'source_path'],
    'login' => [['source_path' => '/login', 'destination' => '/x'], 'source_path'],
    'homepage' => [['source_path' => '/', 'destination' => '/x'], 'source_path'],
    'duplicate' => [['source_path' => '/A/', 'destination' => '/x'], 'source_path'],
    'another site' => [['source_path' => 'https://other.example/x', 'destination' => '/x'], 'source_path'],
    'javascript' => [['source_path' => '/d', 'destination' => 'javascript:alert(1)'], 'destination'],
    'protocol relative' => [['source_path' => '/d', 'destination' => '//evil.example/x'], 'destination'],
    'data url' => [['source_path' => '/d', 'destination' => 'data:text/html,hi'], 'destination'],
]);

test('external https destinations and old blog addresses are allowed', function () {
    redirectFrom('/blog/old-post', 'https://example.com/story');

    $this->get('/blog/old-post')->assertRedirect('https://example.com/story');
});

test('chains are collapsed into single hops', function () {
    redirectFrom('/a', '/b');
    redirectFrom('/b', '/c');
    redirectFrom('/z', '/a');

    expect(Redirect::query()->orderBy('id')->pluck('destination', 'source_path')->all())->toBe(['/a' => '/c', '/b' => '/c', '/z' => '/c']);
});

test('a published page that changes its slug keeps its old address working', function () {
    $editor = cmsUser('editor');
    $page = publishContent(Page::class, pageInput(['slug' => 'services']), $editor);

    app(ContentDraftService::class)->saveDraft($editor, $page, pageInput(['slug' => 'what-we-do']), $page->lock_version);
    app(ContentPublisher::class)->publish($editor, $page->fresh());

    $this->get('/services')->assertRedirect('/what-we-do')->assertStatus(301);
    expect(Redirect::sole()->automatic)->toBeTrue();

    // Moving again collapses the chain, and moving back removes the redirect from the live address.
    app(ContentDraftService::class)->saveDraft($editor, $page->fresh(), pageInput(['slug' => 'services']), $page->fresh()->lock_version);
    app(ContentPublisher::class)->publish($editor, $page->fresh());

    expect(Redirect::query()->pluck('destination', 'source_path')->all())->toBe(['/what-we-do' => '/services']);
    $this->get('/services')->assertOk();
});

test('a post that changes its slug redirects under the blog', function () {
    $editor = cmsUser('editor');
    $post = publishContent(Post::class, pageInput(['slug' => 'first-look']), $editor);

    app(ContentDraftService::class)->saveDraft($editor, $post, pageInput(['slug' => 'hands-on']), $post->lock_version);
    app(ContentPublisher::class)->publish($editor, $post->fresh());

    $this->get('/blog/first-look')->assertRedirect('/blog/hands-on');
});

test('administrators manage redirects in the admin', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin);

    $this->get(RedirectResource::getUrl())->assertOk();

    Livewire::test(ManageRedirects::class)
        ->callAction('create', ['source_path' => '/spring-sale', 'destination' => '/offers', 'status_code' => 302, 'is_enabled' => true])
        ->assertHasNoActionErrors();

    Livewire::test(ManageRedirects::class)
        ->callAction('create', ['source_path' => '/offers', 'destination' => '/spring-sale', 'status_code' => 301, 'is_enabled' => true])
        ->assertHasActionErrors(['destination']);

    expect(Redirect::sole())->source_path->toBe('/spring-sale')->created_by->toBe($this->admin->id);
});

test('editors and authors cannot manage redirects', function (string $role) {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $user = cmsUser($role);
    $this->actingAs($user);

    $this->get(RedirectResource::getUrl())->assertForbidden();
    expect(fn () => app(Redirects::class)->save($user, ['source_path' => '/x', 'destination' => '/y']))
        ->toThrow(AuthorizationException::class);
})->with(['editor', 'author']);
