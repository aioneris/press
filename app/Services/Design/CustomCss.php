<?php

namespace App\Services\Design;

/**
 * Checks custom CSS from the Design page before it is stored. The CSS is
 * printed inside a <style> element, so nothing may close that element or
 * pull in outside code; everything else is plain CSS and allowed.
 */
final class CustomCss
{
    public const MAX_LENGTH = 50000;

    /**
     * Rejected anywhere in the CSS, with the reason shown to the editor.
     */
    private const FORBIDDEN = [
        '<' => 'The "<" character is not allowed; CSS never needs it.',
        '@import' => '@import is not allowed. Paste the CSS itself instead.',
        'javascript:' => 'javascript: addresses are not allowed.',
        'vbscript:' => 'vbscript: addresses are not allowed.',
        'expression(' => 'CSS expressions are not allowed.',
        'behavior:' => 'The behavior property is not allowed.',
        '-moz-binding' => '-moz-binding is not allowed.',
    ];

    /** CSS functions that fetch what they are given. */
    private const FETCHES = ['url', 'src', 'image', 'image-set', 'cross-fade'];

    /**
     * Why the CSS cannot be saved, or null when it can.
     */
    public static function error(?string $css): ?string
    {
        if ($css === null || $css === '') {
            return null;
        }

        if (mb_strlen($css) > self::MAX_LENGTH) {
            return 'Keep custom CSS under '.number_format(self::MAX_LENGTH).' characters.';
        }

        // Comments and escapes could hide a word ("java\73 cript:"), so check a decoded copy too.
        $decoded = self::decode((string) preg_replace('#/\*.*?\*/#s', '', $css));

        foreach (self::FORBIDDEN as $needle => $reason) {
            if (str_contains(strtolower($css), $needle) || str_contains($decoded, $needle) || str_contains(preg_replace('/\s+/', '', $decoded) ?? '', $needle)) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Whether the CSS makes the browser fetch anything. Together with
     * attribute selectors that can send out what a page holds, such as what is
     * typed in a form, so pages with fields get withoutRequests() instead.
     */
    public static function makesRequests(string $css): bool
    {
        // With and without comments: each can hide something from the other.
        foreach ([$css, (string) preg_replace('#/\*.*?\*/#s', '', $css)] as $copy) {
            if (preg_match('/(?:url|src)\(\s*+["\']?+\s*+(?!data:)|(?:image|image-set|cross-fade)\(/', self::decode($copy)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same CSS with everything that fetches replaced by "none", keeping
     * embedded data: files. Whatever cannot be read for certain is left out,
     * down to all of it.
     */
    public static function withoutRequests(string $css): string
    {
        if (! self::makesRequests($css)) {
            return $css;
        }

        // A comment, a string, or a name directly followed by "(".
        $token = '~/\*.*?\*/|"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|(?<name>(?:[-\w]|[^\x00-\x7F]|\\\\(?:[0-9a-fA-F]{1,6}\s?|.))++)\(~s';
        $arguments = '~\G(?<args>(?:/\*.*?\*/|"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\\\\.|[^()"\'\\\\]|\((?&args)\))*+)\)~s';
        $safe = '';
        $at = 0;

        while (($found = preg_match($token, $css, $match, PREG_OFFSET_CAPTURE, $at)) === 1) {
            $start = $match[0][1];
            $next = $start + strlen($match[0][0]);
            $name = isset($match['name']) ? (string) preg_replace('/^-\w+-/', '', self::decode($match['name'][0])) : '';

            if (! in_array($name, self::FETCHES, true)) {
                $safe .= substr($css, $at, $next - $at);
                $at = $next;

                continue;
            }

            if (preg_match($arguments, $css, $rest, 0, $next) !== 1) {
                return '';
            }

            $whole = $match[0][0].$rest[0];
            $safe .= substr($css, $at, $start - $at).(self::makesRequests($whole) ? 'none' : $whole);
            $at = $next + strlen($rest[0]);
        }

        $safe .= substr($css, $at);

        return $found === false || self::makesRequests($safe) ? '' : $safe;
    }

    /** Lower case, with escapes such as "\75 rl(" undone. */
    private static function decode(string $css): string
    {
        $decoded = strtolower((string) preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})\s?/',
            fn (array $m) => mb_chr((int) hexdec($m[1])) ?: '',
            $css,
        ));

        return (string) preg_replace('/\\\\(.)/', '$1', $decoded);
    }
}
