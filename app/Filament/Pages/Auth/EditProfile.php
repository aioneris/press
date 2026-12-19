<?php

namespace App\Filament\Pages\Auth;

use Closure;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;

/**
 * Admin profile page. Adds one rule to Filament's default form: a new
 * password must differ from the current one, so an account flagged for a
 * starter password cannot clear the flag by re-entering it.
 */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema
            ->inlineLabel(false)
            ->components([
                Section::make('Your details')
                    ->description('Your name, and the email address you sign in with.')
                    ->icon('heroicon-o-user')
                    ->columns(2)
                    ->schema([
                        $this->getNameFormComponent(),
                        $this->getEmailFormComponent(),
                    ]),
                Section::make('Password')
                    ->description('Leave it empty to keep the one you have.')
                    ->icon('heroicon-o-key')
                    ->columns(2)
                    ->schema([
                        $this->getPasswordFormComponent(),
                        $this->getPasswordConfirmationFormComponent(),
                    ]),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $component */
        $component = parent::getPasswordFormComponent();

        return $component->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && Hash::check($value, (string) $this->getUser()->getAuthPassword())) {
                $fail(__('message.password_must_differ'));
            }
        });
    }
}
