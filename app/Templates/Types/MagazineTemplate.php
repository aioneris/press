<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A publication with sections: a cover story, features, interviews, reviews and pitches.
 */
final class MagazineTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'magazine';
    }

    public function name(): string
    {
        return 'Online magazine';
    }

    public function description(): string
    {
        return 'For publications with several sections: a cover story, features, interviews and reviews.';
    }

    public function icon(): string
    {
        return 'heroicon-o-book-open';
    }

    public function preset(): string
    {
        return 'editorial';
    }

    public function definition(): array
    {
        $story = fn (string $title, string $slug, string $excerpt, string $cover, string $section, bool $featured = false) => [
            'title' => $title,
            'slug' => $slug,
            'excerpt' => $excerpt,
            'featured_image_id' => "@media:{$cover}",
            'category_ids' => ["@category:{$section}"],
            'featured' => $featured,
            'blocks' => [$this->richText(
                $this->paragraph($excerpt),
                $this->heading('Start with a scene'),
                $this->paragraph('This is a sample story. Open with a person in a place, then say why it matters. Replace this text with your own.'),
                $this->heading('End with a question'),
                $this->paragraph('Leave readers with something to think about, and a link to what they should read next.'),
            )],
        ];

        return [
            'features' => ['features.blog' => true, 'features.newsletter' => true, 'features.contact_forms' => true],
            'media' => [
                'c1' => $this->artwork('cover-story.jpg', '#7f1d1d', '#fca5a5', 'blocks'),
                'c2' => $this->artwork('interview.jpg', '#1e3a8a', '#93c5fd', 'circles'),
                'c3' => $this->artwork('feature.jpg', '#14532d', '#86efac', 'waves'),
                'c4' => $this->artwork('review.jpg', '#713f12', '#fde047', 'blocks'),
                'c5' => $this->artwork('photo-essay.jpg', '#4c1d95', '#c4b5fd', 'circles'),
                'c6' => $this->artwork('opinion.jpg', '#0f172a', '#94a3b8', 'waves'),
            ],
            'forms' => [
                'newsletter' => ['name' => 'Newsletter', 'kind' => 'newsletter', 'success_message' => 'Thanks for subscribing. Check your inbox to confirm.'],
                'pitch' => ['name' => 'Pitches and letters', 'kind' => 'contact', 'success_message' => 'Thank you. An editor will read it.'],
            ],
            'categories' => ['features' => 'Features', 'interviews' => 'Interviews', 'reviews' => 'Reviews'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name}: features, interviews and reviews.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'background_image', 'heading' => 'Stories worth slowing down for', 'subheading' => 'Features, interviews and reviews from people who care about the subject.', 'image_id' => '@media:c1', 'buttons' => [
                            ['label' => 'Read the cover story', 'url' => '{post:cover}', 'style' => 'primary'],
                            ['label' => 'Subscribe', 'url' => '#subscribe', 'style' => 'outline'],
                        ]]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'Editor’s picks', 'source' => 'featured', 'count' => 3, 'show_more_link' => false]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'Interviews', 'source' => 'category', 'category_id' => '@category:interviews', 'count' => 3, 'show_more_link' => true], 'settings' => ['background' => 'muted']],
                        ['type' => 'post_list', 'data' => ['variant' => 'list', 'heading' => 'Reviews', 'source' => 'category', 'category_id' => '@category:reviews', 'count' => 4, 'show_more_link' => true]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:newsletter', 'heading' => 'Get new stories by email', 'intro' => 'You can unsubscribe whenever you like.'], 'settings' => ['anchor' => 'subscribe', 'background' => 'muted', 'width' => 'narrow']],
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'template' => 'narrow',
                    'seo' => ['description' => 'What we publish, and who makes it.'],
                    'blocks' => [
                        $this->richText(
                            $this->paragraph('Say what {site:name} covers, who it is for and why it exists.'),
                            $this->heading('Who makes it'),
                            $this->paragraph('Introduce the editors and regular writers here.'),
                            $this->heading('How we work'),
                            $this->bullets(['How you choose stories.', 'How you correct mistakes.', 'How you are paid for.']),
                        ),
                    ],
                ],
                'write' => [
                    'title' => 'Write for us',
                    'slug' => 'write-for-us',
                    'template' => 'narrow',
                    'seo' => ['description' => 'How to pitch a story.'],
                    'blocks' => [
                        $this->richText(
                            $this->heading('What we look for'),
                            $this->paragraph('Tell writers what makes a good pitch, how long stories are, and what you pay.'),
                        ),
                        ['type' => 'form', 'data' => ['form_id' => '@form:pitch', 'heading' => 'Send a pitch', 'intro' => 'Three sentences and a link to something you have written.']],
                    ],
                ],
            ],
            'posts' => [
                'cover' => $story('The town that kept its clock', 'the-town-that-kept-its-clock', 'A sample cover story about the people who mend old things.', 'c1', 'features', true),
                'talk' => $story('In conversation: a maker at work', 'a-maker-at-work', 'A sample interview about doing one thing for a long time.', 'c2', 'interviews', true),
                'river' => $story('Following the river home', 'following-the-river-home', 'A sample feature about a journey on foot.', 'c3', 'features', true),
                'book' => $story('Review: a book worth lending', 'a-book-worth-lending', 'A sample review, short and honest.', 'c4', 'reviews'),
                'show' => $story('Review: a small show with big ideas', 'a-small-show', 'A sample exhibition review.', 'c5', 'reviews'),
                'voice' => $story('In conversation: finding a voice', 'finding-a-voice', 'A sample interview about starting late.', 'c6', 'interviews'),
            ],
            'design' => [
                'header' => ['layout' => 'centered', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Subscribe', 'url' => '/#subscribe'], 'show_login' => false, 'show_search' => true],
                'footer' => ['description' => 'Features, interviews and reviews.', 'columns' => [['heading' => 'Sections', 'menu' => '@menu:main'], ['heading' => 'Magazine', 'menu' => '@menu:about']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->categoryLink('features', 'Features'),
                        $this->categoryLink('interviews', 'Interviews'),
                        $this->categoryLink('reviews', 'Reviews'),
                        $this->pageLink('about', 'About'),
                    ]],
                    'about' => ['name' => 'About', 'items' => [
                        $this->pageLink('about', 'About'),
                        $this->pageLink('write', 'Write for us'),
                    ]],
                ],
            ],
        ];
    }
}
