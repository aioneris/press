<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;

/**
 * Shows one of the website forms (contact, enquiry or newsletter sign-up).
 * A form that is turned off or deleted simply does not appear.
 */
class FormBlock extends BlockType
{
    public function type(): string
    {
        return 'form';
    }

    public function name(): string
    {
        return 'Form';
    }

    public function description(): string
    {
        return 'A contact, enquiry or newsletter form. Build forms under Grow › Forms.';
    }

    public function icon(): string
    {
        return 'heroicon-o-envelope';
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['form_id' => null, 'heading' => null, 'intro' => null];
    }

    public function rules(): array
    {
        return [
            'form_id' => ['required', 'integer', 'min:1'],
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
