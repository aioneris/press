<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * Guides by topic, with a glossary, common questions and a way to ask.
 */
final class KnowledgeTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'knowledge';
    }

    public function name(): string
    {
        return 'Knowledge hub';
    }

    public function description(): string
    {
        return 'For guides and how-tos: articles by topic, a glossary, common questions and a way to ask.';
    }

    public function icon(): string
    {
        return 'heroicon-o-academic-cap';
    }

    public function preset(): string
    {
        return 'clean';
    }

    public function definition(): array
    {
        $guide = fn (string $title, string $slug, string $excerpt, string $topic, bool $featured = false) => [
            'title' => $title,
            'slug' => $slug,
            'excerpt' => $excerpt,
            'category_ids' => ["@category:{$topic}"],
            'featured' => $featured,
            'blocks' => [$this->richText(
                $this->paragraph($excerpt),
                $this->heading('Before you start'),
                $this->bullets(['What the reader needs.', 'How long it takes.', 'Who should not do this alone.']),
                $this->heading('Step by step'),
                $this->paragraph('This is a sample guide. Write one step per paragraph, and say how the reader knows it worked.'),
                $this->heading('If something goes wrong'),
                $this->paragraph('List the mistakes people make most, and how to put them right.'),
            )],
        ];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'hero' => $this->artwork('the-library.jpg', '#134e4a', '#5eead4', 'blocks'),
            ],
            'forms' => [
                'question' => ['name' => 'Ask a question', 'kind' => 'contact', 'success_message' => 'Thank you. If others need the answer too, we will write a guide.'],
            ],
            'categories' => ['basics' => 'Basics', 'guides' => 'How-to guides', 'reference' => 'Reference'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'seo' => ['description' => '{site:name}: plain-language guides, a glossary and answers.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'split', 'heading' => 'Clear answers, in plain language', 'subheading' => 'Guides you can follow, words explained and questions answered.', 'image_id' => '@media:hero', 'buttons' => [
                            ['label' => 'Browse the guides', 'url' => '/blog', 'style' => 'primary'],
                            ['label' => 'Ask a question', 'url' => '{page:ask}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'Start here', 'source' => 'featured', 'count' => 3, 'show_more_link' => false]],
                        ['type' => 'post_list', 'data' => ['variant' => 'list', 'heading' => 'How-to guides', 'source' => 'category', 'category_id' => '@category:guides', 'count' => 5, 'show_more_link' => true], 'settings' => ['background' => 'muted']],
                        ['type' => 'faq', 'data' => ['heading' => 'Common questions', 'items' => [
                            ['question' => 'Who are these guides for?', 'answer' => 'Say who you write for, and what they already know.'],
                            ['question' => 'How often are they checked?', 'answer' => 'Tell readers when you last went through them.'],
                            ['question' => 'Can I suggest a topic?', 'answer' => 'Yes. Use the Ask page.'],
                        ]]],
                    ],
                ],
                'glossary' => [
                    'title' => 'Glossary',
                    'slug' => 'glossary',
                    'template' => 'narrow',
                    'seo' => ['description' => 'The words we use, explained.'],
                    'blocks' => [
                        $this->richText(
                            $this->paragraph('Explain each word as you would to a friend.'),
                            $this->heading('A'),
                            $this->heading('A first term', 3),
                            $this->paragraph('What it means, in one sentence, with an example.'),
                            $this->heading('B'),
                            $this->heading('Another term', 3),
                            $this->paragraph('Say how it differs from the word people confuse it with.'),
                        ),
                    ],
                ],
                'ask' => [
                    'title' => 'Ask',
                    'slug' => 'ask',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Ask a question.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:question', 'heading' => 'Ask a question', 'intro' => 'Tell us what you are trying to do, and where you got stuck.']],
                    ],
                ],
            ],
            'posts' => [
                'begin' => $guide('Where to begin', 'where-to-begin', 'A sample guide for someone starting from nothing.', 'basics', true),
                'plan' => $guide('Make a simple plan', 'make-a-simple-plan', 'A sample guide to planning the first month.', 'guides', true),
                'check' => $guide('A checklist for every month', 'a-checklist-for-every-month', 'A sample reference page to come back to.', 'reference', true),
                'fix' => $guide('Fix the most common mistake', 'fix-the-most-common-mistake', 'A sample guide to a problem your readers often have.', 'guides'),
            ],
            'design' => [
                'header' => ['layout' => 'logo_left', 'menu' => '@menu:main', 'show_login' => false, 'show_search' => true],
                'footer' => ['description' => 'Plain-language guides and answers.', 'columns' => [['heading' => 'Topics', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->categoryLink('basics', 'Basics'),
                        $this->categoryLink('guides', 'How-to guides'),
                        $this->categoryLink('reference', 'Reference'),
                        $this->pageLink('glossary', 'Glossary'),
                        $this->pageLink('ask', 'Ask'),
                    ]],
                ],
            ],
        ];
    }
}
