<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * The homepage every new site starts with: a general-purpose page built from
 * ordinary blocks, so it can be edited, rearranged or replaced like any other
 * page. Installed with the site (see StarterHomepage) and available again
 * from Publish › Website type.
 */
final class StarterHomepageTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'starter';
    }

    public function name(): string
    {
        return 'Starter homepage';
    }

    public function description(): string
    {
        return 'A single, general-purpose homepage: introduction, about, services, who it is for and a call to action.';
    }

    public function icon(): string
    {
        return 'heroicon-o-home';
    }

    public function preset(): string
    {
        return 'clean';
    }

    public function definition(): array
    {
        return [
            'media' => [
                'hero' => ['file' => 'welcome.jpg', 'alt' => 'Abstract artwork', 'colors' => ['#312e81', '#60a5fa'], 'shape' => 'blocks'],
                'about' => ['file' => 'about-us.jpg', 'alt' => 'Abstract artwork', 'colors' => ['#4c1d95', '#c4b5fd'], 'shape' => 'waves'],
            ],
            'forms' => [],
            'posts' => [],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => 'A flexible website for businesses, portfolios, products and personal brands.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => [
                            'variant' => 'split',
                            'heading' => 'A home for everything you are building',
                            'subheading' => 'A flexible website for businesses, portfolios, products and personal brands. Edit this page under Publish › Pages to make it yours.',
                            'image_id' => '@media:hero',
                            'buttons' => [
                                ['label' => 'Get started', 'url' => '/register', 'style' => 'primary'],
                                ['label' => 'Learn more', 'url' => '#about', 'style' => 'outline'],
                            ],
                        ]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Made for', 'columns' => 3, 'items' => [
                            ['icon' => 'briefcase', 'title' => 'Businesses', 'description' => 'Explain what you offer and take enquiries.'],
                            ['icon' => 'palette', 'title' => 'Studios and creators', 'description' => 'Show your work with galleries and stories.'],
                            ['icon' => 'heart', 'title' => 'Nonprofits and communities', 'description' => 'Share your mission and bring people together.'],
                        ]], 'settings' => ['background' => 'muted', 'alignment' => 'center', 'padding' => 'md']],
                        ['type' => 'image_text', 'data' => [
                            'media_id' => '@media:about',
                            'alt' => 'Abstract artwork',
                            'image_position' => 'right',
                            'eyebrow' => 'About',
                            'heading' => 'Who we are',
                            'text' => "We bring ideas to life with care and a clear focus on the people we serve. Whatever brought you here, we want your visit to be simple, useful and enjoyable.\n\nThis is the starting point for our site. Over time it will fill with our story, our work and the ways you can get involved.",
                            'buttons' => [['label' => 'See what we do', 'url' => '#services', 'style' => 'secondary']],
                        ], 'settings' => ['anchor' => 'about']],
                        ['type' => 'feature_grid', 'data' => ['columns' => 3, 'items' => [
                            ['icon' => 'check-circle', 'title' => 'Clear and honest', 'description' => 'Plain answers, no jargon and nothing hidden.'],
                            ['icon' => 'award', 'title' => 'Built to last', 'description' => 'Thoughtful work we are proud to stand behind.'],
                            ['icon' => 'users', 'title' => 'People first', 'description' => 'Every decision starts with the people it is for.'],
                        ]], 'settings' => ['padding' => 'sm']],
                        ['type' => 'feature_grid', 'data' => [
                            'heading' => 'Everything in one place',
                            'intro' => 'What you offer, what you have made and how people can reach you, together on one site.',
                            'columns' => 3,
                            'items' => [
                                ['icon' => 'layers', 'title' => 'Pages that fit what you do', 'description' => 'Home, about, services and landing pages, built from sections designed to work together.'],
                                ['icon' => 'globe', 'title' => 'Right on every screen', 'description' => 'Phones, tablets and desktops all get a layout made for them.'],
                                ['icon' => 'book-open', 'title' => 'News and stories', 'description' => 'Updates, announcements and articles, organised by topic.'],
                                ['icon' => 'message-circle', 'title' => 'Easy to reach', 'description' => 'Contact forms that bring enquiries straight to you.'],
                                ['icon' => 'zap', 'title' => 'Quick to load', 'description' => 'Lightweight pages that stay fast on any connection.'],
                                ['icon' => 'shield-check', 'title' => 'Safe by default', 'description' => 'Protected accounts and careful handling of every upload.'],
                            ],
                        ], 'settings' => ['anchor' => 'services', 'background' => 'muted']],
                        ['type' => 'feature_grid', 'data' => [
                            'heading' => 'One site, many uses',
                            'intro' => 'Start with what you need today and add more as you grow.',
                            'columns' => 2,
                            'items' => [
                                ['icon' => 'briefcase', 'title' => 'Businesses and services', 'description' => 'Explain what you offer, introduce your team and take enquiries.'],
                                ['icon' => 'camera', 'title' => 'Studios and creatives', 'description' => 'Show your portfolio with galleries and project stories.'],
                                ['icon' => 'rocket', 'title' => 'Products and memberships', 'description' => 'Launch something new and offer plans to your community.'],
                                ['icon' => 'smile', 'title' => 'Personal sites', 'description' => 'Share your story, your writing and the work you care about.'],
                            ],
                        ], 'settings' => ['anchor' => 'uses']],
                        ['type' => 'call_to_action', 'data' => [
                            'variant' => 'split',
                            'heading' => 'Ready when you are',
                            'text' => 'Create an account in a minute, or sign in if you have been here before.',
                            'buttons' => [
                                ['label' => 'Create an account', 'url' => '/register', 'style' => 'primary'],
                                ['label' => 'Log in', 'url' => '/login', 'style' => 'outline'],
                            ],
                        ], 'settings' => ['anchor' => 'contact', 'background' => 'dark']],
                    ],
                ],
            ],
            'design' => [
                'header' => [
                    'layout' => 'logo_left',
                    'menu' => '@menu:main',
                    'show_login' => true,
                    'show_register' => true,
                ],
                'footer' => [
                    'description' => 'A flexible website for businesses, portfolios, products and personal brands.',
                    'columns' => [['heading' => 'Explore', 'menu' => '@menu:main']],
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->anchorLink('about', 'About'),
                        $this->anchorLink('services', 'Services'),
                        $this->anchorLink('uses', 'Who it is for'),
                        $this->anchorLink('contact', 'Contact'),
                    ]],
                ],
            ],
        ];
    }

    /**
     * A menu link to a section of the homepage.
     *
     * @return array<string, mixed>
     */
    private function anchorLink(string $anchor, string $label): array
    {
        return ['type' => 'anchor', 'label' => $label, 'anchor' => $anchor, 'target' => null, 'children' => []];
    }
}
