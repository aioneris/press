<?php

namespace App\Filament\Comments;

use App\Enums\CommentStatus;
use App\Filament\Resources\PostResource;
use App\Models\Comment;
use App\Models\User;
use App\Services\Comments\Comments;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * The comment list used by Write › Posts › Comments and at the bottom of
 * each post's edit page.
 */
final class CommentTable
{
    public static function configure(Table $table, bool $showPost = true): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('author_name')
                    ->label('Author')
                    ->weight('semibold')
                    ->searchable()
                    ->description(fn (Comment $record) => $record->user_id !== null ? 'Member' : $record->author_email),
                TextColumn::make('body')
                    ->label('Comment')
                    ->searchable()
                    ->wrap()
                    ->formatStateUsing(fn (string $state) => Str::limit($state, 160))
                    ->description(fn (Comment $record) => collect([
                        $record->parent_id !== null ? 'Reply to '.($record->parent->author_name ?? 'a comment') : null,
                        $showPost ? 'On “'.($record->post->draft_title ?? 'a deleted post').'”' : null,
                    ])->filter()->implode(' · ') ?: null),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (CommentStatus $state) => $state->label())
                    ->color(fn (CommentStatus $state) => $state->color()),
                TextColumn::make('created_at')->label('Sent')->since()->sortable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['post', 'parent']))
            ->filters([
                SelectFilter::make('status')->options(collect(CommentStatus::cases())->mapWithKeys(fn (CommentStatus $s) => [$s->value => $s->label()])->all()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (Comment $record) => ! $record->trashed() && ! $record->isApproved() && self::can('update', $record))
                    ->action(function (Comment $record): void {
                        $record->approve(self::actor());
                        Notification::make()->title('Comment approved')->success()->send();
                    }),
                Action::make('reply')
                    ->label('Reply')
                    ->icon('heroicon-o-chat-bubble-left')
                    ->color('primary')
                    ->visible(fn (Comment $record) => ! $record->trashed() && $record->isApproved() && self::can('update', $record))
                    ->modalHeading(fn (Comment $record) => 'Reply to '.$record->author_name)
                    ->modalDescription(fn (Comment $record) => Str::limit($record->body, 200))
                    ->modalWidth('lg')
                    ->schema([Textarea::make('body')->label('Your reply')->rows(4)->required()->maxLength(3000)])
                    ->modalSubmitActionLabel('Publish reply')
                    ->action(function (Comment $record, array $data): void {
                        app(Comments::class)->reply($record, self::actor(), (string) $data['body']);
                        Notification::make()->title('Reply published')->success()->send();
                    }),
                ActionGroup::make([
                    Action::make('view')
                        ->label('View on the website')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->visible(fn (Comment $record) => $record->isApproved() && $record->post?->isLive())
                        ->url(fn (Comment $record) => route('blog.show', ['slug' => $record->post?->published_slug]).'#comments')
                        ->openUrlInNewTab(),
                    Action::make('editPost')
                        ->label('Edit the post')
                        ->icon('heroicon-o-pencil-square')
                        ->visible($showPost)
                        ->url(fn (Comment $record) => PostResource::getUrl('edit', ['record' => $record->post_id])),
                    EditAction::make()
                        ->label('Edit comment')
                        ->modalHeading('Edit comment')
                        ->modalWidth('lg')
                        ->schema([Textarea::make('body')->label('Comment')->rows(5)->required()->maxLength(3000)])
                        ->mutateDataUsing(fn (array $data) => ['body' => app(Comments::class)->clean((string) $data['body'])]),
                    Action::make('unapprove')
                        ->label('Unapprove')
                        ->icon('heroicon-o-clock')
                        ->visible(fn (Comment $record) => ! $record->trashed() && $record->isApproved() && self::can('update', $record))
                        ->action(fn (Comment $record) => $record->markAs(CommentStatus::Pending)),
                    Action::make('spam')
                        ->label('Mark as spam')
                        ->icon('heroicon-o-no-symbol')
                        ->color('danger')
                        ->visible(fn (Comment $record) => ! $record->trashed() && $record->status !== CommentStatus::Spam && self::can('update', $record))
                        ->action(fn (Comment $record) => $record->markAs(CommentStatus::Spam)),
                    DeleteAction::make()->label('Move to trash')->modalDescription('It disappears from the website. You can restore it from the Trashed filter.'),
                    RestoreAction::make(),
                    ForceDeleteAction::make()->label('Delete for good'),
                ])->tooltip('More'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::bulkStatus('approveSelected', 'Approve', 'heroicon-o-check', 'success', CommentStatus::Approved),
                    self::bulkStatus('pendingSelected', 'Unapprove', 'heroicon-o-clock', 'gray', CommentStatus::Pending),
                    self::bulkStatus('spamSelected', 'Mark as spam', 'heroicon-o-no-symbol', 'danger', CommentStatus::Spam),
                    DeleteBulkAction::make()->label('Move to trash'),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make()->label('Delete for good'),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-chat-bubble-left-right')
            ->emptyStateHeading('No comments yet')
            ->emptyStateDescription('Comments people leave on posts appear here.');
    }

    private static function bulkStatus(string $name, string $label, string $icon, string $color, CommentStatus $status): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->authorize(fn () => self::can('update', Comment::class))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($status): void {
                $records->each(fn (Comment $comment) => $comment->trashed() ? null : $comment->markAs($status, self::actor()));
                Notification::make()->title(trans_choice('{1}1 comment updated|[2,*]:count comments updated', $records->count()))->success()->send();
            });
    }

    private static function can(string $ability, Comment|string $subject): bool
    {
        return (bool) Auth::user()?->can($ability, $subject);
    }

    private static function actor(): User
    {
        /** @var User */
        return Auth::user();
    }
}
