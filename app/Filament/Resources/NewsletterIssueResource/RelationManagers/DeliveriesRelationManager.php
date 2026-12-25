<?php

namespace App\Filament\Resources\NewsletterIssueResource\RelationManagers;

use App\Models\NewsletterDelivery;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Who a newsletter went to, and why it did not reach some.
 */
class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Deliveries';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->getAttribute('recipients') > 0;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('email')->searchable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => NewsletterDelivery::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        NewsletterDelivery::SENT => 'success',
                        NewsletterDelivery::FAILED => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (NewsletterDelivery $record) => $record->error),
                TextColumn::make('sent_at')->label('Sent')->since()->dateTimeTooltip()->placeholder('—'),
            ])
            ->filters([SelectFilter::make('status')->options(NewsletterDelivery::STATUSES)]);
    }
}
