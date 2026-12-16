<?php

namespace Chikaima\PressAi\SiteBuilder;

use Chikaima\PressAi\LanguageModels\LanguageModel;
use Chikaima\PressAi\Pictures\Picture;
use Chikaima\PressAi\Pictures\Pictures;
use Closure;

/**
 * Writes a whole website from a description: a plan, then each page, then
 * its pictures, then a template definition for TemplateInstaller. Nothing
 * is saved here: fetched pictures wait in the temporary directory.
 *
 * @phpstan-import-type Plan from SitePlanner
 */
final class SiteGenerator
{
    public function __construct(
        private readonly SitePlanner $planner,
        private readonly PageWriter $writer,
        private readonly Pictures $pictures,
    ) {}

    /**
     * @param  Usage  $usage  Filled in as requests are made, so it is complete even if a later request fails.
     * @param  Closure(string $step, int $percent): void  $progress
     * @param  string  $pictures  Pictures::DRAWN, STOCK or GENERATED.
     * @return array{template: GeneratedTemplate, plan: Plan, dropped: array<string, list<string>>, pictures: array<string, Picture>}
     */
    public function generate(LanguageModel $model, string $description, Usage $usage, Closure $progress, string $pictures = Pictures::DRAWN): array
    {
        $progress('Planning the pages and the look', 5);
        $plan = $this->planner->plan($model, $description, $usage, $pictures);

        $pages = [];
        $dropped = [];
        $count = count($plan['pages']);

        foreach ($plan['pages'] as $index => $page) {
            $progress(sprintf('Writing %s (page %d of %d)', $page['title'], $index + 1, $count), 10 + (int) floor(80 * $index / $count));

            $written = $this->writer->write($model, $description, $plan, $page, $usage);
            $pages[$page['key']] = $written;

            if ($written['dropped'] !== []) {
                $dropped[$page['title']] = $written['dropped'];
            }
        }

        $found = $this->findPictures($plan, $pages, $pictures, $usage, $progress);

        $progress('Saving the drafts', 92);

        return [
            'template' => new GeneratedTemplate($this->definition($plan, $pages, $found), $plan['preset']),
            'plan' => $plan,
            'dropped' => $dropped,
            'pictures' => $found,
        ];
    }

    /**
     * Photos for the pictures the pages use. Logo-like tiles, and pictures
     * no photo could be had for, stay drawn artwork.
     *
     * @param  Plan  $plan
     * @param  array<string, array<string, mixed>>  $pages
     * @param  Closure(string $step, int $percent): void  $progress
     * @return array<string, Picture>
     */
    private function findPictures(array $plan, array $pages, string $choice, Usage $usage, Closure $progress): array
    {
        $usage->pictures = $choice;
        $source = $this->pictures->source($choice);
        $wanted = array_values(array_filter(
            $plan['images'],
            fn (array $image) => $image['shape'] !== 'mark' && $image['subject'] !== '' && $this->uses($pages, $image['key']),
        ));

        if ($source === null || $wanted === []) {
            return [];
        }

        $found = [];
        $style = $plan['summary'];

        foreach ($wanted as $index => $image) {
            $progress(
                sprintf($source->paid() ? 'Making pictures (%d of %d)' : 'Finding photos (%d of %d)', $index + 1, count($wanted)),
                88 + (int) floor(4 * $index / count($wanted)),
            );

            $picture = $source->find($image['subject'], $style);

            if ($picture === null) {
                continue;
            }

            $found[$image['key']] = $picture;

            if ($source->paid()) {
                $usage->addPicture($source);
            } else {
                $usage->stockPhotos++;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $pages
     */
    private function uses(array $pages, string $key): bool
    {
        return str_contains(json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', '"@media:'.$key.'"');
    }

    /**
     * @param  Plan  $plan
     * @param  array<string, array{blocks: list<array<string, mixed>>, seo_description: ?string, dropped: list<string>}>  $pages
     * @param  array<string, Picture>  $pictures  Photos found for some of the plan's pictures.
     * @return array<string, mixed>
     */
    public function definition(array $plan, array $pages, array $pictures = []): array
    {
        $used = json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';

        // Only the pictures and form the pages ended up using are created.
        $media = [];
        foreach ($plan['images'] as $image) {
            $picture = $pictures[$image['key']] ?? null;

            if ($picture !== null) {
                $media[$image['key']] = [
                    'file' => $image['key'].'.'.$picture->extension,
                    'temp_file' => $picture->path,
                    'alt' => $image['alt'],
                    'caption' => $picture->credit,
                ];
            } elseif (str_contains($used, '"@media:'.$image['key'].'"')) {
                $mark = $image['shape'] === 'mark';
                $media[$image['key']] = [
                    'file' => $image['key'].($mark ? '.png' : '.jpg'),
                    'alt' => $image['alt'],
                    'colors' => $image['colors'],
                    'shape' => $image['shape'],
                    ...($mark ? ['width' => 480, 'height' => 160] : []),
                ];
            }
        }

        $forms = $plan['contact_form'] && str_contains($used, '"@form:contact"')
            ? ['contact' => ['name' => 'Contact form', 'kind' => 'contact', 'success_message' => null]]
            : [];

        $definitionPages = [];
        foreach ($plan['pages'] as $page) {
            $definitionPages[$page['key']] = [
                'title' => $page['title'],
                'slug' => $page['slug'],
                'template' => $page['key'] === SitePlanner::HOME ? 'landing' : 'default',
                'seo' => ['description' => $pages[$page['key']]['seo_description'] ?? null],
                'blocks' => $pages[$page['key']]['blocks'] ?? [],
            ];
        }

        $link = fn (array $page) => ['type' => 'page', 'label' => $page['title'], 'target' => '@page:'.$page['key'], 'children' => []];
        $button = $plan['header_button'];

        return [
            'media' => $media,
            'forms' => $forms,
            'homepage' => SitePlanner::HOME,
            'pages' => $definitionPages,
            'design' => [
                // The preset with the brand colours, fonts and layout chosen for this site.
                'theme' => $plan['theme'],
                'header' => [
                    'layout' => $plan['header_layout'],
                    'menu' => '@menu:main',
                    'primary_cta' => $button === null
                        ? ['label' => null, 'url' => null]
                        : ['label' => $button['label'], 'url' => '{page:'.$button['page_key'].'}'],
                    'show_login' => false,
                ],
                'footer' => [
                    'description' => $plan['footer_description'] ?: null,
                    'columns' => [['heading' => 'Pages', 'menu' => '@menu:footer']],
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => array_values(array_map($link, array_filter($plan['pages'], fn (array $page) => $page['in_menu'])))],
                    'footer' => ['name' => 'Footer', 'items' => array_map($link, $plan['pages'])],
                ],
            ],
        ];
    }
}
