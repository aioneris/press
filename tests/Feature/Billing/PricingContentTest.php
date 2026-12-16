<?php

use App\Filament\Clusters\Subscriptions;
use App\Filament\Pages\PricingPage;
use App\Models\User;
use App\Services\Billing\PricingContent;
use Filament\Facades\Filament;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('the pricing page shows the default questions until they are edited', function () {
    $this->get(route('pricing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('content.heading', 'Simple, transparent pricing')
        ->where('content.faq.0.question', 'Can I change plans?')
        ->count('content.faq', 3));
});

test('super admins edit the pricing page heading and questions', function () {
    $this->actingAs(cmsUser('admin'));

    $this->get(PricingPage::getUrl(panel: 'admin'))->assertOk()->assertSee('Is there a contract?');

    Livewire::test(PricingPage::class)
        ->set('data.heading', 'Plans for every team')
        ->set('data.faq', [
            ['question' => 'Do you take transfers?', 'answer' => "Yes.\nSee checkout for details."],
        ])
        ->call('save')
        ->assertHasNoErrors();

    $this->get(route('pricing.show'))->assertInertia(fn (Assert $page) => $page
        ->where('content.heading', 'Plans for every team')
        ->count('content.faq', 1)
        ->where('content.faq.0.answer', "Yes.\nSee checkout for details."));
});

test('a question without an answer is refused', function () {
    $this->actingAs(cmsUser('admin'));

    Livewire::test(PricingPage::class)
        ->set('data.faq', [['question' => 'Half done?', 'answer' => '']])
        ->call('save')
        ->assertHasErrors();

    expect(app(PricingContent::class)->get()['faq'])->toHaveCount(3);
});

test('the questions can be hidden', function () {
    $this->actingAs(cmsUser('admin'));

    Livewire::test(PricingPage::class)->set('data.faq_enabled', false)->call('save');

    $this->get(route('pricing.show'))->assertInertia(fn (Assert $page) => $page->where('content.faq_enabled', false));
});

test('only people who manage plans can edit the pricing page', function (string $role) {
    $this->actingAs(cmsUser($role))->get(PricingPage::getUrl(panel: 'admin'))->assertForbidden();
})->with(['administrator', 'editor']);

test('Administrative › Subscriptions holds plans, the pricing page and customer subscriptions in a side menu', function () {
    $this->actingAs(cmsUser(User::superAdminRoleName()));

    $this->get(Subscriptions::getUrl(panel: 'admin'))->assertRedirect();

    $this->get(PricingPage::getUrl(panel: 'admin'))
        ->assertOk()
        ->assertSee('Plans')
        ->assertSee('Pricing page')
        ->assertSee('Customers')
        ->assertDontSee('Customer Subscriptions');
});
