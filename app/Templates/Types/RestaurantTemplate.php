<?php

namespace App\Templates\Types;

use App\Templates\StarterTemplate;

/**
 * A restaurant's, café's or bakery's site: menu, hours, story and bookings by request.
 */
final class RestaurantTemplate extends StarterTemplate
{
    public function key(): string
    {
        return 'restaurant';
    }

    public function name(): string
    {
        return 'Restaurant website';
    }

    public function description(): string
    {
        return 'For restaurants, cafés and bakeries: the menu, opening hours, your story and booking requests.';
    }

    public function icon(): string
    {
        return 'heroicon-o-cake';
    }

    public function preset(): string
    {
        return 'editorial';
    }

    public function definition(): array
    {
        $book = ['label' => 'Book a table', 'url' => '{page:book}', 'style' => 'primary'];
        $hours = ['type' => 'opening_hours', 'data' => ['heading' => 'Opening hours', 'note' => 'Sample hours: change them to yours.', 'days' => array_map(
            fn (string $day) => ['day' => $day, 'closed' => $day === 'monday', 'opens' => '12:00', 'closes' => in_array($day, ['friday', 'saturday'], true) ? '23:00' : '22:00'],
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        )]];

        return [
            'features' => ['features.contact_forms' => true],
            'media' => [
                'hero' => $this->artwork('the-table.jpg', '#7c2d12', '#fbbf24', 'circles'),
                'kitchen' => $this->artwork('the-kitchen.jpg', '#14532d', '#a3e635', 'waves'),
                'dish1' => $this->artwork('starters.jpg', '#9a3412', '#fdba74', 'circles'),
                'dish2' => $this->artwork('mains.jpg', '#881337', '#fb7185', 'waves'),
                'dish3' => $this->artwork('desserts.jpg', '#78350f', '#fde68a', 'blocks'),
            ],
            'forms' => [
                'booking' => ['name' => 'Table request', 'kind' => 'enquiry', 'success_message' => 'Thank you. This is a request, not a confirmed table: we will reply to confirm.'],
            ],
            'posts' => [],
            'homepage' => 'home',
            'pages' => [
                'home' => [
                    'title' => 'Home',
                    'slug' => 'home',
                    'template' => 'landing',
                    'seo' => ['description' => '{site:name}: our menu, opening hours and how to book.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'split', 'heading' => 'Good food, and time to enjoy it', 'subheading' => 'Seasonal cooking, a short menu and a table with your name on it.', 'image_id' => '@media:hero', 'buttons' => [
                            $book,
                            ['label' => 'See the menu', 'url' => '{page:menu}', 'style' => 'outline'],
                        ]]],
                        ['type' => 'gallery', 'data' => ['heading' => 'From the kitchen', 'columns' => 3, 'lightbox' => true, 'images' => [
                            ['media_id' => '@media:dish1', 'alt' => 'Abstract artwork', 'caption' => 'Small plates'],
                            ['media_id' => '@media:dish2', 'alt' => 'Abstract artwork', 'caption' => 'Mains'],
                            ['media_id' => '@media:dish3', 'alt' => 'Abstract artwork', 'caption' => 'Desserts'],
                        ]]],
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:kitchen', 'alt' => 'Abstract artwork', 'image_position' => 'left', 'eyebrow' => 'Our story', 'heading' => 'Why we cook', 'text' => 'Tell guests who is in the kitchen, where the food comes from and what they should not leave without trying.', 'buttons' => [['label' => 'About us', 'url' => '{page:about}', 'style' => 'secondary']]], 'settings' => ['background' => 'muted']],
                        $hours,
                        ['type' => 'call_to_action', 'data' => ['variant' => 'split', 'heading' => 'Hungry?', 'text' => 'Ask for a table and we will reply to confirm it.', 'buttons' => [$book]], 'settings' => ['background' => 'primary']],
                    ],
                ],
                'menu' => [
                    'title' => 'Menu',
                    'slug' => 'menu',
                    'seo' => ['description' => 'What we are serving at {site:name}.'],
                    'blocks' => [
                        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Menu', 'subheading' => 'Sample dishes and prices: replace them with your own.', 'buttons' => []]],
                        ['type' => 'services', 'data' => ['heading' => 'Small plates', 'columns' => 2, 'items' => [
                            ['title' => 'Soup of the day', 'description' => 'With warm bread and butter.', 'price' => '£6'],
                            ['title' => 'Charred greens', 'description' => 'Lemon, garlic and toasted seeds.', 'price' => '£7'],
                        ]]],
                        ['type' => 'services', 'data' => ['heading' => 'Mains', 'columns' => 2, 'items' => [
                            ['title' => 'Grilled fish', 'description' => 'Today’s catch, new potatoes and herbs.', 'price' => '£18'],
                            ['title' => 'Slow-cooked beans', 'description' => 'Tomato, peppers and greens.', 'price' => '£14'],
                            ['title' => 'Roast chicken', 'description' => 'Half a bird, gravy and seasonal vegetables.', 'price' => '£17'],
                            ['title' => 'Mushroom pie', 'description' => 'Short pastry and a proper gravy.', 'price' => '£15'],
                        ]], 'settings' => ['background' => 'muted']],
                        ['type' => 'services', 'data' => ['heading' => 'Desserts', 'columns' => 2, 'items' => [
                            ['title' => 'Baked custard', 'description' => 'With stewed fruit.', 'price' => '£7'],
                            ['title' => 'Chocolate cake', 'description' => 'Dark, and served warm.', 'price' => '£8'],
                        ]]],
                        $this->richText($this->heading('Allergies'), $this->paragraph('Tell guests how to ask about allergens before they order.')),
                    ],
                ],
                'about' => [
                    'title' => 'About',
                    'slug' => 'about',
                    'seo' => ['description' => 'The people and the story behind {site:name}.'],
                    'blocks' => [
                        ['type' => 'image_text', 'data' => ['media_id' => '@media:kitchen', 'alt' => 'Abstract artwork', 'image_position' => 'right', 'eyebrow' => 'About', 'heading' => 'The story of {site:name}', 'text' => 'Write your story here: how you started, who cooks and what makes a meal with you different.', 'buttons' => [$book]]],
                    ],
                ],
                'book' => [
                    'title' => 'Book a table',
                    'slug' => 'book',
                    'seo' => ['description' => 'Ask for a table at {site:name}.'],
                    'blocks' => [
                        ['type' => 'form', 'data' => ['form_id' => '@form:booking', 'heading' => 'Ask for a table', 'intro' => 'Give us the day, the time and how many of you there are. We will reply to confirm.']],
                        ['type' => 'contact_details', 'data' => ['heading' => 'Find us', 'source' => 'site']],
                        $hours,
                    ],
                ],
            ],
            'design' => [
                'header' => ['layout' => 'centered', 'menu' => '@menu:main', 'primary_cta' => ['label' => 'Book a table', 'url' => '{page:book}'], 'show_login' => false, 'show_search' => false],
                'footer' => ['description' => 'Seasonal cooking and a warm welcome.', 'columns' => [['heading' => 'Visit', 'menu' => '@menu:main']]],
                'menus' => [
                    'main' => ['name' => 'Main menu', 'items' => [
                        $this->pageLink('menu', 'Menu'),
                        $this->pageLink('about', 'About'),
                        $this->pageLink('book', 'Book'),
                    ]],
                ],
            ],
        ];
    }
}
