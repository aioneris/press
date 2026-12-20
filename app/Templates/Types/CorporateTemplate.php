<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A small professional-services company: services, team, case for trust,
 * news and a contact form.
 */
final class CorporateTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'corporate';
    }

    public function name(): string
    {
        return 'Corporate website';
    }

    public function description(): string
    {
        return 'For a company or practice: services, team, client stories, news and a contact form.';
    }

    public function icon(): string
    {
        return 'heroicon-o-building-office-2';
    }

    public function preset(): string
    {
        return 'clean';
    }

    public function definition(): array
    {
        $contact = ['label' => 'Talk to us', 'url' => '{page:contact}', 'style' => 'primary'];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'hero' => ['file' => 'office.jpg', 'alt' => 'Abstract artwork in blue tones', 'colors' => ['#1e3a8a', '#0ea5e9'], 'shape' => 'waves'],
                'team' => ['file' => 'team.jpg', 'alt' => 'Abstract artwork in teal tones', 'colors' => ['#0f766e', '#22d3ee'], 'shape' => 'circles'],
            ],
            'forms' => [
                'contact' => ['name' => 'Contact the team', 'kind' => 'enquiry', 'success_message' => 'Thank you. We have your message and will reply by email.'],
            ],
            'categories' => ['news' => 'News', 'insights' => 'Insights'],
            'tags' => ['strategy' => 'Strategy', 'operations' => 'Operations'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => 'Practical advice that helps growing companies plan, organise and deliver.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => [
                            'variant' => 'split',
                            'heading' => 'Clear advice for growing companies',
                            'subheading' => 'We help owners and leadership teams plan with confidence, run smoother operations and grow without the growing pains.',
                            'image_id' => '@media:hero',
                            'buttons' => [$contact, ['label' => 'Our services', 'url' => '{page:services}', 'style' => 'outline']],
                        ]],
                        ['type' => 'services', 'data' => ['heading' => 'How we help', 'intro' => 'Focused engagements with a clear scope, a fixed price and a named lead.', 'columns' => 3, 'items' => [
                            ['icon' => 'lightbulb', 'title' => 'Strategy', 'description' => 'A plan for the next three years that your whole team understands.', 'link_label' => 'Learn more', 'link_url' => '{page:services}'],
                            ['icon' => 'layers', 'title' => 'Operations', 'description' => 'Simpler processes, clearer roles and fewer things falling through the cracks.', 'link_label' => 'Learn more', 'link_url' => '{page:services}'],
                            ['icon' => 'bar-chart', 'title' => 'Finance', 'description' => 'Budgets, forecasts and reporting you can make decisions with.', 'link_label' => 'Learn more', 'link_url' => '{page:services}'],
                        ]]],
                        ['type' => 'image_text', 'data' => [
                            'media_id' => '@media:team', 'alt' => 'Abstract artwork in teal tones', 'image_position' => 'right',
                            'eyebrow' => 'About us', 'heading' => 'Who you will work with',
                            'text' => 'We work alongside your people, not over their heads, and we leave behind tools your team can keep using.',
                            'buttons' => [['label' => 'About us', 'url' => '{page:about}', 'style' => 'secondary']],
                        ]],
                        ['type' => 'post_list', 'data' => ['variant' => 'grid', 'heading' => 'Latest news', 'source' => 'latest', 'count' => 3, 'show_more_link' => true]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'centered', 'heading' => 'Ready to talk?', 'text' => 'Book a free 30-minute call. No obligation, just an honest conversation about where you are.', 'buttons' => [$contact]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'about' => [
                    'title' => 'About us',
                    'slug' => 'about',
                    'seo' => ['description' => 'Who we are, how we work and the people you will work with.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'About us', 'subheading' => 'Advice for owner-led companies.', 'buttons' => []]],
                        $this->richText(
                            $this->heading('Our story'),
                            $this->paragraph('Write your own story here: how the company started, what it does and who it is for. Add a Team block to introduce the people visitors will meet, and a Testimonials block once clients have given you their words and agreed that you may show them.'),
                            $this->heading('How we work'),
                            $this->bullets(['A named partner leads every engagement.', 'Fixed prices agreed before we start.', 'We hand over everything we build.']),
                        ),
                    ],
                ],
                'services' => [
                    'title' => 'Services',
                    'slug' => 'services',
                    'seo' => ['description' => 'Strategy, operations and finance support for growing companies.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Services', 'subheading' => 'Three ways we help, each with a clear scope and a fixed price.', 'buttons' => []]],
                        ['type' => 'services', 'data' => ['columns' => 3, 'items' => [
                            ['icon' => 'lightbulb', 'title' => 'Strategy review', 'description' => 'Four workshops and a written plan your leadership team owns.', 'price' => 'From £4,500'],
                            ['icon' => 'layers', 'title' => 'Operations audit', 'description' => 'We map how work really flows and remove what slows it down.', 'price' => 'From £3,800'],
                            ['icon' => 'bar-chart', 'title' => 'Finance partner', 'description' => 'Monthly reporting, forecasting and a seat at your board meetings.', 'price' => 'From £1,200 a month'],
                        ]]],
                        ['type' => 'faq', 'data' => ['heading' => 'Common questions', 'items' => [
                            ['question' => 'How long does an engagement take?', 'answer' => 'Most strategy and operations projects take six to ten weeks. Finance support runs month to month.'],
                            ['question' => 'Do you work with companies outside the region?', 'answer' => 'Yes. Much of our work happens remotely, with on-site days where they help.'],
                            ['question' => 'What happens after the project?', 'answer' => 'You keep everything we produce.'],
                        ]]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'split', 'heading' => 'Not sure where to start?', 'text' => 'Tell us what is on your mind and we will suggest the smallest useful next step.', 'buttons' => [$contact]], 'settings' => ['background' => 'muted']],
                    ],
                ],
                'contact' => [
                    'title' => 'Contact',
                    'slug' => 'contact',
                    'seo' => ['description' => 'Get in touch to arrange a free first conversation.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Contact us', 'subheading' => 'Tell us what you need and we will reply by email.', 'buttons' => []]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:contact', 'heading' => 'Send us a message', 'intro' => 'Tell us a little about your company and what you need.']],
                        ['type' => 'contact_details', 'data' => ['heading' => 'Other ways to reach us', 'source' => 'site']],
                    ],
                ],
                'privacy' => [
                    'title' => 'Privacy policy',
                    'slug' => 'privacy-policy',
                    'template' => 'narrow',
                    'blocks' => [
                        $this->richText(
                            $this->paragraph('This is a starting point. Replace it with a policy that describes what your company actually collects, why, how long you keep it and how people can contact you about their data.'),
                            $this->heading('What we collect'),
                            $this->paragraph('When you use our contact form we receive the details you enter. We use them only to reply to you.'),
                        ),
                    ],
                ],
            ],
            'posts' => [
                'welcome' => [
                    'title' => 'Three signs your plan needs a refresh',
                    'slug' => 'three-signs-your-plan-needs-a-refresh',
                    'excerpt' => 'If your team cannot name your top three priorities, the plan is not doing its job.',
                    'category_ids' => ['@category:insights'],
                    'tag_ids' => ['@tag:strategy'],
                    'featured' => true,
                    'blocks' => [$this->richText(
                        $this->paragraph('A plan is only useful if it changes what people do on a Monday morning. Here are three signs yours has drifted.'),
                        $this->heading('1. Nobody can name the priorities'),
                        $this->paragraph('Ask five people what matters most this year. If you hear five different answers, the plan is not shared.'),
                        $this->heading('2. Every project is urgent'),
                        $this->paragraph('When everything is a priority, nothing is. A good plan makes saying no easier.'),
                        $this->heading('3. The numbers surprise you'),
                        $this->paragraph('If month-end results regularly surprise the leadership team, the plan and the forecast have come apart.'),
                    )],
                ],
                'office' => [
                    'title' => 'We have moved to a new office',
                    'slug' => 'we-have-moved',
                    'excerpt' => 'Same team, more meeting space, and coffee that is noticeably better.',
                    'category_ids' => ['@category:news'],
                    'blocks' => [$this->richText(
                        $this->paragraph('We have moved to a larger office in the centre of town, with two meeting rooms for client workshops. Our phone number and email stay the same.'),
                    )],
                ],
            ],
            'design' => [
                'header' => [
                    'layout' => 'logo_left',
                    'menu' => '@menu:main',
                    'primary_cta' => ['label' => 'Contact us', 'url' => '{page:contact}'],
                    'show_login' => false,
                ],
                'footer' => [
                    'description' => 'Independent advisers for owner-led companies.',
                    'columns' => [
                        ['heading' => 'Company', 'menu' => '@menu:company'],
                    ],
                    'legal_menu' => '@menu:legal',
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('about', 'About'),
                        $this->pageLink('services', 'Services'),
                        $this->blogLink('News'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                    'company' => ['name' => 'Company', 'items' => [
                        $this->pageLink('about', 'About us'),
                        $this->pageLink('services', 'Services'),
                        $this->pageLink('contact', 'Contact'),
                    ]],
                    'legal' => ['name' => 'Legal', 'items' => [
                        $this->pageLink('privacy', 'Privacy policy'),
                    ]],
                ],
            ],
        ];
    }
}
