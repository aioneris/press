<?php

namespace App\Filament\Resources\EntryResource\Pages;

use App\Filament\Content\Concerns\EditsContent;
use App\Filament\Resources\AppRecordResource;
use App\Filament\Resources\EntryResource;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Services\Collections\Collections;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;

class EditEntry extends EditRecord
{
    use EditsContent {
        getHeaderActions as contentActions;
    }

    protected static string $resource = EntryResource::class;

    public function collection(): ContentCollection
    {
        $record = $this->getRecord();
        abort_unless($record instanceof Entry, 404);

        return $record->collection->loadMissing('schema');
    }

    protected function getHeaderActions(): array
    {
        return [...$this->contentActions(), $this->ownerAction()];
    }

    /**
     * The member who sees it as theirs in the website's app, such as the
     * employer a job was added for.
     */
    private function ownerAction(): Action
    {
        return Action::make('owner')
            ->label('Owner')
            ->icon('heroicon-o-user-circle')
            ->color('gray')
            ->visible(fn () => Features::apps() && $this->can('update') && Gate::allows('viewAny', User::class))
            ->modalDescription('The collection\'s access rules say what the owner can do with it on the website.')
            ->fillForm(fn () => ['author_id' => $this->versioned()->author_id])
            ->schema([
                Select::make('author_id')->label('Belongs to')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => AppRecordResource::findMembers($search))
                    ->getOptionLabelUsing(fn (mixed $value) => User::query()->find($value)?->email),
            ])
            ->action(function (array $data): void {
                $entry = $this->versioned();
                abort_unless($entry instanceof Entry, 404);
                app(Collections::class)->giveTo($this->actor(), $entry, User::query()->findOrFail($data['author_id']));
                Notification::make()->title('Owner changed')->success()->send();
            });
    }

    /**
     * After moving an entry to the trash: back to its own collection's list.
     */
    public function getListUrl(): string
    {
        return EntryResource::listUrl($this->collection());
    }
}
