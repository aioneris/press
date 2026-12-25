<?php

namespace Aioneris\PressAi\Filament\Pages;

use Aioneris\PressAi\Builds\BuildRefused;
use Aioneris\PressAi\Builds\StartBuild;
use Aioneris\PressAi\Connection;
use Aioneris\PressAi\LanguageModels\JsonRequest;
use Aioneris\PressAi\LanguageModels\LanguageModelException;
use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use Aioneris\PressAi\Models\Generation;
use Aioneris\PressAi\Pictures\Pictures;
use Aioneris\PressAi\PressAiServiceProvider;
use App\Filament\AdminGroups;
use App\Filament\Resources\PageResource;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

/**
 * Publish › Build with AI: connect your own AI (a provider account or a
 * model you run yourself), describe the website, and have it built as
 * pages and a design you then edit like any other.
 *
 * Private by design: requests go from this server straight to the provider
 * chosen here, with the site owner's key. Press by C runs no AI service in
 * between and never sees descriptions, keys or content.
 *
 * @property-read Schema $connectionForm
 * @property-read Schema $buildForm
 */
class BuildWithAi extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'build-with-ai';

    protected static ?string $title = 'Build with AI';

    protected static ?string $navigationLabel = 'Build with AI';

    protected string $view = 'press-ai::filament.pages.build-with-ai';

    /** @var array<string, mixed> */
    public array $connection = [];

    /** @var array<string, mixed> */
    public array $build = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return Features::entitled(PressAiServiceProvider::FEATURE)
            && $user !== null
            && StartBuild::mayBuild($user);
    }

    public function getSubheading(): ?string
    {
        return 'Describe your website and your own AI builds it. Your key, your provider, your data.';
    }

    public function mount(): void
    {
        $this->connectionForm->fill(Connection::form());
        $this->buildForm->fill(['description' => '', 'pictures' => app(Pictures::class)->default(), 'publish' => false]);
    }

    public function connectionForm(Schema $schema): Schema
    {
        $is = fn (string $provider) => fn (Get $get) => $get('provider') === $provider;

        return $schema
            ->statePath('connection')
            ->components([
                Section::make('Your AI connection')
                    ->icon('heroicon-o-lock-closed')
                    ->description('Requests go from this server straight to the provider you choose, with your key. Keys are stored encrypted in this site\'s database and are never shown again. Press by C runs no AI service in between and never sees your descriptions, keys or content.')
                    ->schema([
                        Select::make('provider')
                            ->label('Provider')
                            ->options(Connection::PROVIDERS)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->live(),

                        Grid::make(2)->visible($is('anthropic'))->schema([
                            $this->secret('anthropic_api_key', 'press_ai.anthropic.api_key', 'Anthropic API key', 'sk-ant-…'),
                            TextInput::make('anthropic_model')->label('Model')->placeholder('claude-opus-5-5')->maxLength(120),
                            $this->forget('press_ai.anthropic.api_key'),
                        ]),

                        Grid::make(2)->visible($is('openai'))->schema([
                            $this->secret('openai_api_key', 'press_ai.openai.api_key', 'OpenAI API key', 'sk-…'),
                            TextInput::make('openai_model')->label('Model')->required($is('openai'))->maxLength(120),
                            $this->forget('press_ai.openai.api_key'),
                        ]),

                        Grid::make(2)->visible($is('compatible'))->schema([
                            TextInput::make('compatible_base_url')
                                ->label('Server address')
                                ->placeholder('http://localhost:11434/v1')
                                ->helperText('Any server with an OpenAI-compatible Chat Completions API: Ollama, vLLM, LM Studio, LocalAI, or a gateway in your own network. Nothing leaves your infrastructure.')
                                ->url()
                                ->required($is('compatible'))
                                ->maxLength(500)
                                ->columnSpanFull(),
                            TextInput::make('compatible_model')->label('Model')->placeholder('llama3.3:70b')->required($is('compatible'))->maxLength(120),
                            $this->secret('compatible_api_key', 'press_ai.compatible.api_key', 'API key (if your server needs one)', 'Optional'),
                            $this->forget('press_ai.compatible.api_key'),
                        ]),
                    ]),

                Section::make('Pictures')
                    ->icon('heroicon-o-photo')
                    ->description('Drawn artwork is made on this server and sends nothing anywhere. Stock photos use your Pexels key; generated pictures use your OpenAI key and are billed to your OpenAI account.')
                    ->collapsible()
                    ->columns(2)
                    ->schema([
                        Select::make('pictures')
                            ->label('Pictures by default')
                            ->options(self::pictureOptions())
                            ->required()
                            ->selectablePlaceholder(false),
                        $this->secret('pexels_api_key', 'press_ai.pexels.api_key', 'Pexels API key', 'For stock photos'),
                        $this->forget('press_ai.pexels.api_key'),
                    ]),
            ]);
    }

    public function buildForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('build')
            ->components([
                Textarea::make('description')
                    ->label('Describe your website')
                    ->placeholder('A family bakery in Leeds. Sourdough, pastries and celebration cakes; we deliver locally and run weekend baking classes. Warm and friendly, with a menu, an about page and a way to order cakes.')
                    ->helperText('Who it is for, what you offer, the pages you want and the feel. Sent only to the provider above.')
                    ->rows(6)
                    ->required()
                    ->minLength(StartBuild::MIN_DESCRIPTION)
                    ->maxLength(StartBuild::MAX_DESCRIPTION),
                Grid::make(2)->schema([
                    Select::make('pictures')
                        ->label('Pictures')
                        ->options(self::pictureOptions())
                        ->required()
                        ->selectablePlaceholder(false),
                    Toggle::make('publish')
                        ->label('Publish when it is ready')
                        ->helperText('Off: the pages are saved as drafts for you to review first.')
                        ->inline(false),
                ]),
            ]);
    }

    public function saveConnectionAction(): Action
    {
        return Action::make('saveConnection')
            ->label('Save connection')
            ->icon('heroicon-m-check')
            ->action(function (): void {
                abort_unless(self::canAccess(), 403);

                $state = $this->connectionForm->getState();
                $forget = array_values(array_filter(Connection::SECRETS, fn (string $key) => (bool) data_get($state, 'forget.'.$key, false)));

                Connection::save($state, $forget);
                $this->connectionForm->fill(Connection::form());

                Notification::make()->success()->title('AI connection saved')->send();
            });
    }

    public function testConnectionAction(): Action
    {
        return Action::make('testConnection')
            ->label('Test connection')
            ->icon('heroicon-m-signal')
            ->color('gray')
            ->action(function (LanguageModelManager $models): void {
                abort_unless(self::canAccess(), 403);

                try {
                    $result = $models->driver()->generateJson(new JsonRequest(
                        system: 'You check that a connection works. Answer with the JSON asked for.',
                        messages: [['role' => 'user', 'content' => 'Reply with ok set to true and a five-word greeting for a website owner.']],
                        schemaName: 'connection_check',
                        schema: [
                            'type' => 'object',
                            'properties' => [
                                'ok' => ['type' => 'boolean'],
                                'greeting' => ['type' => 'string'],
                            ],
                            'required' => ['ok', 'greeting'],
                            'additionalProperties' => false,
                        ],
                        maxTokens: 2000,
                    ));
                } catch (LanguageModelException $e) {
                    report($e);

                    Notification::make()->danger()->title('Your AI did not answer')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Connected to '.$result->model)
                    ->body(sprintf(
                        '“%s” · %s input and %s output tokens.',
                        (string) ($result->data['greeting'] ?? ''),
                        Number::format($result->inputTokens + $result->cachedInputTokens),
                        Number::format($result->outputTokens),
                    ))
                    ->send();
            });
    }

    public function startBuildAction(): Action
    {
        return Action::make('startBuild')
            ->label('Build my website')
            ->icon('heroicon-m-sparkles')
            ->disabled(fn () => $this->latest()?->inProgress() ?? false)
            ->action(function (StartBuild $builds): void {
                abort_unless(self::canAccess(), 403);

                $state = $this->buildForm->getState();
                $user = Auth::user();

                try {
                    $builds->handle((string) $state['description'], (bool) ($state['publish'] ?? false), $user, pictures: (string) $state['pictures']);
                } catch (BuildRefused $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();

                    return;
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ['build.'.$key => $messages])->all());
                }

                Notification::make()->success()->title('Your website is being built')->body('This page follows its progress. It takes a few minutes.')->send();
            });
    }

    /**
     * The most recent build, for the progress panel.
     */
    public function latest(): ?Generation
    {
        return Generation::query()->latest('id')->first();
    }

    /**
     * What the page shows about the provider in use. Never a key.
     *
     * @return array{provider: string, label: string, model: ?string, key_set: bool, address: ?string}
     */
    public function summary(): array
    {
        return Connection::summary();
    }

    /**
     * Whether builds wait for a queue worker (anything but the sync driver).
     */
    public function needsWorker(): bool
    {
        return config('queue.connections.'.config('press-ai.queue.connection').'.driver') !== 'sync';
    }

    public function editUrl(int $pageId): string
    {
        return PageResource::getUrl('edit', ['record' => $pageId]);
    }

    public function tokens(Generation $generation): string
    {
        return Number::format($generation->input_tokens + $generation->cached_input_tokens).' in · '.Number::format($generation->output_tokens).' out';
    }

    /**
     * @return array<string, string>
     */
    private static function pictureOptions(): array
    {
        return [
            Pictures::DRAWN => 'Drawn artwork (made on this server)',
            Pictures::STOCK => 'Stock photos (Pexels)',
            Pictures::GENERATED => 'Generated pictures (OpenAI)',
        ];
    }

    /**
     * A write-only key field: empty keeps the key saved, typing replaces it.
     */
    private function secret(string $name, string $setting, string $label, string $placeholder): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->password()
            ->autocomplete('new-password')
            ->maxLength(500)
            ->placeholder(fn () => Connection::hasSaved($setting) ? 'Saved and encrypted. Type a new key to replace it.' : $placeholder);
    }

    private function forget(string $setting): Checkbox
    {
        return Checkbox::make('forget.'.$setting)
            ->label('Remove the saved key')
            ->visible(fn () => Connection::hasSaved($setting))
            ->columnSpanFull();
    }
}
