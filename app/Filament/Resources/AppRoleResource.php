<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Resources\AppRoleResource\Pages;
use App\Models\AppRole;
use App\Support\Features;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

/**
 * Roles members hold in the website's app, such as employer or candidate.
 * Staff roles and permissions are RoleResource.
 */
class AppRoleResource extends Resource
{
    protected static ?string $model = AppRole::class;

    protected static ?string $modelLabel = 'app role';

    protected static ?string $slug = 'app-roles';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::APPS;

    protected static ?int $navigationSort = 1000;

    public static function canAccess(): bool
    {
        return Features::apps() && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->schema([
            TextInput::make('name')->required()->maxLength(80)->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->withoutTrashed())->placeholder('Employer'),
            TextInput::make('description')->maxLength(255)->placeholder('Post jobs and read the applications for them.')->helperText('Shown to members.'),
            Toggle::make('joinable')->label('Members can take it themselves')
                ->helperText('In their account. Off: only staff give it, on the Users page. Anyone who can open an account gets what this role may see.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('users'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->weight('medium')->description(fn (AppRole $record) => $record->description),
                TextColumn::make('users_count')->label('Members')->sortable(),
                IconColumn::make('joinable')->label('Self-service')->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('Members lose the role. Pages, blocks and rules that name it are closed to them until you change them.'),
            ])
            ->emptyStateIcon('heroicon-o-identification')
            ->emptyStateHeading('No app roles yet')
            ->emptyStateDescription('Roles tell members apart, such as employers and candidates. You only need them when people should see or do different things.');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageAppRoles::route('/')];
    }
}
