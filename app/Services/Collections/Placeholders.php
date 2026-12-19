<?php

namespace App\Services\Collections;

/**
 * Fills {{field}} and {{field|text when empty}} in a layout's blocks with
 * the entry being shown. Runs on the server, on blocks already prepared for
 * the website, so nothing about the entry is saved in the layout.
 *
 * Plain text needs no escaping here (React escapes it). In HTML the value
 * is escaped, and only text between tags is filled. In addresses it is
 * percent-encoded, so a value can never change where a link goes.
 */
final class Placeholders
{
    public const PATTERN = '/\{\{\s*([a-z][a-z0-9_]{0,39})\s*(?:\|([^{}]*))?\}\}/';

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function fill(array $data, EntryContext $entry): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::fill($value, $entry);
            } elseif (is_string($value) && str_contains($value, '{{')) {
                $data[$key] = match (true) {
                    $key === 'html' => self::html($value, $entry),
                    is_string($key) && preg_match('/(^|_)(url|href|action)$/', $key) === 1 => self::replace($value, $entry, fn (string $text) => rawurlencode($text)),
                    default => self::replace($value, $entry, fn (string $text) => $text),
                };
            }
        }

        return $data;
    }

    private static function html(string $html, EntryContext $entry): string
    {
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($parts as $index => $part) {
            // Odd parts are tags: an address inside one gets encoded values, as elsewhere.
            $parts[$index] = $index % 2 === 1
                ? self::replace($part, $entry, fn (string $text) => rawurlencode($text))
                : self::replace($part, $entry, fn (string $text, bool $fallback) => $fallback ? $text : e($text));
        }

        return implode('', $parts);
    }

    private static function replace(string $text, EntryContext $entry, callable $encode): string
    {
        return (string) preg_replace_callback(self::PATTERN, function (array $match) use ($entry, $encode): string {
            $value = $entry->text($match[1]);

            return $encode($value ?? trim($match[2] ?? ''), $value === null);
        }, $text);
    }
}
