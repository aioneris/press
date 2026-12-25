<?php

use App\Blocks\BlockRegistry;
use App\Blocks\BlockType;
use App\Filament\Content\BlockForm;
use App\Filament\Pages\SetUp;
use App\Support\Features;

/*
 * The admin's menu and block list follow publishing first: Write,
 * Publish, Grow, Earn and Settings, with the app builder out of the way
 * until it is switched on.
 */

beforeEach(function () {
    setSetting(SetUp::SETTING, 'true');
    $this->actingAs(cmsUser('admin'));
});

test('the menu is grouped as Write, Publish, Grow and Settings, with no Apps or Components', function () {
    $this->get('/admin')->assertOk()
        ->assertSee('Overview')
        ->assertSeeInOrder(['data-group-label="Write"', 'Posts', 'Media library', 'data-group-label="Publish"', 'Pages', 'Design', 'Redirects', 'data-group-label="Grow"', 'Subscribers', 'Comments', 'Forms', 'data-group-label="Settings"', 'Import and export'], false)
        ->assertDontSee('data-group-label="Apps"', false)
        ->assertDontSee('data-group-label="Components"', false)
        ->assertDontSee('data-group-label="Website"', false)
        ->assertDontSee('Automations');
});

test('switching Apps on brings the Apps group', function () {
    setSetting(Features::COLLECTIONS, 'true');
    setSetting(Features::APPS, 'true');
    setSetting(Features::MEMBER_ACCOUNTS, 'true');

    $this->get('/admin')->assertOk()
        ->assertSee('data-group-label="Apps"', false)
        ->assertSee('Automations');
});

test('the block list offers app and collection blocks only once they are switched on', function () {
    // What "Add block" lists, from each block's limit: 0 keeps it known to pages that have one, but not offered.
    $offered = fn () => array_keys(array_filter(
        array_map(fn (BlockType $type) => (new ReflectionMethod(BlockForm::class, 'offered'))->invoke(app(BlockForm::class), $type->type()), app(BlockRegistry::class)->all()),
    ));

    expect($offered())->toContain('post_list', 'form', 'pricing_table')
        ->not->toContain('record_list', 'record_form', 'collection_list', 'entry_fields');

    setSetting(Features::COLLECTIONS, 'true');
    setSetting(Features::APPS, 'true');
    setSetting(Features::MEMBER_ACCOUNTS, 'true');

    expect($offered())->toContain('record_list', 'record_form', 'collection_list', 'entry_fields');
});
