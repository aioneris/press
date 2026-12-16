<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A designer's, photographer's or studio's site: selected work up front,
 * services, an about page and a way to get in touch.
 */
final class PortfolioTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'portfolio';
    }

    public function name(): string
    {
        return 'Portfolio website';
    }

    public function description(): string
    {
        return 'For designers, photographers and studios: selected work, services, about and contact.';
    }

    public function icon(): string
    {
        return 'heroicon-o-photo';
    }

    public function preset(): string
    {
        return 'minimal';
    }

    public function definition(): array
    {
        // Illustrations drawn for the sample site, in resources/demo/portfolio.
        $projects = [
            ['key' => 'p1', 'title' => 'Harbour Coffee', 'category' => 'Branding', 'description' => 'Identity and packaging for a neighbourhood roaster.', 'alt' => 'Illustration of Harbour Coffee bags and a takeaway cup with an anchor logo, and a barista pouring coffee'],
            ['key' => 'p2', 'title' => 'Field Notes App', 'category' => 'Digital', 'description' => 'Interface design for a note-taking app for researchers.', 'alt' => 'Illustration of a phone showing notes, a map and a checklist, held up by a researcher with a notebook'],
            ['key' => 'p3', 'title' => 'North Gallery', 'category' => 'Branding', 'description' => 'Visual identity and signage for a contemporary gallery.', 'alt' => 'Illustration of a gallery wall with abstract paintings, a North sign and two visitors'],
            ['key' => 'p4', 'title' => 'Open Kitchen', 'category' => 'Print', 'description' => 'A cookbook designed to lie flat on the counter.', 'alt' => 'Illustration of an open cookbook on a kitchen counter with herbs, tomatoes and a wooden spoon'],
            ['key' => 'p5', 'title' => 'Tidewater Festival', 'category' => 'Print', 'description' => 'Posters and programme for a coastal music festival.', 'alt' => 'Illustration of Tidewater festival posters on a wall and a musician playing guitar'],
            ['key' => 'p6', 'title' => 'Ledger', 'category' => 'Digital', 'description' => 'Website and product design for a bookkeeping service.', 'alt' => 'Illustration of a bookkeeper pointing at charts on a laptop dashboard'],
        ];

        $media = ['studio' => ['file' => 'studio.jpg', 'source' => 'demo/portfolio/studio.jpg', 'alt' => 'Illustration of two designers at work in a bright studio']];

        foreach ($projects as $project) {
            $file = str($project['title'])->slug().'.jpg';
            $media[$project['key']] = ['file' => $file, 'source' => "demo/portfolio/{$file}", 'alt' => $project['alt']];
        }

        $work = array_map(fn (array $project) => [
            'media_id' => "@media:{$project['key']}",
            'title' => $project['title'],
            'category' => $project['category'],
            'description' => $project['description'],
        ], $projects);

        $talk = ['label' => 'Start a project', 'url' => '{page:contact}', 'style' => 'primary'];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => $media,
            'forms' => [
                'enquiry' => ['name' => 'Project enquiry', 'kind' => 'enquiry', 'success_message' => 'Thank you. I will be in touch within two working days.'],
            ],
            'categories' => ['journal' => 'Journal'],
            'tags' => ['process' => 'Process'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'seo' => ['description' => 'Independent design studio for brands, print and digital products.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Design that feels considered', 'subheading' => 'An independent studio for identities, print and digital products.', 'buttons' => [
                            ['label' => 'See the work', 'url' => '#work', 'style' => 'primary'],
                            ['label' => 'About the studio', 'url' => '{page:about}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'portfolio', 'data' => ['heading' => 'Selected work', 'columns' => 3, 'filters' => true, 'projects' => $work], 'settings' => ['anchor' => 'work']],
                        ['type' => 'services', 'data' => ['heading' => 'What I do', 'columns' => 3, 'items' => [
                            ['icon' => 'palette', 'title' => 'Brand identity', 'description' => 'Names, logos, type and colour that work everywhere.'],
                            ['icon' => 'book-open', 'title' => 'Print', 'description' => 'Books, posters and packaging people keep.'],
                            ['icon' => 'code', 'title' => 'Digital', 'description' => 'Websites and product interfaces that are a pleasure to use.'],
                        ]], 'settings' => ['background' => 'muted']],
                        ['type' => 'testimonials', 'data' => ['variant' => 'featured', 'items' => [
                            ['quote' => 'Calm, thoughtful and quick. The new identity has changed how customers see us.', 'name' => 'Maya Chen', 'position' => 'Founder', 'company' => 'Sample client'],
                        ]]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'split', 'heading' => 'Have a project in mind?', 'text' => 'I take on a small number of projects each season. Tell me about yours.', 'buttons' => [$talk]]],
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'seo' => ['description' => 'About the studio and how we work together.'],
                    'blocks' => [
                        ['type' => 'image_text', 'data' => [
                            'media_id' => '@media:studio', 'alt' => 'Illustration of designers at work in a bright studio', 'image_position' => 'left',
                            'eyebrow' => 'About', 'heading' => 'A one-person studio, on purpose',
                            'text' => 'I have worked with cafés, galleries, publishers and start-ups for over ten years. Staying small means you work with me directly, from the first sketch to the final file.',
                            'buttons' => [$talk],
                        ]],
                        ['type' => 'stats', 'data' => ['animate' => true, 'items' => [
                            ['value' => '10', 'suffix' => '+', 'label' => 'Years'],
                            ['value' => '80', 'suffix' => '+', 'label' => 'Projects'],
                            ['value' => '6', 'label' => 'Awards'],
                        ]], 'settings' => ['alignment' => 'center']],
                        $this->richText(
                            $this->heading('How a project works'),
                            $this->bullets(['A short call to understand what you need.', 'A written proposal with a fixed price.', 'Two rounds of ideas, then refinement.', 'Final files and a simple guide to using them.']),
                        ),
                    ],
                ],
                'contact' => [
                    'title' => 'Contact',
                    'slug' => 'contact',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Tell me about your project.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:enquiry', 'heading' => 'Tell me about your project', 'intro' => 'A few lines is plenty. I reply within two working days.']],
                        ['type' => 'social_links', 'data' => ['variant' => 'icons', 'heading' => 'Elsewhere', 'source' => 'site']],
                    ],
                ],
            ],
            'posts' => [
                'process' => [
                    'title' => 'Why I start every project on paper',
                    'slug' => 'why-i-start-on-paper',
                    'excerpt' => 'A pencil is still the fastest way to think through an idea.',
                    'featured_image_id' => '@media:p4',
                    'category_ids' => ['@category:journal'],
                    'tag_ids' => ['@tag:process'],
                    'blocks' => [$this->richText(
                        $this->paragraph('Screens invite polish too early. Paper keeps ideas rough, quick and cheap to throw away.'),
                        $this->heading('Twenty sketches, then one'),
                        $this->paragraph('I aim for twenty small sketches before I open any software. Most are bad. That is the point.'),
                    )],
                ],
            ],
            'design' => [
                'header' => [
                    'layout' => 'minimal',
                    'menu' => '@menu:main',
                    'primary_cta' => ['label' => 'Start a project', 'url' => '{page:contact}'],
                    'show_login' => false,
                    'show_search' => false,
                ],
                'footer' => [
                    'description' => 'Independent design studio.',
                    'columns' => [['heading' => 'Studio', 'menu' => '@menu:main']],
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        ['type' => 'anchor', 'label' => 'Work', 'target' => '@page:home', 'anchor' => 'work', 'children' => []],
                        $this->pageLink('about', 'About'),
                        $this->blogLink('Journal'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                ],
            ],
        ];
    }
}
