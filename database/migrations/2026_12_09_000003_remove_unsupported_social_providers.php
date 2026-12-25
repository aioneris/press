<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Removes stored credentials for the Microsoft, Yahoo and Twitter social
 * login providers, and clears the starter kit's placeholder Google/GitHub
 * credentials so those providers count as "not configured" until real
 * values are saved.
 *
 * Users who previously signed in with a removed provider keep their account
 * and can sign in with Google/GitHub (if linked to the same verified email)
 * or reset their password by email.
 */
return new class extends Migration
{
    private const PLACEHOLDERS = [
        'your_github_client_id',
        'your_github_client_secreate',
        'your_google_client_id.apps.googleusercontent.com',
        'your_google_client_secret',
    ];

    public function up(): void
    {
        DB::table('settings')
            ->where('key', 'like', 'social.microsoft.%')
            ->orWhere('key', 'like', 'social.yahoo.%')
            ->orWhere('key', 'like', 'social.twitter.%')
            ->delete();

        DB::table('settings')
            ->whereIn('key', [
                'social.github.client_id',
                'social.github.client_secret',
                'social.google.client_id',
                'social.google.client_secret',
            ])
            ->get(['id', 'value'])
            ->each(function (object $row): void {
                if (in_array($this->decrypt($row->value), self::PLACEHOLDERS, true)) {
                    DB::table('settings')->where('id', $row->id)->update([
                        'value' => Crypt::encryptString(''),
                        'updated_at' => now(),
                    ]);
                }
            });

        Setting::forgetCache();
    }

    /**
     * The deleted settings held third-party credentials and cannot be restored.
     */
    public function down(): void
    {
        //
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
