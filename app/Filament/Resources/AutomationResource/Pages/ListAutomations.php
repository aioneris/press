<?php

namespace App\Filament\Resources\AutomationResource\Pages;

use App\Filament\Resources\AutomationResource;
use App\Services\Operations\HealthChecks;
use App\Support\Features;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;

class ListAutomations extends ListRecords
{
    protected static string $resource = AutomationResource::class;

    public function content(Schema $schema): Schema
    {
        $problems = app(HealthChecks::class)->backgroundProblems();

        if (! Features::mailConfigured()) {
            $problems[] = 'Email is not set up, so automations cannot send any. Do that under Site Settings › Email Clients.';
        }

        return $schema->components([
            Callout::make('Automations are held up')
                ->description(implode(' ', $problems))
                ->warning()
                ->visible($problems !== []),
            ...parent::content($schema)->getComponents(withHidden: true),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New automation')];
    }
}
