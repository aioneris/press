<?php

use App\Models\Setting;
use Chikaima\PressAi\Connection;
use Chikaima\PressAi\Filament\Pages\BuildWithAi;
use Chikaima\PressAi\Jobs\GenerateSite;
use Chikaima\PressAi\LanguageModels\CompatibleLanguageModel;
use Chikaima\PressAi\LanguageModels\JsonRequest;
use Chikaima\PressAi\LanguageModels\LanguageModelException;
use Chikaima\PressAi\LanguageModels\LanguageModelManager;
use Chikaima\PressAi\Models\Generation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse as ChatResponse;
use OpenAI\Testing\ClientFake;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

function privateAiRequest(): JsonRequest
{
    return new JsonRequest(
        system: 'You write websites.',
        messages: [['role' => 'user', 'content' => 'A bakery']],
        schemaName: 'site',
        schema: ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'additionalProperties' => false],
        maxTokens: 4000,
    );
}

function chatAnswer(string $content, string $finish = 'stop'): ChatResponse
{
    return ChatResponse::fake([
        'model' => 'llama3.3:70b',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'logprobs' => null, 'finish_reason' => $finish]],
        'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20, 'total_tokens' => 320],
    ]);
}

test('a private model is asked for schema-shaped JSON over chat completions', function () {
    $client = new ClientFake([chatAnswer('{"title":"Crumb & Co"}')]);
    $result = (new CompatibleLanguageModel($client, 'llama3.3:70b'))->generateJson(privateAiRequest());

    expect($result->data)->toBe(['title' => 'Crumb & Co'])
        ->and($result->provider)->toBe('compatible')
        ->and($result->inputTokens)->toBe(300)
        ->and($result->outputTokens)->toBe(20);

    $client->assertSent(Chat::class, fn (string $method, array $parameters) => $method === 'create'
        && $parameters['model'] === 'llama3.3:70b'
        && $parameters['messages'][0] === ['role' => 'system', 'content' => 'You write websites.']
        && $parameters['messages'][1] === ['role' => 'user', 'content' => 'A bakery']
        && $parameters['response_format']['json_schema']['schema'] === privateAiRequest()->schema);
});

test('a private model may answer with fenced JSON', function () {
    $model = new CompatibleLanguageModel(new ClientFake([chatAnswer("```json\n{\"title\":\"Crumb\"}\n```")]), 'local');

    expect($model->generateJson(privateAiRequest())->data)->toBe(['title' => 'Crumb']);
});

test('a private model reports cut-off and unreadable answers', function (ChatResponse $answer, string $reason) {
    $model = new CompatibleLanguageModel(new ClientFake([$answer]), 'local');

    expect(fn () => $model->generateJson(privateAiRequest()))
        ->toThrow(fn (LanguageModelException $e) => expect($e->reason)->toBe($reason));
})->with([
    'cut off' => fn () => [chatAnswer('{"title":', 'length'), LanguageModelException::TRUNCATED],
    'not JSON' => fn () => [chatAnswer('Sure! Here is your site.'), LanguageModelException::INVALID_JSON],
]);

test('the manager needs an address and a model for a private model, but no key', function () {
    config()->set('press-ai.providers.compatible', ['base_url' => null, 'model' => 'local']);
    expect(fn () => (new LanguageModelManager(app()))->driver('compatible'))->toThrow(LanguageModelException::class, 'server address');

    config()->set('press-ai.providers.compatible', ['base_url' => 'http://localhost:11434/v1', 'model' => null]);
    expect(fn () => (new LanguageModelManager(app()))->driver('compatible'))->toThrow(LanguageModelException::class, 'model');

    config()->set('press-ai.providers.compatible', ['base_url' => 'http://localhost:11434/v1', 'model' => 'llama3.3:70b']);
    expect((new LanguageModelManager(app()))->driver('compatible'))->toBeInstanceOf(CompatibleLanguageModel::class);
});

test('a connection saved in the admin is encrypted, wins over .env and keeps keys write-only', function () {
    config()->set('press-ai.providers.anthropic.api_key', 'env-key');
    Connection::flush();

    Connection::save(['provider' => 'compatible', 'compatible_base_url' => 'http://10.0.0.5:8000/v1', 'compatible_model' => 'qwen', 'compatible_api_key' => 'secret-local', 'pictures' => 'drawn']);

    expect(config('press-ai.provider'))->toBe('compatible')
        ->and(config('press-ai.providers.compatible.api_key'))->toBe('secret-local')
        ->and(config('press-ai.providers.anthropic.api_key'))->toBe('env-key')
        ->and(DB::table('settings')->where('key', 'press_ai.compatible.api_key')->value('value'))->not->toContain('secret-local')
        ->and(Connection::form()['compatible_api_key'])->toBeNull()
        ->and(Connection::summary())->not->toHaveKey('api_key');

    // An empty key keeps the saved one; removing it stops it being used at once.
    Connection::save(['provider' => 'compatible', 'compatible_base_url' => 'http://10.0.0.5:8000/v1', 'compatible_model' => 'qwen', 'pictures' => 'drawn']);
    expect(config('press-ai.providers.compatible.api_key'))->toBe('secret-local');

    Connection::save(['provider' => 'compatible', 'compatible_base_url' => 'http://10.0.0.5:8000/v1', 'compatible_model' => 'qwen', 'pictures' => 'drawn'], ['press_ai.compatible.api_key']);
    // Back to .env, which may hold an empty value (null without the line, '' with it).
    expect(filled(config('press-ai.providers.compatible.api_key')))->toBeFalse()
        ->and(Setting::query()->where('key', 'press_ai.compatible.api_key')->exists())->toBeFalse();
});

test('administrators connect their own AI and start a build from the admin', function () {
    Queue::fake();
    $this->actingAs(cmsUser('admin'));

    $this->get(BuildWithAi::getUrl(panel: 'admin'))->assertOk()->assertSee('Your AI connection')->assertSee('never sees');

    Livewire::test(BuildWithAi::class)
        ->fillForm(['provider' => 'compatible', 'compatible_base_url' => 'http://localhost:11434/v1', 'compatible_model' => 'llama3.3:70b'], 'connectionForm')
        ->callAction('saveConnection')
        ->assertHasNoErrors()
        ->fillForm(['description' => 'A family bakery in Leeds with sourdough, cakes and weekend baking classes.', 'pictures' => 'drawn', 'publish' => false], 'buildForm')
        ->callAction('startBuild')
        ->assertHasNoErrors();

    expect(config('press-ai.provider'))->toBe('compatible')
        ->and(Generation::query()->sole()->status)->toBe(Generation::QUEUED);
    Queue::assertPushed(GenerateSite::class);
});

test('a build needs a description long enough to work from', function () {
    Queue::fake();
    $this->actingAs(cmsUser('admin'));

    Livewire::test(BuildWithAi::class)
        ->fillForm(['description' => 'A bakery'], 'buildForm')
        ->callAction('startBuild')
        ->assertHasErrors(['build.description']);

    expect(Generation::query()->exists())->toBeFalse();
});

test('only people who may build the site see Build with AI', function (string $role) {
    $this->actingAs(cmsUser($role))->get(BuildWithAi::getUrl(panel: 'admin'))->assertForbidden();
})->with(['editor', 'author']);
