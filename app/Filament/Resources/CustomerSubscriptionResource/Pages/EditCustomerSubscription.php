<?php

namespace App\Filament\Resources\CustomerSubscriptionResource\Pages;

use App\Filament\Resources\CustomerSubscriptionResource;
use App\Models\CustomerSubscription;
use App\Models\User;
use App\Services\Billing\SubscriptionEdits;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Edits one subscription. Cancelling or resuming it here reaches Stripe or
 * Paystack too (see SubscriptionEdits).
 */
class EditCustomerSubscription extends EditRecord
{
    protected static string $resource = CustomerSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        assert($record instanceof CustomerSubscription);
        $user = Auth::user();

        try {
            $saved = app(SubscriptionEdits::class)->save($record, $data, $user instanceof User ? $user : null);
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('The payment provider did not accept the change')->body('Nothing was saved. Please try again.')->danger()->send();

            $this->halt();

            return $record;
        }

        if (array_key_exists('user_id', $data) && (int) $data['user_id'] !== (int) $saved->user_id) {
            $saved->update(['user_id' => (int) $data['user_id']]);
        }

        return $saved;
    }
}
