<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Your AI, your keys
    |--------------------------------------------------------------------------
    |
    | Press never brings its own AI. A site is built by the provider you
    | connect, with your key, straight from this server: no prompts, keys or
    | content pass through Press by C. Connect one in the admin (Website ›
    | Build with AI; the key is stored encrypted in this site's database) or
    | set it here through .env. What you save in the admin takes precedence.
    |
    | "anthropic", "openai", or "compatible": any server that speaks the
    | OpenAI Chat Completions API, such as a model you run yourself (Ollama,
    | vLLM, LM Studio, LocalAI) or a private gateway in your own network.
    */
    'provider' => env('PRESS_AI_PROVIDER', 'anthropic'),

    'providers' => [

        'anthropic' => [
            // Without a key the SDK looks for other credentials, such as an
            // `ant auth login` profile (handy on a development machine).
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model' => env('PRESS_AI_ANTHROPIC_MODEL', 'claude-opus-5-5'),
            // low, medium, high, xhigh or max: more effort is slower and costs more.
            'effort' => env('PRESS_AI_ANTHROPIC_EFFORT', 'medium'),
            // Retry on Anthropic's default fallback model when a request is declined.
            'fallbacks' => (bool) env('PRESS_AI_ANTHROPIC_FALLBACKS', true),
        ],

        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'organization' => env('OPENAI_ORGANIZATION'),
            'project' => env('OPENAI_PROJECT'),
            // Required: no default, so the model is always a deliberate choice.
            'model' => env('PRESS_AI_OPENAI_MODEL'),
            // For reasoning models: low, medium or high. Leave empty otherwise.
            'reasoning_effort' => env('PRESS_AI_OPENAI_REASONING_EFFORT'),
        ],

        // A private or self-hosted model behind an OpenAI-compatible API.
        'compatible' => [
            // For example http://localhost:11434/v1 (Ollama) or http://10.0.0.5:8000/v1 (vLLM).
            'base_url' => env('PRESS_AI_COMPATIBLE_URL'),
            // Many self-hosted servers need no key.
            'api_key' => env('PRESS_AI_COMPATIBLE_KEY'),
            'model' => env('PRESS_AI_COMPATIBLE_MODEL'),
        ],

    ],

    /*
    | Where a built site's pictures come from, unless the build asks for one:
    | "drawn" (abstract artwork made on this server: nothing leaves it),
    | "stock" (free Pexels photos, with your Pexels key) or "generated" (made
    | by OpenAI's image model, with your OpenAI key, billed to your account).
    | Without the key for a source, pictures are drawn instead.
    */
    'pictures' => [
        'source' => env('PRESS_AI_PICTURES', 'drawn'),

        'pexels' => [
            'api_key' => env('PEXELS_API_KEY'),
        ],

        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'model' => env('PRESS_AI_PICTURE_MODEL', 'gpt-image-1'),
            // low, medium or high: higher costs more per picture.
            'quality' => env('PRESS_AI_PICTURE_QUALITY', 'medium'),
        ],
    ],

    // Seconds to wait for one answer.
    'timeout' => (int) env('PRESS_AI_TIMEOUT', 600),

    /*
    | Building a site takes several minutes, longer than ordinary queue
    | connections wait before retrying a job (90 seconds by default). Sites
    | are built on their own connection: "press-ai" is created from the
    | default connection, with a retry window longer than the job. Run a
    | worker for it:
    |
    |   php artisan queue:work press-ai --queue=press-ai --timeout=1800 --tries=1
    */
    'queue' => [
        'connection' => env('PRESS_AI_QUEUE_CONNECTION', 'press-ai'),
        'name' => env('PRESS_AI_QUEUE', 'press-ai'),
        // Seconds one site may take before the job is stopped.
        'timeout' => (int) env('PRESS_AI_JOB_TIMEOUT', 1800),
    ],

];
