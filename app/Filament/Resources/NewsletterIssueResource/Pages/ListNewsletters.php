<?php

namespace App\Filament\Resources\NewsletterIssueResource\Pages;

use App\Filament\Resources\NewsletterIssueResource;
use App\Services\Newsletter\Suppressions;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Text;

class ListNewsletters extends ListRecords
{
    protected static string $resource = NewsletterIssueResource::class;

    public function getSubheading(): ?string
    {
        return match (true) {
            ! Features::enabled(Features::NEWSLETTER) => 'Newsletters are switched off, so nothing can be sent. Switch them on under Site Settings › Features.',
            ! Features::mailConfigured() => 'Email is not set up, so nothing can be sent. Add a mail service under Site Settings › Email Clients.',
            default => 'Sent with your own mail service, one email for each subscriber, each with its own unsubscribe link.',
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('deliverability')->label('Bounces and complaints')->icon('heroicon-o-shield-check')->color('gray')
                ->modalHeading('Bounces and complaints')
                ->modalDescription('Tell your mail service where to report addresses that bounce or mark your newsletter as spam. Press then stops sending to them. Copy the address for your service into its webhook settings, and choose the bounce and spam complaint events.')
                ->schema(fn () => [
                    ...array_map(fn (string $provider, string $name) => Text::make($name.': '.app(Suppressions::class)->webhookUrl($provider))->copyable(), array_keys(Suppressions::PROVIDERS), Suppressions::PROVIDERS),
                    Text::make('Send from an address on your own domain, and set up SPF and DKIM for it at your mail service, as it explains. Without them, many newsletters end up in spam.'),
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),
            CreateAction::make()->label('Write a newsletter'),
        ];
    }
}
