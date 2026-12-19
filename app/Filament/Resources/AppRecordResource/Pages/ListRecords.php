<?php

namespace App\Filament\Resources\AppRecordResource\Pages;

use App\Filament\Resources\AppRecordResource;
use App\Filament\Resources\ContentCollectionResource;
use App\Filament\Resources\EntryResource\Pages\ChoosesCollection;
use App\Models\AppRecord;
use App\Models\User;
use App\Policies\AppRecordPolicy;
use App\Services\Apps\RecordExport;
use App\Services\Audit\AuditLogger;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords as FilamentListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListRecords extends FilamentListRecords
{
    use ChoosesCollection;

    protected static string $resource = AppRecordResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->collection()->name;
    }

    public function getSubheading(): ?string
    {
        return $this->collection()->description;
    }

    protected function getTableQuery(): Builder
    {
        return AppRecord::query()->where('collection_id', $this->collection()->getKey());
    }

    protected function getHeaderActions(): array
    {
        $collection = $this->collection();

        return [
            Action::make('settings')
                ->label('Fields and access')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->visible(fn () => Gate::allows('update', $collection))
                ->url(ContentCollectionResource::getUrl('edit', ['record' => $collection])),
            Action::make('export')
                ->label('Export as CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn () => Gate::allows(AppRecordPolicy::EXPORT))
                ->action(function () use ($collection) {
                    Gate::authorize(AppRecordPolicy::EXPORT);
                    $user = Auth::user();
                    app(AuditLogger::class)->record('records.exported', $user instanceof User ? $user : null, $collection, ['name' => $collection->name]);

                    return app(RecordExport::class)->download($collection, $this->getFilteredSortedTableQuery() ?? AppRecord::query()->whereRaw('1 = 0'));
                }),
            CreateAction::make()
                ->label('New '.mb_strtolower($collection->singular))
                ->url(AppRecordResource::getUrl('create', ['collection' => $collection->key])),
        ];
    }
}
