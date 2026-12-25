<?php

namespace App\Templates;

use App\Templates\Types\AgencyTemplate;
use App\Templates\Types\BlogTemplate;
use App\Templates\Types\CorporateTemplate;
use App\Templates\Types\EventTemplate;
use App\Templates\Types\KnowledgeTemplate;
use App\Templates\Types\MagazineTemplate;
use App\Templates\Types\NewsletterTemplate;
use App\Templates\Types\NonprofitTemplate;
use App\Templates\Types\PersonalTemplate;
use App\Templates\Types\PortfolioTemplate;
use App\Templates\Types\RestaurantTemplate;
use App\Templates\Types\SaasTemplate;
use App\Templates\Types\StarterHomepageTemplate;

/**
 * The starter templates on offer. To add one, write a StarterTemplate
 * subclass and list it here. There is none for online shops,
 * which Press does not run.
 */
final class StarterTemplates
{
    /** @var list<class-string<StarterTemplate>> */
    public const TEMPLATES = [
        CorporateTemplate::class,
        AgencyTemplate::class,
        PortfolioTemplate::class,
        PersonalTemplate::class,
        RestaurantTemplate::class,
        SaasTemplate::class,
        EventTemplate::class,
        NonprofitTemplate::class,
        BlogTemplate::class,
        MagazineTemplate::class,
        NewsletterTemplate::class,
        KnowledgeTemplate::class,
        StarterHomepageTemplate::class,
    ];

    /**
     * @return array<string, StarterTemplate>
     */
    public function all(): array
    {
        $templates = [];

        foreach (self::TEMPLATES as $class) {
            $template = app($class);
            $templates[$template->key()] = $template;
        }

        return $templates;
    }

    public function get(?string $key): ?StarterTemplate
    {
        return $key === null ? null : ($this->all()[$key] ?? null);
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_map(fn (StarterTemplate $template) => $template->name(), $this->all());
    }
}
