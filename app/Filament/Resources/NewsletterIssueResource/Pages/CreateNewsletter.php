<?php

namespace App\Filament\Resources\NewsletterIssueResource\Pages;

use App\Filament\Resources\NewsletterIssueResource;
use App\Models\User;
use App\Services\Newsletter\Newsletters;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateNewsletter extends CreateRecord
{
    protected static string $resource = NewsletterIssueResource::class;

    protected static ?string $title = 'Write a newsletter';

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return app(Newsletters::class)->save($user, $data);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => ["data.{$key}" => $messages])->all());
        }
    }

    protected function getRedirectUrl(): string
    {
        return NewsletterIssueResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
