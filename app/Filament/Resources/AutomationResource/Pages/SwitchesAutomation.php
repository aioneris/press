<?php

namespace App\Filament\Resources\AutomationResource\Pages;

use App\Models\Automation;
use App\Models\User;
use App\Services\Automations\Automations;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The button that switches an automation on and off.
 */
trait SwitchesAutomation
{
    protected function automation(): Automation
    {
        $record = $this->getRecord();
        abort_unless($record instanceof Automation, 404);

        return $record;
    }

    protected function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function switchAction(): Action
    {
        $waiting = fn (): int => app(Automations::class)->waiting($this->automation());

        return Action::make('switch')
            ->label(fn () => $this->automation()->isEnabled() ? 'Switch off' : 'Switch on')
            ->icon(fn () => $this->automation()->isEnabled() ? 'heroicon-o-pause' : 'heroicon-o-play')
            ->color(fn () => $this->automation()->isEnabled() ? 'gray' : 'success')
            ->requiresConfirmation()
            ->modalDescription(fn () => $this->automation()->isEnabled()
                ? 'Nothing new starts. What is not finished waits until you switch it on again.'
                : 'It runs for everything that happens from now on. Save your changes first.')
            ->schema(fn () => $this->automation()->isEnabled() || $waiting() === 0 ? [] : [
                Radio::make('held')
                    ->label($waiting().' that started before it was switched off')
                    ->options(['finish' => 'Finish them now', 'forget' => 'Leave them out'])
                    ->default('finish')
                    ->required(),
            ])
            ->action(function (array $data): void {
                $automation = $this->automation();

                try {
                    $automation->isEnabled()
                        ? app(Automations::class)->switchOff($this->actor(), $automation)
                        : app(Automations::class)->switchOn($this->actor(), $automation, ($data['held'] ?? null) === 'forget');
                } catch (ValidationException $e) {
                    Notification::make()->title('It was not switched on')->body($e->validator->errors()->first())->danger()->persistent()->send();

                    return;
                }

                Notification::make()->title($automation->isEnabled() ? 'It is on' : 'It is off')->success()->send();
            });
    }
}
