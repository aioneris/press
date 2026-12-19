<?php

namespace App\Services\Apps;

/**
 * Formatted text as members write it in an ordinary text box: an empty line
 * starts a paragraph, and lines that start with "- " make a list.
 */
final class PlainRichText
{
    /**
     * @return array<string, mixed>|null
     */
    public static function toDocument(string $text): ?array
    {
        $blocks = preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [];
        $content = [];

        foreach ($blocks as $block) {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $block)), fn (string $line) => $line !== ''));
            $paragraph = [];
            $items = [];

            foreach ($lines as $line) {
                if (preg_match('/^[-*•]\s+(.+)$/u', $line, $match)) {
                    array_push($content, ...self::paragraph($paragraph));
                    $paragraph = [];
                    $items[] = ['type' => 'listItem', 'content' => self::paragraph([$match[1]])];
                } else {
                    array_push($content, ...self::list($items));
                    $items = [];
                    $paragraph[] = $line;
                }
            }

            array_push($content, ...self::list($items), ...self::paragraph($paragraph));
        }

        return $content === [] ? null : ['type' => 'doc', 'content' => $content];
    }

    /**
     * @param  array<string, mixed>|null  $document
     */
    public static function fromDocument(?array $document): string
    {
        $blocks = [];

        foreach ($document['content'] ?? [] as $node) {
            $blocks[] = in_array($node['type'] ?? '', ['bulletList', 'orderedList'], true)
                ? implode("\n", array_map(fn (array $item) => '- '.trim(self::text($item)), $node['content'] ?? []))
                : trim(self::text($node));
        }

        return implode("\n\n", array_filter($blocks, fn (string $block) => $block !== ''));
    }

    /**
     * The document for what somebody sent back. Text they did not touch
     * keeps the formatting an editor gave it.
     *
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>|null
     */
    public static function merge(string $text, ?array $previous): ?array
    {
        $clean = fn (string $value) => trim((string) preg_replace('/\s+/u', ' ', $value));

        return $previous !== null && $clean($text) === $clean(self::fromDocument($previous)) ? $previous : self::toDocument($text);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private static function text(array $node): string
    {
        if (($node['type'] ?? null) === 'hardBreak') {
            return "\n";
        }

        return ($node['text'] ?? '').implode('', array_map(self::text(...), $node['content'] ?? []));
    }

    /**
     * @param  list<string>  $lines
     * @return list<array<string, mixed>>
     */
    private static function paragraph(array $lines): array
    {
        $content = [];

        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $content[] = ['type' => 'hardBreak'];
            }

            $content[] = ['type' => 'text', 'text' => $line];
        }

        return $content === [] ? [] : [['type' => 'paragraph', 'content' => $content]];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function list(array $items): array
    {
        return $items === [] ? [] : [['type' => 'bulletList', 'content' => $items]];
    }
}
