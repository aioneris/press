<?php

namespace App\Blocks\RichText;

use App\Services\Website\PublicMedia;
use App\Support\SafeUrl;
use Highlight\Highlighter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns validated rich text JSON into HTML. Output is built element by
 * element from an allow-list and every piece of text and every attribute is
 * escaped, so stored content can never inject markup. Anything the renderer
 * does not recognise is dropped rather than passed through.
 */
final class RichTextRenderer
{
    private const SIMPLE_NODES = [
        'paragraph' => 'p',
        'bulletList' => 'ul',
        'listItem' => 'li',
        'blockquote' => 'blockquote',
        'tableRow' => 'tr',
    ];

    private const SIMPLE_MARKS = [
        'bold' => 'strong',
        'italic' => 'em',
        'underline' => 'u',
        'strike' => 's',
        'code' => 'code',
    ];

    /** @var array<string, int> each id given out, and the last number added to it */
    private array $usedIds = [];

    /** @var list<array{id: string, text: string, level: int}> */
    private array $headings = [];

    /** Language names editors use, mapped to the highlighter's own. */
    private const CODE_LANGUAGES = [
        'sh' => 'bash', 'shell' => 'bash', 'zsh' => 'bash', 'console' => 'bash',
        'env' => 'ini', 'dotenv' => 'ini', 'toml' => 'ini',
        'js' => 'javascript', 'jsx' => 'javascript', 'ts' => 'typescript', 'tsx' => 'typescript',
        'html' => 'xml', 'blade' => 'xml', 'vue' => 'xml', 'yml' => 'yaml', 'plaintext' => 'text', 'txt' => 'text',
    ];

    private ?Highlighter $highlighter = null;

    public function __construct(private readonly PublicMedia $media) {}

    /**
     * @param  array<string, mixed>  $document
     * @return array{html: string, headings: list<array{id: string, text: string, level: int}>}
     */
    public function render(array $document): array
    {
        $this->headings = [];

        $html = ($document['type'] ?? null) === 'doc' ? $this->children($document) : '';

        return ['html' => $html, 'headings' => $this->headings];
    }

    /**
     * Heading IDs must be unique across every rich text block on a page,
     * so the table of contents links to the right place.
     */
    public function resetHeadingIds(): void
    {
        $this->usedIds = [];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function children(array $node): string
    {
        $html = '';

        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                $html .= $this->node($child);
            }
        }

        return $html;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function node(array $node): string
    {
        $type = $node['type'] ?? null;
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        if (isset(self::SIMPLE_NODES[$type])) {
            $tag = self::SIMPLE_NODES[$type];

            return "<{$tag}{$this->align($attrs)}>{$this->children($node)}</{$tag}>";
        }

        return match ($type) {
            'text' => $this->text($node),
            'heading' => $this->heading($node, $attrs),
            'orderedList' => $this->orderedList($node, $attrs),
            'codeBlock' => $this->codeBlock($node, $attrs),
            // Wide tables scroll in a box of their own, which the keyboard can reach too.
            'table' => '<div class="site-table-scroll" role="group" aria-label="'.e(__('Table')).'" tabindex="0"><table>'.$this->children($node).'</table></div>',
            'hardBreak' => '<br>',
            'horizontalRule' => '<hr>',
            'tableHeader', 'tableCell' => $this->tableCell($node, $attrs, $type === 'tableHeader' ? 'th' : 'td'),
            'image' => $this->image($attrs),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function text(array $node): string
    {
        $html = e((string) ($node['text'] ?? ''));

        foreach (array_reverse(is_array($node['marks'] ?? null) ? $node['marks'] : []) as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (isset(self::SIMPLE_MARKS[$type])) {
                $tag = self::SIMPLE_MARKS[$type];
                $html = "<{$tag}>{$html}</{$tag}>";
            } elseif ($type === 'link') {
                $html = $this->link($mark['attrs'] ?? [], $html);
            }
        }

        return $html;
    }

    private function link(mixed $attrs, string $inner): string
    {
        $href = is_array($attrs) ? ($attrs['href'] ?? null) : null;

        if (! SafeUrl::isSafe($href)) {
            return $inner;
        }

        $external = (bool) preg_match('#^https?://#i', $href);
        $newTab = is_array($attrs) && ($attrs['target'] ?? null) === '_blank';
        $extra = $newTab ? ' target="_blank" rel="noopener noreferrer"' : ($external ? ' rel="noopener"' : '');

        return '<a href="'.e($href).'"'.$extra.'>'.$inner.'</a>';
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $attrs
     */
    private function heading(array $node, array $attrs): string
    {
        $level = is_int($attrs['level'] ?? null) ? max(2, min(6, $attrs['level'])) : 2;
        // Rendered once: doing it again here would double the work with every level of nesting.
        $inner = $this->children($node);
        $text = trim(strip_tags(html_entity_decode($inner, ENT_QUOTES | ENT_HTML5)));
        $id = $this->uniqueId($text);

        $this->headings[] = ['id' => $id, 'text' => $text, 'level' => $level];

        return "<h{$level} id=\"{$id}\"{$this->align($attrs)}>{$inner}</h{$level}>";
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $attrs
     */
    private function orderedList(array $node, array $attrs): string
    {
        $start = is_int($attrs['start'] ?? null) && $attrs['start'] > 1 ? ' start="'.$attrs['start'].'"' : '';
        $type = in_array($attrs['type'] ?? null, ['a', 'A', 'i', 'I'], true) ? ' type="'.$attrs['type'].'"' : '';

        return "<ol{$start}{$type}>{$this->children($node)}</ol>";
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $attrs
     */
    private function codeBlock(array $node, array $attrs): string
    {
        $language = is_string($attrs['language'] ?? null) && preg_match('/^[a-z0-9+#-]{1,30}$/', $attrs['language'])
            ? $attrs['language']
            : null;

        $code = '';
        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            $code .= is_array($child) && ($child['type'] ?? null) === 'text' ? (string) ($child['text'] ?? '') : '';
        }

        $highlighted = $this->highlight($code, $language);
        $class = $language === null ? '' : ' class="'.($highlighted === null ? '' : 'hljs ').'language-'.e($language).'"';

        return "<pre tabindex=\"0\"><code{$class}>".($highlighted ?? e($code)).'</code></pre>';
    }

    /**
     * Syntax colours for a code block, as <span class="hljs-..."> around
     * escaped text; null leaves the code plain.
     */
    private function highlight(string $code, ?string $language): ?string
    {
        $language = self::CODE_LANGUAGES[$language] ?? $language;

        if ($language === null || $language === 'text' || $code === '') {
            return null;
        }

        $this->highlighter ??= new Highlighter;

        try {
            return $this->highlighter->highlight($language, $code)->value;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $attrs
     */
    private function tableCell(array $node, array $attrs, string $tag): string
    {
        $span = '';
        foreach (['colspan', 'rowspan'] as $name) {
            if (is_int($attrs[$name] ?? null) && $attrs[$name] > 1 && $attrs[$name] <= 20) {
                $span .= " {$name}=\"{$attrs[$name]}\"";
            }
        }

        return "<{$tag}{$span}>{$this->children($node)}</{$tag}>";
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function image(array $attrs): string
    {
        $image = $this->media->image($attrs['media_id'] ?? null, is_string($attrs['alt'] ?? null) ? $attrs['alt'] : null);

        if (! $image) {
            return '';
        }

        $size = $image['width'] && $image['height'] ? " width=\"{$image['width']}\" height=\"{$image['height']}\"" : '';

        return '<figure><img src="'.e($image['url']).'" alt="'.e($image['alt']).'"'.$size.' loading="lazy" decoding="async"></figure>';
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function align(array $attrs): string
    {
        $align = $attrs['textAlign'] ?? null;

        return in_array($align, ['center', 'right', 'justify'], true) ? " style=\"text-align: {$align}\"" : '';
    }

    private function uniqueId(string $text): string
    {
        $base = Str::slug(Str::limit($text, 60, '')) ?: 'section';
        $base = preg_match('/^[a-z]/', $base) ? $base : "h-{$base}";
        $id = $base;
        $suffix = $this->usedIds[$base] ?? 1;

        // Goes on from the last number used, however many headings are the same.
        while (isset($this->usedIds[$id])) {
            $suffix++;
            $id = "{$base}-{$suffix}";
        }

        $this->usedIds[$base] = $suffix;
        $this->usedIds[$id] ??= 1;

        return $id;
    }
}
