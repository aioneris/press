<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Subscriptions;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\PricingContent;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Edit the text on the public pricing page: heading, intro and FAQ.
 *
 * @property-read Schema $form
 */
class PricingPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $cluster = Subscriptions::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'pricing-page';

    protected static ?string $title = 'Pricing page';

    protected string $view = 'filament.pages.pricing-page';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->can('managePlans', SubscriptionPlan::class);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled') && static::canAccess();
    }

    public function getSubheading(): ?string
    {
        return 'The heading and questions shown with your plans.';
    }

    public function mount(): void
    {
        $this->form->fill(app(PricingContent::class)->get());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Page heading')
                    ->icon('heroicon-o-megaphone')
                    ->compact()
                    ->columns(2)
                    ->schema([
                        TextInput::make('heading')->label('Heading')->required()->maxLength(120),
                        TextInput::make('intro')->label('Intro line')->maxLength(300)->placeholder('Optional'),
                    ]),
                Section::make('Frequently asked questions')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->compact()
                    ->description('Shown under the plans. Drag to reorder.')
                    ->schema([
                        Toggle::make('faq_enabled')->label('Show the questions')->live(),
                        TextInput::make('faq_heading')
                            ->label('Section heading')
                            ->required()
                            ->maxLength(120)
                            ->visible(fn (Get $get) => (bool) $get('faq_enabled'))
                            ->dehydratedWhenHidden(),
                        Repeater::make('faq')
                            ->hiddenLabel()
                            ->visible(fn (Get $get) => (bool) $get('faq_enabled'))
                            ->dehydratedWhenHidden()
                            ->schema([
                                TextInput::make('question')->label('Question')->required()->maxLength(200),
                                Textarea::make('answer')->label('Answer')->required()->rows(3)->maxLength(1500),
                            ])
                            ->itemLabel(fn (array $state): ?string => $state['question'] ?? null)
                            ->addActionLabel('Add a question')
                            ->maxItems(PricingContent::MAX_QUESTIONS)
                            ->reorderableWithDragAndDrop()
                            ->collapsible()
                            ->collapsed()
                            ->cloneable()
                            ->defaultItems(0),
                    ]),
            ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('view')
                ->label('View page')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->url(fn () => route('pricing.show'), shouldOpenInNewTab: true),
            Action::make('reset')
                ->label('Reset')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Puts the original heading and questions back in the form. Nothing changes until you save.')
                ->action(fn () => $this->form->fill(PricingContent::defaults())),
            Action::make('save')
                ->label('Save')
                ->icon('heroicon-o-check')
                ->keyBindings(['mod+s'])
                ->action(fn () => $this->save()),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();

        try {
            $user = Auth::user();
            assert($user instanceof User);
            app(PricingContent::class)->save($user, $state);
        } catch (ValidationException $e) {
            Notification::make()->title('Check the highlighted fields')->danger()->send();

            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ['data.'.$key => $messages])->all());
        }

        Notification::make()->title('Pricing page saved')->success()->send();
    }
}
