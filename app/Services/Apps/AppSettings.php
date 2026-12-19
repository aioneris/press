<?php

namespace App\Services\Apps;

use App\Models\ContentCollection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How members work with a collection (content_collections.app): who may see
 * and change its items, the statuses of records and who may move them on,
 * and what happens to a member's items when their account is deleted.
 */
final class AppSettings
{
    public const MAX_STATUSES = 20;

    public const MAX_MOVES = 40;

    /** Delete a member's items with their account, or keep them without an owner. */
    public const ON_ACCOUNT_DELETE = ['delete', 'keep'];

    /**
     * @param  array<string, mixed>  $app
     * @return array{access: array<string, list<string>>, statuses: list<array{key: string, label: string, locked: bool}>, moves: list<array{key: string, label: string, from: list<string>, to: string, by: list<string>}>, title_field: string|null, on_account_delete: string}
     */
    public static function complete(string $kind, array $app): array
    {
        return [
            'access' => array_replace(array_fill_keys(AccessRules::ABILITIES, []), (array) ($app['access'] ?? [])),
            'statuses' => array_values((array) ($app['statuses'] ?? [])),
            'moves' => array_values((array) ($app['moves'] ?? [])),
            'title_field' => $app['title_field'] ?? null,
            'on_account_delete' => $app['on_account_delete'] ?? ($kind === ContentCollection::KIND_RECORD ? 'delete' : 'keep'),
        ];
    }

    /**
     * Check settings and return them complete. Statuses and moves without a
     * key are new and get one made from their label.
     *
     * @param  list<array<string, mixed>>  $fields  The collection's checked fields.
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function define(string $kind, array $fields, array $input): array
    {
        $records = $kind === ContentCollection::KIND_RECORD;
        $rules = fn (string $use): array => ['string', Rule::in(array_keys(AccessRules::options($kind, $fields, $use)))];

        $validated = Validator::make(['app' => $input], [
            'app' => ['array:access,statuses,moves,title_field,on_account_delete'],
            'app.access' => ['nullable', 'array:'.implode(',', AccessRules::ABILITIES)],
            'app.access.*' => ['nullable', 'array', 'list'],
            'app.access.view.*' => $rules('view'),
            'app.access.create.*' => $rules('create'),
            'app.access.update.*' => $rules('change'),
            'app.access.delete.*' => $rules('change'),
            'app.statuses' => ['nullable', 'array', 'list', 'max:'.self::MAX_STATUSES],
            'app.statuses.*' => ['array:key,label,locked'],
            'app.statuses.*.key' => ['nullable', 'string', 'distinct', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'app.statuses.*.label' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'app.statuses.*.locked' => ['nullable', 'boolean'],
            'app.moves' => ['nullable', 'array', 'list', 'max:'.self::MAX_MOVES],
            'app.moves.*' => ['array:key,label,from,to,by'],
            'app.moves.*.key' => ['nullable', 'string', 'distinct', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'app.moves.*.label' => ['required', 'string', 'max:60'],
            'app.moves.*.from' => ['nullable', 'array', 'list'],
            'app.moves.*.from.*' => ['string'],
            'app.moves.*.to' => ['required', 'string'],
            'app.moves.*.by' => ['nullable', 'array', 'list'],
            'app.moves.*.by.*' => $rules('change'),
            'app.title_field' => ['nullable', 'string', Rule::in(array_column(self::titleFields($fields), 'key'))],
            'app.on_account_delete' => ['nullable', Rule::in(self::ON_ACCOUNT_DELETE)],
        ], [
            'app.access.*.*.in' => 'This role or field no longer exists. Choose again.',
            'app.moves.*.by.*.in' => 'This role or field no longer exists. Choose again.',
        ], [
            'app.statuses.*.label' => 'status', 'app.moves.*.label' => 'button', 'app.moves.*.to' => 'new status', 'app.title_field' => 'name field',
        ])->validate()['app'] ?? [];

        $app = self::complete($kind, array_filter($validated, fn ($value) => $value !== null));
        $app['access'] = array_map(fn (?array $rules): array => array_values(array_unique($rules ?? [])), (array) $app['access']);

        if (! $records) {
            // Publishing decides who sees an entry, and review takes the place of statuses.
            return [...$app, 'access' => [...$app['access'], 'view' => []], 'statuses' => [], 'moves' => [], 'title_field' => null];
        }

        $app['statuses'] = array_map(fn (array $status) => ['key' => $status['key'], 'label' => trim($status['label']), 'locked' => (bool) ($status['locked'] ?? false)], $this->keyed($app['statuses']));
        $keys = array_column($app['statuses'], 'key');
        // The form may name a status added in the same save by its label.
        $byLabel = array_column($app['statuses'], 'key', 'label');
        $errors = [];

        $app['moves'] = array_map(function (array $move, int $index) use ($keys, $byLabel, &$errors): array {
            $find = fn (string $name) => $byLabel[$name] ?? $name;
            $move = ['key' => $move['key'], 'label' => trim($move['label']), 'from' => array_map($find, array_values($move['from'] ?? [])), 'to' => $find($move['to']), 'by' => array_values(array_unique($move['by'] ?? []))];

            if (! in_array($move['to'], $keys, true)) {
                $errors["app.moves.{$index}.to"][] = 'Choose one of the statuses above.';
            }

            if (array_diff($move['from'], $keys) !== []) {
                $errors["app.moves.{$index}.from"][] = 'Choose from the statuses above.';
            }

            return $move;
        }, $this->keyed($app['moves']), array_keys($app['moves']));

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $app;
    }

    /**
     * Check the rules on fields: who sees one and who may change it.
     *
     * @param  list<array<string, mixed>>  $fields
     *
     * @throws ValidationException
     */
    public function checkFieldRules(string $kind, array $fields): void
    {
        $known = array_keys(AccessRules::options($kind, $fields, 'change'));
        $errors = [];

        foreach ($fields as $index => $field) {
            foreach (['see', 'change'] as $use) {
                if (array_diff($field[$use], $known) !== []) {
                    $errors["fields.{$index}.{$use}"][] = 'This role or field no longer exists. Choose again.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Fields a record can be named by: short, and open to everyone who may
     * see the record.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    public static function titleFields(array $fields): array
    {
        return array_values(array_filter($fields, fn (array $field) => $field['public'] && $field['see'] === [] && in_array($field['type'], ['text', 'email', 'choice', 'number', 'date'], true)));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function keyed(array $items): array
    {
        $taken = array_fill_keys(array_filter(array_column($items, 'key')), true);

        return array_map(function (array $item) use (&$taken): array {
            if (blank($item['key'] ?? null)) {
                $base = Str::limit(trim((string) preg_replace('/^[^a-z]+/', '', Str::slug((string) $item['label'], '_')), '_'), 36, '') ?: 'status';
                $item['key'] = $base;

                for ($n = 2; isset($taken[$item['key']]); $n++) {
                    $item['key'] = "{$base}_{$n}";
                }

                $taken[$item['key']] = true;
            }

            return $item;
        }, $items);
    }
}
