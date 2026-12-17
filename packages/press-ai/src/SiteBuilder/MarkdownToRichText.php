<?php

namespace Aioneris\PressAi\SiteBuilder;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Turns the Markdown a model writes into the rich text document the core
 * stores (Tiptap JSON). Covers headings, paragraphs, lists, quotes, rules,
 * code, bold, italic and links. Raw HTML and images are dropped: the core
 * would reject them anyway.
 */
final class MarkdownToRichText
{
    private readonly MarkdownParser $parser;

    public function __construct()
    {
        $environment = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension);

        $this->parser = new MarkdownParser($environment);
    }

    /**
     * @return array{type: 'doc', content: list<array<string, mixed>>}
     */
    public function convert(string $markdown): array
    {
        $content = $this->blocks($this->parser->parse($markdown));

        return ['type' => 'doc', 'content' => $content !== [] ? $content : [['type' => 'paragraph']]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blocks(Node $parent): array
    {
        $nodes = [];

        foreach ($parent->children() as $child) {
            $node = match (true) {
                $child instanceof Heading => $this->withInline(['type' => 'heading', 'attrs' => ['level' => min(6, max(2, $child->getLevel()))]], $child),
                $child instanceof Paragraph => $this->withInline(['type' => 'paragraph'], $child),
                $child instanceof ListBlock => $this->listBlock($child),
                $child instanceof BlockQuote => $this->container('blockquote', $child),
                $child instanceof ThematicBreak => ['type' => 'horizontalRule'],
                $child instanceof FencedCode, $child instanceof IndentedCode => $this->code($child),
                default => null,
            };

            if ($node !== null) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function listBlock(ListBlock $list): ?array
    {
        $items = [];

        foreach ($list->children() as $item) {
            if ($item instanceof ListItem) {
                $items[] = $this->container('listItem', $item) ?? ['type' => 'listItem', 'content' => [['type' => 'paragraph']]];
            }
        }

        if ($items === []) {
            return null;
        }

        if ($list->getListData()->type === ListBlock::TYPE_ORDERED) {
            $start = (int) ($list->getListData()->start ?? 1);

            return ['type' => 'orderedList', 'attrs' => ['start' => max(1, $start)], 'content' => $items];
        }

        return ['type' => 'bulletList', 'content' => $items];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function container(string $type, Node $node): ?array
    {
        $content = $this->blocks($node);

        return $content === [] ? null : ['type' => $type, 'content' => $content];
    }

    /**
     * @return array<string, mixed>
     */
    private function code(FencedCode|IndentedCode $block): array
    {
        $text = rtrim($block->getLiteral(), "\n");

        return ['type' => 'codeBlock', 'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function withInline(array $node, Node $parent): array
    {
        $inline = $this->inline($parent, []);

        if ($inline !== []) {
            $node['content'] = $inline;
        }

        return $node;
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private function inline(Node $parent, array $marks): array
    {
        $nodes = [];

        foreach ($parent->children() as $child) {
            $nodes = [...$nodes, ...match (true) {
                $child instanceof Text => $this->text($child->getLiteral(), $marks),
                $child instanceof Code => $this->text($child->getLiteral(), [...$marks, ['type' => 'code']]),
                $child instanceof Strong => $this->inline($child, [...$marks, ['type' => 'bold']]),
                $child instanceof Emphasis => $this->inline($child, [...$marks, ['type' => 'italic']]),
                $child instanceof Link => $this->inline($child, [...$marks, ['type' => 'link', 'attrs' => ['href' => $child->getUrl()]]]),
                $child instanceof Newline => $child->getType() === Newline::HARDBREAK ? [['type' => 'hardBreak']] : $this->text(' ', $marks),
                default => $this->inline($child, $marks),
            }];
        }

        return $this->merge($nodes);
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private function text(string $text, array $marks): array
    {
        if ($text === '') {
            return [];
        }

        $node = ['type' => 'text', 'text' => $text];

        if ($marks !== []) {
            $node['marks'] = $marks;
        }

        return [$node];
    }

    /**
     * Join neighbouring text with the same marks (soft line breaks split it).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function merge(array $nodes): array
    {
        $merged = [];

        foreach ($nodes as $node) {
            $last = array_key_last($merged);

            if ($last !== null
                && $node['type'] === 'text' && $merged[$last]['type'] === 'text'
                && ($node['marks'] ?? []) === ($merged[$last]['marks'] ?? [])) {
                $merged[$last]['text'] .= $node['text'];

                continue;
            }

            $merged[] = $node;
        }

        return $merged;
    }
}
