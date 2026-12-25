<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * An agency's site: what it does, projects, how it works and enquiries.
 */
final class AgencyTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'agency';
    }

    public function name(): string
    {
        return 'Agency website';
    }

    public function description(): string
    {
        return 'For studios and agencies with a team: services, selected projects, how you work and new enquiries.';
    }

    public function icon(): string
    {
        return 'heroicon-o-rocket-launch';
    }

    public function preset(): string
    {
        return 'bold';
    }

    public function definition(): array
    {
        $brief = ['label' => 'Send a brief', 'url' => '{page:contact}', 'style' => 'primary'];
        $projects = [
            ['media_id' => '@media:p1', 'title' => 'Project one', 'category' => 'Brand', 'description' => 'What the client needed, and what changed once it launched.'],
            ['media_id' => '@media:p2', 'title' => 'Project two', 'category' => 'Web', 'description' => 'One sentence on the problem and one on the result.'],
            ['media_id' => '@media:p3', 'title' => 'Project three', 'category' => 'Campaign', 'description' => 'Where it ran, who it was for and what they did next.'],
            ['media_id' => '@media:p4', 'title' => 'Project four', 'category' => 'Web', 'description' => 'Replace these four with work you are proud of.'],
        ];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'hero' => $this->artwork('agency.jpg', '#1d4ed8', '#f97316', 'blocks'),
                'p1' => $this->artwork('project-one.jpg', '#be123c', '#fda4af', 'circles'),
                'p2' => $this->artwork('project-two.jpg', '#1e3a8a', '#38bdf8', 'waves'),
                'p3' => $this->artwork('project-three.jpg', '#c2410c', '#fde047', 'blocks'),
                'p4' => $this->artwork('project-four.jpg', '#065f46', '#6ee7b7', 'circles'),
                'studio' => $this->artwork('the-studio.jpg', '#312e81', '#f472b6', 'waves'),
            ],
            'forms' => [
                'brief' => ['name' => 'Project brief', 'kind' => 'enquiry', 'success_message' => 'Thank you. We have your brief and will reply by email.'],
            ],
            'categories' => ['thinking' => 'Thinking'],
            'tags' => ['process' => 'Process'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name} makes brands, websites and campaigns.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'background_image', 'heading' => 'Ideas that earn their keep', 'subheading' => 'We make brands, websites and campaigns for people with something worth saying.', 'image_id' => '@media:hero', 'buttons' => [
                            $brief,
                            ['label' => 'See our work', 'url' => '{page:work}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'portfolio', 'data' => ['heading' => 'Recent work', 'columns' => 2, 'filters' => false, 'projects' => $projects]],
                        ['type' => 'services', 'data' => ['heading' => 'What we do', 'columns' => 3, 'items' => [
                            ['icon' => 'palette', 'title' => 'Brand', 'description' => 'Names, identities and guidelines your team will really use.'],
                            ['icon' => 'code', 'title' => 'Web', 'description' => 'Websites that load fast, read well and are easy to look after.'],
                            ['icon' => 'zap', 'title' => 'Campaigns', 'description' => 'One clear idea, carried across every place people meet it.'],
                        ]], 'settings' => ['background' => 'muted']],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'How a project runs', 'columns' => 4, 'items' => [
                            ['title' => '1. Listen', 'description' => 'We learn your business before we suggest anything.'],
                            ['title' => '2. Shape', 'description' => 'One direction, explained in plain words.'],
                            ['title' => '3. Make', 'description' => 'You see real work every week, not slides.'],
                            ['title' => '4. Hand over', 'description' => 'Files, guides and training. It is yours.'],
                        ]]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'centered', 'heading' => 'Got something in mind?', 'text' => 'A few lines is enough to start.', 'buttons' => [$brief]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'work' => [
                    'title' => 'Work',
                    'slug' => 'work',
                    'seo' => ['description' => 'Selected projects by {site:name}.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Work', 'subheading' => 'Selected projects, and what each one was for.', 'buttons' => []]],
                        ['type' => 'portfolio', 'data' => ['columns' => 2, 'filters' => true, 'projects' => $projects]],
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'seo' => ['description' => 'Who we are and how we work.'],
                    'blocks' => [
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:studio', 'alt' => 'Abstract artwork', 'image_position' => 'right', 'eyebrow' => 'About', 'heading' => 'Meet {site:name}', 'text' => 'Say who you are here: when you started, what you are known for and the kind of client you do your best work with.', 'buttons' => [$brief]]],
                        ['type' => 'team', 'data' => ['heading' => 'The team', 'intro' => 'Introduce the people clients will work with.', 'columns' => 3, 'members' => [
                            ['name' => 'Your name', 'role' => 'Founder', 'bio' => 'A line or two about what you do.'],
                            ['name' => 'A colleague', 'role' => 'Design', 'bio' => 'Add a photo and a short introduction.'],
                            ['name' => 'Another colleague', 'role' => 'Development', 'bio' => 'Add as many people as you need.'],
                        ]]],
                    ],
                ],
                'contact' => [
                    'title' => 'Contact',
                    'slug' => 'contact',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Tell us about your project.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:brief', 'heading' => 'Send us a brief', 'intro' => 'What you need, when you need it and a rough budget, if you have one.']],
                    ],
                ],
            ],
            'posts' => [
                'brief' => [
                    'title' => 'How to write a brief we can say yes to',
                    'slug' => 'how-to-write-a-brief',
                    'excerpt' => 'Four questions that save everyone a week.',
                    'featured_image_id' => '@media:studio',
                    'category_ids' => ['@category:thinking'],
                    'tag_ids' => ['@tag:process'],
                    'blocks' => [$this->richText(
                        $this->paragraph('A good brief is short. It answers four questions and leaves the rest open.'),
                        $this->bullets(['What has to change?', 'Who needs to notice?', 'When does it matter by?', 'What can you spend?']),
                        $this->paragraph('Everything else is a conversation.'),
                    )],
                ],
            ],
            'design' => [
                'header' => ['layout' => 'split', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Send a brief', 'url' => '{page:contact}'], 'show_login' => false],
                'footer' => ['description' => 'Brands, websites and campaigns.', 'columns' => [['heading' => 'Agency', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('work', 'Work'),
                        $this->pageLink('about', 'About'),
                        $this->blogLink('Thinking'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                ],
            ],
        ];
    }
}
