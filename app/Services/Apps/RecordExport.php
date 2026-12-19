<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Services\Collections\EntryFields;
use App\Services\Forms\SubmissionExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Records as a CSV file for staff. Cells a spreadsheet would run as a
 * formula are made plain text, and files are listed by name only.
 */
class RecordExport
{
    public function __construct(
        private readonly EntryFields $fields,
        private readonly Relationships $relationships,
    ) {}

    /**
     * @param  Builder<covariant Model>  $records
     */
    public function download(ContentCollection $collection, Builder $records): StreamedResponse
    {
        return response()->streamDownload(function () use ($collection, $records): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 for spreadsheet apps

            foreach ($this->rows($collection, $records) as $row) {
                fputcsv($out, array_map(SubmissionExport::safe(...), $row), escape: '');
            }

            fclose($out);
        }, $collection->key.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  Builder<covariant Model>  $records
     * @return iterable<list<string>>
     */
    public function rows(ContentCollection $collection, Builder $records): iterable
    {
        $fields = $collection->fields();
        $statuses = array_column($collection->app()['statuses'], 'label', 'key');

        yield ['ID', 'Name', 'Status', 'Member', 'Email', ...array_column($fields, 'label'), 'Made', 'Changed'];

        foreach ($records->with(['owner', 'files'])->lazy(200) as $record) {
            if (! $record instanceof AppRecord) {
                continue;
            }

            $record->setRelation('collection', $collection);

            yield [
                (string) $record->getKey(),
                $record->name(),
                $statuses[$record->status ?? ''] ?? '',
                (string) $record->owner?->name,
                (string) $record->owner?->email,
                ...array_map(fn (array $field) => $this->cell($record, $field), $fields),
                self::date($record->created_at),
                self::date($record->updated_at),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function cell(AppRecord $record, array $field): string
    {
        $value = $record->values[$field['key']] ?? null;
        $type = EntryFieldType::from($field['type']);

        return match (true) {
            $value === null => '',
            $type->isMedia() => (string) $record->files->firstWhere('id', $value)?->filename,
            $type === EntryFieldType::Relationship => implode(', ', $this->relationships->titles($field, array_values((array) $value))),
            $type === EntryFieldType::RichText => PlainRichText::fromDocument(is_array($value) ? $value : null),
            default => (string) $this->fields->text($field, $value),
        };
    }

    private static function date(?Carbon $date): string
    {
        return (string) $date?->copy()->timezone(EntryFields::timezone())->format('Y-m-d H:i');
    }
}
