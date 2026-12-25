<?php

namespace Aioneris\PressAi\SiteBuilder;

use Aioneris\PressAi\LanguageModels\JsonRequest;
use Aioneris\PressAi\LanguageModels\LanguageModel;
use App\Blocks\BlockRegistry;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Second step, once per page: write the page's blocks.
 *
 * Every block is checked with the core's own BlockRegistry. When some fail,
 * the model gets the errors and one more try (twice at most); blocks that
 * are still invalid after that are left out, so one bad block never costs
 * the whole site.
 *
 * Blocks keep the installer's placeholders ("@media:key", "@form:contact",
 * "{page:key}"); TemplateInstaller swaps them for real IDs and addresses.
 *
 * @phpstan-import-type Plan from SitePlanner
 */
final class PageWriter
{
    public const ATTEMPTS = 3;

    public const MAX_BLOCKS = 12;

    /** Block fields that hold a picture. */
    private const PICTURE_FIELDS = ['image_id', 'media_id'];

    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly BlockCatalogue $catalogue,
        private readonly MarkdownToRichText $markdown,
    ) {}

    /**
     * @param  Plan  $plan
     * @param  array{key: string, title: string, slug: string, outline: string, in_menu: bool}  $page
     * @return array{blocks: list<array<string, mixed>>, seo_description: ?string, dropped: list<string>}
     */
    public function write(LanguageModel $model, string $description, array $plan, array $page, Usage $usage): array
    {
        $messages = [['role' => 'user', 'content' => $this->brief($description, $plan, $page)]];
        $checked = ['blocks' => [], 'errors' => [], 'seo_description' => null];

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $result = $model->generateJson(new JsonRequest(
                system: $this->instructions(),
                messages: $messages,
                schemaName: 'page_blocks',
                schema: $this->schema(),
                maxTokens: 16000,
            ));

            $usage->add($result);
            $checked = $this->check($result->data, $plan, last: $attempt === self::ATTEMPTS);

            if ($checked['errors'] === []) {
                break;
            }

            $messages[] = ['role' => 'assistant', 'content' => json_encode($result->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            $messages[] = ['role' => 'user', 'content' => "Some blocks are not valid:\n".implode("\n", $checked['errors'])."\n\nReturn the whole page again with these fixed."];
        }

        $blocks = array_values(array_filter($checked['blocks'], fn (array $block) => ! isset($block['invalid'])));

        if ($blocks === []) {
            $blocks = [['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => $page['title'], 'subheading' => null, 'image_id' => null, 'buttons' => []]]];
        }

        return [
            'blocks' => $blocks,
            'seo_description' => $checked['seo_description'],
            'dropped' => array_values(array_map(fn (array $block) => $block['type'], array_filter($checked['blocks'], fn (array $block) => isset($block['invalid'])))),
        ];
    }

    public function instructions(): string
    {
        $types = implode(', ', $this->catalogue->types());
        $backgrounds = implode(', ', $this->catalogue->backgrounds());
        $max = self::MAX_BLOCKS;

        return <<<TEXT
        You write one page of a website for Press by C, a website builder, as a list of content blocks. A site plan says which pages exist and what each should contain.

        Each block has:
        - type: one of {$types}.
        - data_json: the block's data as a JSON object in a string, following the block's fields and validation rules below exactly. Include every field; use null for optional fields you leave empty and [] for empty lists.
        - background: the section background ({$backgrounds}). Use none for most blocks, muted or surface to set sections apart, and primary for one closing call to action.

        Placeholders, the only way to point at other things:
        - Pictures: "@media:KEY" as the value of image_id or media_id, with a KEY from the plan's pictures. Never a number.
        - Contact form: "@form:contact" as form_id, only when the plan says contact_form is true.
        - Other pages: "{page:KEY}" as a link url, for example "{page:contact}". Only keys from the plan.
        - Do not invent outside web addresses. contact_details and social_links use source "site", which shows the details from the site settings.

        Writing:
        - Write specific, natural copy for this business, in the language of the description. No lorem ipsum, no placeholder brackets.
        - Never present invented facts as real: no made-up awards, clients, reviews, quotes, people, ratings, prices, years or figures, and no promises the description does not make, such as a reply time, a guarantee or a certificate. Use stats only for numbers the description gives, and team only for people it names.
        - Respect field limits (max:N is a character limit for text).
        - Home page: 4 to 9 blocks. Other pages: 2 to 6 blocks, at most {$max}. Most pages start with a hero.
        - seo_description: one sentence of at most 155 characters.

        Block reference:

        {$this->catalogue->describe()}
        TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['seo_description', 'blocks'],
            'properties' => [
                'seo_description' => ['type' => 'string'],
                'blocks' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['type', 'data_json', 'background'],
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => $this->catalogue->types()],
                        'data_json' => ['type' => 'string'],
                        'background' => ['type' => 'string', 'enum' => $this->catalogue->backgrounds()],
                    ],
                ]],
            ],
        ];
    }

    /**
     * Turn the answer into blocks and list what is wrong with them.
     *
     * @param  array<string, mixed>  $data
     * @param  Plan  $plan
     * @param  bool  $last  There is no other try: a picture that is not there is left out, rather than its whole block.
     * @return array{blocks: list<array<string, mixed>>, errors: list<string>, seo_description: ?string}
     */
    public function check(array $data, array $plan, bool $last = false): array
    {
        $blocks = [];
        $errors = [];

        foreach (array_slice(array_values((array) ($data['blocks'] ?? [])), 0, self::MAX_BLOCKS) as $index => $item) {
            $number = $index + 1;
            $type = is_array($item) ? (string) ($item['type'] ?? '') : '';

            if (! in_array($type, $this->catalogue->types(), true)) {
                $errors[] = "- block {$number}: unknown type [{$type}].";
                $blocks[] = ['type' => $type, 'invalid' => true];

                continue;
            }

            try {
                $blockData = json_decode((string) ($item['data_json'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $blockData = null;
            }

            if (! is_array($blockData) || array_is_list($blockData) && $blockData !== []) {
                $errors[] = "- block {$number} ({$type}): data_json is not a JSON object.";
                $blocks[] = ['type' => $type, 'invalid' => true];

                continue;
            }

            if ($type === 'rich_text') {
                $blockData = ['content' => $this->markdown->convert((string) ($blockData['markdown'] ?? ''))];
            }

            if ($last) {
                $blockData = $this->withoutUnknownPictures($blockData, $plan);
            }

            $block = ['type' => $type, 'data' => $blockData];
            $background = $item['background'] ?? 'none';

            if ($background !== 'none' && in_array($background, $this->catalogue->backgrounds(), true) && $this->catalogue->supportsBackground($type)) {
                $block['settings'] = ['background' => $background];
            }

            $problems = [...$this->placeholderErrors($blockData, $plan), ...$this->registryErrors($block, $plan)];

            foreach ($problems as $problem) {
                $errors[] = "- block {$number} ({$type}): {$problem}";
            }

            $blocks[] = $problems === [] ? $block : [...$block, 'invalid' => true];
        }

        if ($blocks === []) {
            $errors[] = '- The page has no blocks.';
        }

        $seo = trim((string) ($data['seo_description'] ?? ''));

        return [
            'blocks' => $blocks,
            'errors' => $errors,
            'seo_description' => $seo === '' ? null : Str::limit($seo, 300, ''),
        ];
    }

    /**
     * The core's validation, with placeholders swapped for stand-ins of the
     * right type (the installer swaps in the real values later).
     *
     * @param  array<string, mixed>  $block
     * @param  Plan  $plan
     * @return list<string>
     */
    private function registryErrors(array $block, array $plan): array
    {
        try {
            $this->registry->validate([$this->standIns($block, $plan)]);
        } catch (ValidationException $e) {
            $messages = [];

            foreach ($e->errors() as $path => $list) {
                foreach ($list as $message) {
                    $messages[] = preg_replace('/^blocks\.0\./', '', $path).': '.$message;
                }
            }

            return $messages;
        }

        return [];
    }

    /**
     * @param  Plan  $plan
     */
    private function standIns(mixed $value, array $plan): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->standIns($item, $plan), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^@(media|form):[a-z0-9_-]+$/', $value) === 1) {
            return 1;
        }

        $slugs = array_column($plan['pages'], 'slug', 'key');

        return (string) preg_replace_callback('/\{page:([a-z0-9_-]+)\}/', fn (array $m) => '/'.($slugs[$m[1]] ?? $m[1]), $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  Plan  $plan
     * @return array<array-key, mixed>
     */
    private function withoutUnknownPictures(array $data, array $plan): array
    {
        $known = array_map(fn (string $key) => '@media:'.$key, array_column($plan['images'], 'key'));

        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = $this->withoutUnknownPictures($value, $plan);
            } elseif (in_array($field, self::PICTURE_FIELDS, true) && ! in_array($value, $known, true)) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    /**
     * Placeholders that point at nothing in the plan, and pictures and forms
     * that are no placeholder: a number the model made up looks valid here,
     * but is no picture of this website, and would stop the whole site from
     * being saved.
     *
     * @param  Plan  $plan
     * @return list<string>
     */
    private function placeholderErrors(mixed $value, array $plan, string $path = 'data'): array
    {
        if (is_array($value)) {
            $errors = [];

            foreach ($value as $key => $item) {
                $errors = [...$errors, ...$this->placeholderErrors($item, $plan, "{$path}.{$key}")];
            }

            return $errors;
        }

        $field = Str::afterLast($path, '.');

        if ($value !== null && in_array($field, self::PICTURE_FIELDS, true) && ! (is_string($value) && preg_match('/^@media:[a-z0-9_-]+$/', $value) === 1)) {
            return ["{$path}: use \"@media:KEY\", never a number or anything else. Use one of: {$this->pictureKeys($plan)}."];
        }

        if ($value !== null && $field === 'form_id' && ! (is_string($value) && preg_match('/^@form:[a-z0-9_-]+$/', $value) === 1)) {
            return ["{$path}: ".($plan['contact_form'] ? 'use "@form:contact", never a number or anything else.' : 'there is no form. Leave this block out.')];
        }

        if (! is_string($value)) {
            return [];
        }

        $errors = [];

        if (preg_match('/^@media:([a-z0-9_-]+)$/', $value, $m) === 1 && ! in_array($m[1], array_column($plan['images'], 'key'), true)) {
            $errors[] = "{$path}: unknown picture [{$m[1]}]. Use one of: ".$this->pictureKeys($plan).'.';
        }

        if (preg_match('/^@form:([a-z0-9_-]+)$/', $value, $m) === 1 && ($m[1] !== 'contact' || ! $plan['contact_form'])) {
            $errors[] = "{$path}: there is no form [{$m[1]}].";
        }

        preg_match_all('/\{page:([a-z0-9_-]+)\}/', $value, $matches);

        foreach ($matches[1] as $key) {
            if (! in_array($key, array_column($plan['pages'], 'key'), true)) {
                $errors[] = "{$path}: unknown page [{$key}]. Use one of: ".implode(', ', array_column($plan['pages'], 'key')).'.';
            }
        }

        return $errors;
    }

    /**
     * @param  Plan  $plan
     */
    private function pictureKeys(array $plan): string
    {
        return implode(', ', array_column($plan['images'], 'key')) ?: 'none (leave the picture out)';
    }

    /**
     * @param  Plan  $plan
     * @param  array{key: string, title: string, slug: string, outline: string, in_menu: bool}  $page
     */
    private function brief(string $description, array $plan, array $page): string
    {
        $context = [
            'summary' => $plan['summary'],
            'contact_form' => $plan['contact_form'],
            'pictures' => array_map(fn (array $image) => ['key' => $image['key'], 'alt' => $image['alt']], $plan['images']),
            'pages' => array_map(fn (array $p) => ['key' => $p['key'], 'title' => $p['title'], 'outline' => $p['outline']], $plan['pages']),
        ];

        return "Website description:\n\n{$description}\n\n"
            ."Site plan:\n".json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n"
            ."Write the page \"{$page['title']}\" (key {$page['key']}).\nOutline: {$page['outline']}";
    }
}
