<?php

namespace App\Filament\Resources\ContentCollectionResource\Pages;

use App\Filament\Resources\ContentCollectionResource;
use App\Filament\Resources\EntryResource;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\ReusableSectionResource;
use App\Models\ContentCollection;
use App\Models\Page as WebsitePage;
use App\Models\User;
use App\Services\Collections\Collections;
use App\Services\Content\ReusableSections;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class EditCollection extends EditRecord
{
    protected static string $resource = ContentCollectionResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $collection = $this->collection();

        return [
            ...$collection->only(['kind', 'name', 'singular', 'description', 'path']),
            'fields' => ContentCollectionResource::toForm($collection->fields()),
            'app' => $collection->app(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $collection = app(Collections::class)->update($this->actor(), $this->collection(), ContentCollectionResource::toInput($data));
        } catch (ValidationException $e) {
            throw CollectionErrors::forForm($e, (array) ($this->data['fields'] ?? []));
        }

        $this->record = $collection;

        return $collection;
    }

    protected function afterSave(): void
    {
        // New fields now have a permanent key, which the form needs for the next save.
        $this->fillForm();
    }

    /**
     * Without a form around the fields, Enter cannot save past the question below.
     */
    public function hasFormWrapper(): bool
    {
        return false;
    }

    /**
     * Changes that touch live entries or lists are spelled out first.
     */
    protected function getSaveFormAction(): Action
    {
        return Action::make('save')
            ->label('Save changes')
            ->keyBindings(['mod+s'])
            ->submit(null)
            ->requiresConfirmation()
            ->modalHidden(fn () => $this->impact() === [])
            ->modalHeading('Save these changes?')
            ->modalDescription(fn () => new HtmlString('<ul style="text-align:start;list-style:disc;padding-inline-start:1.25rem">'.implode('', array_map(fn (string $line) => '<li>'.e($line).'</li>', $this->impact())).'</ul>'))
            ->modalSubmitActionLabel('Save')
            ->action(fn () => $this->save());
    }

    /**
     * @return list<string>
     */
    private function impact(): array
    {
        try {
            return app(Collections::class)->impact($this->collection(), ContentCollectionResource::toInput([
                'fields' => array_map(fn (array $field) => array_intersect_key($field, array_flip(['key', 'label', 'type', 'help', 'required', 'public', 'searchable', 'filterable', 'sortable', 'options', 'currency', 'default', 'target', 'max', 'on_delete', 'see', 'change'])), (array) ($this->data['fields'] ?? [])),
            ])['fields']);
        } catch (ValidationException) {
            // Saving shows what is wrong, next to each field.
            return [];
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('entries')
                ->label(fn () => $this->collection()->holdsRecords() ? 'Records' : 'Entries')
                ->icon('heroicon-o-rectangle-stack')
                ->color('gray')
                ->url(fn () => EntryResource::listUrl($this->collection())),
            Action::make('layout')
                ->label('Entry page layout')
                ->icon('heroicon-o-paint-brush')
                ->color('gray')
                ->visible(fn () => $this->collection()->path !== null && Gate::allows(ReusableSections::ABILITY))
                ->tooltip('The blocks every entry page is made of. Until you publish one, entries show their fields in a plain layout.')
                ->action(function () {
                    $section = app(Collections::class)->ensureLayout($this->actor(), $this->collection());

                    return redirect(ReusableSectionResource::getUrl('edit', ['record' => $section]));
                }),
            ActionGroup::make([
                Action::make('listPage')
                    ->label('Create a list page')
                    ->icon('heroicon-o-document-plus')
                    ->visible(fn () => ! $this->collection()->holdsRecords() && Gate::allows('create', WebsitePage::class))
                    ->requiresConfirmation()
                    ->modalHeading('Create a page that lists the entries?')
                    ->modalDescription(fn () => 'It is saved as a draft'.($this->collection()->path === null ? '' : ' at /'.$this->collection()->path).', with search and filters. Change it and publish it when it is ready.')
                    ->modalSubmitActionLabel('Create draft page')
                    ->action(function () {
                        try {
                            $page = app(Collections::class)->createListPage($this->actor(), $this->collection());
                        } catch (ValidationException $e) {
                            Notification::make()->title('The page was not created')->body($e->validator->errors()->first())->danger()->send();

                            return null;
                        }

                        return redirect(PageResource::getUrl('edit', ['record' => $page]));
                    }),
                Action::make('memberPage')
                    ->label('Create a member page')
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn () => Features::apps() && Gate::allows('create', WebsitePage::class))
                    ->requiresConfirmation()
                    ->modalHeading('Create a page where members work with this?')
                    ->modalDescription('It is saved as a draft for people who are signed in, with their own list, the item they open and a form to add one. Change it and publish it when it is ready.')
                    ->modalSubmitActionLabel('Create draft page')
                    ->action(function () {
                        try {
                            $page = app(Collections::class)->createMemberPage($this->actor(), $this->collection());
                        } catch (ValidationException $e) {
                            Notification::make()->title('The page was not created')->body($e->validator->errors()->first())->danger()->send();

                            return null;
                        }

                        return redirect(PageResource::getUrl('edit', ['record' => $page]));
                    }),
                Action::make('dashboardPage')
                    ->label('Create a dashboard page')
                    ->icon('heroicon-o-chart-bar')
                    ->visible(fn () => Features::apps() && $this->collection()->holdsRecords() && Gate::allows('create', WebsitePage::class))
                    ->requiresConfirmation()
                    ->modalHeading('Create a page with numbers and charts?')
                    ->modalDescription('It is saved as a draft for people who are signed in. Each person\'s totals count only the records they may see. Change it and publish it when it is ready.')
                    ->modalSubmitActionLabel('Create draft page')
                    ->action(function () {
                        try {
                            $page = app(Collections::class)->createDashboardPage($this->actor(), $this->collection());
                        } catch (ValidationException $e) {
                            Notification::make()->title('The page was not created')->body($e->validator->errors()->first())->danger()->send();

                            return null;
                        }

                        return redirect(PageResource::getUrl('edit', ['record' => $page]));
                    }),
                Action::make('delete')
                    ->label('Delete collection')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn () => Gate::allows('delete', $this->collection()))
                    ->requiresConfirmation()
                    ->modalDescription(function (): string {
                        $collection = $this->collection();
                        $count = $collection->holdsRecords() ? $collection->records()->count() : $collection->entries()->withTrashed()->count();
                        $one = $collection->holdsRecords() ? 'record' : 'entry';
                        $many = $collection->holdsRecords() ? 'records' : 'entries';
                        $used = array_column(app(Collections::class)->usage($this->collection()), 'title');

                        return ($count === 0 ? "It has no {$many}." : "Its {$count} ".($count === 1 ? "{$one} and its" : "{$many} and their").' history are deleted for good.')
                            .($used === [] ? '' : ' Lists on these pages go empty: '.implode(', ', $used).'.');
                    })
                    ->action(function () {
                        try {
                            app(Collections::class)->delete($this->actor(), $this->collection());
                        } catch (ValidationException $e) {
                            Notification::make()->title('This collection is still in use')->body($e->validator->errors()->first())->danger()->persistent()->send();

                            return null;
                        }

                        Notification::make()->title('Collection deleted')->success()->send();

                        return redirect(ContentCollectionResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }

    private function collection(): ContentCollection
    {
        $record = $this->getRecord();
        abort_unless($record instanceof ContentCollection, 404);

        return $record;
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
