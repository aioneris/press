<?php

use App\Filament\Pages\ImportExport;
use App\Models\CustomerSubscription;
use App\Models\Page;
use App\Models\PlanPrice;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Services\Portability\ExportArchive;
use App\Services\Portability\ExportFormat;
use App\Services\Portability\ImportException;
use App\Services\Portability\SiteExporter;
use App\Services\Portability\SiteImporter;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
| Subscription plans and prices, taken from one copy of a website to the
| live one.
*/

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Storage::fake('public');
    Storage::fake('local');
    $this->admin = cmsUser('admin');
    $this->files = [];

    $this->gold = SubscriptionPlan::create(['slug' => 'gold', 'name' => 'Gold', 'description' => 'Everything', 'sort_order' => 2, 'is_active' => true, 'is_most_popular' => true, 'cta_type' => 'subscribe', 'stripe_product_id' => 'prod_here']);
    $this->gold->prices()->create(['interval' => 'monthly', 'amount' => 1200, 'trial_days' => 14, 'stripe_price_id' => 'price_here', 'is_active' => true]);
    $this->gold->prices()->create(['interval' => 'annually', 'amount' => 12000, 'trial_days' => 0, 'is_active' => true]);
    $this->gold->features()->create(['feature_key' => 'support', 'feature_name' => 'Support', 'value' => 'true']);
});

afterEach(fn () => array_map(fn (string $path) => @unlink($path), $this->files));

/** Deleted after the test. */
function temporary(string $path): string
{
    test()->files = [...test()->files, $path];

    return $path;
}

function plansFile(): string
{
    return temporary(app(SiteExporter::class)->export(test()->admin, true, ['pricing' => true]));
}

function importPlans(string $path, array $options = []): array
{
    return app(SiteImporter::class)->import(test()->admin, $path, ['pricing' => true, 'conflicts' => SiteImporter::OVERWRITE, ...$options]);
}

/** The same file, with something in it changed. */
function changedFile(string $path, callable $change): string
{
    $copy = temporary((string) tempnam(sys_get_temp_dir(), 'plans-'));
    copy($path, $copy);
    $zip = new ZipArchive;
    $zip->open($copy);
    $content = json_decode($zip->getFromName('content.json'), true);
    $change($content['pricing']);
    $zip->addFromString('content.json', json_encode($content));
    $zip->close();

    return $copy;
}

test('a file with only plans has nothing else, and nothing of Stripe or of subscribers', function () {
    publishContent(Page::class, pageInput(['slug' => 'about-us']));
    $archive = ExportArchive::open(plansFile());

    expect($archive->manifest['version'])->toBe(ExportFormat::VERSION_WITH_PRICING)
        ->and($archive->content['pages'])->toBe([])->and($archive->content['settings'])->toBe([])
        ->and($archive->content['pricing']['currency'])->toBe('USD')
        ->and($archive->content['pricing']['plans'][0])->toMatchArray(['slug' => 'gold', 'name' => 'Gold', 'is_most_popular' => true])
        ->and($archive->content['pricing']['plans'][0]['prices'])->toHaveCount(2)
        ->and(json_encode($archive->content))->not->toContain('prod_here')->not->toContain('price_here');
    // Other files do not mention them, and older websites can still read those.
    $whole = temporary(app(SiteExporter::class)->export($this->admin, false));
    expect(ExportArchive::open($whole)->content)->not->toHaveKey('pricing')->and(ExportArchive::open($whole)->manifest['version'])->toBeLessThan(ExportFormat::VERSION_WITH_PRICING);
});

test('plans are added to a website that has none, and the same file again changes nothing', function () {
    $file = plansFile();
    SubscriptionPlan::query()->delete();

    $report = importPlans($file);
    $plan = SubscriptionPlan::query()->with(['prices', 'features'])->sole();
    expect($report['ok'])->toBeTrue()->and($report['pricing'])->toBe(['Gold: new'])
        ->and($plan->stripe_product_id)->toBeNull()->and($plan->is_most_popular)->toBeTrue()
        ->and($plan->getMonthlyPrice()->amount)->toBe(1200)->and($plan->getMonthlyPrice()->trial_days)->toBe(14)->and($plan->getAnnuallyPrice()->amount)->toBe(12000)
        ->and($plan->features->sole()->feature_name)->toBe('Support');

    $again = importPlans($file);
    expect($again['pricing'])->toBe([])->and($again['unchanged'])->toBe(['Plan “Gold”']);
});

test('a plan here is updated in place, without touching who has it', function () {
    $file = changedFile(plansFile(), function (array &$pricing) {
        $pricing['plans'][0]['prices'] = [['interval' => 'monthly', 'amount' => 1500, 'trial_days' => 7, 'is_active' => true]];
        $pricing['plans'][0]['features'] = [['key' => 'calls', 'name' => 'Calls', 'description' => null, 'value' => null]];
        $pricing['plans'][0]['name'] = 'Gold plus';
    });
    SubscriptionPlan::create(['slug' => 'silver', 'name' => 'Silver']);
    $subscription = CustomerSubscription::create(['user_id' => $this->admin->id, 'plan_id' => $this->gold->id, 'stripe_subscription_id' => 'sub_1', 'stripe_customer_id' => 'cus_1', 'status' => 'active', 'interval' => 'annually', 'amount' => 12000, 'current_period_start' => now(), 'current_period_end' => now()->addYear()]);

    // Checking says what would happen and changes nothing.
    $check = importPlans($file, ['dry_run' => true]);
    expect($check['pricing'])->toBe(['Gold plus: monthly price 12.00 USD → 15.00 USD, monthly trial 14 → 7 days, yearly price 120.00 USD → not sold, name, features'])
        ->and($check['warnings'])->toContain('Plans and prices: these plans are not in the file and stay as they are: Silver.')
        ->and($this->gold->fresh()->name)->toBe('Gold')->and($this->gold->getMonthlyPrice()->amount)->toBe(1200);

    importPlans($file);
    $plan = $this->gold->fresh();
    expect($plan->name)->toBe('Gold plus')->and($plan->stripe_product_id)->toBe('prod_here')
        // A new price at Stripe for new subscribers; the old one was for another amount.
        ->and($plan->getMonthlyPrice()->amount)->toBe(1500)->and($plan->getMonthlyPrice()->stripe_price_id)->toBeNull()
        ->and($plan->getAnnuallyPrice())->toBeNull()->and(PlanPrice::query()->where('interval', 'annually')->count())->toBe(1)
        ->and($plan->features()->pluck('feature_key')->all())->toBe(['calls'])
        ->and($subscription->fresh()->only(['plan_id', 'status', 'amount']))->toEqual(['plan_id' => $plan->id, 'status' => 'active', 'amount' => 12000])
        ->and(SubscriptionPlan::query()->where('slug', 'silver')->exists())->toBeTrue();
});

test('plans are only changed when asked, and the report says so', function () {
    $file = plansFile();
    SubscriptionPlan::query()->delete();
    $report = importPlans($file, ['pricing' => false]);
    expect(SubscriptionPlan::query()->count())->toBe(0)->and(implode(' ', $report['warnings']))->toContain('Update plans and prices');
});

test('prices in another currency are refused', function () {
    $file = plansFile();
    Setting::query()->updateOrCreate(['key' => 'payments.currency'], ['value' => 'NGN', 'type' => 'string', 'group' => 'payments']);
    $report = importPlans($file);
    expect($report['ok'])->toBeFalse()->and($report['errors'][0])->toContain('USD')->toContain('NGN');
});

test('a file that was tampered with is refused', function (callable $change) {
    expect(fn () => importPlans(changedFile(plansFile(), $change)))->toThrow(ImportException::class);
})->with([
    'a script as link' => [function (array &$p) {
        $p['plans'][0]['contact_url'] = 'javascript:alert(1)';
    }],
    'less than nothing' => [function (array &$p) {
        $p['plans'][0]['prices'][0]['amount'] = -5;
    }],
    'part of a cent' => [function (array &$p) {
        $p['plans'][0]['prices'][0]['amount'] = 12.5;
    }],
    'a Stripe product' => [function (array &$p) {
        $p['plans'][0]['stripe_product_id'] = 'prod_theirs';
    }],
    'another interval' => [function (array &$p) {
        $p['plans'][0]['prices'][0]['interval'] = 'weekly';
    }],
]);

test('only people who manage plans take them in or out', function () {
    $staff = cmsUser('administrator');
    $file = plansFile();
    // May change site settings, so may use the page, but not for this.
    $staff->givePermissionTo(Permission::findOrCreate('modify_setting'));
    expect(fn () => app(SiteExporter::class)->export($staff, false, ['pricing' => true]))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SiteImporter::class)->import($staff, $file, ['pricing' => true]))->toThrow(AuthorizationException::class);
});

test('from the page and from the command line', function () {
    $this->actingAs($this->admin);
    $screen = Livewire::test(ImportExport::class)->callAction('export', ['what' => 'chosen', 'parts' => ['pricing'], 'with_media' => true])->assertHasNoActionErrors();
    $name = $screen->instance()->exports()[0]['name'];
    $file = UploadedFile::fake()->createWithContent('plans.zip', Storage::disk('local')->get('exports/'.$name));
    $this->gold->getMonthlyPrice()->update(['amount' => 900]);

    Livewire::test(ImportExport::class)->fillForm(['file' => $file, 'pricing' => true])->call('checkImport')
        ->assertSee('Plans and prices that will change')->assertSee('monthly price 9.00 USD → 12.00 USD')
        ->callAction('import')->assertNotified('Import finished');
    expect($this->gold->getMonthlyPrice()->amount)->toBe(1200);

    $path = temporary(sys_get_temp_dir().'/plans-'.uniqid().'.zip');
    $this->artisan('cms:export', ['path' => $path, '--user' => $this->admin->email, '--plans' => true])->assertSuccessful();
    SubscriptionPlan::query()->delete();
    $this->artisan('cms:import', ['path' => $path, '--user' => $this->admin->email, '--plans' => true])->expectsOutputToContain('Updated: Gold: new')->assertSuccessful();
    expect(SubscriptionPlan::query()->count())->toBe(1);

    // A part that is ticked needs something chosen from it.
    Livewire::test(ImportExport::class)->callAction('export', ['what' => 'chosen', 'parts' => ['pages'], 'pages' => [], 'with_media' => true])->assertHasActionErrors(['pages']);
    Livewire::test(ImportExport::class)->callAction('export', ['what' => 'chosen', 'parts' => [], 'with_media' => true])->assertHasActionErrors(['parts']);
});
