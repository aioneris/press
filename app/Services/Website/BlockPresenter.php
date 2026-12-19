<?php

namespace App\Services\Website;

use App\Blocks\BlockControls;
use App\Blocks\BlockRegistry;
use App\Blocks\Icons;
use App\Blocks\RichText\RichTextRenderer;
use App\Models\Form;
use App\Models\ReusableSection;
use App\Services\Apps\AppBlocks;
use App\Services\Apps\BlockAudience;
use App\Services\Collections\EntryContext;
use App\Services\Collections\EntryListings;
use App\Services\Collections\EntryPresenter;
use App\Services\Collections\Placeholders;
use App\Services\Design\SiteDesignService;
use App\Services\Forms\Captcha;
use App\Services\Forms\FormFields;
use App\Services\Forms\FormSubmitter;
use App\Support\Features;
use App\Support\SafeUrl;
use App\Support\VideoUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Turns stored blocks into the public data contract the React renderer
 * receives. Every block type has an explicit shape here: media IDs become
 * public image objects, rich text becomes escaped HTML, and blocks hidden
 * through their visibility setting are removed before they leave the
 * server.
 *
 * Keep the shapes in sync with resources/js/types/blocks.ts.
 */
class BlockPresenter
{
    private RichTextRenderer $richText;

    /** @var list<array{id: string, text: string, level: int}> */
    private array $headings = [];

    /** How deep reusable sections may show other sections. */
    private const MAX_SECTION_DEPTH = 3;

    /** @var list<int> Reusable sections being shown, innermost last. */
    private array $sectionStack = [];

    /** The post being shown, for related posts. */
    private ?int $postId = null;

    /** The collection entry being shown, for its page layout. */
    private ?EntryContext $entry = null;

    /** @var array{path: string, title: string}|null Where the blocks are shown, for breadcrumbs. */
    private ?array $location = null;

    /** Blocks that show other content, whose text is not the layout's to fill in. */
    private const SHOWS_OTHER_CONTENT = ['section', 'reusable_section', 'collection_list', 'entry_fields', 'post_list', 'breadcrumbs', 'pricing_table', ...AppBlocks::TYPES];

    /** Request attribute: the blocks shown depend on who is asking, so the response must not be kept. */
    public const PERSONAL = 'content.personal';

    /** Request attribute: an unpublished version is shown to somebody who may see all of it. */
    public const PREVIEW = 'content.preview';

    /** @var list<string> Collections the page opens single items of. */
    private array $opens = [];

    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly PublicMedia $media,
    ) {
        $this->richText = new RichTextRenderer($media);
    }

    /**
     * @param  array<string, mixed>  $context  Added to log entries for invalid blocks. "path" and "title" also say where the blocks are shown.
     * @param  EntryContext|null  $entry  The entry a collection's page layout is shown for.
     * @return list<array<string, mixed>>
     */
    public function present(mixed $blocks, array $context = [], ?EntryContext $entry = null): array
    {
        $this->headings = [];
        $this->richText->resetHeadingIds();
        $this->postId = is_int($context['post_id'] ?? null) ? $context['post_id'] : null;
        $this->entry = $entry;
        $this->location = isset($context['path'], $context['title']) ? ['path' => (string) $context['path'], 'title' => (string) $context['title']] : null;

        $prepared = $this->registry->prepareForRender(
            is_array($blocks) ? $this->registry->upgrade($blocks) : [],
            $context,
        );

        $this->media->load(array_values($this->registry->mediaReferences($prepared)));
        $this->opens = Features::apps() ? $this->opens($prepared) : [];
        $presented = $this->list($prepared);

        if ($entry !== null) {
            $this->headings = Placeholders::fill($this->headings, $entry);
        }

        return $this->withContents($presented);
    }

    /**
     * Fill table of contents blocks with the headings found on the whole
     * page, which are only known once every block has been presented.
     * Contents blocks with nothing to list are removed.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private function withContents(array $blocks): array
    {
        $filled = [];

        foreach ($blocks as $block) {
            if ($block['type'] === 'table_of_contents') {
                $depth = $block['data']['depth'];
                $block['data']['headings'] = array_values(array_filter($this->headings, fn (array $heading) => $heading['level'] <= $depth));

                if ($block['data']['headings'] === []) {
                    continue;
                }
            } elseif ($block['type'] === 'section') {
                $block['data']['columns'] = array_map(fn (array $column) => ['blocks' => $this->withContents($column['blocks'])], $block['data']['columns']);
            } elseif ($block['type'] === 'reusable_section') {
                $block['data']['blocks'] = $this->withContents($block['data']['blocks']);
            }

            $filled[] = $block;
        }

        return $filled;
    }

    /**
     * Headings found in rich text blocks by the last present() call, for a
     * table of contents.
     *
     * @return list<array{id: string, text: string, level: int}>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private function list(array $blocks): array
    {
        $presented = [];

        foreach ($blocks as $block) {
            $settings = is_array($block['settings'] ?? null) ? $block['settings'] : [];

            if (($settings['visibility'] ?? null) === 'hidden' || ! $this->isFor($settings[BlockControls::AUDIENCE] ?? null)) {
                continue;
            }

            unset($settings[BlockControls::AUDIENCE]);

            $data = $this->data((string) $block['type'], is_array($block['data'] ?? null) ? $block['data'] : [], $block);

            if ($data === null) {
                continue;
            }

            if ($this->entry !== null && ! in_array($block['type'], self::SHOWS_OTHER_CONTENT, true)) {
                $data = Placeholders::fill($data, $this->entry);
            }

            $presented[] = [
                'id' => (string) $block['id'],
                'type' => (string) $block['type'],
                'data' => $data,
                'settings' => array_filter($settings, fn ($value) => $value !== null),
            ];
        }

        return $presented;
    }

    /**
     * What is shown depends on who is asking: no cache may keep it, and the
     * browser's history holds it encrypted, unreadable after signing out.
     */
    public static function personal(Request $request): void
    {
        $request->attributes->set(self::PERSONAL, true);

        if ($request->user() !== null) {
            Inertia::encryptHistory();
        }
    }

    /**
     * Whether a block is for the person asking. Previews show every block.
     */
    private function isFor(mixed $audience): bool
    {
        if (blank($audience)) {
            return true;
        }

        self::personal(request());

        return request()->attributes->get(self::PREVIEW) === true
            || app(BlockAudience::class)->includes((string) $audience, request(), $this->entry, $this->opens);
    }

    /**
     * Collections with an item block among these blocks.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return list<string>
     */
    private function opens(array $blocks): array
    {
        $keys = [];

        foreach ($blocks as $block) {
            if ($block['type'] === 'record_detail') {
                $keys[] = (string) $block['data']['collection'];
            }

            foreach ($block['type'] === 'section' ? $block['data']['columns'] : [] as $column) {
                array_push($keys, ...$this->opens($column['blocks'] ?? []));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Blocks of the website's app are made for the person asking.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function app(string $type, array $data, array $block): ?array
    {
        self::personal(request());
        $app = app(AppBlocks::class);

        return match ($type) {
            'record_form' => $app->form($data, (string) $block['id'], $this->entry, request(), request()->attributes->get(self::PREVIEW) === true),
            'record_list' => $app->list($data, $this->listId($block), $this->entry, request(), $this->opens),
            'record_numbers' => $app->numbers($data, $this->entry, request()),
            'record_chart' => $app->chart($data, $this->entry, request()),
            default => $app->detail($data, (string) $block['id'], request()),
        };
    }

    /**
     * Public data for one block, or null when the block has nothing to show
     * (for example an image block whose image was removed).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function data(string $type, array $data, array $block): ?array
    {
        return match ($type) {
            'hero' => [
                'variant' => $data['variant'],
                'heading' => $data['heading'],
                'subheading' => $data['subheading'],
                'image' => $this->media->image($data['image_id']),
                'buttons' => $this->buttons($data['buttons']),
            ],
            'rich_text' => $this->richText($data),
            'callout' => $this->callout($data),
            'image' => ($image = $this->media->image($data['media_id'], $data['alt'])) ? [
                'image' => $image,
                'caption' => $data['caption'],
                'alignment' => $data['alignment'],
            ] : null,
            'section' => [
                'variant' => $data['variant'],
                'columns' => array_map(
                    fn (array $column) => ['blocks' => $this->list($column['blocks'] ?? [])],
                    $data['columns'],
                ),
            ],
            'gallery' => $this->gallery($data),
            'image_text' => [
                'image' => $this->media->image($data['media_id'], $data['alt']),
                'image_position' => $data['image_position'],
                'eyebrow' => $data['eyebrow'],
                'heading' => $data['heading'],
                'text' => $data['text'],
                'buttons' => $this->buttons($data['buttons']),
            ],
            'feature_grid' => [
                'heading' => $data['heading'],
                'intro' => $data['intro'],
                'columns' => $data['columns'],
                'items' => array_map(fn (array $item) => [
                    'icon' => $item['icon'] ?? null,
                    'title' => $item['title'],
                    'description' => $item['description'] ?? null,
                    'link' => filled($item['link_url'] ?? null)
                        ? ['label' => $item['link_label'] ?? '', 'url' => $item['link_url']]
                        : null,
                ], $data['items']),
            ],
            'call_to_action' => [
                'variant' => $data['variant'],
                'heading' => $data['heading'],
                'text' => $data['text'],
                'buttons' => $this->buttons($data['buttons']),
            ],
            'faq' => [
                'heading' => $data['heading'],
                'items' => array_map(fn (array $item) => [
                    'question' => $item['question'],
                    'answer' => $item['answer'],
                ], $data['items']),
            ],
            'testimonials' => [
                'variant' => $data['variant'],
                'heading' => $data['heading'],
                'items' => array_map(fn (array $item) => [
                    'quote' => $item['quote'],
                    'name' => $item['name'],
                    'position' => $item['position'] ?? null,
                    'company' => $item['company'] ?? null,
                    'image' => $this->media->image($item['media_id'] ?? null, $item['name']),
                ], $data['items']),
            ],
            'video' => $this->video($data),
            'spacer' => ['size' => $data['size'], 'divider' => $data['divider']],
            'files' => $this->files($data),
            'form' => $this->form($data),
            'reusable_section' => $this->reusableSection($data),
            'services' => [
                'heading' => $data['heading'],
                'intro' => $data['intro'],
                'columns' => $data['columns'],
                'items' => array_map(fn (array $item) => [
                    'icon' => $this->icon($item['icon'] ?? null),
                    'title' => $item['title'],
                    'description' => $item['description'] ?? null,
                    'price' => $item['price'] ?? null,
                    'link' => filled($item['link_url'] ?? null) ? ['label' => $item['link_label'] ?? '', 'url' => $item['link_url']] : null,
                ], $data['items']),
            ],
            'team' => [
                'heading' => $data['heading'],
                'intro' => $data['intro'],
                'columns' => $data['columns'],
                'members' => array_map(fn (array $member) => [
                    'name' => $member['name'],
                    'role' => $member['role'] ?? null,
                    'bio' => $member['bio'] ?? null,
                    'image' => $this->media->image($member['media_id'] ?? null, $member['name']),
                    'links' => $this->socialLinks($member['links'] ?? []),
                ], $data['members']),
            ],
            'logos' => $this->logos($data),
            'stats' => [
                'heading' => $data['heading'],
                'intro' => $data['intro'],
                'animate' => (bool) $data['animate'],
                'items' => array_map(fn (array $item) => [
                    'value' => (float) $item['value'],
                    'decimals' => str_contains((string) $item['value'], '.') ? min(2, strlen(rtrim(explode('.', (string) $item['value'])[1], '0'))) : 0,
                    'prefix' => $item['prefix'] ?? null,
                    'suffix' => $item['suffix'] ?? null,
                    'label' => $item['label'],
                    'description' => $item['description'] ?? null,
                ], $data['items']),
            ],
            'portfolio' => $this->portfolio($data),
            'contact_details' => $this->contactDetails($data),
            'opening_hours' => [
                'heading' => $data['heading'],
                'note' => $data['note'],
                'days' => array_map(fn (array $day) => [
                    'day' => $day['day'],
                    'closed' => (bool) ($day['closed'] ?? false),
                    'opens' => ($day['closed'] ?? false) ? null : $day['opens'],
                    'closes' => ($day['closed'] ?? false) ? null : $day['closes'],
                ], $data['days']),
            ],
            'social_links' => ($links = $this->socialLinks($data['source'] === 'site' ? $this->footer()['social'] : ($data['links'] ?? []))) ? [
                'variant' => $data['variant'],
                'heading' => $data['heading'],
                'links' => $links,
            ] : null,
            'announcement' => [
                'text' => $data['text'],
                'tone' => $data['tone'],
                'icon' => $this->icon($data['icon'] ?? null),
                'link' => filled($data['link_url'] ?? null) ? ['label' => $data['link_label'] ?? '', 'url' => $data['link_url']] : null,
                'dismissible' => (bool) $data['dismissible'],
            ],
            'post_list' => app(PostListings::class)->forBlock($data, $this->postId),
            'collection_list' => app(EntryListings::class)->forBlock($data, $this->listId($block), $this->entry, request()),
            'entry_fields' => app(EntryPresenter::class)->details($data, $this->entry),
            'breadcrumbs' => $this->breadcrumbs($data),
            'record_form', 'record_list', 'record_detail', 'record_numbers', 'record_chart' => $this->app($type, $data, $block),
            'author' => [
                'heading' => $data['heading'],
                'name' => $data['name'],
                'role' => $data['role'],
                'bio' => $data['bio'],
                'image' => $this->media->image($data['media_id'], $data['name']),
                'link' => filled($data['link_url'] ?? null) ? ['label' => $data['link_label'] ?? '', 'url' => $data['link_url']] : null,
            ],
            // Headings are added by withContents() once the page is complete.
            'table_of_contents' => ['heading' => $data['heading'], 'depth' => $data['depth'], 'headings' => []],
            'pricing_table' => app(PricingPlans::class)->forBlock($data),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function richText(array $data): array
    {
        $rendered = $this->richText->render($data['content']);
        array_push($this->headings, ...$rendered['headings']);

        return ['html' => $rendered['html']];
    }

    /**
     * Short, stable name for a list's query parameters: its HTML ID, or the
     * end of its block ID.
     *
     * @param  array<string, mixed>  $block
     */
    private function listId(array $block): string
    {
        $anchor = $block['settings']['anchor'] ?? null;

        return is_string($anchor) && $anchor !== '' ? $anchor : 'l'.strtolower(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $block['id']), -6));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function breadcrumbs(array $data): ?array
    {
        $trail = $this->location === null ? [] : app(Breadcrumbs::class)->trail($this->location['path'], $this->location['title'], $data['home_label']);

        return count($trail) < 2 ? null : ['items' => $trail];
    }

    /**
     * A callout's headings stay out of the page's table of contents.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function callout(array $data): array
    {
        return ['variant' => $data['variant'], 'title' => $data['title'], 'html' => $this->richText->render($data['content'])['html']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function gallery(array $data): ?array
    {
        $images = [];

        foreach ($data['images'] as $item) {
            if ($image = $this->media->image($item['media_id'], $item['alt'] ?? null)) {
                $images[] = ['image' => $image, 'caption' => $item['caption'] ?? null];
            }
        }

        return $images === [] ? null : [
            'heading' => $data['heading'],
            'columns' => $data['columns'],
            'lightbox' => $data['lightbox'],
            'images' => $images,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function files(array $data): ?array
    {
        $files = [];

        foreach ($data['files'] as $item) {
            if ($file = $this->media->file($item['media_id'], $item['label'] ?? null)) {
                $files[] = $file + ['description' => $item['description'] ?? null];
            }
        }

        return $files === [] ? null : ['heading' => $data['heading'], 'files' => $files];
    }

    /**
     * A reusable section's live blocks. Sections already being shown are
     * skipped, so a loop in stored data can never recurse.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function reusableSection(array $data): ?array
    {
        $id = (int) $data['section_id'];

        if (in_array($id, $this->sectionStack, true) || count($this->sectionStack) >= self::MAX_SECTION_DEPTH) {
            return null;
        }

        // Cached under the website version, which every section publish replaces.
        $blocks = app(PublicCache::class)->remember("section.{$id}", fn () => ReusableSection::query()->with('publishedVersion')->find($id)?->publishedVersion?->get('blocks') ?? []);

        if (! is_array($blocks) || $blocks === []) {
            return null;
        }

        $prepared = $this->registry->prepareForRender($this->registry->upgrade($blocks), ['reusable_section' => $id]);
        $this->media->load(array_values($this->registry->mediaReferences($prepared)));

        $this->sectionStack[] = $id;
        $presented = $this->list($prepared);
        array_pop($this->sectionStack);

        return $presented === [] ? null : ['blocks' => $presented];
    }

    /**
     * The form's fields and a fresh spam-check token. Nothing when the form
     * is turned off or gone.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function form(array $data): ?array
    {
        $form = Form::query()->where('is_enabled', true)->find((int) $data['form_id']);

        if ($form === null) {
            return null;
        }

        $captcha = app(Captcha::class);

        return [
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'form' => [
                'id' => $form->getKey(),
                'kind' => $form->kind,
                'action' => route('website.forms.submit', ['form' => $form->getKey()], false),
                'fields' => array_map(fn (array $field) => [
                    'key' => $field['key'],
                    'type' => $field['type'],
                    'label' => $field['label'],
                    'required' => $field['required'],
                    'placeholder' => $field['placeholder'],
                    'help' => $field['help'],
                    'options' => $field['options'],
                    'max_length' => FormFields::MAX_LENGTH[$field['type']] ?? null,
                ], $form->fields),
                'submit_label' => $form->submit_label ?: ($form->kind === 'newsletter' ? __('Subscribe') : __('Send')),
                'token' => app(FormSubmitter::class)->token(),
                'captcha_site_key' => $form->use_captcha && $captcha->enabled() ? $captcha->siteKey() : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function video(array $data): ?array
    {
        $video = VideoUrl::parse($data['url']);

        return $video ? [
            'provider' => $video['provider'],
            'embed_url' => VideoUrl::embedUrl($data['url']),
            'watch_url' => $data['url'],
            'title' => $data['title'],
            'caption' => $data['caption'],
            'aspect_ratio' => $data['aspect_ratio'],
        ] : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function logos(array $data): ?array
    {
        $logos = [];

        foreach ($data['logos'] as $item) {
            if ($image = $this->media->image($item['media_id'], $item['name'])) {
                $logos[] = ['image' => $image, 'name' => $item['name'], 'url' => $item['url'] ?? null];
            }
        }

        return $logos === [] ? null : [
            'variant' => $data['variant'],
            'heading' => $data['heading'],
            'grayscale' => (bool) $data['grayscale'],
            'logos' => $logos,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function portfolio(array $data): ?array
    {
        $projects = [];

        foreach ($data['projects'] as $item) {
            if ($image = $this->media->image($item['media_id'], $item['title'])) {
                $projects[] = [
                    'image' => $image,
                    'title' => $item['title'],
                    'category' => filled($item['category'] ?? null) ? $item['category'] : null,
                    'description' => $item['description'] ?? null,
                    'url' => $item['link_url'] ?? null,
                ];
            }
        }

        return $projects === [] ? null : [
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'columns' => $data['columns'],
            'filters' => (bool) $data['filters'],
            'projects' => $projects,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function contactDetails(array $data): ?array
    {
        $details = $data['source'] === 'site'
            ? $this->footer()['contact']
            : ['email' => $data['email'], 'phone' => $data['phone'], 'address' => $data['address']];

        $details = array_map(fn ($value) => is_string($value) && trim($value) !== '' ? trim($value) : null, [
            'email' => $details['email'] ?? null,
            'phone' => $details['phone'] ?? null,
            'address' => $details['address'] ?? null,
        ]);

        if (array_filter($details) === []) {
            return null;
        }

        return [
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            ...$details,
            'map_url' => $data['map_url'],
        ];
    }

    /**
     * The footer of the design this request shows, for blocks that reuse
     * its contact details and social links.
     *
     * @return array{contact: array<string, mixed>, social: list<array<string, mixed>>}
     */
    private function footer(): array
    {
        $footer = app(SiteDesignService::class)->forRequest()['footer'] ?? [];

        return [
            'contact' => is_array($footer['contact'] ?? null) ? $footer['contact'] : [],
            'social' => is_array($footer['social'] ?? null) ? array_values($footer['social']) : [],
        ];
    }

    /**
     * @param  array<int, mixed>  $links
     * @return list<array{network: string, url: string}>
     */
    private function socialLinks(array $links): array
    {
        $safe = [];

        foreach ($links as $link) {
            if (is_array($link) && is_string($link['network'] ?? null) && SafeUrl::isSafe($link['url'] ?? null, allowRelative: false)) {
                $safe[] = ['network' => $link['network'], 'url' => (string) $link['url']];
            }
        }

        return $safe;
    }

    private function icon(mixed $name): ?string
    {
        return is_string($name) ? (Icons::RENAMED[$name] ?? $name) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $buttons
     * @return list<array{label: string, url: string, style: string}>
     */
    private function buttons(array $buttons): array
    {
        return array_values(array_map(fn (array $button) => [
            'label' => $button['label'],
            'url' => $button['url'],
            'style' => $button['style'],
        ], $buttons));
    }
}
