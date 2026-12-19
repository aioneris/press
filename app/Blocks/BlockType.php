<?php

namespace App\Blocks;

use Stringable;

/**
 * Definition of one content block type.
 *
 * A block instance is stored as:
 *   ['id' => 'stable-id', 'type' => 'hero', 'version' => 1, 'data' => [...], 'settings' => [...]]
 *
 * "data" holds the block's own fields, validated by rules(); "settings"
 * holds the shared presentation controls listed in controls().
 */
abstract class BlockType
{
    /**
     * Unique identifier stored in content, e.g. "hero". Never change it.
     */
    abstract public function type(): string;

    abstract public function name(): string;

    abstract public function description(): string;

    /**
     * Laravel validation rules for "data". The top-level keys (before the
     * first ".") are the only fields a block accepts.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    public function icon(): string
    {
        return 'heroicon-o-square-3-stack-3d';
    }

    /**
     * Current schema version of "data". Increase it when the shape changes
     * and implement upgrade() for the previous version.
     */
    public function schemaVersion(): int
    {
        return 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [];
    }

    /**
     * Allowed values for data.variant (predefined layouts). Empty when the
     * block has a single layout.
     *
     * @return list<string>
     */
    public function variants(): array
    {
        return [];
    }

    /**
     * Shared presentation controls this block supports (see BlockControls).
     *
     * @return list<string>
     */
    public function controls(): array
    {
        return ['anchor', 'background', 'padding', 'visibility'];
    }

    /**
     * Whether the block renders an element of its own. Blocks that only
     * render other blocks (a reusable section) have nothing to put an HTML
     * id or CSS class on.
     */
    public function rendersElement(): bool
    {
        return true;
    }

    /**
     * Every setting the block accepts: its presentation controls, the
     * identity controls (HTML id and CSS classes) for links and custom CSS,
     * and who it is for.
     *
     * @return list<string>
     */
    final public function settingControls(): array
    {
        $identity = $this->rendersElement() ? BlockControls::IDENTITY : [];

        return array_values(array_unique([...$identity, ...$this->controls(), BlockControls::AUDIENCE]));
    }

    public function isContainer(): bool
    {
        return false;
    }

    /**
     * Blocks that may only be placed at the top level of a page, like
     * containers (a section's columns cannot hold them).
     */
    public function topLevelOnly(): bool
    {
        return $this->isContainer();
    }

    /**
     * Additional validation that rules() cannot express.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> Messages keyed by path relative to "data".
     */
    public function validateData(array $data): array
    {
        return [];
    }

    /**
     * Upgrade data saved with $fromVersion to $fromVersion + 1. Unknown
     * fields must be carried over, never silently dropped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upgrade(int $fromVersion, array $data): array
    {
        return $data;
    }

    /**
     * Media used by this block, keyed by path relative to "data".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    public function mediaReferences(array $data): array
    {
        return [];
    }

    /**
     * Nested block lists for container blocks, keyed by path relative to "data".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function childBlockLists(array $data): array
    {
        return [];
    }

    /**
     * Extracted plain text, used for reading time and search.
     *
     * @param  array<string, mixed>  $data
     */
    public function plainText(array $data): string
    {
        return '';
    }

    /**
     * @return list<string>
     */
    public function allowedFields(): array
    {
        $fields = array_map(
            fn (string $key) => explode('.', $key)[0],
            array_keys($this->rules()),
        );

        if ($this->variants() !== []) {
            $fields[] = 'variant';
        }

        return array_values(array_unique($fields));
    }

    /**
     * Metadata for editors and the frontend registry.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type(),
            'name' => $this->name(),
            'description' => $this->description(),
            'icon' => $this->icon(),
            'version' => $this->schemaVersion(),
            'defaults' => $this->defaults(),
            'variants' => $this->variants(),
            'controls' => $this->settingControls(),
            'container' => $this->isContainer(),
        ];
    }

    /**
     * A complete, JSON-safe description of the block for tools that write
     * content, such as an AI site builder: metadata, the fields "data"
     * accepts, and the validation rules for "data" and "settings".
     *
     * Rules written as code (closures, validateData()) are not listed, so
     * content built from this description must still be saved through
     * BlockRegistry::validate() (ContentDraftService does this).
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return $this->toArray() + [
            'fields' => $this->allowedFields(),
            'rules' => array_map(self::describeRules(...), $this->rules()),
            'settings_rules' => array_map(self::describeRules(...), BlockControls::rules($this->settingControls())),
        ];
    }

    /**
     * @return list<string>
     */
    private static function describeRules(mixed $rules): array
    {
        $rules = is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]);

        return array_values(array_filter(array_map(
            fn (mixed $rule): ?string => match (true) {
                is_string($rule) => $rule,
                $rule instanceof Stringable => (string) $rule,
                default => null,
            },
            $rules,
        ), fn (?string $rule): bool => $rule !== null && $rule !== ''));
    }
}
