<?php

namespace Chikaima\PressAi\Tests\Support;

use Chikaima\PressAi\LanguageModels\JsonRequest;
use Chikaima\PressAi\LanguageModels\JsonResult;
use Chikaima\PressAi\LanguageModels\LanguageModel;
use Chikaima\PressAi\LanguageModels\LanguageModelException;
use Chikaima\PressAi\LanguageModels\LanguageModelManager;
use RuntimeException;

/**
 * Answers with a fixed list of replies, in order, and keeps the requests.
 */
final class ScriptedLanguageModel implements LanguageModel
{
    /** @var list<JsonRequest> */
    public array $requests = [];

    /**
     * @param  list<array<string, mixed>|LanguageModelException>  $replies
     */
    public function __construct(private array $replies) {}

    /**
     * Make this the provider the app uses.
     *
     * @param  list<array<string, mixed>|LanguageModelException>  $replies
     */
    public static function install(array $replies): self
    {
        $model = new self($replies);

        config()->set('press-ai.provider', 'scripted');
        app(LanguageModelManager::class)->forgetDrivers()->extend('scripted', fn () => $model);

        return $model;
    }

    public function generateJson(JsonRequest $request): JsonResult
    {
        $this->requests[] = $request;
        $reply = array_shift($this->replies) ?? throw new RuntimeException('No scripted reply left.');

        if ($reply instanceof LanguageModelException) {
            throw $reply;
        }

        return new JsonResult($reply, 'scripted', 'scripted-model', 100, 50, 400);
    }

    public function provider(): string
    {
        return 'scripted';
    }

    public function model(): string
    {
        return 'scripted-model';
    }
}
