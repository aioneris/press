<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * One person's site, and an online CV: introduction, experience, skills, writing and contact.
 */
final class PersonalTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'personal';
    }

    public function name(): string
    {
        return 'Personal website';
    }

    public function description(): string
    {
        return 'For one person: who you are, experience, skills, writing and how to reach you. Works as an online CV.';
    }

    public function icon(): string
    {
        return 'heroicon-o-user';
    }

    public function preset(): string
    {
        return 'minimal';
    }

    public function definition(): array
    {
        $hello = ['label' => 'Get in touch', 'url' => '{page:contact}', 'style' => 'primary'];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'portrait' => $this->artwork('portrait.jpg', '#334155', '#cbd5e1', 'circles'),
                'note' => $this->artwork('first-note.jpg', '#1e293b', '#94a3b8', 'waves'),
            ],
            'forms' => [
                'contact' => ['name' => 'Contact', 'kind' => 'contact', 'success_message' => 'Thank you for writing. I will reply by email.'],
            ],
            'categories' => ['notes' => 'Notes'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'seo' => ['description' => '{site:name}: who I am, what I do and how to reach me.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'split', 'heading' => 'Hello, and welcome', 'subheading' => 'Say what you do in one sentence, and who you do it for.', 'image_id' => '@media:portrait', 'buttons' => [
                            $hello,
                            ['label' => 'My experience', 'url' => '{page:experience}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'What I do', 'columns' => 3, 'items' => [
                            ['icon' => 'lightbulb', 'title' => 'First skill', 'description' => 'What you are best at, in words a stranger would understand.'],
                            ['icon' => 'layers', 'title' => 'Second skill', 'description' => 'Something people often ask you to help with.'],
                            ['icon' => 'users', 'title' => 'Third skill', 'description' => 'How you like to work with others.'],
                        ]], 'settings' => ['background' => 'muted']],
                        ['type' => 'post_list', 'data' => ['variant' => 'list', 'heading' => 'Latest notes', 'source' => 'latest', 'count' => 3, 'show_more_link' => true]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'split', 'heading' => 'Would you like to work together?', 'text' => 'Tell me what you are working on.', 'buttons' => [$hello]]],
                    ],
                ],
                'experience' => [
                    'title' => 'Experience',
                    'slug' => 'experience',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Work, education and skills.'],
                    'blocks' => [
                        $this->richText(
                            $this->heading('Work'),
                            $this->heading('Job title, organisation', 3),
                            $this->paragraph('Start year to now. What you are responsible for, and one thing you are proud of.'),
                            $this->heading('Earlier job title, organisation', 3),
                            $this->paragraph('Start year to end year. What changed because you were there.'),
                            $this->heading('Education'),
                            $this->paragraph('Course or qualification, school, year.'),
                            $this->heading('Skills'),
                            $this->bullets(['A tool or method you use every week.', 'A language you speak.', 'Something you teach other people.']),
                        ),
                    ],
                ],
                'contact' => [
                    'title' => 'Contact',
                    'slug' => 'contact',
                    'template' => 'narrow',
                    'seo' => ['description' => 'How to reach me.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:contact', 'heading' => 'Write to me', 'intro' => 'I read every message.']],
                        ['type' => 'social_links', 'data' => ['variant' => 'icons', 'heading' => 'Elsewhere', 'source' => 'site']],
                    ],
                ],
            ],
            'posts' => [
                'first' => [
                    'title' => 'A first note',
                    'slug' => 'a-first-note',
                    'excerpt' => 'Use notes for what you are learning, making or thinking about.',
                    'featured_image_id' => '@media:note',
                    'category_ids' => ['@category:notes'],
                    'blocks' => [$this->richText($this->paragraph('This is a sample note. Edit it, or delete it and write your own. Short is fine: a paragraph a week adds up.'))],
                ],
            ],
            'design' => [
                'header' => ['layout' => 'logo_left', 'menu' => '@menu:main', 'show_login' => false, 'show_search' => false],
                'footer' => ['description' => 'Thank you for visiting.', 'columns' => [['heading' => 'More', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('experience', 'Experience'),
                        $this->blogLink('Notes'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                ],
            ],
        ];
    }
}
