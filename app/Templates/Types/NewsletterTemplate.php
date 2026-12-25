<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A newsletter's site: a sign-up page, what readers receive and the archive.
 */
final class NewsletterTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'newsletter';
    }

    public function name(): string
    {
        return 'Newsletter';
    }

    public function description(): string
    {
        return 'For a newsletter: a page that gets sign-ups, what readers receive, and an archive of past issues.';
    }

    public function icon(): string
    {
        return 'heroicon-o-envelope';
    }

    public function preset(): string
    {
        return 'editorial';
    }

    public function definition(): array
    {
        $issue = fn (int $number, string $title, string $slug, string $excerpt) => [
            'title' => $title,
            'slug' => $slug,
            'excerpt' => $excerpt,
            'category_ids' => ['@category:issues'],
            'blocks' => [$this->richText(
                $this->paragraph("This is sample issue {$number}. Replace it with the first issue you send."),
                $this->heading('One big thing'),
                $this->paragraph('The story of the week, and why it matters to your readers.'),
                $this->heading('Three small things'),
                $this->bullets(['A link worth opening.', 'A number worth knowing.', 'A question for readers to answer.']),
            )],
        ];
        $signup = ['form_id' => '@form:newsletter', 'heading' => 'Get the next issue', 'intro' => 'Leave your email address. You can unsubscribe whenever you like.'];

        return [
            'features' => ['features.blog' => true, 'features.newsletter' => true, 'features.contact_forms' => true],
            'media' => [
                'about' => $this->artwork('the-writer.jpg', '#1e3a8a', '#fbbf24', 'waves'),
            ],
            'forms' => [
                'newsletter' => ['name' => 'Newsletter', 'kind' => 'newsletter', 'success_message' => 'Thanks for subscribing. Check your inbox to confirm.'],
                'contact' => ['name' => 'Reply to the editor', 'kind' => 'contact', 'success_message' => 'Thank you for writing.'],
            ],
            'categories' => ['issues' => 'Issues'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name}: a newsletter. Read past issues and subscribe.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'One good email a week', 'subheading' => 'What happened, why it matters and what to do about it.', 'buttons' => [
                            ['label' => 'Subscribe', 'url' => '#subscribe', 'style' => 'primary'],
                            ['label' => 'Read past issues', 'url' => '/blog', 'style' => 'outline'],
                        ]]],
                        ['type' => 'form', 'data' => $signup, 'settings' => ['anchor' => 'subscribe', 'background' => 'muted', 'width' => 'narrow']],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'What you get', 'columns' => 3, 'items' => [
                            ['icon' => 'mail', 'title' => 'Every week', 'description' => 'Say which day it arrives, and keep to it.'],
                            ['icon' => 'clock', 'title' => 'Five minutes', 'description' => 'Short enough to finish with a coffee.'],
                            ['icon' => 'book-open', 'title' => 'The archive', 'description' => 'Past issues stay here to read again.'],
                        ]]],
                        ['type' => 'post_list', 'data' => ['variant' => 'list', 'heading' => 'Past issues', 'source' => 'latest', 'count' => 5, 'show_more_link' => true]],
                        ['type' => 'faq', 'data' => ['heading' => 'Before you subscribe', 'items' => [
                            ['question' => 'Who writes it?', 'answer' => 'Introduce yourself in two sentences.'],
                            ['question' => 'Will you share my address?', 'answer' => 'Say what you do with email addresses, and what you never do.'],
                            ['question' => 'How do I stop it?', 'answer' => 'Every email has an unsubscribe link.'],
                        ]], 'settings' => ['background' => 'muted']],
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'seo' => ['description' => 'Who writes {site:name}, and why.'],
                    'blocks' => [
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:about', 'alt' => 'Abstract artwork', 'image_position' => 'left', 'eyebrow' => 'About', 'heading' => 'Who writes {site:name}', 'text' => 'Tell readers what you know about the subject, why you started and what they can expect from you.', 'buttons' => [['label' => 'Subscribe', 'url' => '/#subscribe', 'style' => 'primary']]]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:contact', 'heading' => 'Reply to the editor', 'intro' => 'Tips, corrections and questions.']],
                    ],
                ],
            ],
            'posts' => [
                'one' => $issue(1, 'Issue 1: where to begin', 'issue-1', 'A sample first issue: what this newsletter is about.'),
                'two' => $issue(2, 'Issue 2: what changed', 'issue-2', 'A sample second issue, with one big story.'),
                'three' => $issue(3, 'Issue 3: your questions', 'issue-3', 'A sample issue that answers readers.'),
            ],
            'design' => [
                'header' => ['layout' => 'logo_left', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Subscribe', 'url' => '/#subscribe'], 'show_login' => false],
                'footer' => ['description' => 'One good email a week.', 'columns' => [['heading' => 'Newsletter', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [$this->blogLink('Past issues'), $this->pageLink('about', 'About')]],
                ],
            ],
        ];
    }
}
