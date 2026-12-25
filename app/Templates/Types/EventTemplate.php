<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A single event's site: programme, venue, questions and registration by form.
 */
final class EventTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'event';
    }

    public function name(): string
    {
        return 'Event website';
    }

    public function description(): string
    {
        return 'For conferences, festivals and weddings: the programme, the venue, common questions and registration.';
    }

    public function icon(): string
    {
        return 'heroicon-o-calendar-days';
    }

    public function preset(): string
    {
        return 'bold';
    }

    public function definition(): array
    {
        $register = ['label' => 'Register', 'url' => '{page:register}', 'style' => 'primary'];

        return [
            'features' => ['features.contact_forms' => true],
            'media' => [
                'hero' => $this->artwork('the-day.jpg', '#be123c', '#fbbf24', 'blocks'),
                'venue' => $this->artwork('the-venue.jpg', '#1e3a8a', '#f472b6', 'waves'),
            ],
            'forms' => [
                'register' => ['name' => 'Registration', 'kind' => 'contact', 'success_message' => 'Thank you. We have your details and will send the next steps by email.'],
            ],
            'posts' => [],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name}: programme, venue and registration.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'background_image', 'heading' => 'Save the date', 'subheading' => 'Put the date, the city and the reason to come here.', 'image_id' => '@media:hero', 'buttons' => [
                            $register,
                            ['label' => 'See the programme', 'url' => '{page:programme}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'feature_grid', 'data' => ['heading' => 'At a glance', 'columns' => 3, 'items' => [
                            ['icon' => 'calendar', 'title' => 'When', 'description' => 'Your date, and when the doors open.'],
                            ['icon' => 'map-pin', 'title' => 'Where', 'description' => 'The venue, and the nearest stop.'],
                            ['icon' => 'users', 'title' => 'Who', 'description' => 'The people you hope will come.'],
                        ]], 'settings' => ['alignment' => 'center']],
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:venue', 'alt' => 'Abstract artwork', 'image_position' => 'left', 'eyebrow' => 'The venue', 'heading' => 'Where it happens', 'text' => 'Describe the place: how to get there, where to stay and what to bring.', 'buttons' => []], 'settings' => ['background' => 'muted']],
                        ['type' => 'faq', 'data' => ['heading' => 'Good to know', 'items' => [
                            ['question' => 'Can I bring someone?', 'answer' => 'Say how guests should register.'],
                            ['question' => 'Is the venue step-free?', 'answer' => 'Describe entrances, lifts and seating.'],
                            ['question' => 'Will there be food?', 'answer' => 'Say what is served, and how to tell you about allergies.'],
                        ]]],
                        ['type' => 'call_to_action', 'data' => ['variant' => 'centered', 'heading' => 'See you there', 'text' => 'Tell us you are coming.', 'buttons' => [$register]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'programme' => [
                    'title' => 'Programme',
                    'slug' => 'programme',
                    'seo' => ['description' => 'What happens, and when.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Programme', 'subheading' => 'A sample running order: change the times and names.', 'buttons' => []]],
                        ['type' => 'feature_grid', 'data' => ['columns' => 2, 'items' => [
                            ['icon' => 'clock', 'title' => '10:00 Doors open', 'description' => 'Coffee and hellos.'],
                            ['icon' => 'clock', 'title' => '11:00 Opening', 'description' => 'Who welcomes everyone, and what the day is about.'],
                            ['icon' => 'clock', 'title' => '13:00 Lunch', 'description' => 'Where it is served.'],
                            ['icon' => 'clock', 'title' => '14:30 Main session', 'description' => 'The part people came for.'],
                            ['icon' => 'clock', 'title' => '17:00 Closing', 'description' => 'Thank-yous, and what happens next.'],
                            ['icon' => 'clock', 'title' => '18:00 Evening', 'description' => 'Music, dinner or an early night.'],
                        ]]],
                    ],
                ],
                'register' => [
                    'title' => 'Register',
                    'slug' => 'register-for-the-event',
                    'template' => 'narrow',
                    'seo' => ['description' => 'Tell us you are coming to {site:name}.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:register', 'heading' => 'Tell us you are coming', 'intro' => 'Say who is coming and anything we should know, such as access needs.']],
                    ],
                ],
            ],
            'design' => [
                'header' => ['layout' => 'split', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Register', 'url' => '{page:register}'], 'show_login' => false, 'show_search' => false],
                'footer' => ['description' => 'We hope you can make it.', 'columns' => [['heading' => 'Event', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('programme', 'Programme'),
                        $this->pageLink('register', 'Register'),
                    ]],
                ],
            ],
        ];
    }
}
