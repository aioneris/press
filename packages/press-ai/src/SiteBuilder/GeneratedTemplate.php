<?php

namespace Chikaima\PressAi\SiteBuilder;

use App\Templates\StarterTemplate;

/**
 * A site the builder wrote, in the shape TemplateInstaller installs.
 */
final class GeneratedTemplate extends StarterTemplate
{
    /**
     * @param  array<string, mixed>  $definition  See StarterTemplate::definition().
     */
    public function __construct(
        private readonly array $definition,
        private readonly string $preset,
    ) {}

    public function key(): string
    {
        return 'ai-generated';
    }

    public function name(): string
    {
        return 'Build with AI';
    }

    public function description(): string
    {
        return 'A website written from a description.';
    }

    public function icon(): string
    {
        return 'heroicon-o-sparkles';
    }

    public function preset(): string
    {
        return $this->preset;
    }

    public function definition(): array
    {
        return $this->definition;
    }
}
