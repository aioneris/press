<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A software product's marketing site: landing page, features, pricing
 * (from Billing when it is switched on), changelog and support.
 */
final class SaasTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'saas';
    }

    public function name(): string
    {
        return 'SaaS landing page';
    }

    public function description(): string
    {
        return 'For a software product: a landing page, features, pricing, changelog and support.';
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
        $start = ['label' => 'Start free trial', 'url' => '{page:pricing}', 'style' => 'primary'];

        return [
            'features' => ['features.blog' => true, 'features.contact_forms' => true],
            'media' => [
                'hero' => ['file' => 'product.jpg', 'alt' => 'Abstract artwork in violet tones', 'colors' => ['#4c1d95', '#a855f7'], 'shape' => 'blocks'],
                'workflow' => ['file' => 'workflow.jpg', 'alt' => 'Abstract artwork in indigo tones', 'colors' => ['#312e81', '#38bdf8'], 'shape' => 'waves'],
            ],
            'forms' => [
                'support' => ['name' => 'Contact support', 'kind' => 'contact', 'success_message' => 'Thank you. We have your message and will reply by email.'],
            ],
            'categories' => ['changelog' => 'Changelog', 'guides' => 'Guides'],
            'tags' => ['release' => 'Release', 'tips' => 'Tips'],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => 'Plan, track and ship work in one calm place your whole team will actually use.'],
                    'blocks' => [
                        ['type' => 'announcement', 'data' => ['text' => 'New: automations are here. Set up your first one in two minutes.', 'tone' => 'brand', 'icon' => 'zap', 'link_label' => 'Read more', 'link_url' => '{post:automations}', 'dismissible' => true]],
                        ['type' => 'hero', 'data' => [
                            'variant' => 'split',
                            'heading' => 'Ship work, not status updates',
                            'subheading' => 'Plan, track and deliver projects in one calm place your whole team will actually use.',
                            'image_id' => '@media:hero',
                            'buttons' => [$start, ['label' => 'See features', 'url' => '{page:features}', 'style' => 'outline']],
                        ]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Everything in one place', 'intro' => 'Replace the spreadsheet, the chat thread and the weekly status meeting.', 'columns' => 3, 'items' => [
                            ['icon' => 'layers', 'title' => 'Boards and lists', 'description' => 'See work the way your team thinks about it.'],
                            ['icon' => 'zap', 'title' => 'Automations', 'description' => 'Move cards, assign people and send reminders automatically.'],
                            ['icon' => 'bar-chart', 'title' => 'Reports', 'description' => 'Know what shipped, what slipped and why.'],
                            ['icon' => 'users', 'title' => 'Guests', 'description' => 'Invite clients to the boards they need, nothing more.'],
                            ['icon' => 'lock', 'title' => 'Secure by default', 'description' => 'Single sign-on and an audit log.'],
                            ['icon' => 'headphones', 'title' => 'Real support', 'description' => 'People who read your message and answer it.'],
                        ]], 'settings' => ['alignment' => 'center']],
                        ['type' => 'image_text', 'data' => [
                            'media_id' => '@media:workflow', 'alt' => 'Abstract artwork in indigo tones', 'image_position' => 'left',
                            'eyebrow' => 'Workflow', 'heading' => 'From idea to done in one view',
                            'text' => 'Capture requests, plan the week and track delivery without switching tools. Everyone sees the same picture, so nobody has to ask for an update.',
                            'buttons' => [['label' => 'Explore features', 'url' => '{page:features}', 'style' => 'secondary']],
                        ]],
                        ['type' => 'pricing_table', 'data' => ['heading' => 'Simple pricing', 'intro' => 'Start free for 14 days. No card needed.', 'interval' => 'monthly'], 'settings' => ['anchor' => 'pricing', 'alignment' => 'center']],
                        ['type' => 'faq', 'data' => ['heading' => 'Questions', 'items' => [
                            ['question' => 'Is there a free trial?', 'answer' => 'Yes. Every plan starts with 14 days free, and you do not need a card to start.'],
                            ['question' => 'Can I import from another tool?', 'answer' => 'Yes. Import from a spreadsheet or most popular project tools in a few clicks.'],
                            ['question' => 'Can I cancel at any time?', 'answer' => 'Yes. Cancel from your account settings and you will not be charged again.'],
                        ]]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'centered', 'heading' => 'Try it with your team today', 'text' => 'Set up in minutes. Free for 14 days.', 'buttons' => [$start]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'features' => [
                    'title' => 'Features',
                    'slug' => 'features',
                    'seo' => ['description' => 'Boards, automations, reports and everything else your team needs to ship.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Features', 'subheading' => 'Built for teams who would rather do the work than talk about it.', 'buttons' => [$start]]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Plan', 'columns' => 3, 'items' => [
                            ['icon' => 'layers', 'title' => 'Boards, lists and timelines', 'description' => 'Switch views without losing anything.'],
                            ['icon' => 'calendar', 'title' => 'Due dates and reminders', 'description' => 'Nobody is surprised by a deadline.'],
                            ['icon' => 'users', 'title' => 'Workload view', 'description' => 'See who is stretched before it becomes a problem.'],
                        ]]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Automate', 'columns' => 3, 'items' => [
                            ['icon' => 'zap', 'title' => 'Rules', 'description' => 'When this happens, do that. No code.'],
                            ['icon' => 'mail', 'title' => 'Email to task', 'description' => 'Forward a request and it becomes a card.'],
                            ['icon' => 'code', 'title' => 'API and webhooks', 'description' => 'Connect the tools you already use.'],
                        ]], 'settings' => ['background' => 'muted']],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'Stay secure', 'columns' => 3, 'items' => [
                            ['icon' => 'lock', 'title' => 'Single sign-on', 'description' => 'Sign in with your company account.'],
                            ['icon' => 'shield-check', 'title' => 'Audit log', 'description' => 'Every change, recorded.'],
                            ['icon' => 'globe', 'title' => 'Data residency', 'description' => 'Choose where your data is stored.'],
                        ]]],
                    ],
                ],
                'pricing' => [
                    'title' => 'Pricing',
                    'slug' => 'pricing',
                    'seo' => ['description' => 'Plans for teams of every size. Start free for 14 days.'],
                    'blocks' => [
                        ['type' => 'pricing_table', 'data' => ['heading' => 'Plans for every team', 'intro' => 'Start free for 14 days. No card needed.', 'interval' => 'monthly'], 'settings' => ['alignment' => 'center']],
                        $this->richText(
                            $this->heading('Setting up your plans'),
                            $this->paragraph('This table shows the plans from Billing in the admin. Until billing is switched on, write your plans here instead, or replace this page with a Services block.'),
                        ),
                        ['type' => 'faq', 'data' => ['heading' => 'Billing questions', 'items' => [
                            ['question' => 'Do you offer annual billing?', 'answer' => 'Yes. Pay yearly and get two months free.'],
                            ['question' => 'Can I change plans later?', 'answer' => 'Yes. Upgrades take effect immediately; downgrades at the end of the billing period.'],
                        ]]],
                    ],
                ],
                'support' => [
                    'title' => 'Support',
                    'slug' => 'support',
                    'seo' => ['description' => 'Get help from the team behind the product.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'How can we help?', 'subheading' => 'Write to us and a person will answer.', 'buttons' => []]],
                        ['type' => 'form', 'data' => ['form_id' => '@form:support', 'heading' => 'Contact support', 'intro' => 'Include your account email so we can find you quickly.']],
                    ],
                ],
                'terms' => [
                    'title' => 'Terms of service',
                    'slug' => 'terms',
                    'template' => 'narrow',
                    'blocks' => [$this->richText(
                        $this->paragraph('Replace this page with your terms of service. They should describe what customers may and may not do, how billing works, and what happens to their data if they leave.'),
                    )],
                ],
                'privacy' => [
                    'title' => 'Privacy policy',
                    'slug' => 'privacy-policy',
                    'template' => 'narrow',
                    'blocks' => [$this->richText(
                        $this->paragraph('Replace this page with your privacy policy: what you collect, why, who processes it on your behalf and how long you keep it.'),
                    )],
                ],
            ],
            'posts' => [
                'automations' => [
                    'title' => 'Automations are here',
                    'slug' => 'automations-are-here',
                    'excerpt' => 'Set rules once and let the busywork take care of itself.',
                    'category_ids' => ['@category:changelog'],
                    'tag_ids' => ['@tag:release'],
                    'featured' => true,
                    'blocks' => [$this->richText(
                        $this->paragraph('Automations let you describe what should happen when something changes, and then stop thinking about it.'),
                        $this->heading('What you can automate'),
                        $this->bullets(['Move a card when its checklist is complete.', 'Assign a reviewer when work is ready.', 'Send a reminder the day before something is due.']),
                    )],
                ],
                'weekly' => [
                    'title' => 'How to run a 15-minute weekly review',
                    'slug' => 'fifteen-minute-weekly-review',
                    'excerpt' => 'A simple routine that keeps a team aligned without another meeting.',
                    'category_ids' => ['@category:guides'],
                    'tag_ids' => ['@tag:tips'],
                    'blocks' => [$this->richText(
                        $this->paragraph('Every Friday, spend fifteen minutes on three questions: what shipped, what slipped and what is next.'),
                        $this->heading('Keep it short'),
                        $this->paragraph('Use the board, not slides. If something needs discussion, take it out of the review.'),
                    )],
                ],
            ],
            'design' => [
                'header' => [
                    'layout' => 'logo_left',
                    'menu' => '@menu:main',
                    'primary_cta' => ['label' => 'Start free trial', 'url' => '{page:pricing}'],
                    'show_login' => true,
                ],
                'footer' => [
                    'description' => 'Plan, track and ship work in one calm place.',
                    'columns' => [
                        ['heading' => 'Product', 'menu' => '@menu:product'],
                        ['heading' => 'Resources', 'menu' => '@menu:resources'],
                    ],
                    'legal_menu' => '@menu:legal',
                ],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('features', 'Features'),
                        $this->pageLink('pricing', 'Pricing'),
                        $this->categoryLink('changelog', 'Changelog'),
                        $this->pageLink('support', 'Support'),
                    ]],
                    'product' => ['name' => 'Product', 'items' => [
                        $this->pageLink('features', 'Features'),
                        $this->pageLink('pricing', 'Pricing'),
                        $this->categoryLink('changelog', 'Changelog'),
                    ]],
                    'resources' => ['name' => 'Resources', 'items' => [
                        $this->categoryLink('guides', 'Guides'),
                        $this->pageLink('support', 'Support'),
                    ]],
                    'legal' => ['name' => 'Legal', 'items' => [
                        $this->pageLink('terms', 'Terms'),
                        $this->pageLink('privacy', 'Privacy'),
                    ]],
                ],
            ],
        ];
    }
}
