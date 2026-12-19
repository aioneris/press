<?php

use App\Filament\Pages\Design;
use App\Models\DesignVersion;
use App\Models\Page;
use App\Models\User;
use App\Services\Design\CustomCss;
use App\Services\Design\DesignDocument;
use App\Services\Design\SiteDesignService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->superAdmin = cmsUser('admin');
    $this->design = app(SiteDesignService::class);
});

/**
 * @return array<string, mixed>
 */
function withCustomCss(?string $website, ?string $admin = null): array
{
    return [...DesignDocument::defaults(), 'custom_css' => ['website' => $website, 'admin' => $admin]];
}

function publishCustomCss(User $actor, ?string $website, ?string $admin = null): void
{
    $design = app(SiteDesignService::class);
    $design->saveDraft($actor, withCustomCss($website, $admin), $design->state()->lock_version);
    $design->publish($actor, $design->state()->lock_version);
}

test('plain css is accepted, including https images and media queries', function () {
    expect(CustomCss::error('.hero { background: url(https://cdn.example.com/a.png) } @media (min-width: 40rem) { h1 { font-size: 4rem } }'))->toBeNull()
        ->and(CustomCss::error(null))->toBeNull();
});

test('css that could run code or leave its style element is rejected', function (string $css) {
    expect(CustomCss::error($css))->not->toBeNull();
})->with([
    'closing the style element' => ['h1{color:red}</style><script>alert(1)</script>'],
    'html comment' => ['<!-- x -->'],
    'import' => ['@import url(https://evil.example/x.css);'],
    'import hidden by a comment' => ['@im/* */port url(x.css);'],
    'javascript url' => ['a { background: url(javascript:alert(1)) }'],
    'escaped javascript' => ['a { background: url(java\\73 cript:alert(1)) }'],
    'expression' => ['a { width: expression(alert(1)) }'],
    'behavior' => ['a { behavior: url(x.htc) }'],
    'too long' => [str_repeat('a', CustomCss::MAX_LENGTH + 1)],
]);

test('unsafe css is refused when saving the design', function () {
    expect(fn () => $this->design->saveDraft($this->superAdmin, withCustomCss('</style>'), $this->design->state()->lock_version))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('custom_css.website'));
});

test('published website css is printed last on visitor pages, and drafts are not', function () {
    publishContent(Page::class, pageInput(['slug' => 'about-us']));
    publishCustomCss($this->superAdmin, '.site-header { border-bottom: 4px solid hotpink; }');

    $html = $this->get('/about-us')->assertOk()->getContent();

    expect($html)->toContain('<style id="site-custom-css">.site-header { border-bottom: 4px solid hotpink; }</style>')
        ->and(strpos($html, 'site-custom-css'))->toBeGreaterThan(strpos($html, 'site-theme'));

    $this->design->saveDraft($this->superAdmin, withCustomCss('body { color: lime; }'), $this->design->state()->lock_version);

    $this->get('/about-us')->assertDontSee('color: lime', false);
});

test('admin css applies to the admin after publishing and ?safe-css skips it', function () {
    publishCustomCss($this->superAdmin, null, '.fi-sidebar { background: #fef3c7; }');

    $this->actingAs($this->superAdmin);

    $this->get('/admin/design')->assertOk()->assertSee('<style id="admin-custom-css">.fi-sidebar { background: #fef3c7; }</style>', false);
    $this->get('/admin/design?safe-css')->assertOk()->assertDontSee('admin-custom-css', false);
});

test('administrators can change website css but not admin css', function () {
    publishCustomCss($this->superAdmin, null, '.fi-topbar { display: none; }');
    $administrator = cmsUser('administrator');

    $this->design->saveDraft($administrator, withCustomCss('h1 { color: navy; }', '.fi-body { opacity: 0; }'), $this->design->state()->lock_version);

    expect($this->design->draft()['custom_css'])->toBe(['website' => 'h1 { color: navy; }', 'admin' => '.fi-topbar { display: none; }']);
});

test('the design page shows a css error on the field instead of saving', function () {
    $this->actingAs($this->superAdmin);

    Livewire::test(Design::class)
        ->set('data.custom_css.website', 'a{}</style>')
        ->call('saveDraft')
        ->assertHasErrors(['data.custom_css.website']);

    expect(DesignVersion::query()->count())->toBe(0);
});

test('css that fetches something is found however it is written', function (string $css, bool $fetches) {
    expect(CustomCss::makesRequests($css))->toBe($fetches);
})->with([
    'plain' => ['.a { color: red }', false],
    'data image' => ['.a { background: url("data:image/svg+xml,%3Csvg/%3E") }', false],
    'remote image' => ['.a { background: url(https://evil.example/x) }', true],
    'quoted and spaced' => ['.a { background: url(  "https://evil.example/x") }', true],
    'escaped' => ['.a { background: \75 rl(https://evil.example/x) }', true],
    'image-set' => ['.a { background: image-set("data:x" 1x, "https://evil.example/x" 2x) }', true],
    'hidden between strings' => ['.a::before { content: "/*" } .b { background: url(https://evil.example/x) } .c::before { content: "*/" }', true],
]);

test('what css fetches can be taken out, leaving the rest', function (string $css, string $left) {
    expect(CustomCss::withoutRequests($css))->toBe($left)
        ->and(CustomCss::makesRequests($left))->toBeFalse();
})->with([
    'nothing to take out' => ['.a { color: red }', '.a { color: red }'],
    'remote image' => ['.a { background: url(https://evil.example/x) no-repeat; color: red }', '.a { background: none no-repeat; color: red }'],
    'quoted, with a bracket' => ['.a { background: url("https://evil.example/x)y") } .b { color: red }', '.a { background: none } .b { color: red }'],
    'embedded image kept' => ['.a { background: url("data:image/svg+xml,%3Csvg/%3E"), url(/x.png) }', '.a { background: url("data:image/svg+xml,%3Csvg/%3E"), none }'],
    'image-set' => ['.a { background: -webkit-image-set(url("/a.png") 1x, "https://evil.example/x" 2x); margin: calc(1px + 2px) }', '.a { background: none; margin: calc(1px + 2px) }'],
    'inside another function' => ['.a { background: var(--x, url(/x.png)) }', '.a { background: var(--x, none) }'],
    'escaped name' => ['.a { background: \75 rl(https://evil.example/x) }', '.a { background: none }'],
    'escaped class names kept' => ['.md\:w-1\/2 { width: 50% } .a { background: url(/x) }', '.md\:w-1\/2 { width: 50% } .a { background: none }'],
    'font' => ['@font-face { font-family: X; src: url(/x.woff2) format("woff2") }', '@font-face { font-family: X; src: none format("woff2") }'],
    'never closed' => ['.a { color: red } .b { background: url(https://evil.example/x', ''],
    'hidden in a broken string' => [".a { content: \"\n} .b { background: url(https://evil.example/x) } .c { content: \"\n}", ''],
]);

test('css that fetches something is sent switched off, with a copy that fetches nothing', function () {
    publishCustomCss($this->superAdmin, 'input[value^="a"] { color: red; background: url(https://evil.example/a) }');
    publishContent(Page::class, pageInput(['slug' => 'about-us']));

    foreach (['/about-us', '/login'] as $address) {
        expect($this->get($address)->assertOk()->getContent())
            ->toContain('<style id="site-custom-css">input[value^="a"] { color: red; background: none }</style>')
            ->toContain('<style id="site-custom-css-full" media="not all">input[value^="a"] { color: red; background: url(https://evil.example/a) }</style>');
    }
});

test('the page does not carry the session token where css can read it', function () {
    publishContent(Page::class, pageInput(['slug' => 'about-us']));

    $html = $this->get('/about-us')->assertOk()->getContent();

    expect($html)->not->toContain(session()->token())->not->toContain('csrf-token');
});
