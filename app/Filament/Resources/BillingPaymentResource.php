<?php

namespace App\Filament\Resources;

use App\Filament\Clusters\Payments;
use App\Filament\Resources\BillingPaymentResource\Pages;
use App\Models\BillingPayment;
use App\Models\User;
use App\Services\Billing\ManualPaymentMethods;
use App\Services\Billing\ManualPayments;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Bank transfer and crypto payments for admins to confirm or reject.
 */
class BillingPaymentResource extends Resource
{
    protected static ?string $model = BillingPayment::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Payments';

    protected static ?string $modelLabel = 'payment';

    protected static ?int $navigationSort = 1;

    protected static ?string $cluster = Payments::class;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->can('viewAny', BillingPayment::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled') && static::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = BillingPayment::query()->where('status', BillingPayment::SUBMITTED)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Payments to review';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'plan', 'price']))
            ->columns([
                TextColumn::make('reference')->fontFamily('mono')->weight('medium')->searchable()->copyable(),
                TextColumn::make('user.name')
                    ->label('Member')
                    ->description(fn (BillingPayment $record) => $record->user?->email)
                    ->searchable(['name', 'email']),
                TextColumn::make('plan.name')
                    ->label('Plan')
                    ->description(fn (BillingPayment $record) => ($record->price?->interval === 'annually' ? 'Yearly' : 'Monthly').($record->subscription_id ? ' · renewal' : '')),
                TextColumn::make('amount')->formatStateUsing(fn (BillingPayment $record) => $record->formattedAmount())->alignEnd(),
                TextColumn::make('method')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ManualPaymentMethods::LABELS[$state] ?? 'Card (Paystack)')
                    ->color(fn (string $state) => match ($state) {
                        'bank' => 'info',
                        'crypto' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('payer_reference')->label('Their reference')->fontFamily('mono')->limit(24)->tooltip(fn (BillingPayment $record) => $record->payer_reference)->copyable()->placeholder('—'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => BillingPayment::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        BillingPayment::SUBMITTED => 'warning',
                        BillingPayment::CONFIRMED => 'success',
                        BillingPayment::REJECTED => 'danger',
                        BillingPayment::AWAITING => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('submitted_at')->label('Sent')->since()->placeholder('—')->sortable(),
            ])
            ->filters([
                SelectFilter::make('method')->options(ManualPaymentMethods::LABELS + ['paystack' => 'Card (Paystack)']),
                SelectFilter::make('status')->options(BillingPayment::STATUS_LABELS),
            ])
            ->recordActions([
                static::confirmAction(),
                ActionGroup::make([
                    static::rejectAction(),
                ]),
            ])
            ->recordUrl(fn (BillingPayment $record) => static::getUrl('view', ['record' => $record]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Payment')
                ->icon('heroicon-o-banknotes')
                ->compact()
                ->columns(3)
                ->schema([
                    TextEntry::make('reference')->fontFamily('mono')->copyable(),
                    TextEntry::make('amount')->formatStateUsing(fn (BillingPayment $record) => $record->formattedAmount()),
                    TextEntry::make('status')->badge()->formatStateUsing(fn (string $state) => BillingPayment::STATUS_LABELS[$state] ?? $state),
                    TextEntry::make('method')->formatStateUsing(fn (string $state) => ManualPaymentMethods::LABELS[$state] ?? 'Card (Paystack)'),
                    TextEntry::make('plan.name')->label('Plan'),
                    TextEntry::make('subscription_id')->label('Type')->formatStateUsing(fn ($state) => $state ? 'Renewal' : 'New subscription')->placeholder('New subscription'),
                ]),
            Section::make('From the member')
                ->icon('heroicon-o-user')
                ->compact()
                ->columns(3)
                ->schema([
                    TextEntry::make('user.name')->label('Member'),
                    TextEntry::make('user.email')->label('Email')->copyable(),
                    TextEntry::make('submitted_at')->label('Marked as sent')->dateTime()->placeholder('Not yet'),
                    TextEntry::make('payer_reference')->label('Their reference')->fontFamily('mono')->copyable()->placeholder('—')->columnSpan(2),
                    TextEntry::make('expires_at')->label('Request expires')->dateTime()->placeholder('—'),
                    TextEntry::make('payer_note')->label('Note')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Review')
                ->icon('heroicon-o-check-badge')
                ->compact()
                ->columns(3)
                ->visible(fn (BillingPayment $record) => $record->reviewed_at !== null)
                ->schema([
                    TextEntry::make('reviewer.name')->label('By')->placeholder('—'),
                    TextEntry::make('reviewed_at')->label('On')->dateTime(),
                    TextEntry::make('review_note')->label('Note')->placeholder('—'),
                ]),
        ]);
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirm')
            ->label('Confirm')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (BillingPayment $record) => $record->isOpen())
            ->requiresConfirmation()
            ->modalHeading(fn (BillingPayment $record) => 'Confirm '.$record->reference.'?')
            ->modalDescription(fn (BillingPayment $record) => 'Only confirm once '.$record->formattedAmount().' has arrived. This starts or renews the member\'s plan and emails them.')
            ->schema([Textarea::make('note')->label('Note (optional)')->rows(2)->maxLength(500)])
            ->action(function (BillingPayment $record, array $data): void {
                static::review(fn (ManualPayments $payments, User $admin) => $payments->confirm($admin, $record, $data['note'] ?? null), 'Payment confirmed. The plan is active.');
            });
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (BillingPayment $record) => $record->isOpen())
            ->modalHeading(fn (BillingPayment $record) => 'Reject '.$record->reference.'?')
            ->modalDescription('The member is emailed the reason.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(500)])
            ->action(function (BillingPayment $record, array $data): void {
                static::review(fn (ManualPayments $payments, User $admin) => $payments->reject($admin, $record, $data['reason']), 'Payment rejected');
            });
    }

    /**
     * @param  \Closure(ManualPayments, User): mixed  $call
     */
    protected static function review(\Closure $call, string $done): void
    {
        $admin = Auth::user();
        assert($admin instanceof User);

        try {
            $call(app(ManualPayments::class), $admin);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->warning()->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBillingPayments::route('/'),
            'view' => Pages\ViewBillingPayment::route('/{record}'),
        ];
    }
}
