<?php

namespace App\Filament\Pages;

use App\Filament\AdminGroups;
use App\Models\User;
use App\Services\Content\Exceptions\ContentConflictException;
use App\Services\Design\DesignDocument;
use App\Services\Design\DesignPreview;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemeOptions;
use App\Services\Design\ThemePresetLibrary;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Theme presets on their own page, under Design in the menu. Choosing one
 * puts its colours, fonts and layout into the design draft; visitors see
 * it once the draft is published on the Design page.
 */
class ThemePresets extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-swatch';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    /** Shown under Design in the menu, only while Design or one of its pages is open. */
    protected static ?string $navigationParentItem = 'Design';

    protected static ?int $navigationSort = 50;

    protected static ?string $slug = 'design/presets';

    protected static ?string $title = 'Theme presets';

    protected string $view = 'filament.pages.theme-presets';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->can(DesignPreview::ABILITY);
    }

    public function getSubheading(): string
    {
        return 'Ready-made colours, fonts and layout. Choosing one changes the design draft; publish it on the Design page.';
    }

    /**
     * The draft's theme: what the cards compare against.
     *
     * @return array<string, mixed>
     */
    private function theme(): array
    {
        return (array) ($this->design()->draft()['theme'] ?? []);
    }

    /**
     * What the draft's theme is based on, for the summary at the top.
     *
     * @return array{label: string|null, changed: bool, published: bool}
     */
    public function summary(): array
    {
        $theme = $this->theme();
        $state = $this->design()->state();

        return [
            'label' => $this->presets()->label((string) ($theme['preset'] ?? '')),
            'changed' => ! $this->presets()->matches($theme),
            'published' => $state->draft_version_id === null || $state->draft_version_id === $state->published_version_id,
        ];
    }

    /**
     * Each preset as a card: a small sample page in its colours and fonts.
     *
     * @return list<array<string, mixed>>
     */
    public function presetCards(): array
    {
        $theme = $this->theme();
        $current = (string) ($theme['preset'] ?? '');
        $cards = [];

        foreach ($this->presets()->options() as $key => $label) {
            $preset = $this->presets()->theme($key);

            if ($preset === null) {
                continue;
            }

            $colors = $preset['colors']['light'];
            $fonts = ThemeOptions::FONTS;
            $heading = $fonts[$preset['typography']['heading_font']] ?? $fonts['instrument_sans'];
            $body = $fonts[$preset['typography']['body_font']] ?? $fonts['instrument_sans'];

            $cards[] = [
                'key' => $key,
                'name' => Str::before($label, ' (saved)'),
                'saved' => str_starts_with($key, ThemePresetLibrary::SAVED),
                'current' => $key === $current,
                'changed' => $key === $current && ! $this->presets()->matches($theme),
                'background' => $colors['background'],
                'surface' => $colors['surface'],
                'border' => $colors['border'],
                'text' => $colors['text'],
                'muted' => $colors['text_muted'],
                'primary' => $colors['primary'],
                'primary_contrast' => $this->readableOn($colors['primary']),
                'secondary' => $colors['secondary'],
                'swatches' => [$colors['primary'], $colors['secondary'], $colors['accent'], $colors['surface'], $colors['text']],
                'heading_font' => $heading['stack'],
                'body_font' => $body['stack'],
                'fonts' => $heading['label'] === $body['label'] ? $heading['label'] : $heading['label'].' and '.$body['label'],
                'radius' => ThemeOptions::RADIUS[$preset['layout']['button'] === 'pill' ? 'lg' : $preset['layout']['radius']] ?? '0.5rem',
                'button_radius' => $preset['layout']['button'] === 'pill' ? '9999px' : (ThemeOptions::RADIUS[$preset['layout']['radius']] ?? '0.5rem'),
            ];
        }

        return $cards;
    }

    /**
     * Opened from a preset card, with the preset's key as an argument.
     */
    public function applyPresetAction(): Action
    {
        return Action::make('applyPreset')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-swatch')
            ->modalHeading(fn (array $arguments) => 'Use the '.($this->presets()->label((string) ($arguments['preset'] ?? '')) ?? 'chosen').' theme?')
            ->modalDescription(fn () => 'This replaces the colours, fonts and layout in the design draft.'
                .(! $this->presets()->matches($this->theme()) ? ' Your own changes to the current theme will be lost: use Save current theme first to keep them.' : '')
                .' The header, footer, menus and pages stay as they are, and visitors see nothing until you publish.')
            ->modalSubmitActionLabel('Use this theme')
            ->action(function (array $arguments): void {
                $key = (string) ($arguments['preset'] ?? '');
                $theme = $this->presets()->theme($key);

                if ($theme === null) {
                    Notification::make()->title('That preset no longer exists')->warning()->send();

                    return;
                }

                $this->saveTheme(['preset' => $key, ...$theme]);

                Notification::make()
                    ->title('The draft now uses '.$this->presets()->label($key))
                    ->body('Preview and publish it on the Design page.')
                    ->actions([Action::make('design')->label('Open Design')->url(Design::getUrl())->button()])
                    ->success()
                    ->send();
            });
    }

    /**
     * Opened from the delete button on a saved preset's card.
     */
    public function deletePresetAction(): Action
    {
        return Action::make('deletePreset')
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(fn (array $arguments) => 'Delete '.Str::before($this->presets()->label((string) ($arguments['preset'] ?? '')) ?? 'this preset', ' (saved)').'?')
            ->modalDescription('The design keeps its colours if it uses this preset now.')
            ->modalSubmitActionLabel('Delete preset')
            ->action(function (array $arguments): void {
                $this->presetCall(fn () => $this->presets()->delete($this->actor(), (string) ($arguments['preset'] ?? '')));
                Notification::make()->title('Preset deleted')->success()->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('savePreset')
                ->label('Save current theme')
                ->icon('heroicon-o-bookmark')
                ->modalDescription('Keep the draft\'s colours, fonts and layout as a preset to reuse later.')
                ->schema([TextInput::make('name')->label('Preset name')->required()->maxLength(60)])
                ->action(function (array $data): void {
                    $preset = $this->presetCall(fn () => $this->presets()->save($this->actor(), $data['name'], $this->theme()));
                    $this->saveTheme([...$this->theme(), 'preset' => ThemePresetLibrary::SAVED.$preset->getKey()]);
                    Notification::make()->title('Preset "'.$preset->name.'" saved')->success()->send();
                }),
            ActionGroup::make([
                Action::make('duplicatePreset')
                    ->label('Duplicate a preset')
                    ->icon('heroicon-o-document-duplicate')
                    ->schema([
                        Select::make('source')->label('Preset to copy')->options(fn () => $this->presets()->options())->required(),
                        TextInput::make('name')->label('Name of the copy')->required()->maxLength(60),
                    ])
                    ->action(function (array $data): void {
                        $preset = $this->presetCall(fn () => $this->presets()->duplicate($this->actor(), $data['source'], $data['name']));
                        Notification::make()->title('Saved a copy as "'.$preset->name.'"')->success()->send();
                    }),
                Action::make('resetTheme')
                    ->label('Reset theme to defaults')
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->modalDescription('Sets colours, fonts and layout in the draft back to the Clean preset.')
                    ->action(function (): void {
                        $this->saveTheme(DesignDocument::defaults()['theme']);
                        Notification::make()->title('Theme reset in the draft')->success()->send();
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->color('gray')->button(),
            Action::make('design')
                ->label('Back to Design')
                ->icon('heroicon-o-paint-brush')
                ->color('gray')
                ->url(Design::getUrl()),
        ];
    }

    /**
     * @param  array<string, mixed>  $theme
     */
    private function saveTheme(array $theme): void
    {
        $design = $this->design();

        try {
            $design->saveDraft($this->actor(), [...$design->draft(), 'theme' => $theme], $design->state()->lock_version);
        } catch (ValidationException|ContentConflictException $e) {
            Notification::make()->title('The design draft could not be saved')->body($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function presetCall(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first() ?? 'The preset could not be saved')->danger()->send();

            throw new Halt;
        }
    }

    /**
     * White or near-black, whichever reads better on the colour.
     */
    private function readableOn(string $hex): string
    {
        [$r, $g, $b] = array_map(fn (string $part) => hexdec($part) / 255, str_split(ltrim($hex, '#'), 2) + ['0', '0', '0']);
        $luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

        return $luminance > 0.6 ? '#111827' : '#ffffff';
    }

    private function design(): SiteDesignService
    {
        return app(SiteDesignService::class);
    }

    private function presets(): ThemePresetLibrary
    {
        return app(ThemePresetLibrary::class);
    }

    private function actor(): User
    {
        /** @var User */
        return Auth::user();
    }
}
