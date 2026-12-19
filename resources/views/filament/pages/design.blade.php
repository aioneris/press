@php
    /** @var \App\Filament\Pages\Design $this */
    $state = $this->stateOf();
    $versions = $this->versions();
    $links = $this->previewLinks();
@endphp

<x-filament-panels::page>
    <script>
        // Preview frame beside the design form: real public pages, rendered
        // with the saved draft, scaled to the chosen device width.
        window.cpDesignPreview = (startUrl) => ({
            device: 'desktop',
            dark: false,
            page: '/',
            scale: 1,
            widths: { desktop: 1280, tablet: 768, mobile: 390 },
            init() {
                new ResizeObserver(() => this.fit()).observe(this.$refs.viewport);
                this.reload();
            },
            fit() {
                const available = this.$refs.viewport.clientWidth;
                this.scale = Math.min(1, available / this.widths[this.device]);
            },
            frameStyle() {
                const height = this.$refs.viewport ? this.$refs.viewport.clientHeight / this.scale : 800;

                return `width:${this.widths[this.device]}px;height:${height}px;transform:scale(${this.scale});`;
            },
            setDevice(device) {
                this.device = device;
                this.$nextTick(() => this.fit());
            },
            reload() {
                this.$refs.frame.src = `${startUrl}?to=${encodeURIComponent(this.page)}&t=${Date.now()}`;
            },
            // Unsaved edits from the form: new styles are swapped in place,
            // anything else reloads the page the frame is on.
            update({ themeCss, customCss, reload }) {
                try {
                    const doc = this.$refs.frame.contentDocument;

                    if (reload || ! doc) {
                        this.$refs.frame.contentWindow.location.reload();

                        return;
                    }

                    this.setStyle(doc, 'site-theme', themeCss);
                    this.setStyle(doc, 'site-custom-css', customCss);
                    doc.getElementById('site-custom-css-full')?.remove();
                } catch (e) {
                    this.reload();
                }
            },
            setStyle(doc, id, css) {
                let style = doc.getElementById(id);

                if (! style) {
                    style = doc.createElement('style');
                    style.id = id;
                    const custom = doc.getElementById('site-custom-css');
                    custom && id === 'site-theme' ? doc.head.insertBefore(style, custom) : doc.head.appendChild(style);
                }

                style.textContent = css;
            },
            applyMode() {
                try {
                    const doc = this.$refs.frame.contentDocument;
                    doc.documentElement.classList.toggle('dark', this.dark);

                    if (! doc.getElementById('cp-preview-style')) {
                        const style = doc.createElement('style');
                        style.id = 'cp-preview-style';
                        style.textContent = '[data-design-preview-banner]{display:none!important}';
                        doc.head.appendChild(style);
                    }
                } catch (e) {
                    // The frame is on another origin (should not happen).
                }
            },
        });
    </script>

    <div class="cp-design grid gap-6 xl:grid-cols-12">
        <div class="space-y-6 xl:col-span-7">
            {{-- Send edits shortly after typing stops, so the preview follows along. --}}
            <div x-data x-on:input.debounce.600ms="$wire.$commit()" x-on:change.debounce.600ms="$wire.$commit()">
                {{ $this->form }}
            </div>

            <x-filament::section icon="heroicon-o-clock" collapsible collapsed class="cp-design-card">
                <x-slot name="heading">Version history</x-slot>
                <x-slot name="description">{{ $versions->isEmpty() ? 'Nothing saved yet.' : 'Restoring a version makes it the draft; publish to put it live.' }}</x-slot>

                <ul class="cp-design-list">
                    @forelse ($versions as $version)
                        <li wire:key="version-{{ $version->id }}">
                            <div class="min-w-0">
                                <p class="cp-design-list-title">
                                    Version {{ $version->version_number }}
                                    @if ($state->published_version_id === $version->id)
                                        <x-filament::badge color="success" size="sm">Live</x-filament::badge>
                                    @endif
                                    @if ($state->draft_version_id === $version->id && $state->hasUnpublishedChanges())
                                        <x-filament::badge color="warning" size="sm">Draft</x-filament::badge>
                                    @endif
                                </p>
                                <p class="cp-design-list-meta">
                                    {{ \Illuminate\Support\Str::headline($version->change_type) }}
                                    by {{ $version->creator?->name ?? 'someone' }}
                                    · {{ $version->created_at?->diffForHumans() }}
                                </p>
                            </div>
                            @if ($state->draft_version_id !== $version->id)
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-m-arrow-uturn-left"
                                    wire:click="restoreVersion({{ $version->id }})"
                                    wire:confirm="Restore version {{ $version->version_number }} as the draft? Unsaved changes in the form are lost."
                                >
                                    Restore
                                </x-filament::button>
                            @endif
                        </li>
                    @empty
                        <li class="cp-design-list-meta">Nothing saved yet.</li>
                    @endforelse
                </ul>
            </x-filament::section>

            <x-filament::section icon="heroicon-o-link" collapsible collapsed class="cp-design-card">
                <x-slot name="heading">Preview links</x-slot>
                <x-slot name="description">Links that show an unpublished version to people without an account.</x-slot>

                <ul class="cp-design-list">
                    @forelse ($links as $link)
                        <li wire:key="link-{{ $link->id }}">
                            <div class="min-w-0">
                                <p class="cp-design-list-title">Version {{ $link->designVersion->version_number }}</p>
                                <p class="cp-design-list-meta">
                                    Created by {{ $link->creator?->name ?? 'someone' }}
                                    · expires {{ $link->expires_at->diffForHumans() }}
                                    @if ($link->last_used_at)
                                        · last opened {{ $link->last_used_at->diffForHumans() }}
                                    @endif
                                </p>
                            </div>
                            <x-filament::button
                                size="sm"
                                color="danger"
                                outlined
                                wire:click="revokePreviewLink({{ $link->id }})"
                                wire:confirm="Revoke this preview link? It stops working straight away."
                            >
                                Revoke
                            </x-filament::button>
                        </li>
                    @empty
                        <li class="cp-design-list-meta">No active links. Use More › Create a preview link.</li>
                    @endforelse
                </ul>
            </x-filament::section>
        </div>

        <aside class="xl:col-span-5">
            <div
                class="cp-design-preview"
                x-data="cpDesignPreview(@js(route('design.preview.start')))"
                x-on:design-saved.window="reload()"
                x-on:design-preview-changed.window="update($event.detail)"
            >
                <div class="cp-design-preview-bar" wire:ignore>
                    <div class="cp-design-segment" role="group" aria-label="Device">
                        @foreach (['desktop' => ['heroicon-o-computer-desktop', 'Desktop'], 'tablet' => ['heroicon-o-device-tablet', 'Tablet'], 'mobile' => ['heroicon-o-device-phone-mobile', 'Phone']] as $device => [$icon, $label])
                            <button
                                type="button"
                                x-on:click="setDevice('{{ $device }}')"
                                x-bind:aria-pressed="device === '{{ $device }}'"
                                title="{{ $label }}"
                            >
                                <x-filament::icon :icon="$icon" class="size-4" />
                                <span class="sr-only">{{ $label }}</span>
                            </button>
                        @endforeach
                    </div>

                    <button
                        type="button"
                        class="cp-design-chip"
                        x-on:click="dark = ! dark; applyMode()"
                        x-bind:aria-pressed="dark"
                        title="Light or dark mode"
                    >
                        <x-filament::icon icon="heroicon-o-moon" class="size-4" x-show="! dark" />
                        <x-filament::icon icon="heroicon-o-sun" class="size-4" x-show="dark" x-cloak />
                        <span x-text="dark ? 'Dark' : 'Light'">Light</span>
                    </button>

                    <label class="sr-only" for="cp-preview-page">Page to preview</label>
                    <select id="cp-preview-page" class="cp-design-select" x-model="page" x-on:change="reload()">
                        <option value="/">Homepage</option>
                        <option value="/design-preview/components">All components</option>
                        @if (\App\Support\Features::enabled(\App\Support\Features::BLOG))
                            <option value="/blog">Blog</option>
                        @endif
                    </select>

                    <span class="ms-auto flex items-center gap-1">
                        <button type="button" class="cp-design-icon-btn" x-on:click="reload()" title="Reload preview">
                            <x-filament::icon icon="heroicon-o-arrow-path" class="size-4" />
                            <span class="sr-only">Reload preview</span>
                        </button>
                        <a class="cp-design-icon-btn" href="{{ route('design.preview.start') }}" target="_blank" rel="noopener" title="Open in a new tab">
                            <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="size-4" />
                            <span class="sr-only">Open in a new tab</span>
                        </a>
                    </span>
                </div>

                <div class="cp-design-viewport" x-ref="viewport" wire:ignore>
                    <iframe
                        x-ref="frame"
                        title="Website preview"
                        x-bind:style="frameStyle()"
                        x-on:load="applyMode()"
                        loading="lazy"
                    ></iframe>
                </div>

                <p class="cp-design-preview-note">
                    @if ($this->previewPaused)
                        <x-filament::icon icon="heroicon-m-exclamation-circle" class="size-4 text-warning-600" />
                        Finish the change you are making to see it here.
                    @elseif ($this->hasUnsavedChanges())
                        <x-filament::icon icon="heroicon-m-pencil-square" class="size-4 text-warning-600" />
                        Showing your unsaved changes. Save the draft to keep them.
                    @else
                        <x-filament::icon icon="heroicon-m-eye" class="size-4" />
                        Showing the saved draft. Visitors still see the published design.
                    @endif
                </p>
            </div>
        </aside>
    </div>
</x-filament-panels::page>
