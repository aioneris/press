<?php

namespace App\Filament\Content\Concerns;

use App\Enums\DraftStatus;
use App\Filament\Content\ContentEditor;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Content\ContentWorkflowService;
use App\Services\Content\Exceptions\ContentConflictException;
use App\Services\Content\Exceptions\InvalidWorkflowTransition;
use App\Services\Content\PreviewTokenService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Edit page for versioned content. Saving creates a new draft version
 * through ContentDraftService; the live site only changes when someone
 * publishes. Every change is guarded by the lock version read when the
 * page was opened, so two editors cannot silently overwrite each other.
 */
trait EditsContent
{
    public int $lockVersion = 0;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->lockVersion = $this->versioned()->lock_version;

        return (new ContentEditor)->toForm($this->versioned());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var VersionedModel $record */
        $editor = new ContentEditor;
        $input = $editor->toInput($record::class, $data);

        $this->guarded(function () use ($record, $input, $editor, $data): void {
            try {
                app(ContentDraftService::class)->saveDraft($this->actor(), $record, $input, $this->lockVersion);
            } catch (ValidationException $e) {
                throw $editor->formException($e);
            }

            if (ContentEditor::canChangeLiveSettings($record)) {
                $editor->syncPlans($record, $data);
                $editor->syncComments($record, $data);
            }
        });

        return $this->refreshContent();
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return $this->versioned()->isLive() ? 'Draft saved. Publish to update the live site.' : 'Draft saved';
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->previewAction(),
            $this->publishAction(),
            ActionGroup::make([
                $this->submitAction(),
                $this->approveAction(),
                $this->returnAction(),
                $this->scheduleAction(),
                $this->cancelScheduleAction(),
                $this->unpublishAction(),
                Action::make('revisions')
                    ->label('Revision history')
                    ->icon('heroicon-o-clock')
                    ->url(fn () => static::getResource()::getUrl('revisions', ['record' => $this->versioned()])),
                $this->duplicateAction(),
                $this->archiveAction(),
                $this->trashAction(),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }

    public function getListUrl(): string
    {
        return static::getResource()::getUrl('index');
    }

    private function previewAction(): Action
    {
        return Action::make('preview')
            ->label('Preview')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->tooltip('Opens the last saved draft in a new tab. Save first to include your latest changes.')
            ->action(function (): void {
                ['token' => $token] = app(PreviewTokenService::class)->create($this->actor(), $this->versioned());
                $this->js('window.open('.json_encode(route('website.preview', ['token' => $token])).", '_blank', 'noopener')");
            });
    }

    private function publishAction(): Action
    {
        return Action::make('publish')
            ->label(fn () => $this->versioned()->isLive() ? 'Publish changes' : 'Publish')
            ->icon('heroicon-o-rocket-launch')
            ->visible(fn () => $this->can('publish'))
            ->requiresConfirmation()
            ->modalDescription('Your changes are saved first, then this version goes live straight away.')
            ->action(function (): void {
                $this->saveIfChanged();
                $this->runTransition(fn (VersionedModel $c) => app(ContentPublisher::class)->publish($this->actor(), $c, $this->lockVersion), 'Published');
            });
    }

    private function scheduleAction(): Action
    {
        return Action::make('schedule')
            ->label('Schedule publication')
            ->icon('heroicon-o-calendar')
            ->visible(fn () => $this->can('publish'))
            ->schema([
                DateTimePicker::make('publish_at')->label('Publish on')->required()->seconds(false)->minDate(now())->native(false),
            ])
            ->modalDescription('Your changes are saved first. Later edits do not change what is scheduled.')
            ->action(function (array $data): void {
                $this->saveIfChanged();
                $this->runTransition(fn (VersionedModel $c) => app(ContentPublisher::class)->schedule($this->actor(), $c, new \DateTimeImmutable($data['publish_at']), $this->lockVersion), 'Scheduled');
            });
    }

    private function cancelScheduleAction(): Action
    {
        return Action::make('cancelSchedule')
            ->label('Cancel schedule')
            ->icon('heroicon-o-x-circle')
            ->visible(fn () => $this->can('publish') && $this->versioned()->scheduled_version_id !== null)
            ->requiresConfirmation()
            ->action(fn () => $this->runTransition(fn (VersionedModel $c) => app(ContentPublisher::class)->cancelSchedule($this->actor(), $c, $this->lockVersion), 'Schedule cancelled'));
    }

    private function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label('Unpublish')
            ->icon('heroicon-o-eye-slash')
            ->color('warning')
            ->visible(fn () => $this->can('publish') && $this->versioned()->isLive())
            ->requiresConfirmation()
            ->modalDescription('It disappears from the website, menus and search. The draft and history are kept.')
            ->action(fn () => $this->runTransition(fn (VersionedModel $c) => app(ContentPublisher::class)->unpublish($this->actor(), $c, $this->lockVersion), 'Unpublished'));
    }

    private function submitAction(): Action
    {
        return Action::make('submit')
            ->label('Submit for review')
            ->icon('heroicon-o-paper-airplane')
            ->visible(fn () => $this->versioned()->draft_status === DraftStatus::Draft && $this->versioned()->hasUnpublishedChanges())
            ->action(fn () => $this->runTransition(fn (VersionedModel $c) => app(ContentWorkflowService::class)->submitForReview($this->actor(), $c, $this->lockVersion), 'Submitted for review'));
    }

    private function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-o-check-badge')
            ->visible(fn () => $this->can('review') && $this->versioned()->draft_status === DraftStatus::InReview)
            ->action(fn () => $this->runTransition(fn (VersionedModel $c) => app(ContentWorkflowService::class)->approve($this->actor(), $c, $this->lockVersion), 'Approved'));
    }

    private function returnAction(): Action
    {
        return Action::make('returnToDraft')
            ->label('Return to draft')
            ->icon('heroicon-o-arrow-uturn-left')
            ->visible(fn () => $this->can('review') && in_array($this->versioned()->draft_status, [DraftStatus::InReview, DraftStatus::Approved], true))
            ->schema([Textarea::make('note')->label('Note for the author')->maxLength(1000)])
            ->action(fn (array $data) => $this->runTransition(fn (VersionedModel $c) => app(ContentWorkflowService::class)->returnToDraft($this->actor(), $c, $data['note'] ?? null, $this->lockVersion), 'Returned to draft'));
    }

    private function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label('Duplicate')
            ->icon('heroicon-o-document-duplicate')
            ->visible(fn () => Gate::forUser($this->actor())->allows('create', $this->versioned()::class))
            ->action(function (): void {
                $copy = app(ContentDraftService::class)->duplicate($this->actor(), $this->versioned());
                Notification::make()->title('Copy created')->success()->send();
                $this->redirect(static::getResource()::getUrl('edit', ['record' => $copy]));
            });
    }

    private function archiveAction(): Action
    {
        return Action::make('archive')
            ->label(fn () => $this->versioned()->isArchived() ? 'Restore from archive' : 'Archive')
            ->icon('heroicon-o-archive-box')
            ->visible(fn () => $this->can('publish'))
            ->requiresConfirmation()
            ->action(function (): void {
                $publisher = app(ContentPublisher::class);
                $this->versioned()->isArchived()
                    ? $this->runTransition(fn (VersionedModel $c) => $publisher->unarchive($this->actor(), $c, $this->lockVersion), 'Restored as a draft')
                    : $this->runTransition(fn (VersionedModel $c) => $publisher->archive($this->actor(), $c, $this->lockVersion), 'Archived');
            });
    }

    private function trashAction(): Action
    {
        return Action::make('trash')
            ->label('Move to trash')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn () => $this->can('delete'))
            ->requiresConfirmation()
            ->modalDescription('It is taken offline. You can restore it from the trash filter.')
            ->action(function (): void {
                try {
                    app(ContentPublisher::class)->trash($this->actor(), $this->versioned());
                } catch (ValidationException $e) {
                    Notification::make()->title('It was not moved to the trash')->body($e->validator->errors()->first())->danger()->persistent()->send();

                    return;
                }

                Notification::make()->title('Moved to trash')->success()->send();
                $this->redirect($this->getListUrl());
            });
    }

    /**
     * Run a publishing or workflow step and report the outcome.
     */
    private function runTransition(Closure $step, string $success): void
    {
        $this->guarded(function () use ($step, $success): void {
            try {
                $step($this->refreshContent());
            } catch (ValidationException $e) {
                Notification::make()
                    ->title('This cannot be published yet')
                    ->body(implode(' ', array_slice(array_merge(...array_values($e->errors())), 0, 3)))
                    ->danger()
                    ->send();

                throw (new ContentEditor)->formException($e);
            } catch (InvalidWorkflowTransition $e) {
                Notification::make()->title($e->getMessage())->warning()->send();

                throw new Halt;
            }

            Notification::make()->title($success)->success()->send();
        });

        $this->refreshContent();
    }

    /**
     * Save the form as a new draft version, unless it is identical to the
     * current draft (publishing an unchanged draft adds no version).
     */
    private function saveIfChanged(): void
    {
        $editor = new ContentEditor;
        $class = $this->versioned()::class;
        $current = $editor->toInput($class, $editor->toForm($this->versioned()));
        $submitted = $editor->toInput($class, $this->form->getState());

        if ($submitted != $current) {
            $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        }
    }

    private function guarded(Closure $callback): void
    {
        try {
            $callback();
        } catch (ContentConflictException) {
            Notification::make()
                ->title('Someone else changed this while you were editing')
                ->body('Reload the page to see their changes. Copy anything you want to keep first.')
                ->danger()
                ->persistent()
                ->send();

            throw new Halt;
        }
    }

    private function refreshContent(): VersionedModel
    {
        $record = $this->versioned()->fresh(['draftVersion', 'publishedVersion']) ?? $this->versioned();
        $this->record = $record;
        $this->lockVersion = $record->lock_version;

        return $record;
    }

    private function versioned(): VersionedModel
    {
        /** @var VersionedModel */
        return $this->getRecord();
    }

    private function actor(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function can(string $ability): bool
    {
        return Gate::forUser($this->actor())->allows($ability, $this->versioned());
    }
}
