@php
    /** @var \App\Filament\Pages\ImportExport $this */
    $exports = $this->exports();
    $unfinished = $this->unfinished();
    $making = collect($unfinished)->where('state', '!=', \App\Jobs\ExportWebsite::FAILED)->isNotEmpty();
    $problem = $this->exportProblem();
    $report = $this->report;
    $labels = ['pages' => 'pages', 'posts' => 'posts', 'sections' => 'reusable sections', 'forms' => 'forms', 'media' => 'media files', 'categories' => 'categories', 'tags' => 'tags', 'theme_presets' => 'theme presets', 'comments' => 'comments', 'app_roles' => 'app roles', 'collections' => 'collections', 'entries' => 'entries', 'automations' => 'automations'];
@endphp

<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-archive-box-arrow-down" heading="Export" description="All your content, or the pages you choose, as a file for another Press by C website." collapsible>
        <x-slot name="afterHeader">
            {{ $this->exportAction }}
        </x-slot>

        @if ($problem !== null)
            <x-filament::callout class="cp-transfer-problem" icon="heroicon-o-exclamation-triangle" color="warning" heading="Exports may not get made" :description="$problem" />
        @endif

        @if ($unfinished !== [])
            <ul class="cp-transfer-list cp-transfer-unfinished" @if ($making) wire:poll.5s @endif>
                @foreach ($unfinished as $item)
                    <li wire:key="unfinished-{{ $item['ticket'] }}">
                        @if ($item['state'] === \App\Jobs\ExportWebsite::RUNNING)
                            <x-filament::loading-indicator class="cp-transfer-icon" />
                        @else
                            <x-filament::icon :icon="$item['state'] === \App\Jobs\ExportWebsite::FAILED ? 'heroicon-m-x-circle' : 'heroicon-m-clock'" class="cp-transfer-icon" />
                        @endif
                        <span class="cp-transfer-name">{{ $item['whole'] ? 'The whole website' : 'Chosen content' }}</span>
                        <span class="cp-transfer-meta">
                            {{ [\App\Jobs\ExportWebsite::WAITING => 'Waiting to start', \App\Jobs\ExportWebsite::RUNNING => 'Being made', \App\Jobs\ExportWebsite::FAILED => 'Failed. Try again, or look in the application log.'][$item['state']] ?? '' }}
                            · {{ $item['by'] }}, {{ \Illuminate\Support\Carbon::createFromTimestamp($item['at'])->diffForHumans() }}
                        </span>
                        @if ($item['state'] !== \App\Jobs\ExportWebsite::RUNNING)
                            <x-filament::link tag="button" color="gray" wire:click="forgetExport('{{ $item['ticket'] }}')" icon="heroicon-m-x-mark" size="sm">{{ $item['state'] === \App\Jobs\ExportWebsite::WAITING ? 'Cancel' : 'Remove' }}</x-filament::link>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($exports === [] && $unfinished === [])
            <p class="cp-transfer-empty">No exports yet. Exports are kept for {{ \App\Jobs\ExportWebsite::KEEP_DAYS }} days.</p>
        @elseif ($exports !== [])
            <ul class="cp-transfer-list">
                @foreach ($exports as $export)
                    <li>
                        <x-filament::icon icon="heroicon-m-document-arrow-down" class="cp-transfer-icon" />
                        <span class="cp-transfer-name">{{ $export['name'] }}</span>
                        <span class="cp-transfer-meta">{{ \Illuminate\Support\Number::fileSize($export['size'], 1) }} · {{ \Illuminate\Support\Carbon::createFromTimestamp($export['created'])->diffForHumans() }}</span>
                        <x-filament::link :href="$export['url']" icon="heroicon-m-arrow-down-tray" size="sm" download>Download</x-filament::link>
                        <x-filament::link tag="button" color="danger" wire:click="deleteExport('{{ $export['name'] }}')" wire:confirm="Delete this export?" icon="heroicon-m-trash" size="sm">Delete</x-filament::link>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section icon="heroicon-o-arrow-up-tray" heading="Import" description="Add the content of an export to this website, or update the pages it already has." collapsible>
        <form wire:submit="checkImport" class="cp-transfer-form">
            {{ $this->form }}

            @if ($report)
                <div class="cp-report" data-state="{{ $report['ok'] ? 'ok' : 'failed' }}">
                    <p class="cp-report-title">
                        @if (! $report['ok'])
                            <x-filament::icon icon="heroicon-m-x-circle" /> {{ $report['dry_run'] ? 'This file cannot be imported yet' : 'Nothing was imported' }}
                        @elseif ($report['dry_run'])
                            <x-filament::icon icon="heroicon-m-check-circle" /> Ready to import
                        @else
                            <x-filament::icon icon="heroicon-m-check-circle" /> Imported
                        @endif
                    </p>
    
                    @php($created = collect($report['created'] ?? [])->filter()->map(fn ($n, $k) => $n.' '.$labels[$k])->implode(', '))
                    @php($reused = collect($report['reused'] ?? [])->filter()->map(fn ($n, $k) => $n.' '.$labels[$k])->implode(', '))
                    @if ($report['ok'] && $created !== '')
                        <p>{{ $report['dry_run'] ? 'Will add' : 'Added' }} {{ $created }}.</p>
                    @endif
                    @if ($report['ok'] && $reused !== '')
                        <p>{{ $report['dry_run'] ? 'Will reuse' : 'Reused' }} {{ $reused }} already on this website.</p>
                    @endif
    
                    @foreach ([
                        'errors' => ['Problems to fix', 'danger'],
                        'pricing' => [$report['dry_run'] ? 'Plans and prices that will change' : 'Plans and prices that changed', 'warning'],
                        'updated' => [$report['dry_run'] ? 'Will be replaced' : 'Replaced', 'warning'],
                        'unchanged' => ['Already the same, left as they are', 'gray'],
                        'renamed' => ['New addresses', 'warning'],
                        'skipped' => ['Left out', 'gray'],
                        'warnings' => ['Good to know', 'warning'],
                    ] as $key => [$heading, $tone])
                        @if (! empty($report[$key]))
                            <details class="cp-report-group" data-tone="{{ $tone }}" @if (in_array($key, ['errors', 'pricing'], true)) open @endif>
                                <summary>{{ $heading }} ({{ count($report[$key]) }})</summary>
                                <ul>
                                    @foreach ($report[$key] as $from => $line)
                                        <li>{{ $key === 'renamed' ? $from.' → '.$line : $line }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    @endforeach
                </div>
            @endif

            <div class="cp-transfer-actions">
                <x-filament::button type="submit" :color="$this->readyToImport() ? 'gray' : 'primary'" icon="heroicon-m-magnifying-glass" wire:target="checkImport,data.file">Check file</x-filament::button>
                {{ $this->importAction }}
                <p class="cp-transfer-hint">
                    {{ $this->readyToImport() ? 'Checked. Read the report, then import.' : 'Checking changes nothing. You can import once the check succeeds.' }}
                </p>
            </div>
        </form>
    </x-filament::section>

</x-filament-panels::page>
