<?php

namespace App\Filament\Resources;

use App\Filament\Clusters\UsersAndRoles;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers\RolesRelationManager;
use App\Models\User;
use App\Services\Billing\PlanNotEnded;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use BezhanSalleh\FilamentShield\Traits\HasShieldFormComponents;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Facades\Impersonation;

/**
 * Filament resource for managing users.
 */
class UserResource extends Resource implements HasShieldPermissions
{
    use HasShieldFormComponents;

    /** Said before an account is deleted. */
    public const PLANS_END = 'Any paid plan ends straight away, and restoring the account does not bring it back.';

    protected static function superAdminRoleName(): string
    {
        return User::superAdminRoleName();
    }

    public static function getPermissionPrefixes(): array
    {
        return [
            'view',
            'view_any',
            'create',
            'update',
            'delete',
            'delete_any',
            'restore',
            'restore_any',
            'force_delete',
            'force_delete_any',
        ];
    }

    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    protected static ?string $cluster = UsersAndRoles::class;

    protected static ?string $slug = 'accounts';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', User::class);
    }

    public static function canImpersonateRecord(User $record): bool
    {
        $user = auth()->user();

        return (bool) (
            $user?->can('impersonate', User::class) &&
            $record->isStandardUser() &&
            (! ($record->email && ! $record->hasVerifiedEmail()))
        );
    }

    public static function canShowDisabledImpersonateRecord(User $record): bool
    {
        $user = auth()->user();

        return (bool) (
            $user?->can('impersonate', User::class) &&
            $record->isStandardUser() &&
            ($record->email && ! $record->hasVerifiedEmail())
        );
    }

    protected static function canDeleteRecord(User $record): bool
    {
        return (bool) (auth()->user()?->can('delete', $record) && ! $record->isSuperAdmin());
    }

    protected static function canForceDeleteRecord(User $record): bool
    {
        return (bool) (auth()->user()?->can('forceDelete', $record) && ! $record->isSuperAdmin());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                TextInput::make('name')
                    ->label(__('message.name'))
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn ($state) => strtolower($state)),

                TextInput::make('email')
                    ->label(__('message.email'))
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn ($state) => strtolower($state)),

                TextInput::make('phone')
                    ->label(__('message.phone'))
                    ->tel()
                    ->helperText(__('message.phone_login_helper'))
                    ->nullable()
                    ->maxLength(20)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? preg_replace('/\s+/', '', $state) : null),

                Section::make()
                    ->schema([
                        Grid::make()
                            ->schema([
                                TextInput::make('password')
                                    ->label(__('message.password'))
                                    ->password()
                                    ->required(fn ($record) => ! $record || ! $record->exists)
                                    ->confirmed() // ensures it matches confirm_password
                                    ->dehydrateStateUsing(fn ($state) => bcrypt($state))
                                    ->dehydrated(fn ($state) => filled($state)) // don't overwrite the password when left blank on edit
                                    ->maxLength(255),

                                TextInput::make('password_confirmation')
                                    ->label(__('message.confirm_password'))
                                    ->password()
                                    ->required(fn ($record) => ! $record || ! $record->exists)
                                    ->dehydrated(false), // don't save this field to the database
                            ]),
                    ]),

            ]);
    }

    /**
     * People waiting for approval, so the list does not go unnoticed.
     */
    public static function getNavigationBadge(): ?string
    {
        $waiting = User::query()->whereNotNull('waitlisted_at')->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'On the waiting list';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('message.name'))
                    ->weight('font-medium')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('email')
                    ->label(__('message.email'))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('phone')
                    ->label(__('message.phone'))
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('waitlisted_at')
                    ->label('Status')
                    ->badge()
                    ->state(fn (User $record): ?string => $record->isWaitlisted() ? 'Waiting list' : null)
                    ->color('warning')
                    ->placeholder('Active'),
                TextColumn::make('created_at')
                    ->label(__('message.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('updated_at')
                    ->label(__('message.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TrashedFilter::make(),
                Tables\Filters\Filter::make('waiting_list')
                    ->label('Waiting list')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereNotNull('waitlisted_at')),
                SelectFilter::make('role')
                    ->label(__('message.roles'))
                    ->placeholder('All Roles')
                    ->options(function () {
                        $allRoles = Role::pluck('name', 'name')->toArray();
                        $rolesWithNoRole = ['__no_role__' => 'No Role'];

                        $user = auth()->user();
                        $visibleRoles = collect();

                        if ($user->can('viewAdminRole', User::class)) {
                            $superAdminRole = static::superAdminRoleName();

                            if (isset($allRoles[$superAdminRole])) {
                                $visibleRoles->put($superAdminRole, $allRoles[$superAdminRole]);
                            }
                        }

                        if ($user->can('viewStaffRole', User::class)) {
                            $staffRoles = collect($allRoles)
                                ->reject(fn ($name, $key) => in_array(strtolower($key), [strtolower(static::superAdminRoleName()), 'user']));
                            $visibleRoles = $visibleRoles->merge($staffRoles);
                        }

                        if ($user->can('viewNoRole', User::class)) {
                            if ($visibleRoles->isEmpty()) {

                                return $rolesWithNoRole;
                            }

                            $visibleRoles = collect($rolesWithNoRole)->merge($visibleRoles);
                        }

                        if ($user->can('viewUserRole', User::class)) {
                            if (isset($allRoles['user'])) {
                                $visibleRoles->put('user', $allRoles['user']);
                            }
                        }

                        return $visibleRoles->isEmpty()
                            ? []
                            : $visibleRoles->toArray();
                    })
                    ->default(null)  // “All Roles” (no filtering) by default
                    ->query(function (Builder $query, array $data) {
                        if (empty($data['value'])) {
                            return $query; // “All Roles” chosen
                        }

                        if ($data['value'] === '__no_role__') {
                            // Filter users who have NO roles
                            return $query->whereDoesntHave('roles');
                        }

                        return $query->whereHas('roles', fn ($q) => $q->where('name', $data['value']));
                    }),

            ])->filtersFormColumns(2)
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('They can sign in straight away and get an email saying so.')
                    ->visible(fn (User $record) => $record->isWaitlisted() && auth()->user()?->can('update', $record))
                    ->authorize(fn (User $record) => auth()->user()?->can('update', $record))
                    ->action(function (User $record): void {
                        $record->approve();
                        Notification::make()->title('Account approved')->success()->send();
                    }),

                Action::make('impersonate')
                    ->label('')
                    ->size(14)
                    ->icon('heroicon-o-user')
                    ->color('danger')
                    ->tooltip('User Impersonation: you cant return to admin panel')
                    ->action(function ($record) {
                        abort_unless(static::canImpersonateRecord($record), 403);

                        abort_unless(Impersonation::enter(auth()->user(), $record), 403);
                        session()->put('impersonator_id', auth()->id());

                        return redirect('/'); // or your intended redirect path after impersonation
                    })
                    ->authorize(fn (User $record) => static::canImpersonateRecord($record))
                    ->visible(fn (User $record) => static::canImpersonateRecord($record)),

                // Disabled impersonate icon shown when verification is missing
                Action::make('impersonate-disabled')
                    ->label('')
                    ->size(14)
                    ->icon('heroicon-o-user-minus')
                    ->tooltip('Impersonation disabled: user not verified')
                    ->color('gray')
                    ->visible(fn (User $record) => static::canShowDisabledImpersonateRecord($record)),
                ViewAction::make()->icon('heroicon-o-eye')
                    ->color('primary')
                    ->label('')->visible(fn ($record) => auth()->user()?->can('view', $record)),
                EditAction::make()->icon('heroicon-o-pencil')
                    ->label('')
                    ->visible(fn ($record) => auth()->user()?->can('update', $record)),
                DeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->color('warning')
                    ->label('')
                    ->authorize(fn (User $record) => static::canDeleteRecord($record))
                    ->visible(fn (User $record) => static::canDeleteRecord($record))
                    ->modalHeading('Trash User')
                    ->modalDescription('Are you sure you want to temporarily delete this user? '.static::PLANS_END)
                    ->using(fn (User $record) => static::deleteAccount($record))
                    ->modalSubmitActionLabel('Yes, trash user'),

                RestoreAction::make()->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->label('')
                    ->authorize(fn (User $record) => auth()->user()?->can('restore', $record))
                    ->visible(fn (User $record) => $record->trashed() && auth()->user()?->can('restore', $record)),

                ForceDeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->label('')
                    ->authorize(fn (User $record) => static::canForceDeleteRecord($record))
                    ->modalHeading('Permanently Delete User')
                    ->modalDescription('This action cannot be undone. Are you sure you want to permanently delete this user? '.static::PLANS_END)
                    ->using(fn (User $record) => static::deleteAccount($record, forGood: true))
                    ->modalSubmitActionLabel('Yes, delete permanently')
                    ->visible(fn (User $record) => static::canForceDeleteRecord($record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('approve')
                        ->label('Approve')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalDescription('Everyone selected on the waiting list can sign in straight away and gets an email.')
                        ->deselectRecordsAfterCompletion()
                        ->action(function ($records): void {
                            $approved = $records
                                ->filter(fn (User $user) => $user->isWaitlisted() && auth()->user()?->can('update', $user))
                                ->each(fn (User $user) => $user->approve())
                                ->count();

                            Notification::make()->title(trans_choice(':count account approved|:count accounts approved', $approved))->success()->send();
                        }),
                    DeleteBulkAction::make()
                        ->modalDescription('Are you sure you would like to do this? '.static::PLANS_END)
                        ->color('success')
                        ->icon('heroicon-o-trash')
                        ->authorize(fn () => auth()->user()?->can('deleteAny', User::class))
                        ->visible(fn () => auth()->user()?->can('deleteAny', User::class))
                        ->action(function ($records) {
                            abort_unless(auth()->user()?->can('deleteAny', User::class), 403);

                            if ($records->contains(fn ($user) => $user->isSuperAdmin())) {
                                Notification::make()
                                    ->title('Error')
                                    ->body('Cannot delete users with the super admin role.')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            self::onlyAllowed($records, static::canDeleteRecord(...))->each(function (User $record): void {
                                static::deleteAccount($record);
                            });
                        }),

                    ForceDeleteBulkAction::make()
                        ->modalDescription('This action cannot be undone. Are you sure you would like to do this? '.static::PLANS_END)
                        ->authorize(fn () => auth()->user()?->can('forceDeleteAny', User::class))
                        ->visible(fn () => auth()->user()?->can('forceDeleteAny', User::class))
                        ->action(function ($records) {
                            abort_unless(auth()->user()?->can('forceDeleteAny', User::class), 403);

                            if ($records->contains(fn ($user) => $user->isSuperAdmin())) {
                                Notification::make()
                                    ->title('Error')
                                    ->body('Cannot delete users with the super admin role.')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            self::onlyAllowed($records, static::canForceDeleteRecord(...))->each(function (User $record): void {
                                static::deleteAccount($record, forGood: true);
                            });
                        }),
                    RestoreBulkAction::make()
                        ->authorize(fn () => auth()->user()?->can('restoreAny', User::class))
                        ->authorizeIndividualRecords(fn (User $record) => (bool) auth()->user()?->can('restore', $record))
                        ->visible(fn ($records) => auth()->user()?->can('restoreAny', User::class)),
                ]),

            ]);
    }

    /**
     * Delete an account, or say why it has to stay for now.
     */
    public static function deleteAccount(User $record, bool $forGood = false): bool
    {
        try {
            return (bool) ($forGood ? $record->forceDelete() : $record->delete());
        } catch (PlanNotEnded) {
            Notification::make()
                ->title("{$record->name} was not deleted")
                ->body('Their paid plan could not be ended with the payment provider. Try again in a few minutes, or check the payment keys.')
                ->danger()
                ->persistent()
                ->send();

            return false;
        }
    }

    /**
     * The selected accounts this person may act on one by one. Says so when
     * some are left out.
     *
     * @param  Collection<int, User>  $records
     * @return Collection<int, User>
     */
    private static function onlyAllowed(Collection $records, Closure $allowed): Collection
    {
        $permitted = $records->filter(fn (User $record) => $allowed($record));
        $skipped = $records->count() - $permitted->count();

        if ($skipped > 0) {
            Notification::make()->title(trans_choice(':count account was left alone|:count accounts were left alone', $skipped))->body('You cannot delete staff accounts.')->warning()->send();
        }

        return $permitted;
    }

    public static function getRelations(): array
    {
        return [
            RolesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
        $user = auth()->user();

        if ($user->can('viewAdminRole', User::class)) {
            return $query;
        }

        if ($user->can('viewStaffRole', User::class)) {
            $query->whereDoesntHave('roles', fn ($q) => $q->where('name', static::superAdminRoleName()));

            if (! $user->can('viewNoRole', User::class)) {
                $query->whereHas('roles');
            }

            return $query;
        }

        // If the user has neither permission, only show users with "user" role
        return $query->whereHas('roles', fn ($q) => $q->where('name', 'user'));
    }
}
