<?php

use Aioneris\PressAi\LanguageModels\AnthropicLanguageModel;
use Aioneris\PressAi\LanguageModels\JsonRequest;
use Aioneris\PressAi\LanguageModels\LanguageModel;
use Aioneris\PressAi\LanguageModels\LanguageModelException;
use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use Aioneris\PressAi\LanguageModels\OpenAiLanguageModel;
use Anthropic\Client as AnthropicClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenAI\Resources\Responses;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Testing\ClientFake;
use OpenAI\Testing\Enums\OverrideStrategy;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

pest()->extend(TestCase::class);

function pressAiRequest(): JsonRequest
{
    return new JsonRequest(
        system: 'You write websites.',
        messages: [['role' => 'user', 'content' => 'A bakery']],
        schemaName: 'site',
        schema: [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
            'required' => ['title'],
            'additionalProperties' => false,
        ],
        maxTokens: 4000,
    );
}

/**
 * An Anthropic driver whose HTTP calls return the given message bodies.
 *
 * @param  list<array<string, mixed>>  $bodies
 * @param  array<int, array{request: RequestInterface}>  $history
 */
function fakeAnthropic(array $bodies, array &$history = [], bool $fallbacks = true): AnthropicLanguageModel
{
    $stack = HandlerStack::create(new MockHandler(array_map(
        fn (array $body) => new Response(200, ['Content-Type' => 'application/json'], json_encode($body)),
        $bodies,
    )));
    $stack->push(Middleware::history($history));

    $client = new AnthropicClient(
        apiKey: 'test-key',
        requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
    );

    return new AnthropicLanguageModel($client, 'claude-opus-5-5', 'medium', $fallbacks);
}

/**
 * @param  array<string, mixed>  $override
 * @return array<string, mixed>
 */
function anthropicMessage(array $override = []): array
{
    return array_replace([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => '{"title":"Crumb & Co"}']],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 40, 'output_tokens' => 12, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 0],
    ], $override);
}

/**
 * @param  array<string, mixed>  $override
 */
function openAiResponse(array $override = []): CreateResponse
{
    return CreateResponse::fake(array_replace([
        'status' => 'completed',
        'incomplete_details' => null,
        'model' => 'gpt-test',
        'output' => [[
            'type' => 'message',
            'id' => 'msg_1',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => '{"title":"Crumb & Co"}', 'annotations' => []]],
        ]],
        'usage' => [
            'input_tokens' => 1000,
            'input_tokens_details' => ['cached_tokens' => 800],
            'output_tokens' => 12,
            'output_tokens_details' => ['reasoning_tokens' => 0],
            'total_tokens' => 1012,
        ],
    ], $override), strategy: OverrideStrategy::Replace);
}

test('the anthropic driver asks for structured JSON with cached instructions and fallbacks', function () {
    $history = [];
    $result = fakeAnthropic([anthropicMessage()], $history)->generateJson(pressAiRequest());

    expect($result->data)->toBe(['title' => 'Crumb & Co'])
        ->and($result->provider)->toBe('anthropic')
        ->and($result->model)->toBe('claude-opus-5-5')
        ->and($result->inputTokens)->toBe(40)
        ->and($result->cachedInputTokens)->toBe(900)
        ->and($result->outputTokens)->toBe(12);

    $request = $history[0]['request'];
    $body = json_decode((string) $request->getBody(), true);

    expect($request->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01')
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['max_tokens'])->toBe(4000)
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['output_config'])->toBe([
            'effort' => 'medium',
            'format' => ['type' => 'json_schema', 'schema' => pressAiRequest()->schema],
        ])
        ->and($body['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($body)->not->toHaveKey('thinking');
});

test('the anthropic driver can run without fallbacks', function () {
    $history = [];
    fakeAnthropic([anthropicMessage()], $history, fallbacks: false)->generateJson(pressAiRequest());

    $body = json_decode((string) $history[0]['request']->getBody(), true);

    expect($body)->not->toHaveKey('fallbacks')
        ->and($history[0]['request']->getHeaderLine('anthropic-beta'))->toBe('');
});

test('the anthropic driver reports refusals, cut-off answers and broken JSON', function (array $message, string $reason) {
    expect(fn () => fakeAnthropic([$message])->generateJson(pressAiRequest()))
        ->toThrow(fn (LanguageModelException $e) => expect($e->reason)->toBe($reason));
})->with([
    'refusal' => [anthropicMessage(['stop_reason' => 'refusal', 'content' => [], 'stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null]]), LanguageModelException::REFUSED],
    'max tokens' => [anthropicMessage(['stop_reason' => 'max_tokens']), LanguageModelException::TRUNCATED],
    'not json' => [anthropicMessage(['content' => [['type' => 'text', 'text' => 'Sure! Here is']]]), LanguageModelException::INVALID_JSON],
]);

test('anthropic API errors become request failures without leaking details', function () {
    $stack = HandlerStack::create(new MockHandler([
        new Response(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])),
    ]));
    $client = new AnthropicClient(apiKey: 'bad', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]);

    expect(fn () => (new AnthropicLanguageModel($client, 'claude-opus-5-5'))->generateJson(pressAiRequest()))
        ->toThrow(fn (LanguageModelException $e) => expect($e->reason)->toBe(LanguageModelException::REQUEST_FAILED)
            ->and($e->getMessage())->toBe('The anthropic provider did not accept the key.'));
});

test('the openai driver asks for strict JSON and does not store responses', function () {
    $client = new ClientFake([openAiResponse()]);
    $result = (new OpenAiLanguageModel($client, 'gpt-test', 'low'))->generateJson(pressAiRequest());

    expect($result->data)->toBe(['title' => 'Crumb & Co'])
        ->and($result->provider)->toBe('openai')
        ->and($result->inputTokens)->toBe(200)
        ->and($result->cachedInputTokens)->toBe(800)
        ->and($result->outputTokens)->toBe(12);

    $client->assertSent(Responses::class, fn (string $method, array $parameters) => $method === 'create'
        && $parameters['model'] === 'gpt-test'
        && $parameters['instructions'] === 'You write websites.'
        && $parameters['store'] === false
        && $parameters['max_output_tokens'] === 4000
        && $parameters['reasoning'] === ['effort' => 'low']
        && $parameters['text']['format'] === [
            'type' => 'json_schema',
            'name' => 'site',
            'schema' => pressAiRequest()->schema,
            'strict' => true,
        ]);
});

test('the openai driver reports refusals and cut-off answers', function (CreateResponse $response, string $reason) {
    $model = new OpenAiLanguageModel(new ClientFake([$response]), 'gpt-test');

    expect(fn () => $model->generateJson(pressAiRequest()))
        ->toThrow(fn (LanguageModelException $e) => expect($e->reason)->toBe($reason));
})->with([
    'refusal' => fn () => [openAiResponse(['output' => [[
        'type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant',
        'content' => [['type' => 'refusal', 'refusal' => 'I can’t help with that.']],
    ]]]), LanguageModelException::REFUSED],
    'max tokens' => fn () => [openAiResponse(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']]), LanguageModelException::TRUNCATED],
    'content filter' => fn () => [openAiResponse(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'content_filter']]), LanguageModelException::REFUSED],
]);

test('the manager builds the configured provider', function () {
    config()->set('press-ai.provider', 'anthropic');
    expect(app(LanguageModel::class))->toBeInstanceOf(AnthropicLanguageModel::class)
        ->and(app(LanguageModel::class)->model())->toBe('claude-opus-5-5');

    config()->set('press-ai.providers.openai', ['api_key' => 'sk-test', 'model' => 'gpt-test']);
    $manager = new LanguageModelManager(app());
    expect($manager->driver('openai'))->toBeInstanceOf(OpenAiLanguageModel::class)
        ->and($manager->driver('openai')->model())->toBe('gpt-test');
});

test('the manager explains what is missing', function (array $openai, string $setting) {
    config()->set('press-ai.providers.openai', $openai);

    expect(fn () => (new LanguageModelManager(app()))->driver('openai'))
        ->toThrow(LanguageModelException::class, $setting);
})->with([
    'no key' => [['model' => 'gpt-test'], 'OPENAI_API_KEY'],
    'no model' => [['api_key' => 'sk-test'], 'PRESS_AI_OPENAI_MODEL'],
]);

test('the manager rejects unknown providers', function () {
    expect(fn () => (new LanguageModelManager(app()))->driver('gemini'))
        ->toThrow(LanguageModelException::class, 'Unknown AI provider [gemini]');
});
