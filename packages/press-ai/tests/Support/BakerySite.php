<?php

namespace Aioneris\PressAi\Tests\Support;

/**
 * Replies a model might give for a small bakery website.
 */
final class BakerySite
{
    public const DESCRIPTION = 'A family bakery in Leeds selling sourdough, pastries and celebration cakes. Warm and friendly. We take cake orders and want to show our menu and opening hours.';

    /**
     * @return array<string, mixed>
     */
    public static function plan(array $override = []): array
    {
        return array_replace([
            'summary' => 'A warm family bakery in Leeds for local bread lovers and people ordering celebration cakes.',
            'preset' => 'editorial',
            'header_layout' => 'logo_left',
            'header_button' => ['label' => 'Order a cake', 'page_key' => 'contact'],
            'footer_description' => 'Fresh bread and cakes, baked in Leeds every morning.',
            'contact_form' => true,
            'images' => [
                ['key' => 'loaf', 'alt' => 'Sourdough loaves on the bakery counter', 'subject' => 'sourdough loaves on a wooden bakery counter', 'color_from' => '#7c2d12', 'color_to' => '#f59e0b', 'shape' => 'waves'],
                ['key' => 'unused', 'alt' => 'Abstract artwork', 'subject' => 'flour', 'color_from' => '#000000', 'color_to' => '#ffffff', 'shape' => 'circles'],
            ],
            'pages' => [
                ['key' => 'home', 'title' => 'Home', 'slug' => 'home', 'outline' => 'Hero, what we bake, call to order.', 'in_menu' => false],
                ['key' => 'menu', 'title' => 'Our menu', 'slug' => 'menu', 'outline' => 'Breads and pastries with short descriptions.', 'in_menu' => true],
                ['key' => 'contact', 'title' => 'Order a cake', 'slug' => 'order', 'outline' => 'Order form and opening hours.', 'in_menu' => true],
            ],
        ], $override);
    }

    /**
     * A small JPEG, as a stock photo service or an image model would send.
     */
    public static function jpeg(): string
    {
        $image = imagecreatetruecolor(32, 24);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 180, 120, 60));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    public static function page(array $blocks, string $seo = 'Fresh sourdough and cakes from a family bakery in Leeds.'): array
    {
        return ['seo_description' => $seo, 'blocks' => array_map(fn (array $block) => [
            'type' => $block['type'],
            'data_json' => json_encode($block['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'background' => $block['background'] ?? 'none',
        ], $blocks)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function home(): array
    {
        return self::page([
            ['type' => 'hero', 'data' => [
                'variant' => 'background_image', 'heading' => 'Baked in Leeds every morning',
                'subheading' => 'Sourdough, pastries and cakes made by our family since dawn.',
                'image_id' => '@media:loaf',
                'buttons' => [['label' => 'Order a cake', 'url' => '{page:contact}', 'style' => 'primary']],
            ]],
            ['type' => 'rich_text', 'data' => ['markdown' => "## Why we bake\n\nGood bread takes **time**. Ours rests for 36 hours.\n\n- Local flour\n- No shortcuts"]],
            ['type' => 'call_to_action', 'background' => 'primary', 'data' => [
                'variant' => 'centered', 'heading' => 'Planning a celebration?', 'text' => null,
                'buttons' => [['label' => 'Order a cake', 'url' => '{page:contact}', 'style' => 'secondary']],
            ]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function menu(): array
    {
        return self::page([
            ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Our menu', 'subheading' => null, 'image_id' => null, 'buttons' => []]],
            ['type' => 'services', 'background' => 'muted', 'data' => ['heading' => 'Breads', 'intro' => null, 'columns' => 3, 'items' => [
                ['icon' => 'leaf', 'title' => 'Country sourdough', 'description' => 'Our everyday loaf.', 'price' => null, 'link_label' => null, 'link_url' => null],
            ]]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function contact(): array
    {
        return self::page([
            ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Order a cake', 'subheading' => 'Tell us about your celebration.', 'image_id' => null, 'buttons' => []]],
            ['type' => 'form', 'data' => ['form_id' => '@form:contact', 'heading' => 'Your order', 'intro' => null]],
            ['type' => 'contact_details', 'data' => ['heading' => 'Visit us', 'intro' => null, 'source' => 'site', 'email' => null, 'phone' => null, 'address' => null, 'map_url' => null]],
        ]);
    }
}
