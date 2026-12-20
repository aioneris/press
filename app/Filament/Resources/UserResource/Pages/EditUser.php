<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\AppRole;
use App\Models\User;
use App\Policies\AppRecordPolicy;
use App\Services\Apps\AppRoles;
use App\Services\Apps\MemberData;
use App\Services\Audit\AuditLogger;
use App\Support\Features;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use STS\FilamentImpersonate\Actions\Impersonate;

/**
 * Class EditUser.
 */
class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        if (! $record) {
            return false;
        }

        if (! $record instanceof User) {
            $record = User::find($record);
        }

        return $record ? auth()->user()?->can('update', $record) : false;
    }

    protected function getHeaderActions(): array
    {
        $actions = [
            Actions\DeleteAction::make()
                ->modalDescription(UserResource::PLANS_END)
                ->using(fn (User $record) => UserResource::deleteAccount($record))
                ->icon('heroicon-o-trash')
                ->color('success')
                ->label('')
                ->authorize(
                    fn (User $record) => auth()->user()?->can('delete', $record) &&
                        ! $record->isSuperAdmin()
                )
                ->visible(
                    fn (User $record) => auth()->user()?->can('delete', $record) &&
                        ! $record->isSuperAdmin()
                ),
            Actions\RestoreAction::make()
                ->icon('heroicon-o-arrow-path')
                ->label('')->color('warning')
                ->authorize(
                    fn (User $record) => auth()->user()?->can('restore', $record) && $record->trashed()
                )
                ->visible(
                    fn (User $record) => auth()->user()?->can('restore', $record) && $record->trashed()
                ),
            Actions\ForceDeleteAction::make()
                ->modalDescription('This action cannot be undone. '.UserResource::PLANS_END)
                ->using(fn (User $record) => UserResource::deleteAccount($record, forGood: true))
                ->icon('heroicon-o-trash')
                ->label('')->color('danger')
                ->authorize(
                    fn (User $record) => auth()->user()?->can('forceDelete', $record) &&
                        ! $record->isSuperAdmin()
                )
                ->visible(
                    fn (User $record) => auth()->user()?->can('forceDelete', $record) &&
                        ! $record->isSuperAdmin()
                ),
        ];

        $actions[] = ActionGroup::make([
            Action::make('appRoles')
                ->label('App roles')
                ->icon('heroicon-o-identification')
                ->visible(fn () => Features::apps() && Gate::allows(AppRoles::ABILITY))
                ->modalDescription('What this member can do in the website\'s app. These never open the admin panel.')
                ->fillForm(fn (User $record) => ['roles' => $record->appRoles()->pluck('app_roles.id')->all()])
                ->schema([
                    CheckboxList::make('roles')->hiddenLabel()->options(fn () => AppRole::query()->orderBy('name')->pluck('name', 'id')->all()),
                ])
                ->action(function (User $record, array $data): void {
                    app(AppRoles::class)->assign($this->actor(), $record, $data['roles'] ?? []);
                    Notification::make()->title('App roles saved')->success()->send();
                }),
            Action::make('exportAppData')
                ->label('Export app data')
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => Gate::allows(AppRecordPolicy::EXPORT))
                ->action(function (User $record) {
                    Gate::authorize(AppRecordPolicy::EXPORT);
                    app(AuditLogger::class)->record('member_data.exported', $this->actor(), $record);
                    $data = app(MemberData::class)->export($record);

                    return response()->streamDownload(fn () => print (json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), "app-data-{$record->getKey()}.json", ['Content-Type' => 'application/json']);
                }),
            Action::make('deleteAppData')
                ->label('Delete app data')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn () => Gate::allows(AppRecordPolicy::EXPORT) && Gate::allows('delete_record') && Gate::allows('delete_entry'))
                ->requiresConfirmation()
                ->modalDescription('Deletes every record and entry this member made, with their files and history, and takes away their app roles. The account stays. This cannot be undone.')
                ->action(function (User $record): void {
                    app(AuditLogger::class)->record('member_data.deleted', $this->actor(), $record);
                    app(MemberData::class)->erase($record, all: true);
                    Notification::make()->title('App data deleted')->success()->send();
                }),
        ])->label('App')->icon('heroicon-o-inbox-stack')->button()->color('gray');

        $actions[] = Impersonate::make()
            ->record($this->record)
            ->authorize(
                fn () => UserResource::canImpersonateRecord($this->record)
            )
            ->visible(
                fn () => UserResource::canImpersonateRecord($this->record)
            );

        return $actions;
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
