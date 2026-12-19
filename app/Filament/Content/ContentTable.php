<?php

namespace App\Filament\Content;

use App\Enums\ContentState;
use App\Filament\Pages\ImportExport;
use App\Models\ContentCollection;
use App\Models\Post;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Content\ContentLinks;
use App\Services\Content\ContentPublisher;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * List screen shared by pages, posts and collection entries.
 */
final class ContentTable
{
    public static function configure(Table $table, bool $isPost, ?ContentCollection $collection = null): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(match (true) {
                $isPost => ['author', 'categories'],
                $collection !== null => ['collection'],
                default => [],
            }))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('draft_title')
                    ->label('Title')
                    ->searchable(['draft_title', 'draft_slug', 'published_slug'])
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (VersionedModel $record) => ContentLinks::path($record, $record->published_slug ?? $record->draft_slug)),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->state(fn (VersionedModel $record) => $record->state())
                    ->formatStateUsing(fn (ContentState $state) => Str::headline($state->value))
                    ->color(fn (ContentState $state) => match ($state) {
                        ContentState::Published => 'success',
                        ContentState::Scheduled => 'info',
                        ContentState::InReview, ContentState::Approved => 'warning',
                        ContentState::Archived => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('published_visibility')
                    ->label('Visibility')
                    ->formatStateUsing(fn ($state) => $state ? Str::headline($state->value) : '—')
                    ->toggleable(),
                ...($isPost ? [
                    TextColumn::make('author.name')->label('Author')->toggleable(),
                    TextColumn::make('categories.name')->label('Categories')->badge()->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                TextColumn::make('published_at')->label('Published')->since()->sortable()->toggleable(),
                TextColumn::make('updated_at')->label('Last edited')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'live' => 'Live',
                        'draft' => 'Never published',
                        'changes' => 'Live with unpublished changes',
                        'scheduled' => 'Scheduled',
                        'review' => 'In review',
                        'archived' => 'Archived',
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'live' => $query->whereNotNull('published_version_id')->whereNull('archived_at'),
                        'draft' => $query->whereNull('published_version_id')->whereNull('archived_at'),
                        'changes' => $query->whereNotNull('published_version_id')->whereNull('archived_at')->whereColumn('draft_version_id', '!=', 'published_version_id'),
                        'scheduled' => $query->whereNotNull('scheduled_version_id'),
                        'review' => $query->whereIn('draft_status', ['in_review', 'approved']),
                        'archived' => $query->whereNotNull('archived_at'),
                        default => $query,
                    }),
                TrashedFilter::make(),
            ])
            // Clicking a row edits it; "View" opens the live page in a new tab.
            ->recordUrl(fn (VersionedModel $record) => $record->trashed() || Gate::denies('update', $record)
                ? null
                : ContentLinks::edit($record))
            ->recordActions([
                EditAction::make()->hidden(fn (VersionedModel $record) => $record->trashed()),
                // Not named "view": Filament would open it when a row is clicked.
                Action::make('viewLive')
                    ->label('View')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->visible(fn (VersionedModel $record) => ContentLinks::live($record) !== null)
                    ->url(fn (VersionedModel $record) => ContentLinks::live($record))
                    ->openUrlInNewTab(),
                Action::make('restore')
                    ->label('Restore')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (VersionedModel $record) => $record->trashed() && Gate::allows('restore', $record))
                    ->action(fn (VersionedModel $record) => app(ContentPublisher::class)->restoreTrashed(Auth::user(), $record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('export')
                        ->label('Export')
                        ->icon('heroicon-o-archive-box-arrow-down')
                        ->color('gray')
                        ->visible(fn () => ImportExport::canAccess() && $collection === null)
                        ->requiresConfirmation()
                        ->modalHeading('Export the selected items?')
                        ->modalDescription('Makes a file of them, with the pictures they use, to import on another copy of this website.')
                        ->modalSubmitActionLabel('Create export')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            [$posts, $pages] = $records->partition(fn (VersionedModel $record) => $record instanceof Post);

                            ImportExport::start(true, ['pages' => $pages->pluck('id')->values()->all(), 'posts' => $posts->pluck('id')->values()->all()]);
                        }),
                    self::bulk('publish', 'Publish', 'heroicon-o-rocket-launch', 'success', 'publish', 'published',
                        fn (ContentPublisher $p, User $u, VersionedModel $c) => $c->trashed() || $c->isArchived() ? false : $p->publish($u, $c)),
                    self::bulk('unpublish', 'Unpublish', 'heroicon-o-eye-slash', 'gray', 'publish', 'taken offline',
                        fn (ContentPublisher $p, User $u, VersionedModel $c) => $c->trashed() || ! $c->isLive() ? false : $p->unpublish($u, $c)),
                    self::bulk('archive', 'Archive', 'heroicon-o-archive-box', 'gray', 'publish', 'archived',
                        fn (ContentPublisher $p, User $u, VersionedModel $c) => $c->trashed() || $c->isArchived() ? false : $p->archive($u, $c)),
                    self::bulk('trash', 'Move to trash', 'heroicon-o-trash', 'danger', 'delete', 'moved to the trash',
                        fn (ContentPublisher $p, User $u, VersionedModel $c) => $c->trashed() ? false : $p->trash($u, $c),
                        'They are taken offline straight away. Restore them from the Trashed filter.'),
                    self::bulk('restore', 'Restore from trash', 'heroicon-o-arrow-uturn-left', 'gray', 'restore', 'restored as drafts',
                        fn (ContentPublisher $p, User $u, VersionedModel $c) => $c->trashed() ? $p->restoreTrashed($u, $c) : false),
                ]),
            ]);
    }

    /**
     * A bulk action that runs one publishing step on each selected item the
     * person may change, then says how many were done and how many skipped.
     *
     * @param  Closure(ContentPublisher, User, VersionedModel): mixed  $step  Returns false to skip an item.
     */
    private static function bulk(string $name, string $label, string $icon, string $color, string $ability, string $done, Closure $step, ?string $warning = null): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->modalHeading($label.' the selected items?')
            ->modalDescription($warning)
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($ability, $done, $step): void {
                /** @var User $actor */
                $actor = Auth::user();
                $publisher = app(ContentPublisher::class);
                [$changed, $skipped] = [0, 0];

                foreach ($records as $record) {
                    if (! $record instanceof VersionedModel || Gate::forUser($actor)->denies($ability, $record)) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $step($publisher, $actor, $record->fresh() ?? $record) === false ? $skipped++ : $changed++;
                    } catch (Throwable) {
                        // Not ready (e.g. fails publishing checks) or changed meanwhile.
                        $skipped++;
                    }
                }

                Notification::make()
                    ->title(trans_choice('{0}Nothing was :done|{1}1 item :done|[2,*]:count items :done', $changed, ['done' => $done]))
                    ->body($skipped > 0 ? trans_choice('{1}1 was skipped: it was not in a state for this, or you may not change it.|[2,*]:count were skipped: they were not in a state for this, or you may not change them.', $skipped) : null)
                    ->color($changed > 0 ? 'success' : 'warning')
                    ->send();
            });
    }
}
