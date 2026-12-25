<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Moves the starter defaults from pressbyc.com to pressbyc.com: the
 * site address, when it is still the untouched default, and the demo
 * sign-ins, when they still exist. Anything an administrator has changed is
 * left alone.
 */
return new class extends Migration
{
    private const SITE_URL = ['pressbyc.com', 'pressbyc.com'];

    /**
     * old email => new email
     */
    private const ACCOUNTS = [
        'demo@pressbyc.com' => 'demo@pressbyc.com',
        'user1@pressbyc.com' => 'user1@pressbyc.com',
        'user2@pressbyc.com' => 'user2@pressbyc.com',
    ];

    public function up(): void
    {
        $this->swapSiteUrl(...self::SITE_URL);

        foreach (self::ACCOUNTS as $old => $new) {
            $this->renameAccount($old, $new);
        }
    }

    public function down(): void
    {
        $this->swapSiteUrl(...array_reverse(self::SITE_URL));

        foreach (self::ACCOUNTS as $old => $new) {
            $this->renameAccount($new, $old);
        }
    }

    private function swapSiteUrl(string $from, string $to): void
    {
        $row = DB::table('settings')->where('key', 'site.url')->first(['id', 'value']);

        if ($row !== null && $this->decrypt($row->value) === $from) {
            DB::table('settings')->where('id', $row->id)->update([
                'value' => Crypt::encryptString($to),
                'updated_at' => now(),
            ]);
        }

        Setting::forgetCache();
    }

    private function renameAccount(string $from, string $to): void
    {
        if (DB::table('users')->where('email', $to)->exists()) {
            return;
        }

        DB::table('users')->where('email', $from)->update(['email' => $to, 'updated_at' => now()]);
    }

    private function decrypt(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null;
        }
    }
};
