<?php

namespace Database\Seeders;

use App\Filament\Pages\SetUp;
use App\Models\ErrorPage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\StarterAccounts;
use App\Templates\StarterHomepage;
use App\Templates\TemplateStyling;
use Illuminate\Database\Seeder;

/**
 * Class DatabaseSeeder.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        foreach (config('site-defaults', []) as $group => $settings) {
            foreach ($settings as $key => $meta) {
                Setting::firstOrCreate(
                    ['key' => $key],
                    [
                        'value' => $meta['type'] === 'boolean'
                            ? ($meta['value'] ? 'true' : 'false')
                            : (string) $meta['value'],
                        'type' => $meta['type'],
                        'group' => $group,
                    ]
                );
            }
        }

        // Seeding an install that already has a website must not send its
        // administrators back through first-run setup. The untouched starter
        // homepage (below) does not count: every new site has it.
        if (app(StarterHomepage::class)->siteHasOtherContent()) {
            // Through the model: setting values are stored encrypted.
            Setting::query()->where('key', SetUp::SETTING)->first()?->update(['value' => 'true']);
        }

        $adminRole = Role::firstOrCreate([
            'name' => 'admin',
            'guard_name' => 'web',
        ]);

        $userRole = Role::firstOrCreate([
            'name' => 'user',
            'guard_name' => 'web',
        ]);

        $adminUser = User::query()->whereHas('roles', fn ($query) => $query->whereKey($adminRole->getKey()))->oldest('id')->first();

        // Starter accounts share the password "password" so a fresh download
        // can be explored immediately. In production they must choose a new
        // password before doing anything else (RequirePasswordChange). Never
        // on a site in use: the password is public, so seeding again would
        // hand anyone a super admin account.
        if ($adminUser === null && ! Setting::getBooleanValue(SetUp::SETTING, false)) {
            $adminUser = $this->starterAccount(StarterAccounts::ADMIN, 'Admin User');
            $adminUser->markEmailAsVerified();
            $adminUser->syncRoles([$adminRole]);

            // Demo members for trying the member area; setup removes them.
            foreach (StarterAccounts::MEMBERS as $number => $email) {
                $this->starterAccount($email, 'User '.['One', 'Two'][$number])->syncRoles([$userRole]);
            }
        }

        if ((bool) config('billing.enabled')) {
            $this->call(BillingSeeder::class);
        }

        // Content is written in an administrator's name.
        if ($adminUser !== null) {
            // A new site starts with a real, editable homepage (Website › Pages › Home).
            app(StarterHomepage::class)->installIfNew($adminUser);

            // The site's styling follows its template's CSS file until someone edits it in Design.
            app(TemplateStyling::class)->sync($adminUser, app(StarterHomepage::class)->template());
        }

        // The error pages (404, 403 ...), with default text to edit.
        ErrorPage::ensureAll();
    }

    private function starterAccount(string $email, string $name): User
    {
        $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => StarterAccounts::PASSWORD]);

        if ($user->wasRecentlyCreated) {
            $user->forceFill(['must_change_password' => true])->save();
        }

        return $user;
    }
}
