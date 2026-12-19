<?php

use App\Models\DesignPreviewToken;
use App\Services\Design\DesignDocument;
use App\Services\Design\DesignPreview;
use App\Services\Design\SiteDesignService;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = cmsUser('administrator');
    $design = DesignDocument::defaults();
    $design['header']['layout'] = 'centered';
    $this->state = app(SiteDesignService::class)->saveDraft($this->admin, $design, app(SiteDesignService::class)->state()->lock_version);
});

function previewLink(?int $hours = null): string
{
    $state = app(SiteDesignService::class)->state();

    return app(DesignPreview::class)->createLink(test()->admin, $state->draftVersion, $hours)['token'];
}

test('designers preview the draft on the real pages, without caching or indexing', function () {
    $this->actingAs($this->admin)->get('/design-preview/start?to=/blog')->assertRedirect('/blog');

    $response = $this->get('/');

    $response->assertInertia(fn (Assert $page) => $page
        ->where('design.header.layout', 'centered')
        ->where('designPreview.mode', 'draft')
        ->where('designPreview.live', false)
        ->where('designPreview.exit_url', route('design.preview.exit')));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
});

test('nothing says the design is a draft once it is the published one', function () {
    $this->actingAs($this->admin)->get('/design-preview/start?to=/');
    app(SiteDesignService::class)->publish($this->admin, $this->state->lock_version);

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('design.header.layout', 'centered')
        ->where('designPreview.live', true));
});

test('people without the design permission cannot start a draft preview', function () {
    $this->actingAs(cmsUser('editor'))->get('/design-preview/start')->assertForbidden();
    $this->post('/logout');
    $this->get('/design-preview/start')->assertRedirect();
});

test('a draft preview ends when the permission is removed', function () {
    $designer = cmsUser('editor');
    $designer->givePermissionTo('manage_design');

    $this->actingAs($designer)->get('/design-preview/start');
    $this->get('/')->assertInertia(fn (Assert $page) => $page->where('designPreview.mode', 'draft'));

    $designer->revokePermissionTo('manage_design');

    $this->actingAs($designer->fresh())->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('design.header.layout', 'logo_left')
        ->where('designPreview', null));
});

test('only same-site destinations are followed', function (string $to) {
    $this->actingAs($this->admin)->get('/design-preview/start?to='.urlencode($to))->assertRedirect('/');
})->with(['https://evil.test', '//evil.test', '/\\evil.test', 'javascript:alert(1)']);

test('a shareable link shows its version to visitors without an account', function () {
    $token = previewLink();

    $this->get('/design-preview/'.$token)->assertRedirect('/');

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('design.header.layout', 'centered')
        ->where('designPreview.mode', 'link'));

    expect(DesignPreviewToken::query()->first()->last_used_at)->not->toBeNull()
        ->and(DesignPreviewToken::query()->first()->token_hash)->toBe(hash('sha256', $token));
});

test('revoking a link ends previews already using it', function () {
    $token = previewLink();
    $this->get('/design-preview/'.$token);

    app(DesignPreview::class)->revoke($this->admin, DesignPreviewToken::query()->first());

    $this->get('/')->assertInertia(fn (Assert $page) => $page->where('designPreview', null)->where('design.header.layout', 'logo_left'));
    $this->get('/design-preview/'.$token)->assertNotFound();
});

test('expired, unknown and malformed links are not found', function () {
    $token = previewLink(1);

    $this->travel(61)->minutes();

    $this->get('/design-preview/'.$token)->assertNotFound();
    $this->get('/design-preview/'.str_repeat('a', 48))->assertNotFound();
    $this->get('/design-preview/short')->assertNotFound();
});

test('link lifetimes are capped', function () {
    config(['cms.preview.max_ttl_hours' => 48]);

    previewLink(10_000);

    expect(DesignPreviewToken::query()->first()->expires_at->diffInHours(now(), true))->toBeLessThanOrEqual(48.0);
});

test('editors cannot create preview links', function () {
    app(DesignPreview::class)->createLink(cmsUser('editor'), $this->state->draftVersion);
})->throws(AuthorizationException::class);

test('exiting the preview returns to the live design', function () {
    $this->get('/design-preview/'.previewLink());

    $this->get('/design-preview/exit')->assertRedirect('/');

    $this->get('/')->assertInertia(fn (Assert $page) => $page->where('designPreview', null));
});

test('the components page is only available while previewing', function () {
    $this->get('/design-preview/components')->assertNotFound();

    $this->get('/design-preview/'.previewLink());

    $this->get('/design-preview/components')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('website/design-components'));
});
