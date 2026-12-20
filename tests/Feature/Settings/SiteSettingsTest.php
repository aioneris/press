<?php

namespace Tests\Feature\Settings;

use App\Filament\Pages\SiteSettings;
use App\Models\Setting;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Class SiteSettingsTest.
 */
class SiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected $user;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::truncate();

        // Create user with required permission
        $this->user = User::factory()->create();

        // Allow all gates during test
        Gate::before(fn () => true);

        $this->actingAs($this->user);
    }

    #[Test]
    public function mount_populates_form_with_existing_settings()
    {
        Setting::create([
            'key' => 'site.name',
            'value' => 'Acme Corp',
            'type' => 'string',
            'group' => 'site',
        ]);
        Setting::create([
            'key' => 'site.description',
            'value' => 'Plants and pots',
            'type' => 'string',
            'group' => 'site',
        ]);

        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet([
                'data.site.name' => 'Acme Corp',
                'data.site.description' => 'Plants and pots',
            ]);
    }

    #[Test]
    public function modules_without_a_stored_setting_show_their_effective_default()
    {
        Setting::create([
            'key' => 'features.blog',
            'value' => 'false',
            'type' => 'boolean',
            'group' => 'features',
        ]);

        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet([
                'data.features.blog' => false,
                'data.features.billing' => true,
                'data.features.social_login' => true,
                'data.features.newsletter' => false,
            ]);
    }

    #[Test]
    public function validation_fails_if_required_fields_are_missing()
    {
        Livewire::test(SiteSettings::class)
            // we don’t set logo or the required selects
            ->call('submit')
            ->assertHasErrors([
                'data.site.timezone' => 'required',
                'data.site.language' => 'required',
            ]);
    }

    #[Test]
    public function file_upload_logo_is_optional_if_not_already_set()
    {
        // no logo seeded in DB
        Livewire::test(SiteSettings::class)
            ->call('submit')
            ->assertHasNoErrors(['data.site.logo']);
    }

    #[Test]
    public function saving_says_what_is_wrong_when_a_field_on_another_tab_is_invalid()
    {
        foreach (['site.name' => 'Acme', 'site.url' => 'https://acme.test', 'site.description' => 'Plants', 'site.timezone' => 'UTC', 'site.language' => 'en'] as $key => $value) {
            Setting::create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'site']);
        }

        $page = Livewire::test(SiteSettings::class)
            ->set('data.site.name', 'Renamed')
            ->callAction(TestAction::make('save')->schemaComponent())
            ->assertHasErrors('data.site.url')
            ->assertNotified(__('message.settings_not_saved'))
            ->assertActionNotMounted();

        $this->assertSame('Acme', Setting::getValue('site.name'));

        $page->set('data.site.url', 'acme.test')
            ->callAction(TestAction::make('save')->schemaComponent())
            ->assertHasNoErrors()
            ->assertNotified(__('message.settings_saved'));

        $this->assertSame('Renamed', Setting::getValue('site.name'));
    }
}
