<?php

namespace App\Filament\Resources;

use App\Filament\Clusters\Subscriptions;
use App\Filament\Resources\SubscriptionPlanResource\Pages;
use App\Models\Page;
use App\Models\Post;
use App\Models\SubscriptionPlan;
use App\Models\VersionedModel;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Class SubscriptionPlanResource.
 */
class SubscriptionPlanResource extends Resource
{
    protected static ?string $model = SubscriptionPlan::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $cluster = Subscriptions::class;

    protected static ?string $navigationLabel = 'Plans';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', SubscriptionPlan::class) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Tabs::make('PlanTabs')
                    ->columnSpanFull()
                    ->tabs([
                        Tabs\Tab::make('Overview')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Grid::make([
                                    'default' => 1,
                                    'xl' => 3,
                                ])
                                    ->schema([
                                        Section::make('Plan Details')
                                            ->description('Core identity and presentation for this plan.')
                                            ->schema([
                                                TextInput::make('name')
                                                    ->required()
                                                    ->maxLength(255),
                                                TextInput::make('slug')
                                                    ->required()
                                                    ->unique(ignoreRecord: true)
                                                    ->maxLength(255),
                                                Textarea::make('description')
                                                    ->rows(4)
                                                    ->columnSpanFull(),
                                            ])
                                            ->columns([
                                                'default' => 1,
                                                'md' => 2,
                                            ])
                                            ->columnSpan([
                                                'default' => 1,
                                                'xl' => 2,
                                            ]),
                                        Section::make('Display')
                                            ->description('Control how this plan is presented across the pricing page.')
                                            ->schema([
                                                TextInput::make('sort_order')
                                                    ->label('Display order')
                                                    ->numeric()
                                                    ->default(0)
                                                    ->minValue(0),
                                                Select::make('cta_type')
                                                    ->label('Plan CTA')
                                                    ->options([
                                                        'subscribe' => 'Subscribe',
                                                        'contact' => 'Contact Sales',
                                                    ])
                                                    ->default('subscribe')
                                                    ->native(false)
                                                    ->live(),
                                                TextInput::make('contact_button_text')
                                                    ->label('Contact button text')
                                                    ->placeholder('Contact Sales')
                                                    ->maxLength(255)
                                                    ->visible(fn (callable $get): bool => $get('cta_type') === 'contact')
                                                    ->dehydrated(fn (callable $get): bool => $get('cta_type') === 'contact'),
                                                TextInput::make('contact_url')
                                                    ->label('Contact link')
                                                    ->placeholder('mailto:sales@example.com or /contact')
                                                    ->maxLength(255)
                                                    ->helperText('Used when this plan should lead to sales instead of checkout.')
                                                    ->required(fn (callable $get): bool => $get('cta_type') === 'contact')
                                                    ->visible(fn (callable $get): bool => $get('cta_type') === 'contact')
                                                    ->dehydrated(fn (callable $get): bool => $get('cta_type') === 'contact'),
                                                Toggle::make('is_active')
                                                    ->default(true),
                                                Toggle::make('is_most_popular')
                                                    ->label('Most popular')
                                                    ->helperText('Marks this plan as the featured option on the pricing page.')
                                                    ->default(false),
                                            ])
                                            ->compact()
                                            ->columnSpan(1),
                                    ]),
                            ]),
                        Tabs\Tab::make('Pricing')
                            ->icon('heroicon-o-banknotes')
                            ->schema([
                                Section::make('Plan Prices')
                                    ->description('Define monthly and annual prices, including trial periods.')
                                    ->schema([
                                        Repeater::make('prices')
                                            ->relationship()
                                            ->itemLabel(fn (array $state): ?string => match ($state['interval'] ?? null) {
                                                'monthly' => 'Monthly pricing',
                                                'annually' => 'Annual pricing',
                                                default => 'Pricing option',
                                            })
                                            ->schema([
                                                Select::make('interval')
                                                    ->options([
                                                        'monthly' => 'Monthly',
                                                        'annually' => 'Annually',
                                                    ])
                                                    ->required()
                                                    ->native(false),
                                                TextInput::make('amount')
                                                    ->numeric()
                                                    ->step(1)
                                                    ->minValue(0)
                                                    ->required()
                                                    ->helperText('Stored in minor units, e.g. 0 = free, 999 = $9.99'),
                                                TextInput::make('trial_days')
                                                    ->numeric()
                                                    ->step(1)
                                                    ->minValue(0)
                                                    ->default(0)
                                                    ->required(),
                                                Toggle::make('is_active')
                                                    ->default(true),
                                            ])
                                            ->columns([
                                                'default' => 1,
                                                'md' => 2,
                                            ])
                                            ->collapsible()
                                            ->collapsed()
                                            ->cloneable()
                                            ->defaultItems(0)
                                            ->reorderable(false)
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tabs\Tab::make('Features')
                            ->icon('heroicon-o-check-badge')
                            ->schema([
                                Section::make('Included Features')
                                    ->description('Add the feature list displayed on the pricing card and detail pages.')
                                    ->schema([
                                        Repeater::make('features')
                                            ->relationship()
                                            ->itemLabel(fn (array $state): ?string => $state['feature_name'] ?? $state['feature_key'] ?? 'Feature')
                                            ->schema([
                                                TextInput::make('feature_key')
                                                    ->required()
                                                    ->maxLength(255),
                                                TextInput::make('feature_name')
                                                    ->required()
                                                    ->maxLength(255),
                                                TextInput::make('value')
                                                    ->maxLength(255),
                                                Textarea::make('description')
                                                    ->rows(2)
                                                    ->columnSpanFull(),
                                            ])
                                            ->columns([
                                                'default' => 1,
                                                'md' => 3,
                                            ])
                                            ->collapsible()
                                            ->collapsed()
                                            ->cloneable()
                                            ->defaultItems(0)
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tabs\Tab::make('Locked content')
                            ->icon('heroicon-o-lock-closed')
                            ->badge(fn (?SubscriptionPlan $record) => $record ? ($record->pages()->count() + $record->posts()->count() ?: null) : null)
                            ->schema([
                                Section::make('Pages and posts for this plan')
                                    ->description('Only members with an active subscription to this plan (or another plan linked to the same content) can open these.')
                                    ->compact()
                                    ->columns(2)
                                    ->schema([
                                        static::contentSelect('pages', Page::class, 'Pages'),
                                        static::contentSelect('posts', Post::class, 'Posts'),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    /**
     * A multi-select of pages or posts, labelled by their latest title.
     *
     * @param  class-string<VersionedModel>  $model
     */
    protected static function contentSelect(string $relationship, string $model, string $label): Select
    {
        return Select::make($relationship)
            ->label($label)
            ->multiple()
            ->relationship(
                $relationship,
                'draft_slug',
                fn ($query) => $query->with(['draftVersion', 'publishedVersion'])->whereNull('archived_at'),
            )
            ->getOptionLabelFromRecordUsing(fn (VersionedModel $record) => (string) (($record->draftVersion ?? $record->publishedVersion)?->get('title') ?: $record->draft_slug ?: '#'.$record->getKey()))
            ->searchable(['draft_slug', 'published_slug'])
            ->preload()
            ->placeholder('None');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('font-medium'),
                TextColumn::make('slug')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('prices_count')
                    ->counts('prices')
                    ->label('Prices')
                    ->badge(),
                TextColumn::make('features_count')
                    ->counts('features')
                    ->label('Features')
                    ->badge(),
                IconColumn::make('is_active')
                    ->boolean()
                    ->label('Active'),
                TextColumn::make('cta_type')
                    ->label('CTA')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'contact' ? 'Contact Sales' : 'Subscribe'),
                TextColumn::make('sort_order')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (SubscriptionPlan $record) => auth()->user()?->can('update', $record)),
                Action::make('markMostPopular')
                    ->label('Make Most Popular')
                    ->icon('heroicon-o-star')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(fn (SubscriptionPlan $record) => $record->markAsMostPopular())
                    ->visible(fn (SubscriptionPlan $record) => ! $record->is_most_popular && (auth()->user()?->can('update', $record) ?? false)),
                DeleteAction::make()
                    ->visible(fn (SubscriptionPlan $record) => auth()->user()?->can('delete', $record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSubscriptionPlans::route('/'),
            'create' => Pages\CreateSubscriptionPlan::route('/create'),
            'edit' => Pages\EditSubscriptionPlan::route('/{record}/edit'),
        ];
    }
}
