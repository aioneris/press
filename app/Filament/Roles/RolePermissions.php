<?php

namespace App\Filament\Roles;

use App\Helpers\RoleHelper;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use BezhanSalleh\FilamentShield\Support\Utils;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * The role form: the permissions the app really checks, grouped by area,
 * with one switch to give a role all of them.
 *
 * Shield's own tabs listed a permission for every model, page and widget,
 * none of which a policy reads; this lists only names the policies check.
 * CMS permissions take their labels from config('filament-shield.custom_permissions').
 */
class RolePermissions
{
    /** Roles whose names are fixed: the super admin role and the members' role. */
    public const FIXED = ['admin', 'user'];

    /**
     * @return array<string, array{label: string, help: string, icon: string, color: string, permissions: array<string, string|null>}>
     */
    public static function groups(): array
    {
        $groups = [
            'pages' => [
                'label' => 'Pages',
                'help' => 'Write, review and publish pages.',
                'icon' => 'heroicon-o-document-text',
                'color' => 'info',
                'permissions' => self::cms(['view_any_page', 'create_page', 'update_page', 'delete_page', 'restore_page', 'review_page', 'publish_page']),
            ],
            'posts' => [
                'label' => 'Posts',
                'help' => 'Write, review and publish blog posts.',
                'icon' => 'heroicon-o-newspaper',
                'color' => 'primary',
                'permissions' => self::cms(['view_any_post', 'create_post', 'update_post', 'update_any_post', 'delete_post', 'restore_post', 'review_post', 'publish_post']),
            ],
            'collections' => [
                'label' => 'Collections',
                'help' => 'Structured content, such as properties or jobs.',
                'icon' => 'heroicon-o-rectangle-stack',
                'color' => 'info',
                'permissions' => self::cms(['view_any_entry', 'create_entry', 'update_entry', 'delete_entry', 'restore_entry', 'review_entry', 'publish_entry', 'manage_collections']),
            ],
            'apps' => [
                'label' => 'App data',
                'help' => 'What members send in, such as applications or bookings. It can hold personal details.',
                'icon' => 'heroicon-o-inbox-stack',
                'color' => 'danger',
                'permissions' => self::cms(['view_any_record', 'create_record', 'update_record', 'delete_record', 'export_records', 'manage_app_roles', 'manage_automations']),
            ],
            'media' => [
                'label' => 'Media',
                'help' => 'Upload and manage images and files.',
                'icon' => 'heroicon-o-photo',
                'color' => 'success',
                'permissions' => self::cms(['view_any_media', 'create_media', 'update_media', 'delete_media']),
            ],
            'website' => [
                'label' => 'Website',
                'help' => 'Design, sections, forms, newsletters, redirects, categories and comments.',
                'icon' => 'heroicon-o-globe-alt',
                'color' => 'warning',
                'permissions' => self::cms(['manage_design', 'manage_sections', 'manage_forms', 'send_newsletters', 'manage_redirects', 'manage_taxonomy', 'moderate_comments']),
            ],
            'users' => [
                'label' => 'Users',
                'help' => 'See and manage the accounts of people who use the site.',
                'icon' => 'heroicon-o-users',
                'color' => 'gray',
                'permissions' => [
                    'view_any_user' => 'See the user list',
                    'view_user' => 'Open a user',
                    'create_user' => 'Add users',
                    'update_user' => 'Edit users',
                    'delete_user' => 'Delete a user',
                    'delete_any_user' => 'Delete users in bulk',
                    'restore_user' => 'Restore a user',
                    'restore_any_user' => 'Restore users in bulk',
                    'force_delete_user' => 'Delete a user for good',
                    'force_delete_any_user' => 'Delete users for good in bulk',
                    'view_admin_role' => 'See admin accounts',
                    'view_staff_role' => 'See staff accounts',
                    'view_user_role' => 'See member accounts',
                    'view_no_role_role' => 'See accounts without a role',
                ],
            ],
            'access' => [
                'label' => 'Roles and access',
                'help' => 'Only an admin, or a role that can give core roles, can change these.',
                'icon' => 'heroicon-o-shield-check',
                'color' => 'danger',
                'permissions' => [
                    'view_any_role' => 'See roles',
                    'create_role' => 'Create roles',
                    'update_staff_role' => 'Edit staff roles',
                    'update_role' => 'Edit the members’ role',
                    'update_admin_role' => 'Edit the admin role',
                    'delete_role' => 'Delete roles',
                    'assign_core_role' => 'Give the admin and members’ roles',
                    'impersonate_role' => 'Sign in as another user',
                    'modify_settings_role' => 'Change site settings',
                    'view_audit_log' => self::label('view_audit_log'),
                ],
            ],
        ];

        // A CMS permission added to the config later still shows up.
        $listed = collect($groups)->flatMap(fn (array $group) => array_keys($group['permissions']))->all();
        $other = array_diff_key((array) config('filament-shield.custom_permissions', []), array_flip($listed));

        if ($other !== []) {
            $groups['other'] = [
                'label' => 'Other',
                'help' => 'More permissions the site checks.',
                'icon' => 'heroicon-o-ellipsis-horizontal-circle',
                'color' => 'gray',
                'permissions' => array_map(fn ($label) => (string) $label, $other),
            ];
        }

        return $groups;
    }

    /**
     * Every permission the form lists.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return collect(self::groups())->flatMap(fn (array $group) => array_keys($group['permissions']))->values()->all();
    }

    /**
     * The form's name, guard and permission groups.
     *
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        $groups = self::groups();

        return [
            Section::make('Role')
                ->description('A name for the role. Pick what people with it can do below.')
                ->icon('heroicon-o-identification')
                ->iconColor('primary')
                ->compact()
                ->columns(['default' => 1, 'sm' => 6])
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->placeholder('e.g. editor')
                        ->helperText('Lower case. The admin and members’ roles keep their names.')
                        ->required()
                        ->maxLength(255)
                        // Checked as it will be saved: "Admin " is the admin role.
                        ->rule(fn (?Model $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $name = RoleHelper::normalizeName(is_string($value) ? $value : '');

                            if (RoleHelper::isReservedName($name)) {
                                $fail('This name is taken by a built-in role. Choose another.');
                            } elseif ($name === '' || Role::query()->whereRaw('lower(name) = ?', [$name])->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))->exists()) {
                                $fail('Choose a name no other role has.');
                            }
                        })
                        ->dehydrateStateUsing(fn ($state) => RoleHelper::normalizeName((string) $state))
                        ->disabled(fn (?Model $record) => self::isFixed($record))
                        ->columnSpan(['sm' => 3]),
                    TextInput::make('guard_name')
                        ->label('Signs in through')
                        ->default(Utils::getFilamentAuthGuard())
                        ->helperText('Set by the system.')
                        ->disabled()
                        ->dehydrated()
                        ->dehydrateStateUsing(fn ($state) => strtolower((string) ($state ?: Utils::getFilamentAuthGuard())))
                        ->columnSpan(['sm' => 1]),
                    Toggle::make('select_all')
                        ->label('Select all')
                        ->helperText('Give this role every permission below.')
                        ->onIcon('heroicon-s-shield-check')
                        ->offIcon('heroicon-s-shield-exclamation')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(function (Set $set, bool $state) use ($groups): void {
                            foreach ($groups as $key => $group) {
                                $set("permissions.{$key}", $state ? array_keys($group['permissions']) : []);
                            }
                        })
                        ->inline(false)
                        ->columnSpan(['sm' => 2]),
                ]),

            Callout::make('Admins can do everything')
                ->description('The admin role passes every check, so its permissions below are not used.')
                ->info()
                ->visible(fn (?Model $record) => strtolower((string) $record?->getAttribute('name')) === strtolower(User::superAdminRoleName())),

            Grid::make(['default' => 1, 'lg' => 2])
                ->schema(collect($groups)->map(fn (array $group, string $key) => Section::make($group['label'])
                    ->description($group['help'])
                    ->icon($group['icon'])
                    ->iconColor($group['color'])
                    ->compact()
                    ->collapsible()
                    ->schema([
                        CheckboxList::make("permissions.{$key}")
                            ->hiddenLabel()
                            ->options($group['permissions'])
                            ->columns(['default' => 1, 'sm' => 2])
                            ->gridDirection('row')
                            ->bulkToggleable()
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set) => $set('select_all', self::allSelected($get('permissions')))),
                    ]))->values()->all()),
        ];
    }

    /**
     * Form state for a role: its permissions sorted into the groups.
     *
     * @return array{permissions: array<string, list<string>>, select_all: bool}
     */
    public static function fill(Role $role): array
    {
        $has = $role->permissions->pluck('name')->all();
        $permissions = [];

        foreach (self::groups() as $key => $group) {
            $permissions[$key] = array_values(array_intersect(array_keys($group['permissions']), $has));
        }

        return ['permissions' => $permissions, 'select_all' => self::allSelected($permissions)];
    }

    /**
     * The permission names picked in the form, limited to ones it lists.
     */
    public static function picked(array $data): Collection
    {
        return collect($data['permissions'] ?? [])
            ->flatten()
            ->filter(fn ($name) => is_string($name))
            ->intersect(self::names())
            ->unique()
            ->values();
    }

    /**
     * Save the picked permissions on a role. Permissions the form does not
     * list (added by hand or by a plugin) stay as they are.
     *
     * Only people who may manage role permissions can change the "_role" ones.
     */
    public static function save(Role $role, Collection $picked, ?Collection $before = null): void
    {
        $before ??= collect();
        $roleOnly = fn (Collection $names) => $names->filter(fn ($name) => str_ends_with((string) $name, '_role'))->values();

        RoleHelper::assertCanSubmitRolePermissions($roleOnly($picked), $roleOnly($before->intersect(self::names())));
        RoleHelper::assertCanGive($picked->diff($before));

        $kept = $before->diff(self::names());
        $guard = $role->guard_name ?: Utils::getFilamentAuthGuard();

        $models = $picked->merge($kept)->unique()->map(fn (string $name) => Utils::getPermissionModel()::firstOrCreate([
            'name' => $name,
            'guard_name' => $guard,
        ]));

        $role->syncPermissions($models);

        $listed = $before->intersect(self::names());
        app(AuditLogger::class)->record($role->wasRecentlyCreated ? 'role.created' : 'role.updated', auth()->user(), null, [
            'role' => $role->name,
            'added' => $picked->diff($listed)->values()->all(),
            'removed' => $listed->diff($picked)->values()->all(),
        ]);
    }

    public static function isFixed(?Model $record): bool
    {
        return in_array(strtolower((string) $record?->getAttribute('name')), [...self::FIXED, strtolower(User::superAdminRoleName())], true);
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private static function allSelected(?array $state): bool
    {
        foreach (self::groups() as $key => $group) {
            if (array_diff(array_keys($group['permissions']), (array) ($state[$key] ?? [])) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private static function cms(array $names): array
    {
        return collect($names)->mapWithKeys(fn (string $name) => [$name => self::label($name)])->all();
    }

    private static function label(string $name): string
    {
        return (string) (config("filament-shield.custom_permissions.{$name}") ?? str($name)->replace('_', ' ')->ucfirst());
    }
}
