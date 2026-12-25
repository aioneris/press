<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\FormResource\Pages;
use App\Models\Form;
use App\Services\Forms\Captcha;
use App\Services\Forms\FormFields;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Website forms (brief §16): contact, enquiry and newsletter sign-up forms
 * built from a fixed set of field types, placed on pages with the Form block.
 */
class FormResource extends Resource
{
    protected static ?string $model = Form::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::GROW;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->schema([
            Section::make('Form')
                ->icon('heroicon-o-envelope')
                ->description('Place it on a page with the Form block.')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')->required()->maxLength(120)->placeholder('Contact us'),
                    Select::make('kind')
                        ->label('Type')
                        ->options(Form::KINDS)
                        ->default('contact')
                        ->required()
                        ->selectablePlaceholder(false)
                        ->live()
                        ->afterStateUpdated(function (?string $state, Set $set, string $operation): void {
                            if ($operation === 'create') {
                                $set('fields', self::template((string) $state));
                            }
                        })
                        ->helperText(fn (Get $get) => $get('kind') === 'newsletter' ? 'Adds people to Newsletter subscribers.' : null),
                    TextInput::make('submit_label')->label('Button text')->maxLength(40)->placeholder('Send'),
                    Toggle::make('is_enabled')->label('Turned on')->default(true)->inline(false),
                    TextInput::make('success_message')
                        ->label('Thank-you message')
                        ->maxLength(500)
                        ->placeholder('Thank you. Your message has been sent.')
                        ->columnSpanFull(),
                ]),
            Section::make('Fields')
                ->icon('heroicon-o-queue-list')
                ->description('Ask only for what you need.')
                ->schema([
                    Repeater::make('fields')
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('key')->default(fn () => FormFields::newKey()),
                            Grid::make(['default' => 1, 'md' => 3])->schema([
                                Select::make('type')
                                    ->options(FormFields::TYPES)
                                    ->default('text')
                                    ->required()
                                    ->selectablePlaceholder(false)
                                    ->live(),
                                TextInput::make('label')
                                    ->required()
                                    ->maxLength(300)
                                    ->live(onBlur: true)
                                    ->columnSpan(2)
                                    ->placeholder(fn (Get $get) => $get('type') === 'consent' ? 'I agree to be contacted about my enquiry.' : 'Your name'),
                                Toggle::make('required')
                                    ->inline(false)
                                    ->hidden(fn (Get $get) => $get('type') === 'consent'),
                                TextInput::make('placeholder')
                                    ->maxLength(120)
                                    ->hidden(fn (Get $get) => in_array($get('type'), ['checkbox', 'consent'], true)),
                                TextInput::make('help')->label('Help text')->maxLength(300),
                                TagsInput::make('options')
                                    ->label('Choices')
                                    ->placeholder('Type a choice and press Enter')
                                    ->visible(fn (Get $get) => $get('type') === 'select')
                                    ->required(fn (Get $get) => $get('type') === 'select')
                                    ->columnSpanFull(),
                            ]),
                        ])
                        ->itemLabel(fn (array $state): string => (filled($state['label'] ?? null) ? Str::limit($state['label'], 50) : 'New field').' · '.(FormFields::TYPES[$state['type'] ?? 'text'] ?? 'Text').(($state['required'] ?? false) || ($state['type'] ?? null) === 'consent' ? ' · required' : ''))
                        ->default(fn () => self::template('contact'))
                        ->minItems(1)
                        ->maxItems(FormFields::MAX_FIELDS)
                        ->collapsible()
                        ->collapsed(fn (string $operation) => $operation === 'edit')
                        ->reorderableWithButtons()
                        ->addActionLabel('Add field'),
                ]),
            Section::make('Emails and privacy')
                ->icon('heroicon-o-shield-check')
                ->description('Who hears about new submissions, and how long they are kept.')
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible()
                ->schema([
                    TagsInput::make('notify_emails')
                        ->label('Email new submissions to')
                        ->placeholder('name@example.com')
                        ->nestedRecursiveRules(['email:rfc', 'max:254'])
                        ->rules(['array', 'max:10'])
                        ->helperText('Leave empty to only see them under Submissions.')
                        ->columnSpanFull(),
                    TextInput::make('retention_days')
                        ->label('Keep submissions for (days)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(3650)
                        ->placeholder((string) Form::DEFAULT_RETENTION_DAYS)
                        ->helperText('Older submissions are deleted automatically.'),
                    Toggle::make('use_captcha')
                        ->label('CAPTCHA check')
                        ->inline(false)
                        ->helperText(fn () => app(Captcha::class)->enabled()
                            ? 'Cloudflare Turnstile, on top of the built-in spam checks.'
                            : new HtmlString('Add Turnstile keys in <a class="underline" href="'.e(SiteSettings::getUrl()).'">Site Settings › Website</a> first.')),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'submissions',
                'submissions as new_submissions_count' => fn (Builder $q) => $q->where('status', 'new'),
            ]))
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->weight('semibold'),
                TextColumn::make('kind')->label('Type')->badge()->formatStateUsing(fn (string $state) => Form::KINDS[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'newsletter' => 'success',
                        'enquiry' => 'info',
                        default => 'primary',
                    }),
                TextColumn::make('submissions_count')->label('Submissions')->numeric()
                    ->description(fn (Form $record) => $record->getAttribute('new_submissions_count') > 0 ? $record->getAttribute('new_submissions_count').' new' : null),
                ToggleColumn::make('is_enabled')->label('On'),
                TextColumn::make('updated_at')->label('Changed')->since()->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                Action::make('submissions')
                    ->label('Submissions')
                    ->icon('heroicon-o-inbox')
                    ->color('gray')
                    ->url(fn (Form $record) => FormSubmissionResource::getUrl('index', ['tableFilters' => ['form' => ['value' => $record->getKey()]]])),
                EditAction::make(),
                DeleteAction::make()->modalDescription('Its submissions are kept. Pages using this form stop showing it.'),
            ])
            ->emptyStateHeading('No forms yet')
            ->emptyStateDescription('Create a contact, enquiry or newsletter form, then add it to a page with the Form block.');
    }

    /**
     * Starting fields for a new form of this type.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function template(string $kind): array
    {
        $field = fn (string $type, string $label, bool $required = true) => [
            'key' => FormFields::newKey(), 'type' => $type, 'label' => $label, 'required' => $required,
            'placeholder' => null, 'help' => null, 'options' => [],
        ];

        $fields = match ($kind) {
            'newsletter' => [
                $field('email', 'Email'),
                $field('text', 'First name', false),
                $field('consent', 'I agree to receive emails. I can unsubscribe at any time.'),
            ],
            'enquiry' => [
                $field('text', 'Name'),
                $field('email', 'Email'),
                $field('tel', 'Phone', false),
                [...$field('select', 'What is it about?'), 'options' => ['A quote', 'A booking', 'Something else']],
                $field('textarea', 'Details'),
                $field('consent', 'I agree to be contacted about my enquiry.'),
            ],
            default => [
                $field('text', 'Name'),
                $field('email', 'Email'),
                $field('textarea', 'Message'),
            ],
        };

        return collect($fields)->keyBy(fn () => (string) Str::uuid())->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListForms::route('/'),
            'create' => Pages\CreateForm::route('/create'),
            'edit' => Pages\EditForm::route('/{record}/edit'),
        ];
    }
}
