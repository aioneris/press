<?php

use App\Filament\Pages\SetUp;
use App\Models\Setting;
use Filament\Facades\Filament;

/*
 * With the sidebar collapsed, each menu group opens as a flyout. Filament
 * only offers that for groups with an icon, and would then drop the items'
 * own icons; a small override of its sidebar group view keeps them.
 */

it('matches Filament’s own sidebar group view apart from the menu colour changes', function () {
    $vendor = file_get_contents(base_path('vendor/filament/filament/resources/views/components/sidebar/group.blade.php'));
    $override = file_get_contents(resource_path('views/vendor/filament-panels/components/sidebar/group.blade.php'));

    // When this fails after a Filament update, copy the new vendor view and make the same changes.
    $changes = [
        // Items keep their own icons in the open sidebar.
        "                if (\$icon) {\n                    if (\$hasDropdown || (blank(\$itemIcon) && blank(\$itemActiveIcon))) {" => "                if (\$icon && ! \$hasDropdown) {\n                    if (blank(\$itemIcon) && blank(\$itemActiveIcon)) {",
        // Each flyout item gets the colour number its icon has in the open sidebar.
        "            @php\n                \$lists = [];\n" => "            @php\n                \$chips = [];\n                \$chip = 0;\n\n                foreach (\$items as \$item) {\n                    \$chips[spl_object_id(\$item)] = (\$chip++ % 8) + 1;\n                }\n\n                \$lists = [];\n",
        ":attributes=\"\\Filament\\Support\\prepare_inherited_attributes(\$itemExtraAttributes)\"\n                        >\n                            {{ \$item->getLabel() }}" => ":attributes=\"\\Filament\\Support\\prepare_inherited_attributes(\$itemExtraAttributes->merge(['data-chip' => \$chips[spl_object_id(\$item)] ?? 1]))\"\n                        >\n                            {{ \$item->getLabel() }}",
    ];

    $expected = $vendor;

    foreach ($changes as $from => $to) {
        expect(substr_count($expected, $from))->toBe(1);
        $expected = str_replace($from, $to, $expected);
    }

    expect(preg_replace('/\A\{\{--.*?--\}\}\n/s', '', $override))->toBe($expected);
});

it('gives every menu group an icon so it can open as a flyout', function () {
    $groups = Filament::getPanel('admin')->getNavigationGroups();

    // Write, Publish, Grow, Earn, Apps and Settings (publishing first).
    expect(array_map(fn ($group) => $group->getLabel(), $groups))->toBe(['Write', 'Publish', 'Grow', 'Earn', 'Apps', 'Settings']);

    foreach ($groups as $group) {
        expect($group->getIcon())->not->toBeNull();
    }
});

it('renders flyouts while keeping item icons in the open sidebar', function () {
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);

    $html = $this->actingAs(cmsUser('admin'))->get('/admin')->assertOk()->getContent();

    expect($html)->toContain('fi-sidebar-group-dropdown-trigger-btn')
        // Flyout items carry the colour of their icon in the open sidebar.
        ->toContain('data-chip="1"')->toContain('data-chip="2"')
        // Items inside a group still carry their own icons.
        ->and(preg_match('/fi-sidebar-group-items.*?fi-sidebar-item-btn.*?<svg/s', $html))->toBe(1);
});
