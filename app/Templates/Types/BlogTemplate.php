<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A writer's or publication's site: the blog is the centre, with sections,
 * an about page and a newsletter sign-up.
 */
final class BlogTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'blog';
    }

    public function name(): string
    {
        return 'Editorial blog';
    }

    public function description(): string
    {
        return 'For writers and publications: featured stories, sections, an about page and a newsletter.';
    }

    public function icon(): string
    {
        return 'heroicon-o-newspaper';
    }

    public function preset(): string
    {
        return 'editorial';
    }

    public function definition(): array
    {
        $story = fn (string $intro, string $heading, string $body, string $closing) => [
            $this->richText(
                $this->paragraph($intro),
                $this->heading($heading),
                $this->paragraph($body),
                $this->quote('Write the way you speak, then cut a third.'),
                $this->paragraph($closing),
            ),
        ];

        return [
            'features' => ['features.blog' => true, 'features.newsletter' => true, 'features.contact_forms' => true],
            'media' => [
                'cover1' => ['file' => 'slow-mornings.jpg', 'alt' => 'Abstract artwork in warm orange tones', 'colors' => ['#9a3412', '#fbbf24'], 'shape' => 'waves'],
                'cover2' => ['file' => 'city-walks.jpg', 'alt' => 'Abstract artwork in deep green tones', 'colors' => ['#14532d', '#84cc16'], 'shape' => 'blocks'],
                'cover3' => ['file' => 'reading-list.jpg', 'alt' => 'Abstract artwork in plum tones', 'colors' => ['#581c87', '#f472b6'], 'shape' => 'circles'],
                'cover4' => ['file' => 'kitchen-notes.jpg', 'alt' => 'Abstract artwork in red tones', 'colors' => ['#7f1d1d', '#fb923c'], 'shape' => 'circles'],
                'cover5' => ['file' => 'small-tools.jpg', 'alt' => 'Abstract artwork in slate tones', 'colors' => ['#1e293b', '#94a3b8'], 'shape' => 'blocks'],
            ],
            'forms' => [
                'newsletter' => ['name' => 'Newsletter', 'kind' => 'newsletter', 'success_message' => 'Thanks for subscribing. Check your inbox to confirm.'],
                'contact' => ['name' => 'Write to the editor', 'kind' => 'contact', 'success_message' => 'Thank you for writing. I read every message.'],
            ],
            'categories' => ['essays' => 'Essays', 'culture' => 'Culture', 'notes' => 'Notes'],
            'tags' => ['books' => 'Books', 'cities' => 'Cities', 'food' => 'Food', 'craft' => 'Craft'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'seo' => ['description' => 'Essays, notes and recommendations, published every week.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Slow writing for fast times', 'subheading' => 'Essays, notes and recommendations, published every Sunday.', 'buttons' => [
                            ['label' => 'Start reading', 'url' => '/blog', 'style' => 'primary'],
                            ['label' => 'Subscribe', 'url' => '#subscribe', 'style' => 'outline'],
                        ]]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'Featured', 'source' => 'featured', 'count' => 3, 'show_more_link' => false]],
                        ['type' => 'post_list', 'data' => ['variant' => 'list', 'heading' => 'Latest', 'source' => 'latest', 'count' => 6, 'show_more_link' => true]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:newsletter', 'heading' => 'Get the Sunday letter', 'intro' => 'One email a week. No ads, and you can leave whenever you like.'], 'settings' => ['anchor' => 'subscribe', 'background' => 'muted', 'width' => 'narrow']],
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Who writes here and why.'],
                    'blocks' => [
                        $this->richText(
                            $this->paragraph('This is a small, independent publication about the things that make ordinary days better: books, food, cities and the craft of doing things well.'),
                            $this->heading('Who writes here'),
                            $this->paragraph('I am a writer and editor. I started this site to have somewhere to think out loud, without an algorithm deciding who gets to read it.'),
                            $this->heading('How it works'),
                            $this->bullets(['A new essay every Sunday.', 'Short notes in between.', 'No sponsored posts, ever.']),
                        ),
                        ['type' => 'author', 'data' => ['heading' => 'The editor', 'name' => 'Your name', 'role' => 'Writer and editor', 'bio' => 'Write a line or two about yourself here.', 'link_label' => 'Write to me', 'link_url' => '{page:contact}']],
                    ],
                ],
                'contact' => [
                    'title' => 'Contact',
                    'slug' => 'contact',
                    'template' => 'narrow',
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:contact', 'heading' => 'Write to the editor', 'intro' => 'Story ideas, corrections or just hello.']],
                    ],
                ],
            ],
            'posts' => [
                'mornings' => [
                    'title' => 'In praise of slow mornings',
                    'slug' => 'in-praise-of-slow-mornings',
                    'excerpt' => 'The first hour of the day sets the tone for the rest. What happens when you stop rushing it?',
                    'featured_image_id' => '@media:cover1',
                    'category_ids' => ['@category:essays'],
                    'tag_ids' => ['@tag:craft'],
                    'featured' => true,
                    'blocks' => $story('For a month I left my phone in another room until nine.', 'What changed', 'The mornings felt longer. Not because they were, but because nothing was competing for them.', 'I have kept the habit, mostly. Some days are still a rush, and that is fine.'),
                ],
                'walks' => [
                    'title' => 'A city is best read on foot',
                    'slug' => 'a-city-is-best-read-on-foot',
                    'excerpt' => 'Notes from a year of walking somewhere new every weekend.',
                    'featured_image_id' => '@media:cover2',
                    'category_ids' => ['@category:culture'],
                    'tag_ids' => ['@tag:cities'],
                    'featured' => true,
                    'blocks' => $story('You cannot see a street from a bus window. You have to walk it.', 'The rules', 'No maps for the first hour. Turn towards anything that looks interesting. Stop for coffee somewhere you have never been.', 'Fifty-two walks later, I know my own city better than any I have visited.'),
                ],
                'reading' => [
                    'title' => 'Five books for a long winter',
                    'slug' => 'five-books-for-a-long-winter',
                    'excerpt' => 'Big, absorbing novels that reward a dark evening and a warm drink.',
                    'featured_image_id' => '@media:cover3',
                    'category_ids' => ['@category:culture'],
                    'tag_ids' => ['@tag:books'],
                    'featured' => true,
                    'blocks' => $story('Winter is for books you can disappear into.', 'How I chose them', 'Each one is long, each one is worth it, and none of them is new. Good books do not expire.', 'Tell me what you would add to the list.'),
                ],
                'kitchen' => [
                    'title' => 'Notes from a small kitchen',
                    'slug' => 'notes-from-a-small-kitchen',
                    'excerpt' => 'Cooking well with two rings, one pan and not much counter space.',
                    'featured_image_id' => '@media:cover4',
                    'category_ids' => ['@category:notes'],
                    'tag_ids' => ['@tag:food'],
                    'blocks' => $story('A small kitchen forces good habits.', 'Clean as you go', 'There is no other option. The result is a calmer cook and a better meal.', 'Next week: the one pan I would keep if I could keep only one.'),
                ],
                'tools' => [
                    'title' => 'The small tools that last',
                    'slug' => 'the-small-tools-that-last',
                    'excerpt' => 'A pencil, a notebook, a good knife. Why simple tools outlive clever ones.',
                    'featured_image_id' => '@media:cover5',
                    'category_ids' => ['@category:essays'],
                    'tag_ids' => ['@tag:craft'],
                    'blocks' => $story('The tools I use most are the ones I think about least.', 'Simple wins', 'Nothing to charge, nothing to update and nothing to break. They do one thing and get out of the way.', 'What are yours?'),
                ],
            ],
            'design' => [
                'header' => [
                    'layout' => 'centered',
                    'menu' => '@menu:main',
                    'primary_cta' => ['label' => 'Subscribe', 'url' => '/#subscribe'],
                    'show_login' => false,
                ],
                'footer' => [
                    'description' => 'Essays, notes and recommendations, published every Sunday.',
                    'columns' => [
                        ['heading' => 'Sections', 'menu' => '@menu:sections'],
                        ['heading' => 'About', 'menu' => '@menu:about'],
                    ],
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->categoryLink('essays', 'Essays'),
                        $this->categoryLink('culture', 'Culture'),
                        $this->categoryLink('notes', 'Notes'),
                        $this->pageLink('about', 'About'),
                    ]],
                    'sections' => ['name' => 'Sections', 'items' => [
                        $this->blogLink('All stories'),
                        $this->categoryLink('essays', 'Essays'),
                        $this->categoryLink('culture', 'Culture'),
                        $this->categoryLink('notes', 'Notes'),
                    ]],
                    'about' => ['name' => 'About', 'items' => [
                        $this->pageLink('about', 'About'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                ],
            ],
        ];
    }
}
