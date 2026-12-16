<?php

use Chikaima\PressAi\LanguageModels\LanguageModelException;
use Chikaima\PressAi\Models\Generation;
use Chikaima\PressAi\Tests\Support\BakerySite;
use Chikaima\PressAi\Tests\Support\ScriptedLanguageModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/Support/ScriptedLanguageModel.php';
require_once __DIR__.'/Support/BakerySite.php';

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = cmsUser('admin');
});

test('press-ai:build queues a build', function () {
    Queue::fake();

    $this->artisan('press-ai:build', ['description' => BakerySite::DESCRIPTION])
        ->expectsOutputToContain('is queued')
        ->assertSuccessful();

    expect(Generation::query()->sole()->status)->toBe(Generation::QUEUED);
});

test('press-ai:build --now builds the site and lists the pages', function () {
    Storage::fake('public');
    Storage::fake('local');
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);

    $this->artisan('press-ai:build', ['description' => BakerySite::DESCRIPTION, '--now' => true, '--publish' => true])
        ->expectsOutputToContain('published')
        ->expectsTable(['Page', 'Address'], [['Home', '/home'], ['Our menu', '/menu'], ['Order a cake', '/order']])
        ->assertSuccessful();
});

test('press-ai:build explains a refusal', function () {
    Queue::fake();

    $this->artisan('press-ai:build', ['description' => BakerySite::DESCRIPTION, '--owner' => cmsUser('editor')->email])
        ->expectsOutputToContain('No account here may build the website')
        ->assertFailed();

    $this->artisan('press-ai:build', ['description' => 'Too short'])->assertFailed();

    Queue::assertNothingPushed();
});

test('press-ai:check reports the model without showing the key', function () {
    config()->set('press-ai.providers.anthropic.api_key', 'sk-ant-secret');
    ScriptedLanguageModel::install([['ok' => true, 'greeting' => 'Welcome to your new site']]);

    $this->artisan('press-ai:check')
        ->expectsOutputToContain('Connected to scripted-model')
        ->doesntExpectOutputToContain('sk-ant-secret')
        ->assertSuccessful();
});

test('press-ai:check explains a failure', function () {
    ScriptedLanguageModel::install([LanguageModelException::notConfigured('openai', 'OPENAI_API_KEY')]);

    $this->artisan('press-ai:check')->expectsOutputToContain('did not answer')->assertFailed();
});
