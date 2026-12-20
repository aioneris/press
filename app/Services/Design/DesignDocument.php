<?php

namespace App\Services\Design;

use App\Blocks\Concerns\HasButtons;
use App\Support\SafeUrl;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The shape of a website design: theme, header, footer, menus and custom
 * CSS. validate()
 * is the only way data gets into a design version; it fills in defaults,
 * drops unknown keys and rejects anything outside the allowed options.
 */
final class DesignDocument
{
    public const HEADER_LAYOUTS = [
        'logo_left' => 'Logo left, navigation right',
        'centered' => 'Centred logo',
        'split' => 'Split navigation',
        'minimal' => 'Minimal (logo and button only)',
    ];

    public const MOBILE_NAVIGATION = ['dropdown' => 'Drop-down panel', 'fullscreen' => 'Full screen'];

    public const MENU_ITEM_TYPES = [
        'page' => 'Page',
        'post' => 'Blog post',
        'blog' => 'Blog home',
        'category' => 'Blog category',
        'url' => 'Link (any address)',
        'anchor' => 'Section on a page',
    ];

    public const SOCIAL_NETWORKS = [
        'x' => 'X (Twitter)', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'github' => 'GitHub', 'mastodon' => 'Mastodon',
        'bluesky' => 'Bluesky', 'threads' => 'Threads', 'dribbble' => 'Dribbble', 'website' => 'Website',
    ];

    public const MAX_MENUS = 12;

    public const MAX_MENU_ITEMS = 40;

    /**
     * The design a new site starts with.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $menuId = '00000000-0000-4000-8000-000000000001';

        return [
            'theme' => ['preset' => ThemePresets::DEFAULT, ...ThemePresets::get(ThemePresets::DEFAULT)],
            'header' => [
                'layout' => 'logo_left',
                'menu' => $menuId,
                'sticky' => true,
                'announcement' => ['enabled' => false, 'text' => null, 'link_label' => null, 'url' => null],
                'primary_cta' => ['label' => null, 'url' => null],
                'secondary_cta' => ['label' => null, 'url' => null],
                'show_login' => true,
                'show_register' => false,
                'show_theme_toggle' => true,
                'show_search' => true,
                'mobile_navigation' => 'dropdown',
            ],
            'footer' => [
                'columns' => [],
                'show_logo' => true,
                'description' => null,
                'contact' => ['email' => null, 'phone' => null, 'address' => null],
                'social' => [],
                'copyright' => '© {year} {site}',
                'legal_menu' => null,
                'show_powered_by' => true,
                'show_source_link' => true,
            ],
            // The menu shown beside pages that use the Documentation layout.
            'docs' => ['menu' => null],
            // Extra CSS printed after everything else, so it can override any style.
            'custom_css' => ['website' => null, 'admin' => null],
            'menus' => [
                ['id' => $menuId, 'name' => 'Main menu', 'items' => [
                    ['id' => '00000000-0000-4000-8000-000000000002', 'type' => 'blog', 'label' => 'Blog', 'target' => null, 'url' => null, 'anchor' => null, 'new_tab' => false, 'children' => []],
                ]],
            ],
        ];
    }

    /**
     * Validate a submitted design and return it in its stored form.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(array $input): array
    {
        $data = self::withDefaults($input);
        $validator = Validator::make($data, self::rules($data), [], self::attributes());

        $validator->after(function ($validator) use ($data): void {
            $menuIds = array_column($data['menus'], 'id');

            if (count($menuIds) !== count(array_unique($menuIds))) {
                $validator->errors()->add('menus', 'Each menu needs a unique ID.');
            }

            foreach (['header.menu' => $data['header']['menu'], 'footer.legal_menu' => $data['footer']['legal_menu'], 'docs.menu' => $data['docs']['menu']] as $key => $id) {
                if ($id !== null && ! in_array($id, $menuIds, true)) {
                    $validator->errors()->add($key, 'Choose one of the menus below.');
                }
            }

            foreach ($data['footer']['columns'] as $index => $column) {
                if (($column['menu'] ?? null) !== null && ! in_array($column['menu'], $menuIds, true)) {
                    $validator->errors()->add("footer.columns.{$index}.menu", 'Choose one of the menus below.');
                }
            }

            foreach ($data['menus'] as $m => $menu) {
                $count = 0;

                foreach ($menu['items'] as $i => $item) {
                    $count += 1 + count($item['children']);
                    self::itemErrors($validator, "menus.{$m}.items.{$i}", $item);

                    foreach ($item['children'] as $c => $child) {
                        self::itemErrors($validator, "menus.{$m}.items.{$i}.children.{$c}", $child);
                    }
                }

                if ($count > self::MAX_MENU_ITEMS) {
                    $validator->errors()->add("menus.{$m}.items", 'A menu can hold at most '.self::MAX_MENU_ITEMS.' links.');
                }
            }

            foreach (['primary_cta', 'secondary_cta'] as $cta) {
                if (filled($data['header'][$cta]['label']) !== filled($data['header'][$cta]['url'])) {
                    $validator->errors()->add("header.{$cta}.url", 'Enter both a label and a link, or leave both empty.');
                }
            }

            if ($data['header']['announcement']['enabled'] && blank($data['header']['announcement']['text'])) {
                $validator->errors()->add('header.announcement.text', 'Enter the announcement text.');
            }

            foreach (['website', 'admin'] as $area) {
                $value = $data['custom_css'][$area];

                if (is_string($value) && ($error = CustomCss::error($value)) !== null) {
                    $validator->errors()->add("custom_css.{$area}", $error);
                }
            }
        });

        $validator->validate();

        return self::clean($data);
    }

    /**
     * A design known to be valid (a stored version), with any keys added in
     * later releases filled in.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function hydrate(array $data): array
    {
        return self::clean(self::withDefaults($data));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function withDefaults(array $input): array
    {
        $defaults = self::defaults();
        $theme = is_array($input['theme'] ?? null) ? $input['theme'] : [];

        $data = [
            'theme' => [
                'preset' => is_string($theme['preset'] ?? null) ? $theme['preset'] : 'custom',
                'colors' => [
                    'light' => array_replace($defaults['theme']['colors']['light'], self::arrayAt($theme, 'colors.light')),
                    'dark' => array_replace($defaults['theme']['colors']['dark'], self::arrayAt($theme, 'colors.dark')),
                ],
                'typography' => array_replace($defaults['theme']['typography'], self::arrayAt($theme, 'typography')),
                'layout' => array_replace($defaults['theme']['layout'], self::arrayAt($theme, 'layout')),
            ],
            'header' => array_replace($defaults['header'], self::arrayAt($input, 'header')),
            'footer' => array_replace($defaults['footer'], self::arrayAt($input, 'footer')),
            'docs' => array_replace($defaults['docs'], self::arrayAt($input, 'docs')),
            'menus' => array_key_exists('menus', $input) && is_array($input['menus']) ? array_values($input['menus']) : $defaults['menus'],
            'custom_css' => array_replace($defaults['custom_css'], self::arrayAt($input, 'custom_css')),
        ];

        foreach (['announcement', 'primary_cta', 'secondary_cta'] as $key) {
            $data['header'][$key] = array_replace($defaults['header'][$key], is_array($data['header'][$key]) ? $data['header'][$key] : []);
        }

        $data['footer']['contact'] = array_replace($defaults['footer']['contact'], is_array($data['footer']['contact']) ? $data['footer']['contact'] : []);
        $data['footer']['columns'] = is_array($data['footer']['columns']) ? array_values($data['footer']['columns']) : [];
        $data['footer']['social'] = is_array($data['footer']['social']) ? array_values($data['footer']['social']) : [];

        foreach ($data['menus'] as $m => $menu) {
            $menu = is_array($menu) ? $menu : [];
            $menu['id'] = is_string($menu['id'] ?? null) && $menu['id'] !== '' ? $menu['id'] : (string) Str::uuid();
            $menu['items'] = array_values(array_map(fn ($item) => self::itemWithDefaults($item, true), is_array($menu['items'] ?? null) ? $menu['items'] : []));
            $data['menus'][$m] = $menu;
        }

        // Empty strings from forms mean "not set".
        array_walk_recursive($data, function (&$value): void {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
        });

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function itemWithDefaults(mixed $item, bool $withChildren): array
    {
        $item = is_array($item) ? $item : [];
        $target = $item['target'] ?? null;

        $result = [
            'id' => is_string($item['id'] ?? null) && $item['id'] !== '' ? $item['id'] : (string) Str::uuid(),
            'type' => $item['type'] ?? null,
            'label' => $item['label'] ?? null,
            'target' => is_numeric($target) ? (int) $target : null,
            'url' => $item['url'] ?? null,
            'anchor' => $item['anchor'] ?? null,
            'new_tab' => (bool) ($item['new_tab'] ?? false),
        ];

        if ($withChildren) {
            $result['children'] = array_values(array_map(fn ($child) => self::itemWithDefaults($child, false), is_array($item['children'] ?? null) ? $item['children'] : []));
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function rules(array $data): array
    {
        $color = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $url = ['nullable', 'string', 'max:2048', HasButtons::safeUrlRule()];
        $rules = [
            'theme.preset' => ['required', 'string', 'max:80'],
            'custom_css.website' => ['nullable', 'string', 'max:'.CustomCss::MAX_LENGTH],
            'custom_css.admin' => ['nullable', 'string', 'max:'.CustomCss::MAX_LENGTH],
            'header.layout' => ['required', Rule::in(array_keys(self::HEADER_LAYOUTS))],
            'header.menu' => ['nullable', 'string'],
            'docs.menu' => ['nullable', 'string'],
            'header.sticky' => ['boolean'],
            'header.announcement.enabled' => ['boolean'],
            'header.announcement.text' => ['nullable', 'string', 'max:160'],
            'header.announcement.link_label' => ['nullable', 'string', 'max:40'],
            'header.announcement.url' => $url,
            'header.primary_cta.label' => ['nullable', 'string', 'max:40'],
            'header.primary_cta.url' => $url,
            'header.secondary_cta.label' => ['nullable', 'string', 'max:40'],
            'header.secondary_cta.url' => $url,
            'header.show_login' => ['boolean'],
            'header.show_register' => ['boolean'],
            'header.show_theme_toggle' => ['boolean'],
            'header.show_search' => ['boolean'],
            'header.mobile_navigation' => ['required', Rule::in(array_keys(self::MOBILE_NAVIGATION))],
            'footer.columns' => ['array', 'max:4'],
            'footer.columns.*.heading' => ['nullable', 'string', 'max:60'],
            'footer.columns.*.menu' => ['nullable', 'string'],
            'footer.show_logo' => ['boolean'],
            'footer.description' => ['nullable', 'string', 'max:500'],
            'footer.contact.email' => ['nullable', 'email:rfc', 'max:254'],
            'footer.contact.phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+().\s-]+$/'],
            'footer.contact.address' => ['nullable', 'string', 'max:300'],
            'footer.social' => ['array', 'max:12'],
            'footer.social.*.network' => ['required', Rule::in(array_keys(self::SOCIAL_NETWORKS))],
            'footer.social.*.url' => ['required', 'string', 'max:2048', 'url:https,http'],
            'footer.copyright' => ['nullable', 'string', 'max:200'],
            'footer.legal_menu' => ['nullable', 'string'],
            'footer.show_powered_by' => ['boolean'],
            'footer.show_source_link' => ['boolean'],
            'menus' => ['array', 'max:'.self::MAX_MENUS],
            'menus.*.id' => ['required', 'string', 'max:64'],
            'menus.*.name' => ['required', 'string', 'max:60'],
            'menus.*.items' => ['array', 'max:'.self::MAX_MENU_ITEMS],
            'menus.*.items.*.children' => ['array', 'max:20'],
        ];

        foreach (['light', 'dark'] as $mode) {
            foreach (array_keys(ThemeOptions::COLORS) as $key) {
                $rules["theme.colors.{$mode}.{$key}"] = $color;
            }
        }

        foreach (ThemeOptions::choices() as $path => $choices) {
            $rules["theme.{$path}"] = ['required', Rule::in($choices)];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function itemErrors(\Illuminate\Validation\Validator $validator, string $path, array $item): void
    {
        $errors = $validator->errors();

        if (! is_string($item['type']) || ! array_key_exists($item['type'], self::MENU_ITEM_TYPES)) {
            $errors->add("{$path}.type", 'Choose what this link points to.');

            return;
        }

        if ($item['label'] !== null && (! is_string($item['label']) || mb_strlen($item['label']) > 60)) {
            $errors->add("{$path}.label", 'The label may be at most 60 characters.');
        }

        if (in_array($item['type'], ['url', 'anchor', 'blog'], true) && blank($item['label'])) {
            $errors->add("{$path}.label", 'Enter a label.');
        }

        if (in_array($item['type'], ['page', 'post', 'category'], true) && $item['target'] === null) {
            $errors->add("{$path}.target", 'Choose where this link goes.');
        }

        if ($item['type'] === 'url' && (! is_string($item['url']) || mb_strlen($item['url']) > 2048 || ! SafeUrl::isSafe($item['url']))) {
            $errors->add("{$path}.url", 'Enter a safe http(s), mailto:, tel:, relative or #anchor link.');
        }

        if ($item['type'] === 'anchor' && (! is_string($item['anchor']) || preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $item['anchor']) !== 1)) {
            $errors->add("{$path}.anchor", 'Use the section ID set on the block (letters, numbers, dashes and underscores).');
        }
    }

    /**
     * Keep only the known keys, with the right types.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        $defaults = self::defaults();
        $only = fn (array $values, array $keys) => Arr::only($values, array_keys($keys));
        $bools = fn (array $values, array $keys) => array_replace($values, array_map(fn ($key) => (bool) ($values[$key] ?? false), array_combine($keys, $keys)));

        $header = $only($data['header'], $defaults['header']);
        $header['announcement'] = $bools($only($header['announcement'], $defaults['header']['announcement']), ['enabled']);
        $header['primary_cta'] = $only($header['primary_cta'], $defaults['header']['primary_cta']);
        $header['secondary_cta'] = $only($header['secondary_cta'], $defaults['header']['secondary_cta']);
        $header = $bools($header, ['sticky', 'show_login', 'show_register', 'show_theme_toggle', 'show_search']);

        $footer = $bools($only($data['footer'], $defaults['footer']), ['show_logo', 'show_powered_by', 'show_source_link']);
        $footer['contact'] = $only($footer['contact'], $defaults['footer']['contact']);
        $footer['columns'] = array_values(array_map(fn ($c) => ['heading' => $c['heading'] ?? null, 'menu' => $c['menu'] ?? null], array_filter($footer['columns'], 'is_array')));
        $footer['social'] = array_values(array_map(fn ($s) => ['network' => $s['network'] ?? null, 'url' => $s['url'] ?? null], array_filter($footer['social'], 'is_array')));

        $colors = [];

        foreach (['light', 'dark'] as $mode) {
            $colors[$mode] = array_map('strtolower', $only($data['theme']['colors'][$mode], ThemeOptions::COLORS));
        }

        $typography = $only($data['theme']['typography'], $defaults['theme']['typography']);
        $typography['heading_weight'] = (string) $typography['heading_weight'];
        $typography['body_weight'] = (string) $typography['body_weight'];

        return [
            'theme' => [
                'preset' => $data['theme']['preset'],
                'colors' => $colors,
                'typography' => $typography,
                'layout' => $only($data['theme']['layout'], $defaults['theme']['layout']),
            ],
            'header' => $header,
            'footer' => $footer,
            'docs' => ['menu' => is_string($data['docs']['menu'] ?? null) ? $data['docs']['menu'] : null],
            'menus' => array_map(fn (array $menu) => [
                'id' => $menu['id'],
                'name' => $menu['name'] ?? null,
                'items' => $menu['items'],
            ], $data['menus']),
            'custom_css' => [
                'website' => is_string($data['custom_css']['website']) ? $data['custom_css']['website'] : null,
                'admin' => is_string($data['custom_css']['admin']) ? $data['custom_css']['admin'] : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function arrayAt(array $values, string $path): array
    {
        $value = Arr::get($values, $path);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(): array
    {
        $attributes = [];

        foreach (['light' => 'light', 'dark' => 'dark'] as $mode => $label) {
            foreach (ThemeOptions::COLORS as $key => $name) {
                $attributes["theme.colors.{$mode}.{$key}"] = strtolower($name)." ({$label} mode)";
            }
        }

        return $attributes + [
            'footer.social.*.url' => 'social link',
            'footer.contact.email' => 'email address',
            'footer.contact.phone' => 'phone number',
            'menus.*.name' => 'menu name',
        ];
    }
}
