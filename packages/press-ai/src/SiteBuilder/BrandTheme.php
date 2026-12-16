<?php

namespace Chikaima\PressAi\SiteBuilder;

use App\Services\Design\Contrast;
use App\Services\Design\ThemeOptions;
use App\Services\Design\ThemePresets;

/**
 * Turns the model's brand choices into a whole theme on top of a preset:
 * three brand colours become both colour modes, and the fonts and layout
 * are taken from the options Press offers.
 *
 * Colours are adjusted until they pass the same WCAG checks as the built-in
 * presets (Contrast::warnings()). A mode that still fails keeps the preset's
 * own colours, so a build never produces unreadable text.
 */
final class BrandTheme
{
    /** Typography settings the model chooses. */
    public const TYPOGRAPHY = ['heading_font', 'body_font', 'scale', 'heading_weight'];

    /** Layout settings the model chooses. */
    public const LAYOUT = ['container', 'section_spacing', 'density', 'radius', 'button', 'card', 'shadow'];

    /** How far a light background may be from white (contrast ratio against white). */
    private const LIGHTEST_BACKGROUND = 1.15;

    /**
     * The design.theme a template installs over its preset.
     *
     * @param  array{primary?: string, accent?: string, background?: string}  $brand  Light-mode #rrggbb colours.
     * @param  array<string, string>  $typography
     * @param  array<string, string>  $layout
     * @return array{colors: array{light: array<string, string>, dark: array<string, string>}, typography: array<string, string>, layout: array<string, string>}
     */
    public function make(string $preset, array $brand, array $typography = [], array $layout = []): array
    {
        $base = ThemePresets::get($preset);

        return [
            'colors' => $this->colors($base['colors'], $brand),
            'typography' => $this->choose('typography', self::TYPOGRAPHY, $typography, $base['typography']),
            'layout' => $this->choose('layout', self::LAYOUT, $layout, $base['layout']),
        ];
    }

    /**
     * @param  array{light: array<string, string>, dark: array<string, string>}  $preset
     * @param  array<string, mixed>  $brand
     * @return array{light: array<string, string>, dark: array<string, string>}
     */
    public function colors(array $preset, array $brand): array
    {
        $primary = Contrast::isHex($brand['primary'] ?? null) ? strtolower($brand['primary']) : null;

        // Without a brand colour there is nothing to change.
        if ($primary === null) {
            return $preset;
        }

        $accent = Contrast::isHex($brand['accent'] ?? null) ? strtolower($brand['accent']) : $preset['light']['accent'];
        $background = Contrast::isHex($brand['background'] ?? null) ? strtolower($brand['background']) : $preset['light']['background'];

        $light = $this->light($preset['light'], $primary, $accent, $background);
        $dark = $this->dark($preset['dark'], $primary, $accent);

        return [
            'light' => Contrast::warnings(['light' => $light]) === [] ? $light : $preset['light'],
            'dark' => Contrast::warnings(['dark' => $dark]) === [] ? $dark : $preset['dark'],
        ];
    }

    /**
     * @param  array<string, string>  $base
     * @return array<string, string>
     */
    private function light(array $base, string $primary, string $accent, string $background): array
    {
        // Backgrounds stay light: pages are written for dark text.
        $background = $this->until($background, '#ffffff', fn (string $c) => Contrast::ratio('#ffffff', $c) <= self::LIGHTEST_BACKGROUND
            && Contrast::ratio($base['text_muted'], $c) >= Contrast::AA_TEXT);

        $surface = $this->until(self::mix($background, $primary, 0.05), $background, fn (string $c) => Contrast::ratio($base['text_muted'], $c) >= Contrast::AA_TEXT);

        // Links are the primary colour on the background, and buttons put text on it.
        $primary = $this->until($primary, '#000000', fn (string $c) => Contrast::ratio($c, $background) >= Contrast::AA_TEXT && $this->readableAsBackground($c));

        return [
            ...$base,
            'primary' => $primary,
            'accent' => $this->until($accent, '#000000', fn (string $c) => $this->readableAsBackground($c)),
            'background' => $background,
            'surface' => $surface,
            'border' => self::mix($background, $primary, 0.16),
        ];
    }

    /**
     * Dark mode keeps the preset's dark neutrals and lightens the brand
     * colours until they read on them.
     *
     * @param  array<string, string>  $base
     * @return array<string, string>
     */
    private function dark(array $base, string $primary, string $accent): array
    {
        $primary = $this->until($primary, '#ffffff', fn (string $c) => Contrast::ratio($c, $base['background']) >= Contrast::AA_TEXT && $this->readableAsBackground($c));

        return [
            ...$base,
            'primary' => $primary,
            'accent' => $this->until($accent, '#ffffff', fn (string $c) => $this->readableAsBackground($c)),
        ];
    }

    /**
     * Mix a colour towards a target, a little at a time, until it passes.
     * Returns the target itself if nothing before it does.
     *
     * @param  callable(string): bool  $passes
     */
    private function until(string $color, string $target, callable $passes): string
    {
        for ($step = 0; $step <= 20; $step++) {
            $candidate = self::mix($color, $target, $step / 20);

            if ($passes($candidate)) {
                return $candidate;
            }
        }

        return $target;
    }

    private function readableAsBackground(string $color): bool
    {
        return Contrast::ratio(Contrast::onColor($color), $color) >= Contrast::AA_TEXT;
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $chosen
     * @param  array<string, mixed>  $base
     * @return array<string, string>
     */
    private function choose(string $group, array $keys, array $chosen, array $base): array
    {
        $choices = ThemeOptions::choices();
        $result = array_map('strval', $base);

        foreach ($keys as $key) {
            $value = (string) ($chosen[$key] ?? '');

            if (in_array($value, $choices["{$group}.{$key}"] ?? [], true)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * A colour part of the way from one to another (0 = from, 1 = to).
     */
    public static function mix(string $from, string $to, float $amount): string
    {
        $a = array_map('hexdec', str_split(substr($from, 1), 2));
        $b = array_map('hexdec', str_split(substr($to, 1), 2));

        return '#'.implode('', array_map(
            fn (int|float $x, int|float $y) => str_pad(dechex((int) round($x + ($y - $x) * $amount)), 2, '0', STR_PAD_LEFT),
            $a,
            $b,
        ));
    }
}
