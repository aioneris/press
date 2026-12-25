<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Resources\AutomationResource\AutomationForm;
use App\Filament\Resources\AutomationResource\Pages;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Automations\Automations;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the website's app does by itself. Saved and switched through
 * App\Services\Automations\Automations.
 */
class AutomationResource extends Resource
{
    protected static ?string $model = Automation::class;

    protected static ?string $slug = 'automations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bolt';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::APPS;

    protected static ?int $navigationSort = 900;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return Features::apps() && parent::canAccess();
    }

    /**
     * Runs that need somebody to look at them.
     */
    public static function getNavigationBadge(): ?string
    {
        $failed = static::canAccess() ? AutomationRun::query()->where('status', AutomationRun::FAILED)->where('finished_at', '>', now()->subWeek())->count() : 0;

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Failed in the last week';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->schema(AutomationForm::schema());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['collection.schema', 'version'])->withMax('runs', 'created_at')
                ->withCount(['runs as failed_count' => fn ($runs) => $runs->where('status', AutomationRun::FAILED)]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->weight('semibold')->wrap()
                    ->description(fn (Automation $record) => AutomationForm::summary($record)),
                TextColumn::make('state')->label('Status')->badge()
                    ->state(fn (Automation $record) => match (true) {
                        self::problems($record) !== [] => 'Needs attention',
                        $record->isEnabled() => 'On',
                        default => 'Off',
                    })
                    ->color(fn (string $state) => ['On' => 'success', 'Needs attention' => 'danger'][$state] ?? 'gray')
                    ->tooltip(fn (Automation $record) => self::problems($record)[0] ?? null),
                TextColumn::make('runs_max_created_at')->label('Last run')->since()->placeholder('Never'),
                TextColumn::make('failed_count')->label('Failed')->badge()->color(fn (int $state) => $state > 0 ? 'danger' : 'gray'),
            ])
            ->recordActions([
                Action::make('history')->icon('heroicon-o-clock')->color('gray')->url(fn (Automation $record) => static::getUrl('runs', ['record' => $record])),
                EditAction::make(),
            ])
            ->emptyStateIcon('heroicon-o-bolt')
            ->emptyStateHeading('Nothing happens by itself yet')
            ->emptyStateDescription('An automation does something when a record is made, its status changes or a date comes near: send an email, leave a message or change the status.');
    }

    /**
     * @return list<string>
     */
    private static function problems(Automation $automation): array
    {
        /** @var \WeakMap<Automation, list<string>>|null $found */
        static $found = null;
        $found ??= new \WeakMap;

        return $found[$automation] ??= app(Automations::class)->problems($automation);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAutomations::route('/'),
            'create' => Pages\CreateAutomation::route('/create'),
            'edit' => Pages\EditAutomation::route('/{record}/edit'),
            'runs' => Pages\AutomationHistory::route('/{record}/history'),
        ];
    }
}
