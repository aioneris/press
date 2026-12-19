<?php

namespace App\Blocks;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Authoritative list of block types, and the only place block content is
 * validated, upgraded and prepared for rendering.
 */
class BlockRegistry
{
    public const FALLBACK_TYPE = 'unsupported';

    /** Blocks may be nested one level deep (a section's columns). */
    public const MAX_DEPTH = 1;

    /** @var array<string, BlockType> */
    private array $types = [];

    public function register(BlockType $type): void
    {
        if ($type->type() === self::FALLBACK_TYPE || ! preg_match('/^[a-z][a-z0-9_]*$/', $type->type())) {
            throw new InvalidArgumentException("Invalid block type identifier [{$type->type()}].");
        }

        $this->types[$type->type()] = $type;
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function get(string $type): BlockType
    {
        return $this->types[$type] ?? throw new InvalidArgumentException("Unknown block type [{$type}].");
    }

    /**
     * @return array<string, BlockType>
     */
    public function all(): array
    {
        return $this->types;
    }

    /**
     * Descriptions of every registered block type (see BlockType::describe()),
     * for packages that generate content.
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        return array_values(array_map(fn (BlockType $type): array => $type->describe(), $this->types));
    }

    /**
     * Validate blocks for saving and return them normalised: missing IDs
     * generated, older schema versions upgraded, defaults applied.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function validate(mixed $blocks, string $attribute = 'blocks'): array
    {
        $errors = [];
        $ids = [];
        $count = 0;

        $normalized = $this->validateList($blocks, $attribute, 0, $errors, $ids, $count);

        if ($count > (int) config('cms.blocks.max_blocks', 200)) {
            $errors[$attribute][] = 'The content has too many blocks.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalized;
    }

    /**
     * Upgrade stored blocks to the current schema versions without
     * validating them. Unknown types are returned untouched.
     *
     * @param  array<int, mixed>  $blocks
     * @return array<int, mixed>
     */
    public function upgrade(array $blocks): array
    {
        return array_map(function (mixed $block) {
            if (! is_array($block) || ! $this->has((string) ($block['type'] ?? ''))) {
                return $block;
            }

            $type = $this->get($block['type']);
            $block = $this->upgradeBlock($type, $block);

            foreach ($type->childBlockLists($block['data'] ?? []) as $path => $children) {
                if (is_array($children)) {
                    data_set($block['data'], $path, $this->upgrade($children));
                }
            }

            return $block;
        }, $blocks);
    }

    /**
     * Prepare stored (possibly historical) blocks for public rendering.
     * Invalid or unknown blocks are replaced with a harmless fallback and
     * logged, so one bad block never breaks a whole page.
     *
     * @param  array<string, mixed>  $context  Added to log entries.
     * @return list<array<string, mixed>>
     */
    public function prepareForRender(mixed $blocks, array $context = []): array
    {
        if (! is_array($blocks)) {
            return [];
        }

        $prepared = [];

        foreach (array_values($blocks) as $block) {
            try {
                [$normalized] = $this->validate([$block]);
                $prepared[] = $normalized;
            } catch (ValidationException $e) {
                Log::warning('Skipped an invalid content block while rendering.', $context + [
                    'block_id' => is_array($block) ? ($block['id'] ?? null) : null,
                    'block_type' => is_array($block) ? ($block['type'] ?? null) : null,
                    'errors' => $e->errors(),
                ]);

                $prepared[] = [
                    'id' => is_array($block) && is_string($block['id'] ?? null) ? $block['id'] : (string) Str::ulid(),
                    'type' => self::FALLBACK_TYPE,
                    'version' => 1,
                    'data' => [],
                    'settings' => [],
                ];
            }
        }

        return $prepared;
    }

    /**
     * Media IDs referenced by already-normalised blocks, keyed by path.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<string, int>
     */
    public function mediaReferences(array $blocks, string $prefix = 'blocks'): array
    {
        $references = [];

        foreach ($blocks as $index => $block) {
            if (! $this->has((string) ($block['type'] ?? ''))) {
                continue;
            }

            $type = $this->get($block['type']);
            $data = $block['data'] ?? [];

            foreach ($type->mediaReferences($data) as $path => $id) {
                $references["{$prefix}.{$index}.data.{$path}"] = $id;
            }

            foreach ($type->childBlockLists($data) as $path => $children) {
                $references += $this->mediaReferences($children, "{$prefix}.{$index}.data.{$path}");
            }
        }

        return $references;
    }

    /**
     * Plain text of already-normalised blocks, for search, summaries and
     * reading time. Blocks for some people only are left out.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     */
    public function plainText(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (! $this->has((string) ($block['type'] ?? ''))) {
                continue;
            }

            if (filled($block['settings'][BlockControls::AUDIENCE] ?? null)) {
                continue;
            }

            $type = $this->get($block['type']);
            $parts[] = $type->plainText($block['data'] ?? []);

            foreach ($type->childBlockLists($block['data'] ?? []) as $children) {
                $parts[] = $this->plainText($children);
            }
        }

        return trim(implode(' ', array_filter($parts, fn (string $part): bool => $part !== '')));
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, true>  $ids
     * @return list<array<string, mixed>>
     */
    private function validateList(mixed $blocks, string $path, int $depth, array &$errors, array &$ids, int &$count): array
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            $errors[$path][] = 'Blocks must be a list.';

            return [];
        }

        $normalized = [];

        foreach ($blocks as $index => $block) {
            $count++;
            $result = $this->validateBlock($block, "{$path}.{$index}", $depth, $errors, $ids, $count);

            if ($result !== null) {
                $normalized[] = $result;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, true>  $ids
     * @return array<string, mixed>|null
     */
    private function validateBlock(mixed $block, string $path, int $depth, array &$errors, array &$ids, int &$count): ?array
    {
        if (! is_array($block) || ! is_string($block['type'] ?? null)) {
            $errors[$path][] = 'Each block needs a type.';

            return null;
        }

        if (! $this->has($block['type'])) {
            $errors["{$path}.type"][] = "Unknown block type [{$block['type']}].";

            return null;
        }

        if ($unknown = array_diff(array_keys($block), ['id', 'type', 'version', 'data', 'settings'])) {
            $errors[$path][] = 'Unknown block property ['.implode(', ', $unknown).'].';
        }

        $type = $this->get($block['type']);

        $id = $block['id'] ?? null;
        if ($id === null || $id === '') {
            $id = strtolower((string) Str::ulid());
        } elseif (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            $errors["{$path}.id"][] = 'Invalid block identifier.';
        } elseif (isset($ids[$id])) {
            $errors["{$path}.id"][] = 'Block identifiers must be unique.';
        }
        if (is_string($id)) {
            $ids[$id] = true;
        }

        $version = $block['version'] ?? $type->schemaVersion();
        if (! is_int($version) || $version < 1 || $version > $type->schemaVersion()) {
            $errors["{$path}.version"][] = "Unsupported version for block type [{$type->type()}].";

            return null;
        }

        if (! is_array($block['data'] ?? [])) {
            $errors["{$path}.data"][] = 'Block data must be an object.';

            return null;
        }

        $block = $this->upgradeBlock($type, ['version' => $version, 'data' => $block['data'] ?? []] + $block);
        $data = array_replace($type->defaults(), $block['data']);

        if ($unknown = array_diff(array_keys($data), $type->allowedFields())) {
            $errors["{$path}.data"][] = 'Unknown field ['.implode(', ', $unknown).'].';
        }

        $this->collect($errors, "{$path}.data", Validator::make($data, $type->rules())->errors()->toArray());

        foreach ($type->validateData($data) as $field => $message) {
            $errors["{$path}.data.{$field}"][] = $message;
        }

        $settings = $block['settings'] ?? [];
        if (! is_array($settings)) {
            $errors["{$path}.settings"][] = 'Block settings must be an object.';
            $settings = [];
        } elseif ($unknown = array_diff(array_keys($settings), $type->settingControls())) {
            $errors["{$path}.settings"][] = 'Unsupported setting ['.implode(', ', $unknown).'].';
        }

        if (array_key_exists('css_class', $settings)) {
            $settings['css_class'] = BlockControls::normalizeClasses($settings['css_class']);
        }

        $this->collect(
            $errors,
            "{$path}.settings",
            Validator::make($settings, BlockControls::rules($type->settingControls()))->errors()->toArray(),
        );

        // HTML ids must be unique on a page, or links and custom CSS hit the
        // wrong block. Kept in $ids under "#" (block identifiers never use it).
        $anchor = $settings['anchor'] ?? null;
        if (is_string($anchor) && $anchor !== '') {
            if (isset($ids["#{$anchor}"])) {
                $errors["{$path}.settings.anchor"][] = "Another block on this page already uses the HTML ID \"{$anchor}\".";
            }
            $ids["#{$anchor}"] = true;
        }

        if ($type->topLevelOnly() && $depth >= self::MAX_DEPTH) {
            $errors[$path][] = "A [{$type->name()}] cannot be placed inside another container.";

            return null;
        }

        if ($type->isContainer()) {
            foreach ($type->childBlockLists($data) as $childPath => $children) {
                data_set($data, $childPath, $this->validateList($children, "{$path}.data.{$childPath}", $depth + 1, $errors, $ids, $count));
            }
        }

        return [
            'id' => $id,
            'type' => $type->type(),
            'version' => $type->schemaVersion(),
            'data' => $data,
            'settings' => $settings,
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private function upgradeBlock(BlockType $type, array $block): array
    {
        $version = is_int($block['version'] ?? null) ? $block['version'] : $type->schemaVersion();
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        while ($version < $type->schemaVersion()) {
            $data = $type->upgrade($version, $data);
            $version++;
        }

        return ['version' => $version, 'data' => $data] + $block;
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, list<string>>  $messages
     */
    private function collect(array &$errors, string $prefix, array $messages): void
    {
        foreach ($messages as $field => $fieldMessages) {
            foreach ($fieldMessages as $message) {
                $errors["{$prefix}.{$field}"][] = $message;
            }
        }
    }
}
