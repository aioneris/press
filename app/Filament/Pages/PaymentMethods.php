<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Payments;
use App\Models\BillingPayment;
use App\Models\User;
use App\Services\Billing\ManualPaymentMethods;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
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
 * Bank transfer and crypto details, and whether members pay each period.
 *
 * @property-read Schema $form
 */
class PaymentMethods extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?int $navigationSort = 2;

    protected static ?string $cluster = Payments::class;

    protected static ?string $slug = 'payment-methods';

    protected static ?string $title = 'Payment methods';

    protected string $view = 'filament.pages.payment-methods';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->can('reviewPayments', BillingPayment::class);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled') && static::canAccess();
    }

    public function getSubheading(): ?string
    {
        return 'Take payments by bank transfer or crypto, with or without saved cards.';
    }

    public function mount(): void
    {
        $this->form->fill(app(ManualPaymentMethods::class)->get());
    }

    public function form(Schema $schema): Schema
    {
        $on = fn (string $path) => fn (Get $get) => (bool) $get($path);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Renewals')
                    ->icon('heroicon-o-arrow-path')
                    ->compact()
                    ->schema([
                        Radio::make('card_renewal')
                            ->hiddenLabel()
                            ->options([
                                ManualPaymentMethods::RENEW_AUTOMATIC => 'Charge the saved card automatically',
                                ManualPaymentMethods::RENEW_EACH_PERIOD => 'Members pay each period (no saved cards)',
                            ])
                            ->descriptions([
                                ManualPaymentMethods::RENEW_AUTOMATIC => 'Stripe and Paystack renew subscriptions on their own.',
                                ManualPaymentMethods::RENEW_EACH_PERIOD => 'Paystack takes one-off payments; Stripe is hidden, as it always saves cards.',
                            ])
                            ->required(),
                        TextInput::make('grace_days')
                            ->label('Days of access after a period ends unpaid')
                            ->numeric()->minValue(0)->maxValue(30)->required()
                            ->suffix('days')
                            ->columnSpan(1),
                    ])
                    ->columns(2),
                Section::make('Bank transfer')
                    ->icon('heroicon-o-building-library')
                    ->compact()
                    ->collapsible()
                    ->columns(3)
                    ->schema([
                        Toggle::make('bank.enabled')->label('Accept bank transfers')->live()->columnSpanFull(),
                        TextInput::make('bank.account_name')->label('Account name')->maxLength(120)->required($on('bank.enabled'))->visible($on('bank.enabled')),
                        TextInput::make('bank.bank_name')->label('Bank')->maxLength(120)->required($on('bank.enabled'))->visible($on('bank.enabled')),
                        TextInput::make('bank.account_number')->label('Account number')->maxLength(64)->required($on('bank.enabled'))->visible($on('bank.enabled')),
                        Textarea::make('bank.other_details')->label('Other details')->placeholder('Sort code, IBAN, SWIFT, branch…')->rows(2)->maxLength(500)->visible($on('bank.enabled'))->columnSpan(['default' => 3, 'md' => 1]),
                        Textarea::make('bank.instructions')->label('Note for members')->rows(2)->maxLength(1000)->visible($on('bank.enabled'))->columnSpan(['default' => 3, 'md' => 2]),
                    ]),
                Section::make('Cryptocurrency')
                    ->icon('heroicon-o-currency-dollar')
                    ->compact()
                    ->collapsible()
                    ->schema([
                        Toggle::make('crypto.enabled')->label('Accept crypto')->live(),
                        Repeater::make('crypto.wallets')
                            ->hiddenLabel()
                            ->visible($on('crypto.enabled'))
                            ->schema([
                                TextInput::make('asset')->label('Coin')->placeholder('USDT')->required()->maxLength(20)->regex('/^[A-Za-z0-9.\- ]+$/'),
                                TextInput::make('network')->label('Network')->placeholder('TRC20')->required()->maxLength(40),
                                TextInput::make('address')->label('Wallet address')->required()->maxLength(140)->regex('/^[A-Za-z0-9:_\-]+$/')->columnSpan(2),
                            ])
                            ->columns(4)
                            ->addActionLabel('Add a wallet')
                            ->maxItems(ManualPaymentMethods::MAX_WALLETS)
                            ->reorderableWithDragAndDrop()
                            ->itemLabel(fn (array $state): ?string => isset($state['asset']) && $state['asset'] !== '' ? trim($state['asset'].' · '.($state['network'] ?? '')) : null)
                            ->defaultItems(0),
                        Textarea::make('crypto.instructions')->label('Note for members')->rows(2)->maxLength(1000)->visible($on('crypto.enabled')),
                    ]),
                Section::make('Requests')
                    ->icon('heroicon-o-clock')
                    ->compact()
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        TextInput::make('expiry_days')
                            ->label('Unpaid requests expire after')
                            ->numeric()->minValue(1)->maxValue(60)->required()
                            ->suffix('days'),
                    ]),
            ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('Save')->icon('heroicon-o-check')->keyBindings(['mod+s'])->action(fn () => $this->save()),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $user = Auth::user();
        assert($user instanceof User);

        try {
            app(ManualPaymentMethods::class)->save($user, array_replace_recursive(ManualPaymentMethods::defaults(), $state));
        } catch (ValidationException $e) {
            Notification::make()->title('Check the highlighted fields')->danger()->send();

            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ['data.'.$key => $messages])->all());
        }

        Notification::make()->title('Payment methods saved')->success()->send();
    }
}
