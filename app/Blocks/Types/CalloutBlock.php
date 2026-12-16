<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Blocks\RichText\RichTextValidator;
use Illuminate\Validation\Rule;

/**
 * A highlighted box of text that stands apart from the page: a note, a tip,
 * a warning or a danger notice, as in documentation.
 */
class CalloutBlock extends BlockType
{
    public function __construct(private readonly RichTextValidator $validator) {}

    public function type(): string
    {
        return 'callout';
    }

    public function name(): string
    {
        return 'Callout';
    }

    public function description(): string
    {
        return 'A highlighted note, tip, warning or danger box with formatted text.';
    }

    public function icon(): string
    {
        return 'heroicon-o-information-circle';
    }

    public function variants(): array
    {
        return ['note', 'tip', 'warning', 'danger'];
    }

    public function controls(): array
    {
        return ['anchor', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['variant' => 'note', 'title' => null, 'content' => ['type' => 'doc', 'content' => []]];
    }

    public function rules(): array
    {
        return [
            'variant' => ['required', Rule::in($this->variants())],
            'title' => ['nullable', 'string', 'max:160'],
            'content' => ['required', 'array'],
        ];
    }

    public function validateData(array $data): array
    {
        $errors = [];

        foreach ($this->validator->validate($data['content'] ?? null) as $path => $message) {
            $errors[rtrim("content.{$path}", '.')] = $message;
        }

        return $errors;
    }

    public function mediaReferences(array $data): array
    {
        $references = [];

        foreach ($this->validator->mediaReferences($data['content'] ?? []) as $path => $id) {
            $references["content.{$path}"] = $id;
        }

        return $references;
    }

    public function plainText(array $data): string
    {
        return trim(($data['title'] ?? '').' '.$this->validator->plainText($data['content'] ?? []));
    }
}
