<?php

use App\Filament\Pages\SetUp;
use Illuminate\Support\Facades\Vite;

test('admin navigation works on desktops and phones', function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    setSetting(SetUp::SETTING, 'true');
    $this->actingAs(cmsUser('admin'));
    $page = visit('/admin/pages')->resize(1320, 900)->wait(1)->assertSee('Publish')->assertDontSee('Components');
    $page->click('.fi-sidebar-group-btn:has-text("Write")')->wait(1)->assertSee('Media library')->assertNoJavaScriptErrors();

    $page->click('.fi-topbar-close-collapse-sidebar-btn')->wait(1)
        ->click('.fi-sidebar-group-dropdown-trigger-btn[aria-label="Write"]')->assertSee('Posts');
    $page->click('.fi-header-heading')->resize(320, 700)->wait(1)
        ->click('.fi-topbar-open-sidebar-btn')->wait(1)->assertSee('Publish')->assertNoJavaScriptErrors();
    $page->screenshot(filename: 'phone-navigation');
    expect($page->script('() => {
        const nav = document.querySelector(".fi-sidebar-open .fi-sidebar-nav");
        return nav.getBoundingClientRect().right <= innerWidth && nav.scrollWidth <= nav.clientWidth;
    }'))->toBeTrue();
});
