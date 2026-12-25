<?php

namespace App\Templates;

/**
 * A ready-made website: pages, blog posts, forms, menus, header, footer and
 * theme, installed as ordinary content that can be edited afterwards.
 *
 * Content refers to things the installer creates with placeholders, which
 * it swaps for real values once they exist:
 *
 * - "@media:key", "@form:key", "@page:key", "@post:key", "@category:key"
 *   and "@tag:key" (a whole string) become the record's ID.
 * - "{page:key}" and "{post:key}" inside a string become the item's
 *   address, so links keep working if a slug had to change.
 * - "{site:name}" inside a string becomes the website's name.
 *
 * A template says nothing about colours or fonts beyond the preset it
 * suggests, so it works with every theme.
 */
abstract class StarterTemplate
{
    abstract public function key(): string;

    abstract public function name(): string;

    abstract public function description(): string;

    /** Heroicon shown beside the template in the admin. */
    abstract public function icon(): string;

    /** Theme preset key from ThemePresets. */
    abstract public function preset(): string;

    /**
     * Website custom CSS (Design > Custom CSS) that finishes the template's
     * look. Installed only on a site that has no custom CSS of its own.
     */
    public function customCss(): ?string
    {
        return null;
    }

    /**
     * What the template installs. Keys:
     *
     * - media: key => [file, alt, optional caption, and one of: source (a picture under
     *   resources/, such as demo/portfolio/studio.jpg), temp_file (a picture fetched into
     *   the system temporary directory, moved into the library), or colors (two #hex)
     *   and shape to draw one]
     * - forms: key => [name, kind, success_message]
     * - categories / tags: key => name
     * - pages / posts: key => [title, slug, blocks, ...content fields]
     * - homepage: page key
     * - features: setting key => true or false, modules the template needs (or switches off)
     * - design: header, footer and menus; the theme comes from preset(), and
     *   design.theme can adjust its settings (such as layout.container)
     *
     * @return array<string, mixed>
     */
    abstract public function definition(): array;

    /**
     * A drawn placeholder picture.
     *
     * @return array<string, mixed>
     */
    protected function artwork(string $file, string $from, string $to, string $shape = 'waves'): array
    {
        return ['file' => $file, 'alt' => 'Abstract artwork', 'colors' => [$from, $to], 'shape' => $shape];
    }

    // ---------------------------------------------------------------------
    // Rich text helpers
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  ...$nodes
     * @return array<string, mixed>
     */
    protected function richText(array ...$nodes): array
    {
        return ['type' => 'rich_text', 'data' => ['content' => ['type' => 'doc', 'content' => array_values($nodes)]]];
    }

    /**
     * @return array<string, mixed>
     */
    protected function heading(string $text, int $level = 2): array
    {
        return ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @return array<string, mixed>
     */
    protected function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @param  list<string>  $items
     * @return array<string, mixed>
     */
    protected function bullets(array $items): array
    {
        return ['type' => 'bulletList', 'content' => array_map(
            fn (string $item) => ['type' => 'listItem', 'content' => [$this->paragraph($item)]],
            $items,
        )];
    }

    /**
     * @return array<string, mixed>
     */
    protected function quote(string $text): array
    {
        return ['type' => 'blockquote', 'content' => [$this->paragraph($text)]];
    }

    /**
     * A menu link to a page the template creates.
     *
     * @return array<string, mixed>
     */
    protected function pageLink(string $page, string $label): array
    {
        return ['type' => 'page', 'label' => $label, 'target' => "@page:{$page}", 'children' => []];
    }

    /**
     * @return array<string, mixed>
     */
    protected function blogLink(string $label = 'Blog'): array
    {
        return ['type' => 'blog', 'label' => $label, 'children' => []];
    }

    /**
     * @return array<string, mixed>
     */
    protected function categoryLink(string $category, string $label): array
    {
        return ['type' => 'category', 'label' => $label, 'target' => "@category:{$category}", 'children' => []];
    }
}
