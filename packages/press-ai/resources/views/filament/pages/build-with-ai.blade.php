@php
    /** @var \Chikaima\PressAi\Filament\Pages\BuildWithAi $this */
    $summary = $this->summary();
    $latest = $this->latest();
    $running = $latest?->inProgress() ?? false;
@endphp

<x-filament-panels::page>
    <form wire:submit.prevent class="grid gap-y-6">
        {{ $this->connectionForm }}

        <div class="flex flex-wrap items-center gap-3">
            {{ $this->saveConnectionAction }}
            {{ $this->testConnectionAction }}
            <span class="text-sm text-gray-500 dark:text-gray-400">
                In use: {{ $summary['label'] }}{{ $summary['model'] ? ' · '.$summary['model'] : '' }}{{ $summary['address'] ? ' · '.$summary['address'] : '' }}
                @if ($summary['provider'] !== 'compatible')
                    · key {{ $summary['key_set'] ? 'set' : 'not set' }}
                @endif
            </span>
        </div>
    </form>

    <x-filament::section icon="heroicon-o-sparkles" heading="Build your website" description="The result is ordinary pages and a design: you edit, keep or delete everything afterwards.">
        <form wire:submit.prevent class="grid gap-y-6">
            {{ $this->buildForm }}

            <div class="flex flex-wrap items-center gap-3">
                {{ $this->startBuildAction }}
                @if ($this->needsWorker())
                    <span class="text-sm text-gray-500 dark:text-gray-400">
                        Builds run in the background: keep a worker running with
                        <code>php artisan queue:work press-ai --queue=press-ai --timeout=1800 --tries=1</code>
                    </span>
                @endif
            </div>
        </form>
    </x-filament::section>

    @if ($latest)
        <div @if ($running) wire:poll.3s @endif>
            <x-filament::section icon="heroicon-o-clock" heading="Latest build" :description="$latest->created_at?->diffForHumans()">
                <div class="grid gap-y-3 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::badge :color="match ($latest->status) { 'completed' => 'success', 'failed' => 'danger', default => 'info' }">
                            {{ ucfirst($latest->status) }}
                        </x-filament::badge>
                        @if ($running)
                            <span>{{ $latest->step ?? 'Waiting to start' }} · {{ $latest->progress }}%</span>
                        @endif
                        @if ($latest->model)
                            <span class="text-gray-500 dark:text-gray-400">{{ $latest->model }} · {{ $this->tokens($latest) }}</span>
                        @endif
                    </div>

                    @if ($latest->error)
                        <p class="text-danger-600 dark:text-danger-400">{{ $latest->error }}</p>
                    @endif

                    @if (! empty($latest->result['pages']))
                        <ul class="grid gap-y-1">
                            @foreach ($latest->result['pages'] as $page)
                                <li>
                                    <x-filament::link :href="$this->editUrl((int) $page['id'])">{{ $page['title'] }}</x-filament::link>
                                    <span class="text-gray-500 dark:text-gray-400">/{{ $page['home'] ? '' : $page['slug'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-gray-500 dark:text-gray-400">
                            {{ $latest->publish ? 'Published.' : 'Saved as drafts: review and publish them under Website › Pages.' }}
                            The design is under Website › Design.
                        </p>
                    @endif
                </div>
            </x-filament::section>
        </div>
    @endif
</x-filament-panels::page>
