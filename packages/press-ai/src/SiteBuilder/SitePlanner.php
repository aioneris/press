<?php

namespace Aioneris\PressAi\SiteBuilder;

use Aioneris\PressAi\LanguageModels\JsonRequest;
use Aioneris\PressAi\LanguageModels\LanguageModel;
use Aioneris\PressAi\Pictures\Pictures;
use App\Services\Design\DesignDocument;
use App\Services\Design\ThemeOptions;
use App\Services\Design\ThemePresets;
use App\Templates\SampleImages;
use Illuminate\Support\Str;

/**
 * First step: decide the look, the pages and the pictures of the site.
 *
 * The look is a theme preset to start from, three brand colours, and the
 * fonts and layout, all from the options Press offers; BrandTheme turns
 * them into the theme, adjusting colours until they are readable.
 *
 * The answer is tidied rather than trusted: keys and addresses are made
 * safe and unique, unknown options fall back to defaults, and lists are
 * capped, so later steps can rely on the plan's shape.
 *
 * @phpstan-type Plan array{
 *     summary: string,
 *     preset: string,
 *     theme: array{colors: array{light: array<string, string>, dark: array<string, string>}, typography: array<string, string>, layout: array<string, string>},
 *     header_layout: string,
 *     header_button: array{label: string, page_key: string}|null,
 *     footer_description: string,
 *     contact_form: bool,
 *     images: list<array{key: string, alt: string, subject: string, colors: array{string, string}, shape: string}>,
 *     pages: list<array{key: string, title: string, slug: string, outline: string, in_menu: bool}>,
 * }
 */
final class SitePlanner
{
    public const MAX_PAGES = 7;

    public const MAX_IMAGES = 8;

    public const HOME = 'home';

    private const PRESET_STYLES = [
        'clean' => 'modern sans-serif, versatile, violet accent',
        'editorial' => 'serif type, warm paper tones, suits writing, food, culture and crafts',
        'bold' => 'strong colours and large type, suits energetic brands, events and fitness',
        'minimal' => 'black and white, restrained, suits architecture, design and luxury',
    ];

    public function __construct(private readonly BrandTheme $brand) {}

    /**
     * @return Plan
     */
    public function plan(LanguageModel $model, string $description, Usage $usage, string $pictures = Pictures::DRAWN): array
    {
        $result = $model->generateJson(new JsonRequest(
            system: $this->instructions($pictures),
            messages: [['role' => 'user', 'content' => "Website description:\n\n".$description]],
            schemaName: 'site_plan',
            schema: $this->schema(),
            maxTokens: 8000,
        ));

        $usage->add($result);

        return $this->tidy($result->data);
    }

    public function instructions(string $pictures = Pictures::DRAWN): string
    {
        $presets = collect(ThemePresets::names())
            ->map(fn (string $name, string $key) => "- {$key}: ".(self::PRESET_STYLES[$key] ?? $name))
            ->implode("\n");

        $layouts = collect(DesignDocument::HEADER_LAYOUTS)
            ->map(fn (string $label, string $key) => "- {$key}: {$label}")
            ->implode("\n");

        $fonts = collect(ThemeOptions::FONTS)
            ->map(fn (array $font, string $key) => "{$key} ({$font['label']})")
            ->implode(', ');

        $max = self::MAX_PAGES;
        $images = self::MAX_IMAGES;

        $pictureRules = $pictures === Pictures::DRAWN
            ? <<<'TEXT'
            - Pictures are abstract gradient artworks drawn from two colours and a shape (waves, circles or blocks; mark for logo-like tiles). They fill hero backgrounds, image-and-text sections, galleries and portfolios until the owner uploads photos.
            - alt describes the artwork (for example "Abstract artwork in warm orange tones"). subject: a few English words for the photo it stands in for.
            TEXT
            : <<<'TEXT'
            - Pictures are real photographs, found or made from subject. They fill hero backgrounds, image-and-text sections, galleries and portfolios.
            - subject: what the photo shows, in a few concrete English words (for example "sourdough loaves on a wooden bakery counter"). No people's names, brands or text in the picture.
            - alt describes the photo for people who cannot see it, in the language of the description.
            - color_from, color_to and shape draw a stand-in artwork if no photo can be had. Use the shape mark only for logo-like tiles, which stay drawn artwork.
            TEXT;

        return <<<TEXT
        You plan websites for Press by C, a website builder. From the owner's description, decide the look, the pages, a few pictures and the header. Another step writes each page from your outlines.

        Pages:
        - 3 to {$max} pages. The first page is the home page, with key "home" and slug "home".
        - Choose pages the business really needs (for example about, services, menu, pricing, portfolio, contact). Do not add a blog.
        - key: short lowercase identifier (letters, digits, hyphens). slug: the page address, lowercase words joined by hyphens.
        - outline: 2 to 5 sentences naming the sections of the page in order and what each says.
        - in_menu: whether the page is linked from the main menu. The home page is reached through the logo, so false.

        Pictures:
        {$pictureRules}
        - Plan only pictures the pages will use, at most {$images}. Colours are #rrggbb hex that suit the brand.

        The look:
        - preset: the theme to start from. Its dark mode and anything you do not choose come from it.
        - brand: three #rrggbb colours that fit this business, not generic violet. primary is the main brand colour (buttons and links). accent is a second colour for highlights. background is the page colour: white or a very light tint, such as warm paper (#fffaf2) or cool mist (#f7fafc). Colours are adjusted for readability if needed.
        - typography: heading_font and body_font from: {$fonts}. A serif heading suits food, crafts, culture and law; a sans-serif suits tech, health and services. Pairing a serif heading with a sans-serif body works well. scale: compact, default or dramatic heading sizes. heading_weight: 500, 600, 700 or 800.
        - layout: container (narrow, default or wide page width), section_spacing (sm, md or lg), density (compact, comfortable or spacious), radius (none, sm, md or lg corners), button (rounded, pill or square), card (flat, bordered or elevated), shadow (none, soft or strong). Pick a coherent set: for example rounded corners, pill buttons and soft shadows feel friendly; no radius, square buttons and no shadow feel precise and formal.

        Other choices:
        - contact_form: true when visitors should be able to send a message; the contact page then shows the form.
        - header_button: one call to action in the header (label of 2 to 4 words and the key of the page it opens), or null.
        - footer_description: one sentence about the business for the footer.
        - summary: one sentence describing the business, its audience and tone, for the writers of each page.

        Theme presets:
        {$presets}

        Header layouts:
        {$layouts}

        Write all text in the language of the description.
        TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['summary', 'preset', 'brand', 'typography', 'layout', 'header_layout', 'header_button', 'footer_description', 'contact_form', 'images', 'pages'],
            'properties' => [
                'summary' => $string,
                'preset' => ['type' => 'string', 'enum' => array_keys(ThemePresets::names())],
                'brand' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['primary', 'accent', 'background'],
                    'properties' => ['primary' => $string, 'accent' => $string, 'background' => $string],
                ],
                'typography' => $this->choicesSchema('typography', BrandTheme::TYPOGRAPHY),
                'layout' => $this->choicesSchema('layout', BrandTheme::LAYOUT),
                'header_layout' => ['type' => 'string', 'enum' => array_keys(DesignDocument::HEADER_LAYOUTS)],
                'header_button' => ['anyOf' => [
                    ['type' => 'null'],
                    [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['label', 'page_key'],
                        'properties' => ['label' => $string, 'page_key' => $string],
                    ],
                ]],
                'footer_description' => $string,
                'contact_form' => ['type' => 'boolean'],
                'images' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['key', 'alt', 'subject', 'color_from', 'color_to', 'shape'],
                    'properties' => [
                        'key' => $string,
                        'alt' => $string,
                        'subject' => $string,
                        'color_from' => $string,
                        'color_to' => $string,
                        'shape' => ['type' => 'string', 'enum' => SampleImages::SHAPES],
                    ],
                ]],
                'pages' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['key', 'title', 'slug', 'outline', 'in_menu'],
                    'properties' => [
                        'key' => $string,
                        'title' => $string,
                        'slug' => $string,
                        'outline' => $string,
                        'in_menu' => ['type' => 'boolean'],
                    ],
                ]],
            ],
        ];
    }

    /**
     * An object with one enum per theme setting, from ThemeOptions.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function choicesSchema(string $group, array $keys): array
    {
        $choices = ThemeOptions::choices();
        $properties = [];

        foreach ($keys as $key) {
            $properties[$key] = ['type' => 'string', 'enum' => $choices["{$group}.{$key}"]];
        }

        return ['type' => 'object', 'additionalProperties' => false, 'required' => $keys, 'properties' => $properties];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Plan
     */
    public function tidy(array $data): array
    {
        $pages = [];
        $keys = [];
        $slugs = [];

        foreach (array_values((array) ($data['pages'] ?? [])) as $index => $page) {
            if (! is_array($page) || count($pages) >= self::MAX_PAGES) {
                continue;
            }

            $title = Str::limit(trim((string) ($page['title'] ?? '')), 200, '');
            if ($title === '') {
                continue;
            }

            $key = $index === 0 ? self::HOME : $this->unique($this->key((string) ($page['key'] ?? $title)) ?: 'page', $keys);
            $slug = $index === 0 ? self::HOME : $this->unique(Str::limit(Str::slug((string) ($page['slug'] ?? '')) ?: Str::slug($title), 100, '') ?: $key, $slugs);
            $keys[] = $key;
            $slugs[] = $slug;

            $pages[] = [
                'key' => $key,
                'title' => $title,
                'slug' => $slug,
                'outline' => Str::limit(trim((string) ($page['outline'] ?? '')), 1500, ''),
                'in_menu' => $index !== 0 && (bool) ($page['in_menu'] ?? true),
            ];
        }

        if ($pages === []) {
            $pages[] = ['key' => self::HOME, 'title' => 'Home', 'slug' => self::HOME, 'outline' => '', 'in_menu' => false];
        }

        $images = [];
        $imageKeys = [];

        foreach ((array) ($data['images'] ?? []) as $image) {
            if (! is_array($image) || count($images) >= self::MAX_IMAGES) {
                continue;
            }

            $key = $this->unique($this->key((string) ($image['key'] ?? '')) ?: 'picture', $imageKeys);
            $imageKeys[] = $key;

            $images[] = [
                'key' => $key,
                'alt' => Str::limit(trim((string) ($image['alt'] ?? '')) ?: 'Abstract artwork', 300, ''),
                'subject' => Str::limit(trim((string) ($image['subject'] ?? '')), 200, ''),
                'colors' => [$this->hex($image['color_from'] ?? null, '#1e3a8a'), $this->hex($image['color_to'] ?? null, '#0ea5e9')],
                'shape' => in_array($image['shape'] ?? null, SampleImages::SHAPES, true) ? $image['shape'] : 'waves',
            ];
        }

        $button = $data['header_button'] ?? null;
        $button = is_array($button)
            && in_array($this->key((string) ($button['page_key'] ?? '')), $keys, true)
            && trim((string) ($button['label'] ?? '')) !== ''
                ? ['label' => Str::limit(trim((string) $button['label']), 40, ''), 'page_key' => $this->key((string) $button['page_key'])]
                : null;

        $preset = array_key_exists($data['preset'] ?? '', ThemePresets::names()) ? $data['preset'] : ThemePresets::DEFAULT;

        return [
            'summary' => Str::limit(trim((string) ($data['summary'] ?? '')), 500, ''),
            'preset' => $preset,
            'theme' => $this->brand->make(
                $preset,
                array_map(fn ($color) => $this->hex($color, ''), array_intersect_key((array) ($data['brand'] ?? []), array_flip(['primary', 'accent', 'background']))),
                (array) ($data['typography'] ?? []),
                (array) ($data['layout'] ?? []),
            ),
            'header_layout' => array_key_exists($data['header_layout'] ?? '', DesignDocument::HEADER_LAYOUTS) ? $data['header_layout'] : 'logo_left',
            'header_button' => $button,
            'footer_description' => Str::limit(trim((string) ($data['footer_description'] ?? '')), 500, ''),
            'contact_form' => (bool) ($data['contact_form'] ?? false),
            'images' => $images,
            'pages' => $pages,
        ];
    }

    private function key(string $value): string
    {
        return Str::limit(trim((string) preg_replace('/[^a-z0-9-]+/', '-', Str::lower(Str::ascii($value))), '-'), 40, '');
    }

    /**
     * @param  list<string>  $taken
     */
    private function unique(string $value, array $taken): string
    {
        $candidate = $value;

        for ($n = 2; in_array($candidate, $taken, true) || $candidate === self::HOME; $n++) {
            $candidate = "{$value}-{$n}";
        }

        return $candidate;
    }

    private function hex(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : $fallback;
    }
}
