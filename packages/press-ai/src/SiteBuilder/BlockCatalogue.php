<?php

namespace Aioneris\PressAi\SiteBuilder;

use App\Blocks\BlockControls;
use App\Blocks\BlockRegistry;

/**
 * The blocks the site builder may use, described for the model from the
 * core's own block definitions (BlockRegistry::describe()).
 *
 * Left out: blocks that point at records the builder does not create
 * (posts, plans, reusable sections, files), need real web addresses it
 * would have to invent (video), or only make sense on long articles. Reviews
 * and client logos are left out too: made-up ones are against the law in
 * many countries, and the owner adds the real ones.
 */
final class BlockCatalogue
{
    public const TYPES = [
        'hero', 'rich_text', 'image', 'image_text', 'gallery', 'feature_grid', 'services',
        'call_to_action', 'faq', 'team', 'stats', 'portfolio',
        'contact_details', 'opening_hours', 'social_links', 'announcement', 'form', 'spacer',
    ];

    public function __construct(private readonly BlockRegistry $registry) {}

    /**
     * The allowed types that this installation has (all of them, normally).
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_values(array_filter(self::TYPES, fn (string $type) => $this->registry->has($type)));
    }

    /**
     * @return list<string>
     */
    public function backgrounds(): array
    {
        return BlockControls::OPTIONS['background'];
    }

    public function supportsBackground(string $type): bool
    {
        return in_array('background', $this->registry->get($type)->controls(), true);
    }

    /**
     * Block reference for the instructions: stable text, so it is cached.
     */
    public function describe(): string
    {
        $lines = [];

        foreach ($this->registry->describe() as $block) {
            if (! in_array($block['type'], self::TYPES, true)) {
                continue;
            }

            $lines[] = "### {$block['type']} ({$block['name']})";
            $lines[] = $block['description'];

            if ($block['type'] === 'rich_text') {
                $lines[] = 'data: {"markdown": "..."} Markdown with ## or ### headings, paragraphs, lists, quotes, **bold**, *italic* and [links](/page). No images, tables or HTML.';
                $lines[] = '';

                continue;
            }

            $lines[] = 'data fields and Laravel validation rules:';

            foreach ($block['rules'] as $field => $rules) {
                $lines[] = "- {$field}: ".implode('|', $rules);
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }
}
