<?php

namespace App\Filament\Resources\NewsletterIssueResource\Pages;

use App\Filament\Resources\NewsletterIssueResource;
use App\Models\NewsletterIssue;
use App\Models\User;
use App\Services\Newsletter\Newsletters;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class EditNewsletter extends EditRecord
{
    protected static string $resource = NewsletterIssueResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->issue()->subject;
    }

    public function getSubheading(): ?string
    {
        $issue = $this->issue();

        return match ($issue->status) {
            NewsletterIssue::SCHEDULED => 'Goes out '.$issue->scheduled_at?->timezone(config('app.timezone'))->isoFormat('LLL').'. You can still change it until then.',
            NewsletterIssue::SENDING => 'On its way: '.number_format($issue->sent).' of '.number_format($issue->recipients).' sent so far.',
            NewsletterIssue::SENT => 'Sent to '.number_format($issue->sent).' of '.number_format($issue->recipients).' subscribers'.($issue->failed > 0 ? ', '.number_format($issue->failed).' failed' : '').'.',
            NewsletterIssue::FAILED => (string) ($issue->error ?? 'It could not be sent.'),
            default => 'A draft. Send yourself a test before it goes to everyone.',
        };
    }

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(fn () => ! $this->issue()->editable());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->attempt(fn () => app(Newsletters::class)->save($this->actor(), $data, $this->issue()), forForm: true) ?? $record;
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->visible(fn () => $this->issue()->editable());
    }

    protected function getHeaderActions(): array
    {
        $newsletters = app(Newsletters::class);

        return [
            Action::make('test')->label('Send a test')->icon('heroicon-o-beaker')->color('gray')
                ->schema([TextInput::make('email')->label('Send it to')->email()->required()->default(fn () => $this->actor()->email)])
                ->action(function (array $data) use ($newsletters): void {
                    if ($this->attempt(function () use ($newsletters, $data): bool {
                        $newsletters->sendTest($this->actor(), $this->issue(), (string) $data['email']);

                        return true;
                    }) !== null) {
                        Notification::make()->title('Test sent')->body('Look in the inbox of '.$data['email'].'.')->success()->send();
                    }
                }),
            Action::make('send')->label('Send now')->icon('heroicon-o-paper-airplane')
                ->visible(fn () => $this->issue()->editable())
                ->requiresConfirmation()
                ->modalHeading('Send this newsletter now?')
                ->modalDescription(fn () => 'It goes to '.number_format($newsletters->count($this->issue()->audience)).' subscribers, with your saved changes. It cannot be taken back.')
                ->modalSubmitActionLabel('Send')
                ->action(function () use ($newsletters): void {
                    if ($this->attempt(fn () => $newsletters->send($this->actor(), $this->issue())) !== null) {
                        Notification::make()->title('On its way')->body('It is sent in the background. This page shows how far it got.')->success()->send();
                        $this->refreshFormData([]);
                    }
                }),
            Action::make('schedule')->label('Schedule')->icon('heroicon-o-clock')->color('gray')
                ->visible(fn () => $this->issue()->editable())
                ->schema([DateTimePicker::make('scheduled_at')->label('Send it on')->required()->seconds(false)->minDate(now())->default(fn () => $this->issue()->scheduled_at)])
                ->action(function (array $data) use ($newsletters): void {
                    if ($this->attempt(fn () => $newsletters->schedule($this->actor(), $this->issue(), CarbonImmutable::parse($data['scheduled_at'], config('app.timezone')))) !== null) {
                        Notification::make()->title('Scheduled')->success()->send();
                    }
                }),
            Action::make('unschedule')->label('Do not send')->color('gray')
                ->visible(fn () => $this->issue()->status === NewsletterIssue::SCHEDULED)
                ->action(function () use ($newsletters): void {
                    $newsletters->unschedule($this->actor(), $this->issue());
                    Notification::make()->title('It is a draft again')->success()->send();
                }),
            Action::make('delete')->icon('heroicon-o-trash')->color('danger')
                ->visible(fn () => $this->issue()->status !== NewsletterIssue::SENDING)
                ->requiresConfirmation()
                ->modalDescription('It is deleted with the record of who it went to.')
                ->action(function () use ($newsletters): void {
                    if ($this->attempt(function () use ($newsletters): bool {
                        $newsletters->delete($this->actor(), $this->issue());

                        return true;
                    }) !== null) {
                        Notification::make()->title('Deleted')->success()->send();
                        $this->redirect(NewsletterIssueResource::getUrl());
                    }
                }),
        ];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|null Null when it was refused, and said why.
     */
    private function attempt(Closure $work, bool $forForm = false): mixed
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            if ($forForm) {
                throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => ["data.{$key}" => $messages])->all());
            }

            Notification::make()->title('It did not work')->body($e->validator->errors()->first())->danger()->persistent()->send();

            return null;
        }
    }

    private function issue(): NewsletterIssue
    {
        $record = $this->getRecord();
        abort_unless($record instanceof NewsletterIssue, 404);

        return $record->refresh();
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
