<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A charity's or community group's site: mission, programmes, news and volunteering.
 */
final class NonprofitTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'nonprofit';
    }

    public function name(): string
    {
        return 'Nonprofit website';
    }

    public function description(): string
    {
        return 'For charities, churches and community groups: your mission, programmes, news and volunteering.';
    }

    public function icon(): string
    {
        return 'heroicon-o-heart';
    }

    public function preset(): string
    {
        return 'clean';
    }

    public function definition(): array
    {
        $join = ['label' => 'Get involved', 'url' => '{page:involved}', 'style' => 'primary'];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'hero' => $this->artwork('together.jpg', '#166534', '#fde047', 'circles'),
                'mission' => $this->artwork('our-mission.jpg', '#9a3412', '#fdba74', 'waves'),
                'news' => $this->artwork('open-day.jpg', '#1e40af', '#93c5fd', 'blocks'),
            ],
            'forms' => [
                'volunteer' => ['name' => 'Volunteer', 'kind' => 'contact', 'success_message' => 'Thank you for offering to help. We will be in touch by email.'],
            ],
            'categories' => ['news' => 'News'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name}: what we do and how you can help.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'split', 'heading' => 'Small acts, done together', 'subheading' => 'Say what you change, for whom and where, in one sentence.', 'image_id' => '@media:hero', 'buttons' => [
                            $join,
                            ['label' => 'What we do', 'url' => '{page:programmes}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:mission', 'alt' => 'Abstract artwork', 'image_position' => 'right', 'eyebrow' => 'Our mission', 'heading' => 'Why {site:name} exists', 'text' => 'Describe the problem you saw, what you decided to do about it and what a good year looks like.', 'buttons' => []], 'settings' => ['background' => 'muted']],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'What we do', 'columns' => 3, 'items' => [
                            ['icon' => 'heart', 'title' => 'First programme', 'description' => 'Who it helps, and how often it runs.', 'link_label' => 'More about it', 'link_url' => '{page:programmes}'],
                            ['icon' => 'users', 'title' => 'Second programme', 'description' => 'What people do there, and what they take home.', 'link_label' => 'More about it', 'link_url' => '{page:programmes}'],
                            ['icon' => 'leaf', 'title' => 'Third programme', 'description' => 'How someone can join in.', 'link_label' => 'More about it', 'link_url' => '{page:programmes}'],
                        ]]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'News', 'source' => 'latest', 'count' => 3, 'show_more_link' => true]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'centered', 'heading' => 'Lend a hand', 'text' => 'An hour a month makes a difference.', 'buttons' => [$join]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'programmes' => [
                    'title' => 'What we do',
                    'slug' => 'what-we-do',
                    'seo' => ['description' => 'Our programmes, and who they are for.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'What we do', 'subheading' => 'Our programmes, and who they are for.', 'buttons' => []]],
                        $this->richText(
                            $this->heading('First programme'),
                            $this->paragraph('When and where it happens, who can come and what it costs, if anything.'),
                            $this->heading('Second programme'),
                            $this->paragraph('Describe a typical session so newcomers know what to expect.'),
                            $this->heading('Third programme'),
                            $this->paragraph('Say how to sign up, and who to ask.'),
                        ),
                    ],
                ],
                'involved' => [
                    'title' => 'Get involved',
                    'slug' => 'get-involved',
                    'seo' => ['description' => 'Volunteer, spread the word or get in touch.'],
                    'blocks' => [
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Ways to help', 'columns' => 3, 'items' => [
                            ['icon' => 'clock', 'title' => 'Give time', 'description' => 'What volunteers do, and how much time it takes.'],
                            ['icon' => 'gift', 'title' => 'Give things', 'description' => 'What you need now, and where to bring it.'],
                            ['icon' => 'message-circle', 'title' => 'Tell someone', 'description' => 'Share a story, or invite a friend.'],
                        ]]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:volunteer', 'heading' => 'Offer to help', 'intro' => 'Tell us a little about yourself and when you are free.']],
                        ['type' => 'contact_details', 'data' => ['heading' => 'Contact', 'source' => 'site']],
                    ],
                ],
            ],
            'posts' => [
                'open' => [
                    'title' => 'Come to our next open day',
                    'slug' => 'open-day',
                    'excerpt' => 'A sample news post: say when, where and who is welcome.',
                    'featured_image_id' => '@media:news',
                    'category_ids' => ['@category:news'],
                    'blocks' => [$this->richText($this->paragraph('This is a sample news post. Use it for events, thank-yous and changes people should know about.'))],
                ],
            ],
            'design' => [
                'header' => ['layout' => 'logo_left', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Get involved', 'url' => '{page:involved}'], 'show_login' => false],
                'footer' => ['description' => 'Small acts, done together.', 'columns' => [['heading' => 'About', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('programmes', 'What we do'),
                        $this->blogLink('News'),
                        $this->pageLink('involved', 'Get involved'),
                    ]],
                ],
            ],
        ];
    }
}
