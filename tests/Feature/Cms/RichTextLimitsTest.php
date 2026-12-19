<?php

use App\Blocks\RichText\RichTextRenderer;
use App\Blocks\RichText\RichTextValidator;

test('headings hold text, not other blocks', function () {
    $heading = fn (array $child) => ['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$child]]]];
    $validator = new RichTextValidator;

    expect($validator->validate($heading(['type' => 'text', 'text' => 'Hello'])))->toBe([])
        ->and($validator->validate($heading(['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'Hello']]])))->not->toBe([]);
});

test('headings inside headings do not double the work each time', function () {
    $node = ['type' => 'text', 'text' => 'Deep'];
    foreach (range(1, 28) as $i) {
        $node = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$node]];
    }

    $result = app(RichTextRenderer::class)->render(['type' => 'doc', 'content' => [$node]]);

    expect($result['headings'])->toHaveCount(28);
});

test('headings with the same text get their own ids', function () {
    $heading = fn (string $text) => ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]];
    $result = app(RichTextRenderer::class)->render(['type' => 'doc', 'content' => [$heading('Price'), $heading('Price 2'), $heading('Price'), $heading('Price')]]);

    expect(array_column($result['headings'], 'id'))->toBe(['price', 'price-2', 'price-3', 'price-4']);
});
