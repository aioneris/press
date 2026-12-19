<?php

namespace App\Blocks\RichText;

use App\Support\SafeUrl;

/**
 * Validates structured rich text (Tiptap / ProseMirror JSON) against an
 * allow-list of node types, marks and attributes. Anything not listed is
 * rejected, so stored rich text can never carry raw HTML or scripts.
 */
final class RichTextValidator
{
    private const MAX_DEPTH = 30;

    private const MAX_NODES = 10000;

    /**
     * Node type => allowed attributes (attribute => validator kind).
     */
    private const NODES = [
        'doc' => [],
        'paragraph' => ['textAlign' => 'align'],
        'heading' => ['level' => 'level', 'textAlign' => 'align'],
        'text' => [],
        'bulletList' => [],
        'orderedList' => ['start' => 'positive_int', 'type' => 'list_type'],
        'listItem' => [],
        'blockquote' => [],
        'codeBlock' => ['language' => 'language'],
        'hardBreak' => [],
        'horizontalRule' => [],
        'table' => [],
        'tableRow' => [],
        'tableHeader' => ['colspan' => 'span', 'rowspan' => 'span', 'colwidth' => 'colwidth'],
        'tableCell' => ['colspan' => 'span', 'rowspan' => 'span', 'colwidth' => 'colwidth'],
        'image' => ['media_id' => 'media', 'alt' => 'short_text'],
    ];

    private const MARKS = [
        'bold' => [],
        'italic' => [],
        'underline' => [],
        'strike' => [],
        'code' => [],
        'link' => ['href' => 'url', 'target' => 'target'],
    ];

    private const NODE_KEYS = ['type', 'attrs', 'content', 'marks', 'text'];

    /** @var array<string, string> */
    private array $errors = [];

    private int $nodeCount = 0;

    /**
     * @return array<string, string> Error messages keyed by path.
     */
    public function validate(mixed $document): array
    {
        $this->errors = [];
        $this->nodeCount = 0;

        if (! is_array($document) || ($document['type'] ?? null) !== 'doc') {
            return ['' => 'Rich text must be a document.'];
        }

        $this->node($document, '', 0);

        return $this->errors;
    }

    /**
     * Media IDs used by images in the document, keyed by path.
     *
     * @return array<string, int>
     */
    public function mediaReferences(array $document, string $path = ''): array
    {
        $references = [];

        if (($document['type'] ?? null) === 'image' && is_int($document['attrs']['media_id'] ?? null)) {
            $references[ltrim($path.'.attrs.media_id', '.')] = $document['attrs']['media_id'];
        }

        foreach ($document['content'] ?? [] as $index => $child) {
            if (is_array($child)) {
                $references += $this->mediaReferences($child, "{$path}.content.{$index}");
            }
        }

        return $references;
    }

    public function plainText(array $document): string
    {
        if (($document['type'] ?? null) === 'text') {
            return (string) ($document['text'] ?? '');
        }

        $parts = array_map(
            fn ($child) => is_array($child) ? $this->plainText($child) : '',
            $document['content'] ?? [],
        );

        return trim(implode(' ', array_filter($parts, fn (string $part): bool => $part !== '')));
    }

    private function node(mixed $node, string $path, int $depth): void
    {
        $at = $path === '' ? '' : ltrim($path, '.');

        if (++$this->nodeCount > self::MAX_NODES) {
            $this->errors[$at] = 'The document is too large.';

            return;
        }

        if ($depth > self::MAX_DEPTH) {
            $this->errors[$at] = 'The document is nested too deeply.';

            return;
        }

        if (! is_array($node) || ! is_string($node['type'] ?? null)) {
            $this->errors[$at] = 'Invalid rich text node.';

            return;
        }

        $type = $node['type'];

        if (! array_key_exists($type, self::NODES) || ($type === 'doc' && $depth > 0)) {
            $this->errors[$at] = "Unsupported rich text element [{$type}].";

            return;
        }

        if ($unknown = array_diff(array_keys($node), self::NODE_KEYS)) {
            $this->errors[$at] = 'Unsupported rich text property ['.implode(', ', $unknown).'].';
        }

        $this->attributes($node['attrs'] ?? null, self::NODES[$type], "{$path}.attrs", $type === 'image');

        if ($type === 'text') {
            if (! is_string($node['text'] ?? null) || $node['text'] === '') {
                $this->errors[$at] = 'Text nodes must contain text.';
            }

            $this->marks($node['marks'] ?? null, "{$path}.marks");

            if (isset($node['content'])) {
                $this->errors[$at] = 'Text nodes cannot have children.';
            }

            return;
        }

        if (isset($node['text']) || isset($node['marks'])) {
            $this->errors[$at] = 'Only text nodes can have text or marks.';
        }

        if (! isset($node['content'])) {
            return;
        }

        if (! is_array($node['content']) || ! array_is_list($node['content'])) {
            $this->errors[ltrim("{$path}.content", '.')] = 'Invalid rich text content.';

            return;
        }

        if ($type === 'heading' && array_filter($node['content'], fn ($child) => ! in_array(is_array($child) ? ($child['type'] ?? null) : null, ['text', 'hardBreak', 'image'], true)) !== []) {
            $this->errors[$at] = 'Headings can only contain text and images.';

            return;
        }

        foreach ($node['content'] as $index => $child) {
            $this->node($child, "{$path}.content.{$index}", $depth + 1);
        }
    }

    /**
     * @param  array<string, string>  $allowed
     */
    private function attributes(mixed $attrs, array $allowed, string $path, bool $requiresMedia): void
    {
        $at = ltrim($path, '.');

        if ($attrs === null) {
            if ($requiresMedia) {
                $this->errors[$at] = 'Images must reference the media library.';
            }

            return;
        }

        if (! is_array($attrs)) {
            $this->errors[$at] = 'Invalid attributes.';

            return;
        }

        foreach ($attrs as $name => $value) {
            if (! isset($allowed[$name])) {
                $this->errors["{$at}.{$name}"] = "Unsupported attribute [{$name}].";

                continue;
            }

            if (! $this->validAttribute($allowed[$name], $value)) {
                $this->errors["{$at}.{$name}"] = "Invalid value for [{$name}].";
            }
        }

        if ($requiresMedia && ! array_key_exists('media_id', $attrs)) {
            $this->errors["{$at}.media_id"] = 'Images must reference the media library.';
        }
    }

    private function marks(mixed $marks, string $path): void
    {
        if ($marks === null) {
            return;
        }

        $at = ltrim($path, '.');

        if (! is_array($marks) || ! array_is_list($marks)) {
            $this->errors[$at] = 'Invalid text formatting.';

            return;
        }

        foreach ($marks as $index => $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (! is_string($type) || ! array_key_exists($type, self::MARKS)) {
                $this->errors["{$at}.{$index}"] = 'Unsupported text formatting.';

                continue;
            }

            if ($unknown = array_diff(array_keys($mark), ['type', 'attrs'])) {
                $this->errors["{$at}.{$index}"] = 'Unsupported formatting property ['.implode(', ', $unknown).'].';
            }

            $this->attributes($mark['attrs'] ?? null, self::MARKS[$type], "{$path}.{$index}.attrs", false);

            if ($type === 'link' && ! SafeUrl::isSafe($mark['attrs']['href'] ?? null)) {
                $this->errors["{$at}.{$index}.attrs.href"] = 'Links must use a safe URL.';
            }
        }
    }

    private function validAttribute(string $kind, mixed $value): bool
    {
        if ($value === null) {
            return ! in_array($kind, ['media', 'url'], true);
        }

        return match ($kind) {
            'align' => in_array($value, ['left', 'center', 'right', 'justify'], true),
            'level' => is_int($value) && $value >= 2 && $value <= 6,
            'positive_int' => is_int($value) && $value >= 1,
            'list_type' => in_array($value, ['1', 'a', 'A', 'i', 'I'], true),
            'language' => is_string($value) && (bool) preg_match('/^[a-z0-9+#-]{1,30}$/', $value),
            'span' => is_int($value) && $value >= 1 && $value <= 20,
            'colwidth' => is_array($value) && array_is_list($value)
                && array_filter($value, fn ($w) => ! is_int($w) || $w < 1 || $w > 4000) === [],
            'media' => is_int($value) && $value > 0,
            'short_text' => is_string($value) && mb_strlen($value) <= 300,
            'url' => SafeUrl::isSafe($value),
            'target' => $value === '_blank',
            default => false,
        };
    }
}
