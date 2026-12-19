<?php

namespace App\Enums;

/**
 * Kinds of field a collection can have. Never rename a case: the value is
 * stored in every collection's field definitions.
 */
enum EntryFieldType: string
{
    case Text = 'text';
    case RichText = 'rich_text';
    case Number = 'number';
    case Money = 'money';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'datetime';
    case Choice = 'choice';
    case Email = 'email';
    case Url = 'url';
    case Image = 'image';
    case File = 'file';
    case Relationship = 'relationship';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Text',
            self::RichText => 'Formatted text',
            self::Number => 'Number',
            self::Money => 'Money',
            self::Boolean => 'Yes or no',
            self::Date => 'Date',
            self::DateTime => 'Date and time',
            self::Choice => 'Choice',
            self::Email => 'Email address',
            self::Url => 'Web address',
            self::Image => 'Image',
            self::File => 'File',
            self::Relationship => 'Link to another collection',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $type) => $type->label(), self::cases()));
    }

    public function searchable(): bool
    {
        return in_array($this, [self::Text, self::RichText, self::Choice], true);
    }

    public function filterable(): bool
    {
        return in_array($this, [self::Number, self::Money, self::Boolean, self::Date, self::DateTime, self::Choice], true);
    }

    public function sortable(): bool
    {
        return in_array($this, [self::Text, self::Number, self::Money, self::Date, self::DateTime], true);
    }

    /**
     * Whether a default value can be set for the field.
     */
    public function hasDefault(): bool
    {
        return in_array($this, [self::Text, self::Number, self::Money, self::Boolean, self::Choice], true);
    }

    public function isMedia(): bool
    {
        return $this === self::Image || $this === self::File;
    }

    /**
     * The entry_values column that holds this type for filters and sorting.
     */
    public function column(): ?string
    {
        return match ($this) {
            self::Text, self::Choice => 'string_value',
            self::Number, self::Money, self::Boolean => 'number_value',
            self::Date, self::DateTime => 'date_value',
            default => null,
        };
    }
}
